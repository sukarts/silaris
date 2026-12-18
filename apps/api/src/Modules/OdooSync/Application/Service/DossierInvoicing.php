<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Service;

use RuntimeException;
use Silaris\Modules\OdooSync\Application\Exception\InvoicingUnavailable;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClientFactory;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;

/**
 * Étape 29 (décision du 18/12) — la facturation vit dans Odoo. Ce que SILARIS doit en savoir pour
 * ses contrôles d'exploitation (clôture du dossier, remise des colis) se lit sur le compte
 * analytique du dossier : nombre de factures client et reste à encaisser (champs SAHA
 * x_nb_factures et x_reste_client, ceux de la reprise). Sans liaison Odoo active, il n'y a pas de
 * facturation à vérifier : les contrôles passent.
 */
final readonly class DossierInvoicing
{
    private const MODEL = 'account.analytic.account';

    public function __construct(
        private OdooClientFactory $factory,
        private TenantContext $tenant,
        private EntityMap $map,
        private SyncLogger $logger,
    ) {}

    /**
     * @return array{invoiced: bool, outstanding: float}|null null : pas de liaison Odoo, rien à vérifier.
     *                                                        Dossier inconnu d'Odoo : non facturé.
     *
     * @throws InvoicingUnavailable Odoo injoignable : le contrôle ne peut pas conclure
     */
    public function forShipment(string $shipmentId, string $reference): ?array
    {
        if (! ShipmentsToOdoo::enabled($this->tenant->id())) {
            return null;
        }

        try {
            $client = $this->factory->forCurrentTenant();
            $odooId = $this->map->odooIdOf('shipment', $shipmentId)
                ?? $client->call(self::MODEL, 'search', ['domain' => [['name', '=', $reference]], 'limit' => 1], timeout: 5)[0] ?? null;
            $account = $odooId === null ? [] : ($client->call(self::MODEL, 'read', ['ids' => [(int) $odooId], 'fields' => ['x_nb_factures', 'x_reste_client']], timeout: 5)[0] ?? []);
        } catch (RuntimeException $e) {
            $this->logger->log('shipment', $shipmentId, 'pull', 'failed', ['check' => 'invoicing'], $e->getMessage());

            throw InvoicingUnavailable::odooDown($e->getMessage());
        }

        return [
            'invoiced' => (int) ($account['x_nb_factures'] ?? 0) > 0,
            'outstanding' => (float) ($account['x_reste_client'] ?? 0),
        ];
    }
}
