<?php

declare(strict_types=1);

namespace Silaris\Modules\Pricing\Domain\Exception;

use Silaris\Modules\Shared\Domain\Exception\DomainException;

/** D16 — un avenant complète une cotation acceptée qui porte un dossier ; il n'ouvre jamais de dossier. */
final class QuoteAmendmentRefused extends DomainException
{
    private function __construct(string $message, private readonly string $errorCode)
    {
        parent::__construct($message);
    }

    public static function parentNotAccepted(string $number): self
    {
        return new self("La cotation {$number} n'est pas acceptée : un avenant complète une cotation acceptée.", 'quotes.amendment_parent_not_accepted');
    }

    public static function parentWithoutShipment(string $number): self
    {
        return new self("La cotation {$number} ne porte aucun dossier : rien à compléter par avenant.", 'quotes.amendment_parent_without_shipment');
    }

    public static function noShipmentFromAmendment(): self
    {
        return new self('Un avenant complète le dossier existant : il n\'en ouvre pas de nouveau.', 'quotes.amendment_no_shipment');
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
