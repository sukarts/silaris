<?php

declare(strict_types=1);

namespace Silaris\Modules\Purchasing\Application\Exception;

use Silaris\Modules\Shared\Domain\Exception\DomainException;

/** Une demande d'achat qui ne peut pas avancer : le message dit pourquoi, le code dit quoi. */
final class PurchaseRequestInvalid extends DomainException
{
    private function __construct(string $message, private readonly string $errorCode)
    {
        parent::__construct($message);
    }

    public static function natureRequired(): self
    {
        return new self('Dossier repris sans cotation SILARIS : indiquez la nature du débours au catalogue des prestations.', 'purchase_requests.nature_required');
    }

    public static function lineRequired(): self
    {
        return new self('Le dossier a une cotation acceptée : la demande vise une de ses lignes ; un frais imprévu passe par un avenant.', 'purchase_requests.line_required');
    }

    public static function lineOutsideDossier(): self
    {
        return new self('La ligne cotée n\'appartient pas à la cotation acceptée de ce dossier.', 'purchase_requests.line_outside_dossier');
    }

    public static function lineWithoutCost(string $line): self
    {
        return new self("Ligne « {$line} » sans coût coté : aucune demande d'achat possible dessus.", 'purchase_requests.line_without_cost');
    }

    public static function notDraft(): self
    {
        return new self('Seule une demande en brouillon se modifie ou se soumet.', 'purchase_requests.not_draft');
    }

    public static function noProof(): self
    {
        return new self('Au moins une pièce justificative PDF est requise avant de soumettre.', 'purchase_requests.proof_required');
    }

    public static function proofInvalid(): self
    {
        return new self('La pièce justificative doit être un document PDF de ce dossier.', 'purchase_requests.proof_invalid');
    }

    public static function supplierWithoutOdoo(string $supplier): self
    {
        return new self("Fournisseur « {$supplier} » sans fiche Odoo : la demande ne peut pas devenir un bon de commande.", 'purchase_requests.supplier_without_odoo');
    }

    public static function shipmentWithoutOdoo(string $reference): self
    {
        return new self("Le dossier {$reference} n'est pas encore relié à son compte analytique Odoo : réessayez dans quelques minutes.", 'purchase_requests.shipment_without_odoo');
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
