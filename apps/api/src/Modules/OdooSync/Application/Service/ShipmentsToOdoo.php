<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Service;

use Illuminate\Support\Facades\DB;

/**
 * Étape 29, D1 — les dossiers du tenant partent dans Odoo (Paramètres › Odoo) : compte analytique
 * créé à l'ouverture, tenu à jour ensuite, et contrôle de crédit Odoo avant chaque ouverture (D13).
 * Ne dépend pas de l'état de la connexion : une clé refusée doit bloquer les ouvertures, pas lever le contrôle.
 */
final class ShipmentsToOdoo
{
    public static function enabled(string $tenantId): bool
    {
        return DB::table('odoo_connections')
            ->where('tenant_id', $tenantId)
            ->whereRaw("(entity_config->>'shipments_to_odoo')::boolean IS TRUE")
            ->exists();
    }
}
