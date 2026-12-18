<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Job;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Silaris\Modules\OdooSync\Application\Service\PurchaseOrdersFromOdoo;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;

/** Bon de commande signalé par le webhook Odoo : relu par l'API puis appliqué à la demande d'achat. */
class PullPurchaseOrderFromOdoo implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** Odoo injoignable : le rattrapage horaire relit de toute façon la demande. */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(
        public readonly string $tenantId,
        public readonly int $odooId,
    ) {
        $this->onQueue('odoo');
    }

    public function handle(TenantContext $tenant, PurchaseOrdersFromOdoo $pull): void
    {
        $previous = $tenant->idOrNull();
        $tenant->set($this->tenantId);

        try {
            $pull->ids([$this->odooId]);
        } finally {
            $previous !== null ? $tenant->set($previous) : $tenant->forget();
        }
    }
}
