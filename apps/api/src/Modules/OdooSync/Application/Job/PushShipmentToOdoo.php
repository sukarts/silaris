<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Job;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Silaris\Modules\OdooSync\Application\Service\EntityMap;
use Silaris\Modules\OdooSync\Application\Service\ShipmentsToOdoo;
use Silaris\Modules\OdooSync\Application\Service\SyncLogger;
use Silaris\Modules\OdooSync\Application\Translator\ShipmentTranslator;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClient;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClientFactory;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooRequestFailed;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Silaris\Modules\Shipment\Infrastructure\Persistence\Model\ShipmentModel;
use Throwable;

/**
 * Étape 29, D1 — le dossier SILARIS devient (ou tient à jour) son compte analytique Odoo.
 * Création à l'ouverture ; ensuite, seuls les écarts avec Odoo sont écrits, pour ne pas réécrire
 * la référence BL verrouillée (action 837) ni effacer ce que l'équipe saisit dans Odoo.
 */
final class PushShipmentToOdoo implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    private const MODEL = 'account.analytic.account';

    public int $tries = 3;

    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(
        public readonly string $tenantId,
        public readonly string $shipmentId,
    ) {
        $this->onQueue('odoo');
    }

    /** Une rafale de modifications (booking, BL, conteneurs) ne donne qu'un envoi. */
    public function uniqueId(): string
    {
        return "{$this->tenantId}:{$this->shipmentId}";
    }

    /** Met le dossier en file si ses dossiers partent dans Odoo ; après commit. */
    public static function enqueue(?string $tenantId, ?string $shipmentId): void
    {
        if ($tenantId !== null && $shipmentId !== null && ShipmentsToOdoo::enabled($tenantId)) {
            self::dispatch($tenantId, $shipmentId)->afterCommit();
        }
    }

    /**
     * Rattrapage horaire (odoo:sync) : dossiers ouverts, ou clos depuis moins de 30 jours, dont Odoo
     * n'a pas la dernière version — dates d'arrivée du suivi, envoi perdu, panne d'Odoo.
     */
    public static function queueChanged(string $tenantId): int
    {
        $config = self::config($tenantId);
        $pushed = DB::table('odoo_entity_maps')->where('tenant_id', $tenantId)->where('entity_type', 'shipment')
            ->pluck('checksum', 'silaris_id');
        $translator = app(ShipmentTranslator::class);
        $count = 0;

        ShipmentModel::query()
            ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>', now()->subDays(30)))
            ->each(function (ShipmentModel $shipment) use ($tenantId, $config, $pushed, $translator, &$count) {
                if (! $pushed->has($shipment->id) && ! self::eligible($shipment, $config)) {
                    return;
                }
                try {
                    $checksum = self::checksum($translator->toOdoo($shipment, $config));
                } catch (OdooRequestFailed) {
                    $checksum = null; // l'envoi échouera et laissera son message au journal
                }
                if ($checksum === null || $pushed->get($shipment->id) !== $checksum) {
                    self::dispatch($tenantId, $shipment->id);
                    $count++;
                }
            });

        return $count;
    }

    public function handle(
        TenantContext $tenant,
        OdooClientFactory $factory,
        ShipmentTranslator $translator,
        EntityMap $map,
        SyncLogger $logger,
    ): void {
        if (! ShipmentsToOdoo::enabled($this->tenantId)) {
            return; // interrupteur coupé depuis la mise en file
        }
        $tenant->set($this->tenantId);
        $start = hrtime(true);

        try {
            $shipment = ShipmentModel::findOrFail($this->shipmentId);
            $config = self::config($this->tenantId);
            $odooId = $map->odooIdOf('shipment', $shipment->id);
            // Un dossier ouvert avant la mise en service n'est pas poussé : la reprise (lot 4) le relie.
            if ($odooId === null && ! self::eligible($shipment, $config)) {
                return;
            }

            $data = $translator->toOdoo($shipment, $config);
            $client = $factory->forCurrentTenant();
            $types = $data['containers'] === [] ? [] : $this->containerTypes($client);
            // Création perdue sur un délai dépassé, ou dossier déjà présent dans Odoo : repris par son nom.
            $odooId ??= $client->call(self::MODEL, 'search', ['domain' => [['name', '=', $shipment->reference]], 'limit' => 1])[0] ?? null;

            if ($odooId === null) {
                $written = $data['vals'] + [
                    'x_date_etape' => today()->toDateString(),
                    'x_conteneur_ids' => array_map(fn (array $c) => [0, 0, $this->containerVals($c, $types)], $data['containers']),
                ];
                $odooId = $client->create(self::MODEL, $written);
            } else {
                $written = $this->update($client, (int) $odooId, $data, $types);
            }

            $map->remember('shipment', $shipment->id, self::MODEL, (int) $odooId, 'push', self::checksum($data));
            $logger->log('shipment', $shipment->id, 'push', 'success', $written, attempts: $this->attempts(), durationMs: (int) ((hrtime(true) - $start) / 1e6));
        } catch (OdooRequestFailed $e) {
            // Refus d'Odoo (numéro en double, BL verrouillé, client non relié) : inutile de retenter.
            $logger->log('shipment', $this->shipmentId, 'push', 'dead_letter', null, $e->getMessage(), $this->attempts());
            $this->fail($e);
        } catch (Throwable $e) {
            $logger->log('shipment', $this->shipmentId, 'push', 'failed', null, $e->getMessage(), $this->attempts());

            throw $e;
        } finally {
            $tenant->forget();
        }
    }

    /**
     * @param  array{vals: array<string, mixed>, containers: list<array{x_name: string, x_plomb: ?string, size_type: ?string}>}  $data
     * @param  array<string, string>  $types
     * @return array<string, mixed> ce qui a été écrit
     */
    private function update(OdooClient $client, int $id, array $data, array $types): array
    {
        $current = $client->call(self::MODEL, 'read', ['ids' => [$id], 'fields' => array_keys($data['vals'])])[0] ?? [];
        $diff = [];
        foreach ($data['vals'] as $field => $value) {
            $odoo = is_array($current[$field] ?? null) ? ($current[$field][0] ?? null) : ($current[$field] ?? null);
            $same = in_array($field, ['x_ref_transport', 'x_bl_definitif'], true)
                ? ShipmentTranslator::normalizeRef($odoo) === ShipmentTranslator::normalizeRef($value)
                : (string) $odoo === (string) $value;
            if (! $same) {
                $diff[$field] = $value;
            }
        }

        // L'étape n'avance que vers l'avant : « facture », posée dans Odoo, n'est jamais ramenée à « livre ».
        $stage = $current['x_etape'] ?? false;
        if (isset($diff['x_etape']) && is_string($stage)
            && array_search($stage, ShipmentTranslator::STAGES, true) >= array_search($diff['x_etape'], ShipmentTranslator::STAGES, true)) {
            unset($diff['x_etape']);
        }
        if (isset($diff['x_etape'])) {
            $diff['x_date_etape'] = today()->toDateString();
        }

        // Conteneurs ajoutés ou complétés, jamais retirés : Odoo peut en porter que SILARIS ignore.
        if ($data['containers'] !== []) {
            $existing = collect($client->call('x_saha_conteneur', 'search_read', [
                'domain' => [['x_dossier_id', '=', $id]], 'fields' => ['x_name', 'x_plomb', 'x_type'],
            ]))->keyBy(fn (array $c) => ShipmentTranslator::normalizeRef($c['x_name'] ?? ''));
            $commands = [];
            foreach ($data['containers'] as $container) {
                $vals = $this->containerVals($container, $types);
                $found = $existing->get(ShipmentTranslator::normalizeRef($container['x_name']));
                $changed = $found === null ? $vals : array_filter($vals, fn ($v, $k) => $k !== 'x_name' && (string) ($found[$k] ?: '') !== (string) $v, ARRAY_FILTER_USE_BOTH);
                if ($changed !== []) {
                    $commands[] = $found === null ? [0, 0, $vals] : [1, (int) $found['id'], $changed];
                }
            }
            if ($commands !== []) {
                $diff['x_conteneur_ids'] = $commands;
            }
        }

        if ($diff !== []) {
            $client->write(self::MODEL, $id, $diff);
        }

        return $diff;
    }

    /**
     * Valeurs du type de conteneur dans Odoo (sélection propre à SAHA), indexées par forme normalisée.
     *
     * @return array<string, string>
     */
    private function containerTypes(OdooClient $client): array
    {
        $fields = $client->call('x_saha_conteneur', 'fields_get', ['allfields' => ['x_type'], 'attributes' => ['selection']]);
        $types = [];
        foreach ($fields['x_type']['selection'] ?? [] as [$key, $label]) {
            $types[ShipmentTranslator::normalizeRef($key)] = (string) $key;
            $types[ShipmentTranslator::normalizeRef($label)] ??= (string) $key;
        }

        return $types;
    }

    /**
     * @param  array{x_name: string, x_plomb: ?string, size_type: ?string}  $container
     * @param  array<string, string>  $types
     * @return array<string, string>
     */
    private function containerVals(array $container, array $types): array
    {
        $size = ShipmentTranslator::normalizeRef($container['size_type']);
        // ponytail: 40HC cherché tel quel, puis par sa longueur (40) ; inconnu d'Odoo : type laissé vide.
        $type = $size === '' ? null : ($types[$size] ?? $types[substr($size, 0, 2)] ?? null);

        return array_filter(['x_name' => $container['x_name'], 'x_plomb' => $container['x_plomb'], 'x_type' => $type], fn ($v) => $v !== null && $v !== '');
    }

    /** @param array<string, mixed> $data */
    public static function checksum(array $data): string
    {
        return md5((string) json_encode($data));
    }

    /** @return array<string, mixed> */
    private static function config(string $tenantId): array
    {
        return (array) json_decode((string) DB::table('odoo_connections')->where('tenant_id', $tenantId)->value('entity_config'), true);
    }

    /** @param array<string, mixed> $config */
    private static function eligible(ShipmentModel $shipment, array $config): bool
    {
        $since = $config['shipments_to_odoo_since'] ?? null;

        return $since !== null && $shipment->created_at !== null && $shipment->created_at->greaterThanOrEqualTo(Carbon::parse((string) $since));
    }
}
