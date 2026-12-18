<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Silaris\Modules\OdooSync\Application\Service\ImportShipments;
use Silaris\Modules\OdooSync\Application\Service\PullPartners;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Throwable;

/**
 * Étape 29, lot 4 — reprise une fois des tiers puis des dossiers tenus dans Odoo (D7).
 *
 * Rien n'est écrit sans --apply : la simulation liste ce qui serait créé, relié ou écarté, et les
 * dossiers qui resteraient ouverts, pour valider la règle de clôture avant d'écrire. Rien n'est
 * jamais écrit dans Odoo. Rejouable : relancée le 31/12, elle ne prend que ce qui manque.
 */
class OdooRepriseCommand extends Command
{
    protected $signature = 'odoo:reprise {tenant : Slug du tenant}
        {--agent= : E-mail de l\'agent des dossiers dont le créateur Odoo est inconnu de SILARIS}
        {--branch= : Code de l\'agence des dossiers repris, si le tenant en a plusieurs}
        {--apply : Écrit la reprise ; sinon simulation}';

    protected $description = 'Reprise Odoo (étape 29, lot 4) : tiers puis dossiers, en simulation sans --apply.';

    public function handle(TenantContext $tenant, PullPartners $partners, ImportShipments $shipments): int
    {
        $tenantId = DB::table('tenants')->where('slug', $this->argument('tenant'))->value('id');
        if ($tenantId === null) {
            $this->error('Tenant inconnu.');

            return self::FAILURE;
        }
        $tenant->set((string) $tenantId);
        $apply = (bool) $this->option('apply');

        try {
            $agentId = tenantTable('users')->where('is_active', true)->whereNull('deleted_at')
                ->whereRaw('lower(email) = ?', [strtolower((string) $this->option('agent'))])->value('id');
            $branches = tenantTable('branches')->where('is_active', true)
                ->when($this->option('branch'), fn ($q, $code) => $q->where('code', $code))->pluck('id');
            if ($agentId === null) {
                $this->error("Précisez l'agent par défaut (--agent=<e-mail d'un utilisateur actif>) : il reçoit les dossiers dont le créateur Odoo n'a pas de compte SILARIS.");

                return self::FAILURE;
            }
            if ($branches->count() !== 1) {
                $codes = tenantTable('branches')->where('is_active', true)->orderBy('code')->pluck('code')->implode(', ');
                $this->error("Précisez le code de l'agence des dossiers repris (--branch=<code>). Agences actives : {$codes}.");

                return self::FAILURE;
            }

            // Version du code qui produit le rapport : après une mise en production, le worker peut
            // tourner quelques minutes sur l'ancienne version pendant que la nouvelle démarre.
            $release = substr((string) config('app.release'), 0, 7);
            $this->info(($apply ? 'Reprise Odoo — écriture' : 'Reprise Odoo — SIMULATION : rien n\'est écrit (--apply ou « Lancer la reprise » pour écrire)')." · SILARIS {$release}");

            $tiers = $partners->reprise($apply);
            $this->tiers($tiers);

            $linked = array_column(array_filter($tiers, fn (array $r) => in_array($r['action'], ['create', 'update', 'link'], true)), 'odoo_id');
            $this->dossiers($shipments->run($apply, $linked, (string) $branches->first(), (string) $agentId));

            if ($apply) {
                // Un dossier ouvert dans SILARIS après la reprise partira dans Odoo dès l'activation.
                $config = (array) json_decode((string) DB::table('odoo_connections')->where('tenant_id', $tenantId)->value('entity_config'), true);
                $config['shipments_to_odoo_since'] ??= now()->toIso8601String();
                DB::table('odoo_connections')->where('tenant_id', $tenantId)->update(['entity_config' => json_encode($config)]);
                $this->newLine();
                $this->info('Reprise écrite. Activez maintenant « Les fiches tiers viennent d\'Odoo » et « Les dossiers partent dans Odoo » dans Paramètres › Odoo.');
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $tenant->forget();
        }

        return self::SUCCESS;
    }

    /** @param list<array{odoo_id: int, odoo_name: string, action: string, code: ?string, party_id: ?string, message: ?string}> $rows */
    private function tiers(array $rows): void
    {
        $count = array_count_values(array_column($rows, 'action'));
        $this->newLine();
        $this->line(sprintf('Tiers : %d fiches Odoo · %d à créer · %d déjà reliés · %d reliés à un tiers SILARIS existant · %d ignorés (ni client ni fournisseur) · %d en conflit · %d en échec',
            count($rows), $count['create'] ?? 0, $count['update'] ?? 0, $count['link'] ?? 0, $count['ignored'] ?? 0, $count['conflict'] ?? 0, $count['failed'] ?? 0));

        foreach ($rows as $row) {
            if ($row['message'] !== null || $row['action'] === 'link') {
                $this->line(sprintf('  [%s] %s — %s', $row['action'], $row['odoo_name'], $row['message'] ?? 'relié au tiers SILARIS de même code ou de même nom'));
            }
        }

        $unlinked = tenantTable('parties')->whereNull('odoo_id')->whereNull('deleted_at')->whereNull('archived_at')
            ->whereNotIn('id', array_filter(array_column($rows, 'party_id')))->orderBy('name')->get(['code', 'name']);
        foreach ($unlinked as $party) {
            $this->line("  [sans fiche Odoo] {$party->code} {$party->name} — tiers SILARIS qu'aucune fiche Odoo ne reprend");
        }
    }

    /** @param list<array{reference: string, action: string, closed: bool, client: string, invoices: int, due: float, message: ?string}> $rows */
    private function dossiers(array $rows): void
    {
        $count = array_count_values(array_column($rows, 'action'));
        $created = array_filter($rows, fn (array $r) => $r['action'] === 'create');
        $closed = count(array_filter($created, fn (array $r) => $r['closed']));
        $this->newLine();
        $this->line(sprintf('Dossiers : %d comptes Odoo · %d à créer (%d clos, %d ouverts) · %d déjà repris · %d reliés à un dossier SILARIS · %d écartés · %d hors nomenclature · %d en conflit · %d en échec',
            count($rows) - ($count['silaris_only'] ?? 0), count($created), $closed, count($created) - $closed,
            $count['already'] ?? 0, $count['link'] ?? 0, $count['skipped'] ?? 0, $count['excluded'] ?? 0, $count['conflict'] ?? 0, $count['failed'] ?? 0));

        foreach ($rows as $row) {
            if ($row['message'] !== null) {
                $this->line("  [{$row['action']}] {$row['reference']} — {$row['message']}");
            }
        }

        $this->newLine();
        $this->line('Dossiers repris ouverts (règle : clos si facturé et entièrement encaissé, ou étape « soldé ») :');
        foreach ($created as $row) {
            if (! $row['closed']) {
                $this->line(sprintf('  %-12s %-32s %d facture(s), reste à encaisser %s FCFA',
                    $row['reference'], mb_strimwidth($row['client'], 0, 32, '…'), $row['invoices'], number_format($row['due'], 0, ',', ' ')));
            }
        }
    }
}
