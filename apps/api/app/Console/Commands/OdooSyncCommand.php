<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Silaris\Modules\OdooSync\Application\Job\PushPurchaseRequestToOdoo;
use Silaris\Modules\OdooSync\Application\Job\PushShipmentToOdoo;
use Silaris\Modules\OdooSync\Application\Service\PartnersFromOdoo;
use Silaris\Modules\OdooSync\Application\Service\PullPartners;
use Silaris\Modules\OdooSync\Application\Service\PurchaseOrdersFromOdoo;
use Silaris\Modules\OdooSync\Application\Service\PurchasesToOdoo;
use Silaris\Modules\OdooSync\Application\Service\ShipmentsToOdoo;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClientFactory;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Throwable;

class OdooSyncCommand extends Command
{
    protected $signature = 'odoo:sync {--tenant=}';

    protected $description = 'Synchronisation Odoo : healthcheck, rattrapage des tiers, des dossiers et des demandes d\'achat';

    public function handle(TenantContext $tenantContext): int
    {
        $tenants = DB::table('odoo_connections')->where('odoo_connections.is_active', true)
            ->join('tenants', 'tenants.id', '=', 'odoo_connections.tenant_id')
            ->when($this->option('tenant'), fn ($q, $slug) => $q->where('tenants.slug', $slug))
            ->get(['tenants.id', 'tenants.slug']);

        foreach ($tenants as $tenant) {
            $tenantContext->set($tenant->id);
            $factory = app(OdooClientFactory::class);

            try {
                $healthy = $factory->forCurrentTenant()->healthcheck();
                DB::table('odoo_connections')->where('tenant_id', $tenant->id)->update([
                    'health_status' => $healthy ? 'healthy' : 'down',
                    'last_healthcheck_at' => now(),
                ]);
                if (! $healthy) {
                    $this->warn("[{$tenant->slug}] Odoo injoignable — pulls reportés");

                    continue;
                }

                // Rattrapage des tiers : le webhook Odoo peut manquer une fiche (panne, redéploiement).
                if (PartnersFromOdoo::enabled($tenant->id)) {
                    $count = app(PullPartners::class)->changed();
                    $this->info("[{$tenant->slug}] tiers repris d'Odoo : {$count}");
                }
                // Rattrapage des dossiers : dates d'arrivée du suivi, envoi perdu, panne d'Odoo.
                if (ShipmentsToOdoo::enabled($tenant->id)) {
                    $count = PushShipmentToOdoo::queueChanged($tenant->id);
                    $this->info("[{$tenant->slug}] dossiers à renvoyer vers Odoo : {$count}");
                }
                // Demandes d'achat : états relus dans Odoo (webhook manqué), envois perdus remis en file.
                if (PurchasesToOdoo::enabled($tenant->id)) {
                    $changed = app(PurchaseOrdersFromOdoo::class)->pending();
                    $lost = PushPurchaseRequestToOdoo::queueLost($tenant->id);
                    $this->info("[{$tenant->slug}] demandes d'achat : {$changed} état(s) mis à jour, {$lost} envoi(s) relancé(s)");
                }
            } catch (Throwable $e) {
                DB::table('odoo_connections')->where('tenant_id', $tenant->id)->update(['health_status' => 'down', 'last_healthcheck_at' => now()]);
                $this->error("[{$tenant->slug}] {$e->getMessage()}");
            }

            $tenantContext->forget();
        }

        return self::SUCCESS;
    }
}
