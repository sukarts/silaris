<?php

declare(strict_types=1);

namespace Silaris\Modules\Shipment\Domain\Exception;

use Silaris\Modules\Shared\Domain\Exception\DomainException;

/**
 * Un dossier clos a fini ses opérations terrain (D17) : plus aucun frais — demande d'achat,
 * avenant de cotation — ni booking ne peut s'y ajouter ; Odoo facture sur cette base.
 */
final class ShipmentAlreadyClosed extends DomainException
{
    public static function for(string $reference): self
    {
        return new self("Le dossier {$reference} est clos : ses opérations sont terminées, plus aucun frais ni booking ne peut s'y ajouter.");
    }

    public function errorCode(): string
    {
        return 'shipment.closed';
    }
}
