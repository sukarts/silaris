<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

// seedDossierWithForecast() vit dans tests/Pest.php.

it('enregistre une dépense sur le dossier puis la valide', function (): void {
    $ids = seedCore();
    $shipmentId = seedDossierWithForecast($ids);
    $token = tokenFor($ids['user_finance_manager']);

    $expense = $this->withToken($token)->postJson("/api/v1/shipments/{$shipmentId}/expenses", [
        'label' => 'Acconage', 'amount' => 200_000, 'currency_code' => 'XOF',
    ])->assertCreated()->json();
    expect($expense['status'])->toBe('recorded');

    $this->withToken($token)->postJson("/api/v1/expenses/{$expense['id']}/validate", ['status' => 'validated'])->assertOk();

    $rows = $this->withToken($token)->getJson("/api/v1/shipments/{$shipmentId}/expenses")->assertOk()->json('data');
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['status'])->toBe('validated')
        ->and((float) $rows[0]['amount'])->toBe(200_000.0);
});

it('ne laisse pas l\'agent fixer le statut d\'une dépense ni toucher une dépense validée', function (): void {
    $ids = seedCore();
    $shipmentId = seedDossierWithForecast($ids);
    $agent = tokenFor($ids['user_transit_agent']);

    // Le statut envoyé est ignoré : la dépense naît « enregistrée »…
    $expense = $this->withToken($agent)->postJson("/api/v1/shipments/{$shipmentId}/expenses", [
        'label' => 'Transport', 'amount' => 50_000, 'currency_code' => 'XOF', 'status' => 'paid',
    ])->assertCreated()->json();
    expect($expense['status'])->toBe('recorded');

    // …et ne change pas par PATCH, seul /validate en décide.
    $this->withToken($agent)->patchJson("/api/v1/expenses/{$expense['id']}", ['status' => 'paid'])->assertOk();
    expect(DB::table('expenses')->where('id', $expense['id'])->value('status'))->toBe('recorded');

    // Une fois validée, ni modification ni suppression : elle est engagée.
    freshAuth();
    $this->withToken(tokenFor($ids['user_accountant']))->postJson("/api/v1/expenses/{$expense['id']}/validate", ['status' => 'validated'])->assertOk();
    freshAuth();
    $this->withToken($agent)->patchJson("/api/v1/expenses/{$expense['id']}", ['amount' => 1])->assertNotFound();
    // Même avec expenses.delete (responsable exploitation), une dépense validée ne s'efface plus.
    freshAuth();
    $this->withToken(tokenFor($ids['user_ops_manager']))->deleteJson("/api/v1/expenses/{$expense['id']}")->assertNotFound();
    expect((float) DB::table('expenses')->where('id', $expense['id'])->value('amount'))->toBe(50_000.0);
});

it('refuse la saisie d\'une dépense à un rôle sans expenses.create', function (): void {
    $ids = seedCore();
    $shipmentId = seedDossierWithForecast($ids);

    $this->withToken(tokenFor($ids['user_driver']))
        ->postJson("/api/v1/shipments/{$shipmentId}/expenses", ['label' => 'X', 'amount' => 1000, 'currency_code' => 'XOF'])
        ->assertForbidden();
});

it('rattache un fournisseur à la dépense et la liste globalement', function (): void {
    $ids = seedCore();
    $shipmentId = seedDossierWithForecast($ids);
    $token = tokenFor($ids['user_finance_manager']);

    $supplierId = (string) Str::uuid7();
    DB::table('parties')->insert([
        'id' => $supplierId, 'tenant_id' => $ids['tenant'], 'type' => 'supplier', 'supplier_kind' => 'trucker',
        'code' => 'FOU-0001', 'name' => 'Transporteur SARL', 'payment_terms_days' => 30,
        'notification_prefs' => '{}', 'tags' => '[]', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->withToken($token)->postJson("/api/v1/shipments/{$shipmentId}/expenses", [
        'label' => 'Transport', 'amount' => 150_000, 'currency_code' => 'XOF', 'supplier_id' => $supplierId,
    ])->assertCreated()->assertJsonPath('supplier.name', 'Transporteur SARL');

    // Endpoint global : la dépense remonte avec son dossier et son fournisseur.
    $row = collect($this->withToken($token)->getJson('/api/v1/expenses')->assertOk()->json('data'))
        ->firstWhere('label', 'Transport');
    expect($row['shipment']['reference'])->toBe('IMP-EXP-0001')
        ->and($row['supplier']['name'])->toBe('Transporteur SARL');
});

it('enregistre plusieurs dépenses en un seul envoi (lignes)', function (): void {
    $ids = seedCore();
    $shipmentId = seedDossierWithForecast($ids);
    $token = tokenFor($ids['user_finance_manager']);

    $this->withToken($token)->postJson("/api/v1/shipments/{$shipmentId}/expenses", [
        'lines' => [
            ['label' => 'Acconage', 'amount' => 100_000, 'currency_code' => 'XOF'],
            ['label' => 'Transport', 'amount' => 50_000, 'currency_code' => 'XOF'],
        ],
    ])->assertCreated()->assertJsonCount(2, 'data');

    $rows = $this->withToken($token)->getJson("/api/v1/shipments/{$shipmentId}/expenses")->assertOk()->json('data');
    expect($rows)->toHaveCount(2);
});
