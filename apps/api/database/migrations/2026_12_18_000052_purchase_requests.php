<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Étape 29, lot 4 bis (D14, D15) — les dépenses deviennent des demandes d'achat.
 *
 * L'agent demande, Odoo valide (bon de commande, double approbation). Une demande vise une ligne
 * de la cotation acceptée du dossier et, cumulée aux demandes déjà soumises sur cette ligne, ne
 * dépasse pas son coût coté (D15). Les pièces justificatives sont des documents PDF du dossier,
 * reliés par purchase_request_proofs. La table expenses reste en place jusqu'après la bascule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('company_id');
            $table->uuid('shipment_id');
            $table->uuid('supplier_id');
            $table->uuid('quote_line_id')->comment('Ligne cotée dont la demande consomme le coût (D15)');
            $table->string('label', 200);
            $table->decimal('amount', 14, 2)->comment('HT, dans la devise de la ligne cotée');
            $table->char('currency_code', 3);
            $table->string('note', 500)->nullable();
            $table->string('status', 16)->default('draft');
            $table->integer('odoo_id')->nullable()->comment('purchase.order Odoo');
            $table->string('odoo_name', 32)->nullable()->comment('Numéro du bon de commande Odoo');
            $table->string('refusal_reason', 500)->nullable()->comment('Motif saisi dans Odoo, obligatoire au refus');
            $table->uuid('created_by')->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();

            $table->foreign('tenant_id')->references('id')->on('tenants');
            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign('shipment_id')->references('id')->on('shipments')->cascadeOnDelete();
            $table->foreign('supplier_id')->references('id')->on('parties');
            $table->foreign('quote_line_id')->references('id')->on('quote_lines');
            $table->foreign('currency_code')->references('code')->on('currencies');
            $table->foreign('created_by')->references('id')->on('users');
            $table->index(['tenant_id', 'shipment_id'], 'ix_purchase_requests_shipment');
            $table->index(['tenant_id', 'status'], 'ix_purchase_requests_status');
            $table->index('quote_line_id', 'ix_purchase_requests_line');
        });
        DB::statement("ALTER TABLE purchase_requests ADD CONSTRAINT ck_purchase_requests_status CHECK (status IN ('draft','submitted','in_approval','approved','refused'))");
        DB::statement('ALTER TABLE purchase_requests ADD CONSTRAINT ck_purchase_requests_amount CHECK (amount > 0)');

        Schema::create('purchase_request_proofs', function (Blueprint $table): void {
            $table->uuid('purchase_request_id');
            $table->uuid('document_id');
            $table->primary(['purchase_request_id', 'document_id']);
            $table->foreign('purchase_request_id')->references('id')->on('purchase_requests')->cascadeOnDelete();
            $table->foreign('document_id')->references('id')->on('documents')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE documents DROP CONSTRAINT ck_documents_type');
        DB::statement("ALTER TABLE documents ADD CONSTRAINT ck_documents_type CHECK (type IN ('bl','hbl','mbl','awb','commercial_invoice','packing_list','certificate_origin','insurance','customs','photo','contract','purchase_proof','other'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_request_proofs');
        Schema::dropIfExists('purchase_requests');
        DB::statement('ALTER TABLE documents DROP CONSTRAINT ck_documents_type');
        DB::statement("ALTER TABLE documents ADD CONSTRAINT ck_documents_type CHECK (type IN ('bl','hbl','mbl','awb','commercial_invoice','packing_list','certificate_origin','insurance','customs','photo','contract','other'))");
    }
};
