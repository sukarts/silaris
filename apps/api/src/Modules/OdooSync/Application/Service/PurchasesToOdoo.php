<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Service;

use Illuminate\Support\Facades\DB;

/**
 * Étape 29, D4/D14 — les demandes d'achat du tenant deviennent des bons de commande Odoo
 * (Paramètres › Odoo). Interrupteur lu à chaque fois : coupé, rien ne part, rien ne redescend.
 */
final class PurchasesToOdoo
{
    public static function enabled(string $tenantId): bool
    {
        return DB::table('odoo_connections')
            ->where('tenant_id', $tenantId)
            ->whereRaw("(entity_config->>'purchases_to_odoo')::boolean IS TRUE")
            ->exists();
    }
}
