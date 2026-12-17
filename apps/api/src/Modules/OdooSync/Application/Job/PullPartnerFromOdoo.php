<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Job;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Silaris\Modules\OdooSync\Application\Service\PullPartners;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;

/** Fiche signalée par le webhook Odoo : relue par l'API puis appliquée au tiers SILARIS. */
class PullPartnerFromOdoo implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** Odoo injoignable : le rattrapage horaire reprend de toute façon la fiche. */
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

    public function handle(TenantContext $tenant, PullPartners $pull): void
    {
        $tenant->set($this->tenantId);

        try {
            $pull->ids([$this->odooId]);
        } finally {
            $tenant->forget();
        }
    }
}
