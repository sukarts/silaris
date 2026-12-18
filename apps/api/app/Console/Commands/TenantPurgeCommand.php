<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Silaris\Modules\Crm\Infrastructure\Persistence\Model\PartyModel;
use Silaris\Modules\Ocean\Infrastructure\Persistence\Model\BookingModel;
use Silaris\Modules\Ocean\Infrastructure\Persistence\Model\ContainerModel;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Silaris\Modules\Shipment\Infrastructure\Persistence\Model\ShipmentModel;
use Throwable;

/**
 * Étape 29, lot 4 — remise à blanc d'un tenant avant la reprise Odoo.
 *
 * Tout ce qui a été saisi part : dossiers et leurs satellites, cotations, demandes d'achat, tiers,
 * documents (base et fichiers), journaux, séquences. La structure reste : tenant, sociétés, agences,
 * utilisateurs et rôles, paramètres, liaison Odoo (clé comprise), workflows, grilles générales.
 * Rien n'est effacé sans --apply : la simulation compte ce qui partirait, table par table.
 * Irréversible : aucune sauvegarde n'est prise ici.
 */
final class TenantPurgeCommand extends Command
{
    protected $signature = 'silaris:tenant:purge {tenant : Slug du tenant}
        {--apply : Efface ; sinon simulation}';

    protected $description = 'Remise à blanc d\'un tenant (étape 29) : efface les données métier, garde la structure ; simulation sans --apply.';

    /** Structure conservée ; toute autre table portant tenant_id est vidée pour ce tenant. */
    private const KEEP = [
        'tenants', 'companies', 'branches', 'users', 'roles', 'services', 'tenant_settings', 'odoo_connections',
        'workflow_definitions', 'notification_templates', 'notification_preferences', 'dashboard_widgets', 'saved_views',
        'api_keys', 'webhook_endpoints', 'carrier_api_credentials', 'tax_rates', 'password_reset_tokens', 'sessions_log',
        // Grilles générales gardées ; celles propres à un tiers partent avec lui (voir steps()).
        'tariffs',
    ];

    /** Index de recherche : les lignes effacées par requête n'en sortiraient pas d'elles-mêmes. */
    private const SEARCHABLE = [ShipmentModel::class, PartyModel::class, ContainerModel::class, BookingModel::class];

    public function handle(TenantContext $tenant): int
    {
        $tenantId = DB::table('tenants')->where('slug', $this->argument('tenant'))->value('id');
        if ($tenantId === null) {
            $this->error('Tenant inconnu.');

            return self::FAILURE;
        }
        $tenantId = (string) $tenantId;
        $tenant->set($tenantId);
        $apply = (bool) $this->option('apply');

        $release = substr((string) config('app.release'), 0, 7);
        $this->info(($apply
            ? 'Remise à blanc — EFFACEMENT'
            : 'Remise à blanc — SIMULATION : rien n\'est effacé (--apply ou « Purger » pour effacer)')." · SILARIS {$release}");
        $this->newLine();

        $steps = $this->steps($tenantId);
        $counts = array_filter(array_map(fn (array $step): int => $step['count'](), $steps));
        ksort($counts);
        foreach ($counts as $table => $count) {
            $this->line(sprintf('  %-48s %6d', $table, $count));
        }
        $this->newLine();
        $this->info(sprintf('%d enregistrement(s) dans %d table(s) · fichiers du stockage : tenants/%s/documents', array_sum($counts), count($counts), $tenantId));
        $this->line('Conservés : utilisateurs, rôles, sociétés, agences, services, paramètres, liaison Odoo, workflows, modèles de notification, grilles tarifaires générales.');

        if (! $apply) {
            return self::SUCCESS;
        }

        // Chaque étape est journalisée : si le worker meurt en route, le journal dit où.
        $slug = (string) $this->argument('tenant');
        Log::info("Remise à blanc {$slug} : effacement démarré", ['tables' => count($counts)]);
        DB::transaction(function () use ($steps, $slug): void {
            $this->deleteAll($steps, $slug);
            $tenantId = app(TenantContext::class)->id();
            // La liaison Odoo repart d'avant la reprise : interrupteurs coupés, date de mise en service oubliée.
            $connection = DB::table('odoo_connections')->where('tenant_id', $tenantId)->first(['id', 'entity_config']);
            if ($connection !== null) {
                $config = (array) json_decode((string) $connection->entity_config, true);
                unset($config['shipments_to_odoo_since']);
                $config['partners_from_odoo'] = false;
                $config['shipments_to_odoo'] = false;
                DB::table('odoo_connections')->where('id', $connection->id)->update(['entity_config' => json_encode($config)]);
            }
            Log::info("Remise à blanc {$slug} : liaison Odoo remise d'avant la reprise");
        });
        Log::info("Remise à blanc {$slug} : base effacée, nettoyage de l'index et du stockage");
        // Hors transaction : un index de recherche injoignable ne doit pas bloquer l'effacement.
        try {
            foreach (self::SEARCHABLE as $model) {
                $model::query()->chunkById(500, function ($models): void {
                    foreach ($models as $searchable) {
                        $searchable->unsearchable();
                    }
                });
            }
        } catch (Throwable $e) {
            $this->warn("Index de recherche non nettoyé ({$e->getMessage()}) : lancez search:reindex.");
        }
        Storage::disk(config('filesystems.documents_disk', 'local'))->deleteDirectory("tenants/{$tenantId}/documents");
        Log::info("Remise à blanc {$slug} : terminée");

        $this->newLine();
        $this->info('Données effacées. Relancez la reprise Odoo (simulation, puis écriture), puis activez les interrupteurs dans Paramètres › Odoo.');

        return self::SUCCESS;
    }

