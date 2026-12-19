<?php

declare(strict_types=1);

namespace Silaris\Modules\Purchasing\Interface\Http\Controller;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Silaris\Modules\Documents\Infrastructure\Persistence\Model\DocumentModel;
use Silaris\Modules\OdooSync\Application\Job\PushPurchaseRequestToOdoo;
use Silaris\Modules\OdooSync\Application\Service\EntityMap;
use Silaris\Modules\OdooSync\Application\Service\PurchasesToOdoo;
use Silaris\Modules\OdooSync\Application\Service\ShipmentsToOdoo;
use Silaris\Modules\Purchasing\Application\Exception\PurchaseRequestInvalid;
use Silaris\Modules\Purchasing\Application\Service\QuotedCostGuard;
use Silaris\Modules\Purchasing\Infrastructure\Persistence\Model\PurchaseRequestModel;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Silaris\Modules\Shipment\Domain\Exception\ShipmentAlreadyClosed;
use Silaris\Modules\Shipment\Infrastructure\Persistence\Model\ShipmentModel;

/**
 * Demandes d'achat (étape 29, D14) — l'agent de transit demande un débours sur une ligne cotée du
 * dossier, pièces PDF à l'appui ; la validation se fait dans Odoo (bon de commande), jamais ici.
 * Une demande se modifie, se complète et se soumet en brouillon seulement.
 */
class PurchaseRequestController
{
    private const WITH = ['supplier:id,code,name,odoo_id', 'shipment:id,reference', 'quoteLine:id,service_code,description', 'proofs:id,title,type', 'requester:id,first_name,last_name'];

    public function __construct(
        private readonly QuotedCostGuard $guard,
        private readonly TenantContext $tenant,
        private readonly EntityMap $map,
    ) {}

