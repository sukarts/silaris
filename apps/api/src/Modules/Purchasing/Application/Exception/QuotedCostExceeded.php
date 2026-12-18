<?php

declare(strict_types=1);

namespace Silaris\Modules\Purchasing\Application\Exception;

use Silaris\Modules\Shared\Domain\Exception\DomainException;

/** D15 — une demande d'achat ne dépasse pas le coût coté de sa ligne. */
final class QuotedCostExceeded extends DomainException
{
    public static function onLine(string $line, float $quoted, float $used, float $amount, string $currency): self
    {
        $fmt = static fn (float $n): string => number_format($n, 0, ',', ' ');

        return new self(sprintf(
            'Ligne « %s » : coût coté %s %s, déjà demandé %s, reste %s — demande de %s refusée. Si ce frais dépasse la cotation, actualisez-la par un avenant.',
            $line, $fmt($quoted), $currency, $fmt($used), $fmt($quoted - $used), $fmt($amount),
        ));
    }

    public function errorCode(): string
    {
        return 'purchase_requests.quoted_cost_exceeded';
    }
}
