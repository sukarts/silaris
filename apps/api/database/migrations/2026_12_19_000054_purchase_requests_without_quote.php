<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Étape 29, lot 4 bis — demandes d'achat sur les dossiers repris d'Odoo.
 *
 * Un dossier repris n'a pas de cotation SILARIS : sa demande d'achat porte la nature du débours
 * choisie au catalogue des prestations (même code que la ligne cotée, donc même article Odoo),
 * sans plafond. Une demande porte l'un ou l'autre : la ligne cotée (D15) ou la nature.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table): void {
            $table->uuid('quote_line_id')->nullable()->comment('Ligne cotée dont la demande consomme le coût (D15) ; vide sur un dossier repris sans cotation')->change();
            $table->string('service_code', 32)->nullable()->after('quote_line_id')->comment('Nature du débours au catalogue, pour un dossier sans cotation');
            $table->foreign('service_code')->references('code')->on('service_catalog');
        });
        DB::statement('alter table purchase_requests add constraint ck_purchase_requests_nature check (quote_line_id is not null or service_code is not null)');
    }

    public function down(): void
    {
        DB::statement('alter table purchase_requests drop constraint ck_purchase_requests_nature');
        Schema::table('purchase_requests', function (Blueprint $table): void {
            $table->dropForeign(['service_code']);
            $table->dropColumn('service_code');
            $table->uuid('quote_line_id')->nullable(false)->comment('Ligne cotée dont la demande consomme le coût (D15)')->change();
        });
    }
};
