<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
| Étape 29, lot 4 bis — demandes d'achat (D14) sous le garde-fou du coût coté (D15).
| L'agent demande avec ses pièces PDF ; la validation se fait dans Odoo.
*/

uses(RefreshDatabase::class);

/** Ligne de la cotation acceptée du dossier : coût coté = quantité × prix d'achat. */
function seedQuoteLine(string $quoteId, string $code, string $description, float $sell, ?float $buy, int $position = 1): string
{
    $id = (string) Str::uuid7();
    DB::table('quote_lines')->insert([
        'id' => $id, 'quote_id' => $quoteId, 'position' => $position, 'service_code' => $code, 'description' => $description,
        'quantity' => 1, 'unit' => 'flat', 'unit_price' => $sell, 'currency_code' => 'XOF', 'buy_price' => $buy,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

function seedSupplier(array $ids, string $name, ?int $odooId): string
{
    $id = (string) Str::uuid7();
    DB::table('parties')->insert([
        'id' => $id, 'tenant_id' => $ids['tenant'], 'type' => 'supplier', 'supplier_kind' => 'trucker', 'code' => 'FOU-'.substr($id, -3),
        'name' => $name, 'odoo_id' => $odooId, 'payment_terms_days' => 0, 'notification_prefs' => '{}', 'tags' => '[]',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

/** Dossier avec sa cotation acceptée et deux lignes : Acconage (coût coté 450 000) et Honoraires (sans coût). */
function seedDossierWithQuotedLines(array $ids): array
{
    $shipmentId = seedDossierWithForecast($ids);
    $quoteId = (string) DB::table('shipments')->where('id', $shipmentId)->value('quote_id');

    return [
        'shipment' => $shipmentId,
        'acconage' => seedQuoteLine($quoteId, 'ACC', 'Acconage', 600_000, 450_000),
        'honoraires' => seedQuoteLine($quoteId, 'HON', 'Honoraires', 400_000, null, 2),
        'supplier' => seedSupplier($ids, 'Manutention SA', 310),
    ];
}

function uploadProof(array $ids, string $shipmentId, string $token): string
{
    return test()->withToken($token)->post('/api/v1/documents', [
        'shipment_id' => $shipmentId, 'type' => 'purchase_proof', 'title' => 'Facture pro forma acconage',
        'file' => UploadedFile::fake()->create('proforma.pdf', 10, 'application/pdf'),
    ])->assertCreated()->json('document.id');
}

it('ouvre un brouillon sur une ligne cotée, exige une pièce PDF pour le soumettre, puis consomme le coût coté', function (): void {
    Storage::fake(config('filesystems.documents_disk', 'local'));
    $ids = seedCore();
    $d = seedDossierWithQuotedLines($ids);
    $token = tokenFor($ids['user_transit_agent']);

    $request = $this->withToken($token)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", [
        'supplier_id' => $d['supplier'], 'quote_line_id' => $d['acconage'], 'label' => 'Acconage conteneur', 'amount' => 300_000,
    ])->assertCreated()->assertJsonPath('status', 'draft')->assertJsonPath('currency_code', 'XOF')->json();

    // Un brouillon ne consomme rien.
    $this->withToken($token)->getJson("/api/v1/shipments/{$d['shipment']}/purchase-requests")->assertOk()
        ->assertJsonPath('quote_lines.0.quoted_cost', 450000)->assertJsonPath('quote_lines.0.requested', 0)->assertJsonPath('quote_lines.0.remaining', 450000)
        ->assertJsonPath('quote_lines.1.quoted_cost', null);

    // Sans pièce : refus.
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/submit")
        ->assertUnprocessable()->assertJsonPath('error_code', 'purchase_requests.proof_required');

    $documentId = uploadProof($ids, $d['shipment'], $token);
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/proofs", ['document_id' => $documentId])
        ->assertOk()->assertJsonPath('proofs.0.id', $documentId);
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/submit")
        ->assertOk()->assertJsonPath('status', 'submitted');

    // Soumise, elle consomme le coût coté et ne se modifie plus.
    $this->withToken($token)->getJson("/api/v1/shipments/{$d['shipment']}/purchase-requests")->assertOk()
        ->assertJsonPath('quote_lines.0.requested', 300000)->assertJsonPath('quote_lines.0.remaining', 150000);
    $this->withToken($token)->patchJson("/api/v1/purchase-requests/{$request['id']}", ['amount' => 10])
        ->assertUnprocessable()->assertJsonPath('error_code', 'purchase_requests.not_draft');
    $this->withToken($token)->getJson('/api/v1/purchase-requests?status=submitted')->assertOk()->assertJsonCount(1, 'data');
});

it('refuse ce qui dépasse le coût coté, une ligne sans coût ou hors dossier, et dit le reste disponible (D15)', function (): void {
    $ids = seedCore();
    $d = seedDossierWithQuotedLines($ids);
    $token = tokenFor($ids['user_transit_agent']);
    $payload = fn (array $over) => ['supplier_id' => $d['supplier'], 'quote_line_id' => $d['acconage'], 'label' => 'Acconage', 'amount' => 200_000, ...$over];

    // 300 000 déjà soumis sur la ligne : il reste 150 000.
    DB::table('purchase_requests')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $ids['tenant'], 'company_id' => $ids['company'], 'shipment_id' => $d['shipment'],
        'supplier_id' => $d['supplier'], 'quote_line_id' => $d['acconage'], 'label' => 'Acconage', 'amount' => 300_000, 'currency_code' => 'XOF',
        'status' => 'submitted', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $response = $this->withToken($token)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", $payload([]))
        ->assertUnprocessable()->assertJsonPath('error_code', 'purchase_requests.quoted_cost_exceeded');
    expect($response->json('detail'))->toContain('coût coté 450 000 XOF', 'déjà demandé 300 000', 'reste 150 000', 'avenant');

    $this->withToken($token)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", $payload(['amount' => 150_000]))->assertCreated();
    $this->withToken($token)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", $payload(['quote_line_id' => $d['honoraires']]))
        ->assertUnprocessable()->assertJsonPath('error_code', 'purchase_requests.line_without_cost');

    $otherLine = seedQuoteLine(seedAcceptedQuote($ids), 'ACC', 'Acconage autre dossier', 100_000, 90_000);
    $this->withToken($token)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", $payload(['quote_line_id' => $otherLine]))
        ->assertUnprocessable()->assertJsonPath('error_code', 'purchase_requests.line_outside_dossier');
});

it('n accepte qu un PDF du dossier comme pièce et un fournisseur connu d Odoo quand la liaison est active', function (): void {
    Storage::fake(config('filesystems.documents_disk', 'local'));
    $ids = seedCore();
    $d = seedDossierWithQuotedLines($ids);
    $token = tokenFor($ids['user_transit_agent']);
    $noOdoo = seedSupplier($ids, 'Transporteur sans Odoo', null);
    DB::table('odoo_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $ids['tenant'], 'base_url' => 'https://saha.odoo.com', 'database' => 'saha',
        'username' => 'silaris-sync', 'api_key' => Crypt::encryptString('k'), 'odoo_version' => '19', 'is_active' => true,
        'entity_config' => json_encode(['shipments_to_odoo' => true]), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $request = $this->withToken($token)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", [
        'supplier_id' => $noOdoo, 'quote_line_id' => $d['acconage'], 'label' => 'Acconage', 'amount' => 100_000,
    ])->assertCreated()->json();

    // Une photo n'est pas une pièce justificative ; un PDF d'un autre dossier non plus.
    $photo = $this->withToken($token)->post('/api/v1/documents', [
        'shipment_id' => $d['shipment'], 'type' => 'photo', 'title' => 'Photo',
        'file' => UploadedFile::fake()->image('colis.jpg'),
    ])->assertCreated()->json('document.id');
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/proofs", ['document_id' => $photo])
        ->assertUnprocessable()->assertJsonPath('error_code', 'purchase_requests.proof_invalid');
    $otherShipment = seedShipmentFor($ids, $ids['client'], 'IMP-EXP-0002');
    $elsewhere = uploadProof($ids, $otherShipment, $token);
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/proofs", ['document_id' => $elsewhere])
        ->assertUnprocessable()->assertJsonPath('error_code', 'purchase_requests.proof_invalid');

    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/proofs", ['document_id' => uploadProof($ids, $d['shipment'], $token)])->assertOk();
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/submit")
        ->assertUnprocessable()->assertJsonPath('error_code', 'purchase_requests.supplier_without_odoo');

    // Fournisseur relié : la demande part. Le brouillon, lui, se supprime.
    $this->withToken($token)->patchJson("/api/v1/purchase-requests/{$request['id']}", ['supplier_id' => $d['supplier']])->assertOk();
    $this->withToken($token)->postJson("/api/v1/purchase-requests/{$request['id']}/submit")->assertOk()->assertJsonPath('status', 'submitted');

    $draft = $this->withToken($token)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", [
        'supplier_id' => $d['supplier'], 'quote_line_id' => $d['acconage'], 'label' => 'Brouillon', 'amount' => 50_000,
    ])->assertCreated()->json('id');
    $this->withToken($token)->deleteJson("/api/v1/purchase-requests/{$draft}")->assertNoContent();
});
