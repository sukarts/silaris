<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Job;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Silaris\Modules\OdooSync\Application\Service\EntityMap;
use Silaris\Modules\OdooSync\Application\Service\PurchasesToOdoo;
use Silaris\Modules\OdooSync\Application\Service\SyncLogger;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClient;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClientFactory;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooRequestFailed;
use Silaris\Modules\Purchasing\Infrastructure\Persistence\Model\PurchaseRequestModel;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Throwable;

/**
 * Étape 29, D4/D14 — une demande d'achat soumise devient une demande de prix Odoo (purchase.order) :
 * fournisseur, une ligne sur l'article de la nature du débours au montant HT, analytique du dossier, origine =
 * référence du dossier, pièces PDF jointes. Odoo la valide ensuite (double approbation, module
 * saha_achats) ; son état redescend par PurchaseOrdersFromOdoo.
 */
final class PushPurchaseRequestToOdoo implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const MODEL = 'purchase.order';

    /** Article de repli quand aucun article ne porte le code de la ligne cotée ; entity_config.purchase_product_code le remplace. */
    private const PRODUCT_CODE = 'DEBOURS';

    public int $tries = 3;

    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(
        public readonly string $tenantId,
        public readonly string $purchaseRequestId,
    ) {
        $this->onQueue('odoo');
    }

    public function uniqueId(): string
    {
        return "{$this->tenantId}:{$this->purchaseRequestId}";
    }

    /** Met la demande en file si les demandes d'achat partent dans Odoo ; après commit. */
    public static function enqueue(string $tenantId, string $purchaseRequestId): void
    {
        if (PurchasesToOdoo::enabled($tenantId)) {
            self::dispatch($tenantId, $purchaseRequestId)->afterCommit();
        }
    }

    /** Rattrapage horaire (odoo:sync) : demandes soumises depuis plus de cinq minutes sans bon de commande (envoi perdu, panne d'Odoo). */
    public static function queueLost(string $tenantId): int
    {
        $ids = DB::table('purchase_requests')->where('tenant_id', $tenantId)->where('status', 'submitted')
            ->whereNull('odoo_id')->where('submitted_at', '<', now()->subMinutes(5))->pluck('id');
        foreach ($ids as $id) {
            self::dispatch($tenantId, (string) $id);
        }

        return $ids->count();
    }

    public function handle(TenantContext $tenant, OdooClientFactory $factory, EntityMap $map, SyncLogger $logger): void
    {
        if (! PurchasesToOdoo::enabled($this->tenantId)) {
            return; // interrupteur coupé depuis la mise en file
        }
        $previous = $tenant->idOrNull();
        $tenant->set($this->tenantId);
        $start = hrtime(true);

        try {
            $request = PurchaseRequestModel::with(['supplier:id,name,odoo_id', 'shipment:id,reference,branch_id', 'quoteLine:id,service_code', 'proofs.versions', 'requester:id,first_name,last_name'])->findOrFail($this->purchaseRequestId);
            if ($request->status === 'draft' || $request->status === 'refused') {
                return;
            }
            $client = $factory->forCurrentTenant();
            $odooId = $request->odoo_id !== null ? (int) $request->odoo_id : null;
            $written = [];

            if ($odooId === null) {
                $written = $this->order($client, $request, $map);
                $odooId = $client->create(self::MODEL, $written);
                // Mémorisé avant les pièces : une reprise après incident ne crée pas un second bon.
                $name = (string) ($client->call(self::MODEL, 'read', ['ids' => [$odooId], 'fields' => ['name']])[0]['name'] ?? '');
                $request->update(['odoo_id' => $odooId, 'odoo_name' => $name !== '' ? $name : null]);
                $map->remember('purchase_request', $request->id, self::MODEL, $odooId, 'push');
            }

            $attached = $this->attachProofs($client, $odooId, $request);
            $logger->log('purchase_request', $request->id, 'push', 'success', $written + ['attachments' => $attached], attempts: $this->attempts(), durationMs: (int) ((hrtime(true) - $start) / 1e6));
        } catch (OdooRequestFailed $e) {
            // Refus d'Odoo (article absent, fournisseur archivé, droits) : inutile de retenter, visible dans Paramètres › Odoo.
            $logger->log('purchase_request', $this->purchaseRequestId, 'push', 'dead_letter', null, $e->getMessage(), $this->attempts());
            $this->fail($e);
        } catch (Throwable $e) {
            $logger->log('purchase_request', $this->purchaseRequestId, 'push', 'failed', null, $e->getMessage(), $this->attempts());

            throw $e;
        } finally {
            $previous !== null ? $tenant->set($previous) : $tenant->forget();
        }
    }

    /**
     * Valeurs du purchase.order : demande de prix au fournisseur, une ligne au montant HT, analytique du dossier.
     * ponytail: devise de la société Odoo (les cotations SAHA sont en XOF) ; une devise étrangère sur la ligne cotée
     * demandera currency_id.
     *
     * @return array<string, mixed>
     */
    private function order(OdooClient $client, PurchaseRequestModel $request, EntityMap $map): array
    {
        $supplierId = $request->supplier?->odoo_id;
        if ($supplierId === null) {
            throw new OdooRequestFailed("Fournisseur « {$request->supplier?->name} » sans fiche Odoo.");
        }
        $reference = (string) $request->shipment?->reference;
        $analyticId = $map->odooIdOf('shipment', $request->shipment_id)
            ?? $client->call('account.analytic.account', 'search', ['domain' => [['name', '=', $reference]], 'limit' => 1])[0]
            ?? throw new OdooRequestFailed("Le dossier {$reference} n'a pas de compte analytique Odoo.");

        // Article de la nature du débours : sa référence Odoo est le code SILARIS de la ligne cotée, ou celui choisi au
        // catalogue sur un dossier repris sans cotation (module saha_achats, un article par compte 4711xx) ; à défaut
        // l'article de repli, compte « autres frais ».
        $nature = (string) ($request->quote_line_id === null ? $request->service_code : $request->quoteLine->service_code);
        $fallback = (string) (self::config($this->tenantId)['purchase_product_code'] ?? self::PRODUCT_CODE);
        $products = collect((array) $client->call('product.product', 'search_read', [
            'domain' => [['default_code', 'in', array_values(array_unique(array_filter([$nature, $fallback])))], ['purchase_ok', '=', true]],
            'fields' => ['default_code'], 'limit' => 2,
        ]));
        $productId = $products->firstWhere('default_code', $nature)['id']
            ?? $products->firstWhere('default_code', $fallback)['id']
            ?? throw new OdooRequestFailed("Article « {$fallback} » absent d'Odoo : installez le module saha_achats.");

        // Qui a demandé, et quand (heure du tenant) : visible en tête de la note du bon de commande.
        $by = $request->requester;
        $timezone = (string) (DB::table('branches')->where('id', $request->shipment?->branch_id)->value('timezone') ?: config('app.timezone'));
        $at = ($request->submitted_at ?? $request->created_at)->copy()->setTimezone($timezone);
        $header = 'Demande SILARIS'.($by === null ? '' : " de {$by->first_name} {$by->last_name}").", le {$at->format('d/m/Y')} à {$at->format('H:i')}";

        return [
            'partner_id' => (int) $supplierId,
            'origin' => $reference,
            'note' => '<p>'.e($header).'</p>'.($request->note !== null ? '<p>'.e((string) $request->note).'</p>' : ''),
            'order_line' => [[0, 0, [
                'product_id' => (int) $productId,
                'name' => "{$reference} — {$request->label}",
                'product_qty' => 1,
                'price_unit' => (float) $request->amount,
                'analytic_distribution' => [(string) (int) $analyticId => 100],
            ]]],
        ];
    }

    /** Pièces PDF de la demande jointes au bon de commande, une fois : une reprise ne les double pas. */
    private function attachProofs(OdooClient $client, int $odooId, PurchaseRequestModel $request): int
    {
        $existing = (int) $client->call('ir.attachment', 'search_count', ['domain' => [['res_model', '=', self::MODEL], ['res_id', '=', $odooId]]]);
        if ($existing > 0) {
            return 0;
        }
        $disk = Storage::disk(config('filesystems.documents_disk', 'local'));
        $count = 0;
        foreach ($request->proofs as $document) {
            $version = $document->latestVersion();
            if ($version === null) {
                continue;
            }
            $client->create('ir.attachment', [
                'name' => (string) $version->original_filename,
                'res_model' => self::MODEL,
                'res_id' => $odooId,
                'type' => 'binary',
                'mimetype' => (string) ($version->mime_type ?: 'application/pdf'),
                'datas' => base64_encode((string) $disk->get((string) $version->s3_key)),
            ]);
            $count++;
        }

        return $count;
    }

    /** @return array<string, mixed> */
    private static function config(string $tenantId): array
    {
        return (array) json_decode((string) DB::table('odoo_connections')->where('tenant_id', $tenantId)->value('entity_config'), true);
    }
}
