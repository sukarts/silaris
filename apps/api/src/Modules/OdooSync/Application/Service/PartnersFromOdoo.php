<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Service;

use Illuminate\Support\Facades\DB;

/**
 * Étape 29, D2 — les tiers du tenant sont tenus dans Odoo (Paramètres › Odoo). SILARIS ne les
 * crée plus et ne modifie plus ce qu'Odoo porte : code, nom, NCC, adresse, rôle, archivage.
 */
final class PartnersFromOdoo
{
    public static function enabled(string $tenantId): bool
    {
        return DB::table('odoo_connections')
            ->where('tenant_id', $tenantId)
            ->whereRaw("(entity_config->>'partners_from_odoo')::boolean IS TRUE")
            ->exists();
    }
}
