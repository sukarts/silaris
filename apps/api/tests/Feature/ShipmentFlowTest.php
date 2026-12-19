<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('crée un dossier via l API avec référence séquencée, puis bloque et débloque la transition selon les documents', function (): void {
    $ids = seedCore();
    $token = tokenFor($ids['user_service_manager']);

    // Création — sur cotation acceptée, seul point d'entrée d'un dossier.
    $create = $this->withToken($token)->postJson('/api/v1/shipments', [
        'client_id' => $ids['client'], 'branch_id' => $ids['branch'], 'company_id' => $ids['company'],
        'agent_id' => $ids['user_transit_agent'],
        'quote_id' => seedAcceptedQuote($ids),
    ]);
    $create->assertCreated();
    $shipmentId = $create->json('data.id');
    expect($create->json('data.reference'))->toBe('TST-'.date('Y').'-00001')
        ->and($create->json('data.status'))->toBe('creation');

    // Outbox alimentée
    expect(DB::table('outbox_events')->where('aggregate_id', $shipmentId)->where('event_type', 'shipment.created')->exists())->toBeTrue();

    // Avance bloquée : document requis absent
    freshAuth();
    $this->withToken($token)->postJson("/api/v1/shipments/{$shipmentId}/advance", ['next_step' => 'booking'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'shipment.missing_required_documents');

    // Document fourni → avance OK
    DB::table('documents')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $ids['tenant'], 'shipment_id' => $shipmentId, 'type' => 'commercial_invoice', 'title' => 'FC', 'visibility' => 'client', 'status' => 'received', 'created_at' => now(), 'updated_at' => now()]);
    freshAuth();
    $this->withToken($token)->postJson("/api/v1/shipments/{$shipmentId}/advance", ['next_step' => 'booking'])
        ->assertOk()
        ->assertJsonPath('data.status', 'booking');

    // Transition illégale
    freshAuth();
    $this->withToken($token)->postJson("/api/v1/shipments/{$shipmentId}/advance", ['next_step' => 'closure'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'shipment.invalid_workflow_transition');
});

it('applique le RBAC : comptable sans création, chauffeur sans lecture CRM', function (): void {
    $ids = seedCore();

    freshAuth();
    $this->withToken(tokenFor($ids['user_accountant']))->postJson('/api/v1/shipments', [])->assertForbidden();
    freshAuth();
    $this->withToken(tokenFor($ids['user_driver']))->getJson('/api/v1/parties')->assertForbidden();
    freshAuth();
    $this->withToken(tokenFor($ids['user_driver']))->getJson('/api/v1/fleet/trucks')->assertOk();
    freshAuth();
    $this->withoutToken()->getJson('/api/v1/shipments')->assertUnauthorized();
});

it('clôture un dossier livré, le sort des ouverts et le retrouve parmi les clos', function (): void {
    $ids = seedCore();
    seedShipmentFor($ids, $ids['client'], 'IMP2026010');
    $delivered = seedShipmentFor($ids, $ids['client'], 'IMP2026011');
    DB::table('shipments')->where('id', $delivered)->update(['ata' => now()]);
    $token = tokenFor($ids['user_admin']);

    $this->withToken($token)->postJson("/api/v1/shipments/{$delivered}/close")->assertOk();
    expect(DB::table('shipments')->where('id', $delivered)->value('closed_at'))->not->toBeNull();

    $references = function (string $queryString) use ($token) {
        freshAuth();

        return collect($this->withToken($token)->getJson('/api/v1/shipments'.$queryString)->assertOk()->json('data'))->pluck('reference');
    };
    expect($references(''))->toContain('IMP2026010')->not->toContain('IMP2026011');
    expect($references('?filter[closed]=1&sort=-closed_at'))->toContain('IMP2026011')->not->toContain('IMP2026010');
    expect($references('?filter[open]=0'))->toContain('IMP2026010', 'IMP2026011');

    // Clos = opérations terrain finies (D17) : plus de booking sur le dossier.
    $carrierId = (string) Str::uuid7();
    DB::table('carriers')->insert(['id' => $carrierId, 'scac' => 'MSCX', 'name' => 'MSC', 'created_at' => now(), 'updated_at' => now()]);
    freshAuth();
    $this->withToken($token)->postJson('/api/v1/bookings', ['shipment_id' => $delivered, 'carrier_id' => $carrierId])
        ->assertUnprocessable()->assertJsonPath('error_code', 'shipment.closed');
});
