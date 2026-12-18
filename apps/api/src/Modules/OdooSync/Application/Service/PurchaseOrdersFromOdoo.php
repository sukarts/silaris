<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Service;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Silaris\Modules\Notifications\Application\Service\NotificationDispatcher;
use Silaris\Modules\OdooSync\Application\Job\PushPurchaseRequestToOdoo;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClientFactory;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooRequestFailed;
use Silaris\Modules\Purchasing\Infrastructure\Persistence\Model\PurchaseRequestModel;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Throwable;

/**
 * Étape 29, D14 — l'état du bon de commande Odoo redescend sur la demande d'achat : à approuver,
 * validée (n° de bon), refusée avec le motif saisi dans Odoo (module saha_achats). L'agent qui a
 * demandé est prévenu quand Odoo tranche. Appelé par le webhook (une pièce) et par odoo:sync (toutes
 * les demandes encore ouvertes).
 */
final readonly class PurchaseOrdersFromOdoo
{
    /** État Odoo du purchase.order → état SILARIS. */
    private const STATES = ['draft' => 'submitted', 'sent' => 'submitted', 'to approve' => 'in_approval', 'purchase' => 'approved', 'done' => 'approved', 'cancel' => 'refused'];

    /** Champ du module saha_achats ; absent (module non installé), le refus redescend sans motif. */
    private const REASON_FIELD = 'saha_motif_refus';

    public function __construct(
        private TenantContext $tenant,
        private OdooClientFactory $factory,
        private SyncLogger $logger,
        private NotificationDispatcher $notifier,
    ) {}

    /** Bons de commande signalés par le webhook : seuls ceux issus d'une demande SILARIS comptent. */
    public function ids(array $odooIds): int
    {
        $requests = PurchaseRequestModel::whereIn('odoo_id', $odooIds)->whereIn('status', ['submitted', 'in_approval'])->get();

        return $this->refresh($requests);
    }

    /** Rattrapage : toutes les demandes encore ouvertes qui ont leur bon de commande. */
    public function pending(): int
    {
        return $this->refresh(PurchaseRequestModel::whereNotNull('odoo_id')->whereIn('status', ['submitted', 'in_approval'])->get());
    }

    /** @param  Collection<int, PurchaseRequestModel>  $requests */
    private function refresh($requests): int
    {
        if ($requests->isEmpty()) {
            return 0;
        }
        $orders = collect($this->read($requests->pluck('odoo_id')->map(fn ($id) => (int) $id)->all()))->keyBy('id');
        $changed = 0;
        foreach ($requests as $request) {
            $order = $orders->get((int) $request->odoo_id);
            if ($order !== null && $this->apply($request, $order)) {
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function read(array $ids): array
    {
        $client = $this->factory->forCurrentTenant();
        try {
            return (array) $client->call(PushPurchaseRequestToOdoo::MODEL, 'read', ['ids' => $ids, 'fields' => ['name', 'state', self::REASON_FIELD]]);
        } catch (OdooRequestFailed) {
            // Module saha_achats absent : le motif n'existe pas, on lit le reste.
            return (array) $client->call(PushPurchaseRequestToOdoo::MODEL, 'read', ['ids' => $ids, 'fields' => ['name', 'state']]);
        }
    }

    /** @param array<string, mixed> $order */
    private function apply(PurchaseRequestModel $request, array $order): bool
    {
        $status = self::STATES[(string) ($order['state'] ?? '')] ?? null;
        $name = (string) ($order['name'] ?? '');
        if ($status === null || ($status === $request->status && ($name === '' || $name === $request->odoo_name))) {
            return false;
        }
        $decided = in_array($status, ['approved', 'refused'], true);
        $reason = $status === 'refused' ? trim(strip_tags((string) (($order[self::REASON_FIELD] ?? false) ?: ''))) : null;
        $request->update(array_filter([
            'status' => $status,
            'odoo_name' => $name !== '' ? $name : $request->odoo_name,
            'decided_at' => $decided ? now() : null,
            'refusal_reason' => $status === 'refused' ? ($reason !== '' ? mb_substr($reason, 0, 500) : 'Refusé dans Odoo, sans motif renseigné.') : null,
        ], fn ($v) => $v !== null));
        $this->logger->log('purchase_request', $request->id, 'pull', 'success', ['state' => $order['state'] ?? null, 'name' => $name]);

        if ($decided) {
            $this->notify($request, $status);
        }

        return true;
    }

    /** L'agent qui a demandé (sinon l'agent du dossier) apprend la décision par e-mail ; un envoi raté ne défait pas l'état. */
    private function notify(PurchaseRequestModel $request, string $status): void
    {
        $shipment = DB::table('shipments')->where('id', $request->shipment_id)->first(['reference', 'agent_id']);
        $userId = $request->created_by ?? $shipment?->agent_id;
        if ($userId === null) {
            return;
        }
        try {
            $this->notifier->dispatchToUser($this->tenant->id(), $status === 'approved' ? 'purchase_approved' : 'purchase_refused', $request->shipment_id, (string) $userId, [
                'reference' => $shipment?->reference,
                'label' => $request->label,
                'amount' => number_format((float) $request->amount, 0, ',', ' ')." {$request->currency_code}",
                'supplier' => DB::table('parties')->where('id', $request->supplier_id)->value('name'),
                'odoo_name' => $request->odoo_name,
                'reason' => $request->refusal_reason,
            ]);
        } catch (Throwable $e) {
            Log::warning('Notification de demande d\'achat non envoyée', ['purchase_request' => $request->id, 'error' => $e->getMessage()]);
        }
    }
}
