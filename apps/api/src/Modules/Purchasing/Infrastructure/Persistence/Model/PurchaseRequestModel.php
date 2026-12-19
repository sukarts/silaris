<?php

declare(strict_types=1);

namespace Silaris\Modules\Purchasing\Infrastructure\Persistence\Model;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Silaris\Modules\Crm\Infrastructure\Persistence\Model\PartyModel;
use Silaris\Modules\Documents\Infrastructure\Persistence\Model\DocumentModel;
use Silaris\Modules\Identity\Infrastructure\Persistence\Model\UserModel;
use Silaris\Modules\Pricing\Infrastructure\Persistence\Model\QuoteLineModel;
use Silaris\Modules\Shared\Infrastructure\Persistence\BaseModel;
use Silaris\Modules\Shared\Infrastructure\Persistence\Concerns\BelongsToTenant;
use Silaris\Modules\Shipment\Infrastructure\Persistence\Model\ShipmentModel;

/**
 * Demande d'achat d'un dossier (étape 29, D14) : l'agent demande, Odoo valide.
 *
 * @property string $shipment_id
 * @property string|null $quote_line_id
 * @property string|null $service_code
 * @property string $status
 * @property string $amount
 * @property PartyModel|null $supplier
 * @property ShipmentModel|null $shipment
 * @property QuoteLineModel|null $quoteLine
 * @property UserModel|null $requester
 * @property Collection<int, DocumentModel> $proofs
 */
class PurchaseRequestModel extends BaseModel
{
    use BelongsToTenant;

    public const STATUSES = ['draft', 'submitted', 'in_approval', 'approved', 'refused'];

    protected $table = 'purchase_requests';

    protected $attributes = ['status' => 'draft'];

    protected $casts = [
        'amount' => 'decimal:2',
        'submitted_at' => 'immutable_datetime',
        'decided_at' => 'immutable_datetime',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(PartyModel::class, 'supplier_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(ShipmentModel::class, 'shipment_id');
    }

    public function quoteLine(): BelongsTo
    {
        return $this->belongsTo(QuoteLineModel::class, 'quote_line_id');
    }

    /** L'agent qui a fait la demande (created_by) : son nom figure sur la demande et sur le bon de commande Odoo. */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'created_by');
    }

    /** Pièces justificatives : des documents PDF du dossier. */
    public function proofs(): BelongsToMany
    {
        return $this->belongsToMany(DocumentModel::class, 'purchase_request_proofs', 'purchase_request_id', 'document_id');
    }
}
