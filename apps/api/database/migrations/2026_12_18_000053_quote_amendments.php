<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Étape 29, D16 — avenant de cotation.
 *
 * Un frais imprévu refacturé (surestaries, détention, immobilisation camion…) ne passe jamais par
 * une demande d'achat hors cotation : la cotation acceptée du dossier reçoit un avenant, nouvelle
 * cotation rattachée à la première (parent_quote_id) et au dossier (shipment_id), qui suit le
 * circuit habituel (validation interne, envoi, acceptation client). Acceptée, ses lignes ouvrent
 * le budget des demandes d'achat (D15).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table): void {
            $table->uuid('parent_quote_id')->nullable()->comment('Cotation d\'origine quand celle-ci est un avenant (D16)');
            $table->uuid('shipment_id')->nullable()->comment('Dossier de l\'avenant');
            $table->foreign('parent_quote_id')->references('id')->on('quotes');
            $table->foreign('shipment_id')->references('id')->on('shipments')->nullOnDelete();
            $table->index(['shipment_id', 'status'], 'ix_quotes_shipment_status');
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table): void {
            $table->dropIndex('ix_quotes_shipment_status');
            $table->dropForeign(['parent_quote_id']);
            $table->dropForeign(['shipment_id']);
            $table->dropColumn(['parent_quote_id', 'shipment_id']);
        });
    }
};
