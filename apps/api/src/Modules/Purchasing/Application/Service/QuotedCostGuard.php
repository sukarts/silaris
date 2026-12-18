<?php

declare(strict_types=1);

namespace Silaris\Modules\Purchasing\Application\Service;

use Illuminate\Support\Facades\DB;
use Silaris\Modules\Purchasing\Application\Exception\PurchaseRequestInvalid;
use Silaris\Modules\Purchasing\Application\Exception\QuotedCostExceeded;

/**
 * Garde-fou D15 — le coût coté d'une ligne (quantité × prix d'achat de la cotation acceptée du
 * dossier) est le plafond des demandes d'achat qui s'y rattachent. Les brouillons ne consomment
 * rien : seules les demandes soumises, en approbation ou validées comptent. Un frais qui dépasse
 * la cotation passe par un avenant (D16), jamais par une demande hors cotation.
 */
final class QuotedCostGuard
{
    public const COMMITTED = ['submitted', 'in_approval', 'approved'];

    /**
     * Lignes cotées du dossier avec leur reste disponible.
     *
     * @return list<array<string, mixed>>
     */
    public function budgetsFor(string $shipmentId): array
    {
        $quoteIds = $this->quoteIds($shipmentId);
        if ($quoteIds === []) {
            return [];
        }

        $requested = DB::table('purchase_requests')
            ->where('shipment_id', $shipmentId)
            ->whereIn('status', self::COMMITTED)
            ->groupBy('quote_line_id')
            ->selectRaw('quote_line_id, sum(amount) as total')
            ->pluck('total', 'quote_line_id');

        return DB::table('quote_lines as l')
            ->join('quotes as q', 'q.id', '=', 'l.quote_id')
            ->whereIn('l.quote_id', $quoteIds)
            ->orderByRaw('q.parent_quote_id IS NOT NULL')->orderBy('q.created_at')->orderBy('l.position')
            ->get(['l.id', 'l.service_code', 'l.description', 'l.quantity', 'l.buy_price', 'l.currency_code', 'q.number as quote_number', 'q.parent_quote_id'])
            ->map(function (object $line) use ($requested): array {
                $quoted = $line->buy_price === null ? null : round((float) $line->quantity * (float) $line->buy_price, 2);
                $used = round((float) ($requested[$line->id] ?? 0), 2);

                return [
                    'id' => $line->id,
                    'service_code' => $line->service_code,
                    'description' => $line->description,
                    'currency_code' => $line->currency_code,
                    'quote_number' => $line->quote_number,
                    'amendment' => $line->parent_quote_id !== null,
                    'quoted_cost' => $quoted,
                    'requested' => $used,
                    'remaining' => $quoted === null ? null : round($quoted - $used, 2),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Vérifie que la demande tient dans le coût coté de sa ligne, et rend la ligne.
     *
     * @return object{id: string, description: string, currency_code: string}
     */
    public function assert(string $shipmentId, string $quoteLineId, float $amount, ?string $excludeRequestId = null): object
    {
        $quoteIds = $this->quoteIds($shipmentId);
        if ($quoteIds === []) {
            throw PurchaseRequestInvalid::noQuote();
        }

        $line = DB::table('quote_lines as l')
            ->whereIn('l.quote_id', $quoteIds)
            ->where('l.id', $quoteLineId)
            ->first(['l.id', 'l.description', 'l.quantity', 'l.buy_price', 'l.currency_code']);
        if ($line === null) {
            throw PurchaseRequestInvalid::lineOutsideDossier();
        }
        if ($line->buy_price === null) {
            throw PurchaseRequestInvalid::lineWithoutCost((string) $line->description);
        }

        $quoted = round((float) $line->quantity * (float) $line->buy_price, 2);
        $used = round((float) DB::table('purchase_requests')
            ->where('quote_line_id', $quoteLineId)
            ->whereIn('status', self::COMMITTED)
            ->when($excludeRequestId, fn ($q, string $id) => $q->where('id', '<>', $id))
            ->sum('amount'), 2);

        if (round($used + $amount, 2) > $quoted) {
            throw QuotedCostExceeded::onLine((string) $line->description, $quoted, $used, $amount, (string) $line->currency_code);
        }

        return $line;
    }

    /**
     * Cotation d'origine du dossier et ses avenants acceptés (D16).
     *
     * @return array{quote: object|null, amendments: list<object>}
     */
    public function quotesFor(string $shipmentId): array
    {
        $quoteId = DB::table('shipments')->where('id', $shipmentId)->value('quote_id');

        return [
            'quote' => $quoteId === null ? null : DB::table('quotes')->where('id', $quoteId)->first(['id', 'number', 'status']),
            'amendments' => DB::table('quotes')->where('shipment_id', $shipmentId)->whereNotNull('parent_quote_id')
                ->orderBy('created_at')->get(['id', 'number', 'status', 'total_amount'])->all(),
        ];
    }

    /**
     * @return list<string>
     */
    private function quoteIds(string $shipmentId): array
    {
        $main = DB::table('shipments')->where('id', $shipmentId)->value('quote_id');
        if ($main === null) {
            return [];
        }
        $amendments = DB::table('quotes')->where('shipment_id', $shipmentId)->whereNotNull('parent_quote_id')
            ->where('status', 'accepted')->orderBy('created_at')->pluck('id');

        return [(string) $main, ...$amendments->map(fn ($id) => (string) $id)->all()];
    }
}
