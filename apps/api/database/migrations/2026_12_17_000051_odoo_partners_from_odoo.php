<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Étape 29, lot 2 — tiers maîtres dans Odoo.
 *
 * - also_supplier : un client (ou prospect) qui est aussi fournisseur reste une seule fiche.
 * - archived_at : fiche archivée dans Odoo, gardée pour l'historique, hors des listes de choix.
 * - Un fournisseur venu d'Odoo n'a pas encore de catégorie (armateur, transitaire…) : SILARIS la
 *   complète ; la contrainte ne l'exige plus des fiches liées à Odoo.
 * - webhook_token_hash : empreinte du jeton porté par l'adresse du webhook Odoo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parties', function (Blueprint $table): void {
            $table->boolean('also_supplier')->default(false)->after('supplier_kind');
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['tenant_id', 'odoo_id'], 'ux_parties_tenant_odoo');
        });
        DB::statement('ALTER TABLE parties DROP CONSTRAINT ck_parties_supplier_has_kind');
        DB::statement("ALTER TABLE parties ADD CONSTRAINT ck_parties_supplier_has_kind CHECK (type <> 'supplier' OR supplier_kind IS NOT NULL OR odoo_id IS NOT NULL)");

        Schema::table('odoo_connections', function (Blueprint $table): void {
            $table->string('webhook_token_hash', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('odoo_connections', function (Blueprint $table): void {
            $table->dropColumn('webhook_token_hash');
        });

        DB::statement('ALTER TABLE parties DROP CONSTRAINT ck_parties_supplier_has_kind');
        DB::statement("ALTER TABLE parties ADD CONSTRAINT ck_parties_supplier_has_kind CHECK (type <> 'supplier' OR supplier_kind IS NOT NULL)");
        Schema::table('parties', function (Blueprint $table): void {
            $table->dropUnique('ux_parties_tenant_odoo');
            $table->dropColumn(['also_supplier', 'archived_at']);
        });
    }
};