    /**
     * Ce qui part, table par table : les tables du tenant hors structure, puis celles sans tenant_id
     * rattachées à l'une d'elles (lignes de cotation, pièces d'achat, étapes de mission…), lues dans le
     * schéma pour suivre les tables à venir sans liste à tenir.
     *
     * @return array<string, array{count: Closure(): int, delete: Closure(): int}>
     */
    private function steps(string $tenantId): array
    {
        $partitions = collect(DB::select('SELECT inhrelid::regclass::text AS name FROM pg_inherits'))->pluck('name');
        $base = collect(DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'"))
            ->pluck('table_name')->diff($partitions);
        $tenantTables = collect(DB::select("SELECT table_name FROM information_schema.columns WHERE table_schema = current_schema() AND column_name = 'tenant_id'"))
            ->pluck('table_name')->intersect($base);
        $purged = $tenantTables->diff(self::KEEP)->values();
        $links = collect(DB::select(<<<'SQL'
            SELECT kcu.table_name AS child, kcu.column_name AS col, ccu.table_name AS parent
            FROM information_schema.referential_constraints rc
            JOIN information_schema.key_column_usage kcu ON kcu.constraint_name = rc.constraint_name AND kcu.constraint_schema = rc.constraint_schema
            JOIN information_schema.constraint_column_usage ccu ON ccu.constraint_name = rc.constraint_name AND ccu.constraint_schema = rc.constraint_schema
            WHERE rc.constraint_schema = current_schema()
            SQL));

        $steps = [];
        foreach ($purged as $table) {
            $steps[$table] = $this->step(fn (): Builder => DB::table($table)->where('tenant_id', $tenantId));
        }

        // Tables sans tenant_id : par la clé étrangère vers une table effacée, jusqu'au point fixe (petits-enfants compris).
        $reached = $purged;
        do {
            $children = $links->filter(fn (object $l) => $reached->contains($l->parent) && ! $reached->contains($l->child) && ! $tenantTables->contains($l->child) && $base->contains($l->child))
                ->groupBy('child');
            foreach ($children as $table => $tableLinks) {
                $steps[$table] = $this->step(fn (): Builder => DB::table($table)->where(function (Builder $q) use ($tableLinks, $tenantId): void {
                    foreach ($tableLinks as $link) {
                        $q->orWhereIn($link->col, DB::table($link->parent)->where('tenant_id', $tenantId)->select('id'));
                    }
                }));
            }
            $reached = $reached->concat($children->keys());
        } while ($children->isNotEmpty());

        // Grilles tarifaires propres à un tiers : elles partent avec lui ; les grilles générales restent.
        $partyColumns = $links->where('child', 'tariffs')->where('parent', 'parties')->pluck('col');
        if ($partyColumns->isNotEmpty()) {
            $steps['tariffs (grilles propres à un tiers)'] = $this->step(fn (): Builder => DB::table('tariffs')->where('tenant_id', $tenantId)
                ->where(function (Builder $q) use ($partyColumns): void {
                    foreach ($partyColumns as $column) {
                        $q->orWhereNotNull($column);
                    }
                }));
        }

        return $steps;
    }

    /**
     * @param  Closure(): Builder  $query
     * @return array{count: Closure(): int, delete: Closure(): int}
     */
    private function step(Closure $query): array
    {
        return ['count' => fn (): int => $query()->count(), 'delete' => fn (): int => $query()->delete()];
    }

    /**
     * Efface dans l'ordre des dépendances sans le connaître : une table encore référencée (SQLSTATE 23503)
     * attend le tour suivant, chaque essai dans un point de sauvegarde. Les cycles (cotation ↔ dossier)
     * se dénouent par la clé posée à NULL d'un côté.
     *
     * ponytail: un essai raté sur une grosse table se rejoue ; tri topologique si la purge d'un gros tenant traîne.
     *
     * @param  array<string, array{count: Closure(): int, delete: Closure(): int}>  $steps
     */
    private function deleteAll(array $steps, string $slug): void
    {
        $pending = $steps;
        while ($pending !== []) {
            $progress = false;
            foreach ($pending as $name => $step) {
                try {
                    $deleted = DB::transaction(fn (): int => $step['delete']());
                    Log::info("Remise à blanc {$slug} : {$name} effacée", ['lignes' => $deleted]);
                    unset($pending[$name]);
                    $progress = true;
                } catch (QueryException $e) {
                    if ($e->getCode() !== '23503') {
                        throw $e;
                    }
                }
            }
            if (! $progress) {
                throw new RuntimeException('Dépendances non résolues : '.implode(', ', array_keys($pending)));
            }
        }
    }
}
