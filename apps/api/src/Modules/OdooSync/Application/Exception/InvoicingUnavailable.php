<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Exception;

use Silaris\Modules\Shared\Domain\Exception\DomainException;

/** Étape 29 — la facturation du dossier se lit dans Odoo ; injoignable, le contrôle ne peut pas conclure. */
final class InvoicingUnavailable extends DomainException
{
    public static function odooDown(string $reason): self
    {
        return new self("Facturation du dossier invérifiable : Odoo est injoignable. Réessayez dans un instant ({$reason}).");
    }

    public function errorCode(): string
    {
        return 'odoo.invoicing_unavailable';
    }
}