    /** GET /v1/purchase-requests — toutes les demandes, tous dossiers, filtrables. */
    public function all(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(PurchaseRequestModel::STATUSES)],
            'shipment_id' => ['sometimes', 'uuid'],
            'search' => ['sometimes', 'string', 'max:100'],
        ]);

        return response()->json(
            PurchaseRequestModel::with(self::WITH)
                ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
                ->when($filters['shipment_id'] ?? null, fn ($q, $id) => $q->where('shipment_id', $id))
                ->when($filters['search'] ?? null, fn ($q, $s) => $q->whereLike('label', "%{$s}%"))
                ->orderByDesc('created_at')
                ->cursorPaginate(30),
        );
    }

    /** GET /v1/shipments/{id}/purchase-requests — demandes du dossier et reste disponible par ligne cotée. */
    public function index(string $shipmentId): JsonResponse
    {
        ShipmentModel::findOrFail($shipmentId);

        return response()->json([
            'data' => PurchaseRequestModel::where('shipment_id', $shipmentId)->with(self::WITH)->orderByDesc('created_at')->get(),
            'quote_lines' => $this->guard->budgetsFor($shipmentId),
            ...$this->guard->quotesFor($shipmentId),
        ]);
    }

    /** POST /v1/shipments/{id}/purchase-requests — un brouillon, déjà contrôlé par le garde-fou. */
    public function store(Request $request, string $shipmentId): JsonResponse
    {
        $shipment = ShipmentModel::findOrFail($shipmentId);
        if ($shipment->closed_at !== null) {
            throw ShipmentAlreadyClosed::for((string) $shipment->reference);
        }
        $data = $this->validatePayload($request);
        $nature = $this->guard->assert($shipmentId, $data['quote_line_id'] ?? null, $data['service_code'] ?? null, (float) $data['amount']);

        $purchaseRequest = PurchaseRequestModel::create([
            ...$data,
            'quote_line_id' => $nature->quote_line_id,
            'service_code' => $nature->service_code,
            'shipment_id' => $shipmentId,
            'company_id' => $shipment->company_id,
            'currency_code' => $nature->currency_code,
            'created_by' => $request->user()?->id,
        ]);

        return response()->json($purchaseRequest->load(self::WITH), 201);
    }

    /** PATCH /v1/purchase-requests/{id} — brouillon seulement. */
    public function update(Request $request, string $purchaseRequestId): JsonResponse
    {
        $purchaseRequest = $this->draft($purchaseRequestId);
        $data = $this->validatePayload($request, partial: true);
        $nature = $this->guard->assert(
            $purchaseRequest->shipment_id,
            $data['quote_line_id'] ?? $purchaseRequest->quote_line_id,
            $data['service_code'] ?? $purchaseRequest->service_code,
            (float) ($data['amount'] ?? $purchaseRequest->amount),
            $purchaseRequest->id,
        );
        $purchaseRequest->update([...$data, 'quote_line_id' => $nature->quote_line_id, 'service_code' => $nature->service_code, 'currency_code' => $nature->currency_code]);

        return response()->json($purchaseRequest->fresh(self::WITH));
    }

    /** DELETE /v1/purchase-requests/{id} — brouillon seulement. */
    public function destroy(string $purchaseRequestId): JsonResponse
    {
        $this->draft($purchaseRequestId)->delete();

        return response()->json(null, 204);
    }

    /** POST /v1/purchase-requests/{id}/proofs — rattache un document PDF du dossier (déjà déposé via /documents). */
    public function attachProof(Request $request, string $purchaseRequestId): JsonResponse
    {
        $purchaseRequest = $this->draft($purchaseRequestId);
        $documentId = $request->validate(['document_id' => ['required', 'uuid', tenantExists('documents')]])['document_id'];

        $document = DocumentModel::with('versions')->findOrFail($documentId);
        $version = $document->latestVersion();
        $isPdf = $version !== null
            && ($version->mime_type === 'application/pdf' || str_ends_with(strtolower((string) $version->original_filename), '.pdf'));
        if ($document->shipment_id !== $purchaseRequest->shipment_id || $document->is_archived || ! $isPdf) {
            throw PurchaseRequestInvalid::proofInvalid();
        }

        $purchaseRequest->proofs()->syncWithoutDetaching([$documentId]);

        return response()->json($purchaseRequest->fresh(self::WITH));
    }

    /** DELETE /v1/purchase-requests/{id}/proofs/{documentId} — le document reste dans le dossier. */
    public function detachProof(string $purchaseRequestId, string $documentId): JsonResponse
    {
        $purchaseRequest = $this->draft($purchaseRequestId);
        $purchaseRequest->proofs()->detach($documentId);

        return response()->json($purchaseRequest->fresh(self::WITH));
    }

    /**
     * POST /v1/purchase-requests/{id}/submit — la demande part vers Odoo : au moins une pièce, un
     * fournisseur connu d'Odoo quand la liaison est active, un dossier déjà relié à son compte
     * analytique quand les demandes partent dans Odoo, et le coût coté toujours respecté.
     */
    public function submit(string $purchaseRequestId): JsonResponse
    {
        $purchaseRequest = $this->draft($purchaseRequestId)->load(['supplier', 'proofs', 'shipment:id,reference,closed_at']);
        if ($purchaseRequest->shipment?->closed_at !== null) {
            throw ShipmentAlreadyClosed::for((string) $purchaseRequest->shipment->reference);
        }
        if ($purchaseRequest->proofs->isEmpty()) {
            throw PurchaseRequestInvalid::noProof();
        }
        $purchasesToOdoo = PurchasesToOdoo::enabled($this->tenant->id());
        if (($purchasesToOdoo || ShipmentsToOdoo::enabled($this->tenant->id())) && $purchaseRequest->supplier?->odoo_id === null) {
            throw PurchaseRequestInvalid::supplierWithoutOdoo((string) $purchaseRequest->supplier?->name);
        }
        if ($purchasesToOdoo && $this->map->odooIdOf('shipment', $purchaseRequest->shipment_id) === null) {
            throw PurchaseRequestInvalid::shipmentWithoutOdoo((string) $purchaseRequest->shipment?->reference);
        }
        $this->guard->assert($purchaseRequest->shipment_id, $purchaseRequest->quote_line_id, $purchaseRequest->service_code, (float) $purchaseRequest->amount, $purchaseRequest->id);

        $purchaseRequest->update(['status' => 'submitted', 'submitted_at' => now()]);
        PushPurchaseRequestToOdoo::enqueue($this->tenant->id(), $purchaseRequest->id);

        return response()->json($purchaseRequest->fresh(self::WITH));
    }

    private function draft(string $purchaseRequestId): PurchaseRequestModel
    {
        $purchaseRequest = PurchaseRequestModel::findOrFail($purchaseRequestId);
        if ($purchaseRequest->status !== 'draft') {
            throw PurchaseRequestInvalid::notDraft();
        }

        return $purchaseRequest;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            // Fournisseur, ou client aussi fournisseur (fiche unique, étape 29) ; jamais une fiche archivée.
            'supplier_id' => [$req, 'uuid', tenantExists('parties')->whereNull('archived_at')->where(fn ($q) => $q->where('type', 'supplier')->orWhere('also_supplier', true))],
            // Nature du débours : une ligne de la cotation acceptée, ou un poste du catalogue sur un dossier repris sans cotation.
            'quote_line_id' => [$partial ? 'sometimes' : 'required_without:service_code', 'nullable', 'uuid'],
            'service_code' => [$partial ? 'sometimes' : 'required_without:quote_line_id', 'nullable', 'string', 'max:32', Rule::exists('service_catalog', 'code')->where('is_active', true)],
            'label' => [$req, 'string', 'max:200'],
            'amount' => [$req, 'numeric', 'gt:0'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
    }
}
