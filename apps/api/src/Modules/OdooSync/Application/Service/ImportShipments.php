<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Service;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Silaris\Modules\OdooSync\Application\Job\PushShipmentToOdoo;
use Silaris\Modules\OdooSync\Application\Translator\ShipmentTranslator;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClient;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClientFactory;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooRequestFailed;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Silaris\Modules\Shipment\Domain\Service\WorkflowDefinitionProvider;
use Silaris\Modules\Shipment\Infrastructure\Persistence\Model\ShipmentModel;
use Silaris\Modules\Shipment\Infrastructure\Persistence\SequenceReferenceGenerator;
use Throwable;

/**
 * Étape 29, lot 4 (D7) — les dossiers tenus dans Odoo avant la bascule deviennent des dossiers SILARIS
 * reliés à leur compte analytique, sans re-création ni écriture dans Odoo. Rejouable : un dossier déjà
 * repris est laissé tel quel, un dossier SILARIS de même référence est relié sans être modifié.
 */
final readonly class ImportShipments
{
    private const MODEL = 'account.analytic.account';

    private const FIELDS = ['name', 'partner_id', 'plan_id', 'x_type_dossier', 'x_etape', 'x_ref_transport', 'x_navire', 'x_date_arrivee', 'x_nb_factures', 'x_reste_client', 'create_date', 'create_uid'];

    /**
     * Nomenclature SAHA, commune à Odoo et SILARIS : IMP2026058, EXP2026086, TER2026064. Les autres comptes
     * analytiques (VEH2025…, IMM2025…, « CAUTION … », « ANALYTIQUE EN ATTENTE ») ne sont pas des dossiers de transit.
     */
    public const NOMENCLATURE = '/^(IMP|EXP|TER)(\d{4})(\d{3})$/';

    public function __construct(
        private OdooClientFactory $factory,
        private TenantContext $tenant,
        private WorkflowDefinitionProvider $workflows,
        private ShipmentTranslator $translator,
        private EntityMap $map,
        private SequenceReferenceGenerator $references,
    ) {}

    /**
     * @param  list<int>  $partnersToLink  fiches Odoo que la reprise des tiers relie (utile en simulation)
     * @return list<array{reference: string, action: string, closed: bool, client: string, invoices: int, due: float, message: ?string}>
     */
    public function run(bool $write, array $partnersToLink, string $branchId, string $defaultAgentId): array
    {
        $client = $this->factory->forCurrentTenant();
        $accounts = $client->call(self::MODEL, 'search_read', [
            'domain' => [['x_type_dossier', '!=', false], ['active', 'in', [true, false]]],
            'fields' => self::FIELDS,
            'order' => 'name asc',
        ]);

        $config = (array) json_decode((string) DB::table('odoo_connections')->where('tenant_id', $this->tenant->id())->value('entity_config'), true);
        $modes = [];
        foreach ((array) ($config['analytic_plans'] ?? []) + ShipmentTranslator::PLANS as $mode => $plan) {
            $modes[(int) $plan] ??= (string) $mode; // ponytail: plan maritime → FCL, Odoo ne distingue pas le groupage
        }
        $parties = tenantTable('parties')->whereNotNull('odoo_id')->pluck('id', 'odoo_id');
        $mapped = DB::table('odoo_entity_maps')->where('tenant_id', $this->tenant->id())->where('entity_type', 'shipment')->pluck('silaris_id', 'odoo_id');
        $existing = tenantTable('shipments')->pluck('id', 'reference');
        $branch = tenantTable('branches')->where('id', $branchId)->first(['id', 'company_id', 'locode']);
        $agents = $this->agents($client, $accounts);
        $closedOn = $this->lastInvoices($client, array_column(array_filter($accounts, $this->isClosed(...)), 'id'));

        $rows = [];
        $seen = []; // référence → premier compte Odoo qui la porte : SILARIS n'en admet qu'un par agence
        $taken = []; // « IMP:2026 » → plus grand numéro pris dans Odoo, repris ou non : SILARIS continue après
        foreach ($accounts as $account) {
            $reference = trim((string) $account['name']);
            $inSeries = preg_match(self::NOMENCLATURE, $reference, $m) === 1;
            if ($inSeries) {
                $taken["{$m[1]}:{$m[2]}"] = max($taken["{$m[1]}:{$m[2]}"] ?? 0, (int) $m[3]);
            }
            $twin = $inSeries ? ($seen[$reference] ?? null) : null;
            if ($inSeries) {
                $seen[$reference] ??= $account;
            }
            $partnerId = $account['partner_id'][0] ?? null;
            $mode = $modes[$account['plan_id'][0] ?? 0] ?? null;
            $row = [
                'reference' => $reference,
                'action' => 'create',
                'closed' => $this->isClosed($account),
                'client' => (string) ($account['partner_id'][1] ?? ''),
                'invoices' => (int) ($account['x_nb_factures'] ?: 0),
                'due' => (float) ($account['x_reste_client'] ?: 0),
                'message' => null,
            ];

            [$row['action'], $row['message']] = match (true) {
                $mapped->has($account['id']) => ['already', null],
                ! $inSeries => ['excluded', 'Hors nomenclature IMP/EXP/TER + année + n° : pas un dossier de transit, non repris.'],
                $existing->has($reference) => ['link', 'Dossier SILARIS de même référence : relié, non modifié.'],
                $twin !== null => ['conflict', sprintf('Référence aussi portée par le compte Odoo n° %d (client « %s ») : renommez l\'un des deux dans Odoo.', $twin['id'], $twin['partner_id'][1] ?? 'aucun')],
                $partnerId === null => ['skipped', 'Dossier sans client dans Odoo.'],
                ! $parties->has($partnerId) && ! in_array($partnerId, $partnersToLink, true) => ['skipped', "Client « {$row['client']} » non repris (fiche ignorée ou en conflit)."],
                $mode === null => ['skipped', 'Plan analytique inconnu : '.($account['plan_id'][1] ?? 'aucun').'.'],
                default => ['create', null],
            };

            if ($write && in_array($row['action'], ['create', 'link'], true)) {
                try {
                    // Dossier, trace et lien ensemble : un échec ne laisse pas de dossier orphelin.
                    DB::transaction(function () use ($row, $existing, $reference, $account, $mode, $parties, $partnerId, $branch, $agents, $defaultAgentId, $closedOn, $config): void {
                        $shipmentId = $row['action'] === 'link'
                            ? (string) $existing[$reference]
                            : $this->create($account, (string) $mode, (string) $parties[$partnerId], $branch, $agents[$account['create_uid'][0] ?? 0] ?? $defaultAgentId, $closedOn[$account['id']] ?? null);
                        // Odoo a déjà cette version du dossier : rien n'y repart tant que SILARIS ne la change pas.
                        try {
                            $checksum = PushShipmentToOdoo::checksum($this->translator->toOdoo(ShipmentModel::findOrFail($shipmentId), $config));
                        } catch (OdooRequestFailed) {
                            $checksum = null;
                        }
                        $this->map->remember('shipment', $shipmentId, self::MODEL, (int) $account['id'], 'pull', $checksum);
                    });
                } catch (Throwable $e) {
                    [$row['action'], $row['message']] = ['failed', $e->getMessage()];
                }
            }
            $rows[] = $row;
        }

        // Le même numéro des deux côtés : chaque série SILARIS repart après le dernier numéro d'Odoo.
        if ($write) {
            foreach ($taken as $series => $last) {
                [$direction, $year] = explode(':', $series);
                $this->references->raiseTo($branchId, $direction, (int) $year, $last);
            }
        }

        // Dossiers ouverts dans SILARIS mais inconnus d'Odoo : antérieurs à la reprise, ils n'y partiront pas.
        $inOdoo = array_flip(array_map(fn (array $a) => trim((string) $a['name']), $accounts));
        $linked = $mapped->flip();
        foreach (tenantTable('shipments')->whereNull('closed_at')->orderBy('reference')->get(['id', 'reference']) as $shipment) {
            if (! isset($inOdoo[$shipment->reference]) && ! $linked->has($shipment->id)) {
                $rows[] = ['reference' => (string) $shipment->reference, 'action' => 'silaris_only', 'closed' => false, 'client' => '', 'invoices' => 0, 'due' => 0.0,
                    'message' => "Ouvert dans SILARIS, absent d'Odoo : il n'y sera pas créé."];
            }
        }

        return $rows;
    }

    /**
     * L'étape Odoo n'est presque jamais tenue : un dossier facturé dont le client a tout réglé est clos.
     *
     * @param  array<string, mixed>  $account
     */
    private function isClosed(array $account): bool
    {
        return $account['x_etape'] === 'solde' || ((int) ($account['x_nb_factures'] ?: 0) > 0 && (float) ($account['x_reste_client'] ?: 0) < 1);
    }

    /** @param array<string, mixed> $account */
    private function create(array $account, string $mode, string $clientId, object $branch, string $agentId, ?string $closedOn): string
    {
        $export = $account['x_type_dossier'] === 'export';
        $workflowId = $this->workflows->resolveDefaultId($mode, $export ? 'export' : 'import');
        $steps = array_keys($this->workflows->stepsOf($workflowId));
        $closed = $this->isClosed($account);
        $createdAt = Carbon::parse((string) $account['create_date'], 'UTC');
        $arrival = $account['x_date_arrivee'] ? Carbon::parse((string) $account['x_date_arrivee']) : null;
        $home = (string) ($branch->locode ?? '');

        $shipment = new ShipmentModel;
        $shipment->fill([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $this->tenant->id(),
            'reference' => trim((string) $account['name']),
            'client_id' => $clientId,
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
            'agent_id' => $agentId,
            'service_id' => DB::table('users')->where('id', $agentId)->value('service_id'),
            'direction' => $export ? 'export' : 'import',
            'mode' => $mode,
            'workflow_definition_id' => $workflowId,
            'status' => $closed ? end($steps) : $steps[0],
            // Odoo ne connaît ni l'incoterm ni l'autre extrémité du trajet : à compléter sur les dossiers ouverts.
            'incoterm_code' => $export ? 'FOB' : 'CIF',
            'origin_locode' => $export ? $home : '',
            'destination_locode' => $export ? '' : $home,
            'eta' => $arrival,
            'eta_initial' => $arrival,
            'currency_code' => 'XOF',
            'notes' => implode(' ', array_filter([
                "Repris d'Odoo le ".today()->format('d/m/Y').'.',
                $account['x_ref_transport'] ? "Référence BL / booking : {$account['x_ref_transport']}." : null,
                $account['x_navire'] ? "Navire : {$account['x_navire']}." : null,
            ])),
            'closed_at' => $closed ? ($closedOn !== null ? Carbon::parse($closedOn) : $createdAt) : null,
            'created_at' => $createdAt,
        ]);
        $shipment->save();

        DB::table('shipment_events')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $this->tenant->id(),
            'shipment_id' => $shipment->id,
            'type' => 'system',
            'title' => "Dossier repris d'Odoo",
            'payload' => json_encode(['odoo_id' => $account['id'], 'x_etape' => $account['x_etape'] ?: null, 'factures' => $account['x_nb_factures'] ?: 0, 'reste_client' => $account['x_reste_client'] ?: 0]),
            'source' => 'system',
            'occurred_at' => now(),
        ]);

        return (string) $shipment->id;
    }

    /**
     * Créateur Odoo du dossier → utilisateur SILARIS de même e-mail.
     *
     * @param  list<array<string, mixed>>  $accounts
     * @return array<int, string>
     */
    private function agents(OdooClient $client, array $accounts): array
    {
        $uids = array_values(array_unique(array_filter(array_map(fn (array $a) => $a['create_uid'][0] ?? null, $accounts))));
        try {
            $users = $uids === [] ? [] : $client->call('res.users', 'read', ['ids' => $uids, 'fields' => ['login', 'email']]);
        } catch (Throwable) {
            return []; // droits de lecture refusés : l'agent par défaut prend tous les dossiers
        }
        $silaris = tenantTable('users')->whereNull('deleted_at')->where('is_active', true)
            ->selectRaw('id, lower(email) as email')->pluck('id', 'email');

        $agents = [];
        foreach ($users as $user) {
            $id = $silaris->get(strtolower((string) ($user['email'] ?: '')), $silaris->get(strtolower((string) ($user['login'] ?: ''))));
            if ($id !== null) {
                $agents[(int) $user['id']] = (string) $id;
            }
        }

        return $agents;
    }

    /**
     * Date de la dernière facture client validée de chaque dossier : sa date de clôture.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function lastInvoices(OdooClient $client, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $dates = [];
        $moves = $client->call('account.move', 'search_read', [
            'domain' => [['x_dossier_id', 'in', $ids], ['move_type', 'in', ['out_invoice', 'out_refund']], ['state', '=', 'posted']],
            'fields' => ['x_dossier_id', 'invoice_date'],
        ]);
        foreach ($moves as $move) {
            $id = $move['x_dossier_id'][0] ?? null;
            if ($id !== null && $move['invoice_date']) {
                $dates[(int) $id] = max($dates[(int) $id] ?? '', (string) $move['invoice_date']);
            }
        }

        return $dates;
    }
}
