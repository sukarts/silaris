<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Exception;

use Silaris\Modules\Shared\Domain\Exception\DomainException;

/** D13 — Odoo refuse l'ouverture d'un dossier pour ce client, ou ne peut pas en juger. */
final class CreditRefused extends DomainException
{
    public static function byOdoo(string $message): self
    {
        return new self($message !== '' ? $message : 'Crédit client dépassé : accord de la gérante requis dans Odoo.');
    }

    public static function unavailable(string $reason): self
    {
        return new self("Contrôle de crédit indisponible : le dossier n'est pas ouvert. Réessayez dans un instant ({$reason}).");
    }

    public static function notLinked(string $client): self
    {
        return new self("Le client « {$client} » n'est pas relié à sa fiche Odoo : le dossier ne peut pas y être ouvert.");
    }

    public function errorCode(): string
    {
        return 'odoo.credit_refused';
    }
}
