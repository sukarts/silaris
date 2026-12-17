<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Service;

use RuntimeException;
use Silaris\Modules\Crm\Infrastructure\Persistence\Model\PartyModel;
use Silaris\Modules\OdooSync\Application\Exception\CreditRefused;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClientFactory;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;

/**
 * D13 — Odoo est la source de vérité du crédit client (module saha_credit_control). Avant d'ouvrir
 * un dossier, SILARIS lui demande si le client le peut et affiche son message tel quel. Odoo
 * injoignable : pas de dossier. Appelé hors transaction, pour que la trace du refus demeure.
 */
final readonly class ClientCredit
{
    public function __construct(
        private OdooClientFactory $factory,
        private TenantContext $tenant,
        private SyncLogger $logger,
    ) {}

    /**
     * Montant soumis au contrôle : le total de la cotation qui ouvre le dossier ; 0 sans cotation.
     * ponytail: une cotation en devise compte pour 0 — la convertir si SAHA cote hors FCFA.
     */
    public static function quoteAmount(?string $quoteId): float
    {
        $quote = $quoteId === null ? null : tenantTable('quotes')->where('id', $quoteId)->first(['currency_code', 'total_amount']);

        return $quote !== null && $quote->currency_code === 'XOF' ? (float) $quote->total_amount : 0.0;
    }

    public function assertOpenable(string $clientId, float $amount): void
    {
        if (! ShipmentsToOdoo::enabled($this->tenant->id())) {
            return;
        }

        $party = PartyModel::findOrFail($clientId);
        if ($party->odoo_id === null) {
            throw CreditRefused::notLinked((string) $party->name);
        }

        $params = ['ids' => [(int) $party->odoo_id], 'amount' => $amount, 'operation' => 'ouverture du dossier'];
        try {
            $result = $this->factory->forCurrentTenant()->call('res.partner', 'saha_check_credit', $params, timeout: 5);
        } catch (RuntimeException $e) {
            $this->logger->log('credit', $party->id, 'pull', 'failed', $params, $e->getMessage());

            throw CreditRefused::unavailable($e->getMessage());
        }

        $ok = (bool) ($result['ok'] ?? false);
        $this->logger->log('credit', $party->id, 'pull', $ok ? 'success' : 'conflict', $params, $ok ? null : (string) ($result['message'] ?? ''));
        if (! $ok) {
            throw CreditRefused::byOdoo((string) ($result['message'] ?? ''));
        }
    }
}
