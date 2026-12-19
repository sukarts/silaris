<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| Étape 29, lot 4 bis — avenant de cotation (D16).
| Un frais imprévu refacturé (surestaries, détention, immobilisation camion) s'ajoute par un avenant
| à la cotation acceptée du dossier ; accepté, il ouvre le budget des demandes d'achat (D15).
*/

uses(RefreshDatabase::class);

function postAmendment(string $token, string $parentId, array $lines): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($token)->postJson('/api/v1/quotes', ['parent_quote_id' => $parentId, 'lines' => $lines]);
}

it('crée un avenant depuis la cotation acceptée, le fait valider puis accepter, et ouvre le budget des demandes d\'achat', function (): void {
    $ids = seedCore();
    $d = seedDossierWithQuotedLines($ids);
    $parentId = (string) DB::table('shipments')->where('id', $d['shipment'])->value('quote_id');
    $director = tokenFor($ids['user_sales_manager']);

    $amendment = postAmendment($director, $parentId, [[
        'service_code' => 'DEM', 'description' => 'Surestaries 5 jours', 'quantity' => 5, 'unit' => 'unit',
        'unit_price' => 60_000, 'currency_code' => 'XOF', 'buy_price' => 50_000,
    ]])->assertCreated()
        ->assertJsonPath('parent_quote_id', $parentId)->assertJsonPath('shipment_id', $d['shipment'])
        ->assertJsonPath('status', 'draft')->assertJsonPath('party_id', $ids['client'])->assertJsonPath('parent.number', 'Q-2026-0500')
        ->json();

    // Pas encore accepté : la ligne de l'avenant n'ouvre aucun budget.
    $agent = tokenFor($ids['user_transit_agent']);
    app('auth')->forgetGuards();
    $this->withToken($agent)->getJson("/api/v1/shipments/{$d['shipment']}/purchase-requests")->assertOk()
        ->assertJsonCount(2, 'quote_lines')->assertJsonPath('amendments.0.number', $amendment['number'])->assertJsonPath('amendments.0.status', 'draft');
    $this->withToken($agent)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", [
        'supplier_id' => $d['supplier'], 'quote_line_id' => $amendment['lines'][0]['id'], 'label' => 'Surestaries', 'amount' => 100_000,
    ])->assertStatus(422)->assertJsonPath('error_code', 'purchase_requests.line_outside_dossier');

    // Même circuit que la cotation : validation interne, envoi, acceptation client — sans ouvrir de dossier.
    app('auth')->forgetGuards();
    $this->withToken($director)->postJson("/api/v1/quotes/{$amendment['id']}/approve")->assertOk();
    $this->withToken($director)->postJson("/api/v1/quotes/{$amendment['id']}/send")->assertOk();
    $this->withToken($director)->postJson("/api/v1/quotes/{$amendment['id']}/accept", ['create_shipment' => true, 'branch_id' => $ids['branch'], 'agent_id' => $ids['user_transit_agent']])
        ->assertStatus(422)->assertJsonPath('error_code', 'quotes.amendment_no_shipment');
    $this->withToken($director)->postJson("/api/v1/quotes/{$amendment['id']}/accept")->assertOk()->assertJsonPath('shipment_id', null);

    // Accepté : 5 × 50 000 = 250 000 de budget sur la ligne de l'avenant, en plus des lignes d'origine.
    app('auth')->forgetGuards();
    $this->withToken($agent)->getJson("/api/v1/shipments/{$d['shipment']}/purchase-requests")->assertOk()
        ->assertJsonCount(3, 'quote_lines')->assertJsonPath('quote_lines.2.description', 'Surestaries 5 jours')
        ->assertJsonPath('quote_lines.2.quoted_cost', 250000)->assertJsonPath('quote_lines.2.amendment', true)
        ->assertJsonPath('quote_lines.0.amendment', false)->assertJsonPath('amendments.0.status', 'accepted');
    $this->withToken($agent)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", [
        'supplier_id' => $d['supplier'], 'quote_line_id' => $amendment['lines'][0]['id'], 'label' => 'Surestaries', 'amount' => 260_000,
    ])->assertStatus(422)->assertJsonPath('error_code', 'purchase_requests.quoted_cost_exceeded');
    $this->withToken($agent)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", [
        'supplier_id' => $d['supplier'], 'quote_line_id' => $amendment['lines'][0]['id'], 'label' => 'Surestaries', 'amount' => 250_000,
    ])->assertCreated();

    // Le PDF de l'avenant rappelle sa cotation d'origine.
    app('auth')->forgetGuards();
    $this->withToken($director)->get("/api/v1/quotes/{$amendment['id']}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('refuse un avenant sur une cotation non acceptée ou sans dossier', function (): void {
    $ids = seedCore();
    $director = tokenFor($ids['user_sales_manager']);
    $line = [['service_code' => 'DEM', 'description' => 'Détention', 'quantity' => 1, 'unit' => 'flat', 'unit_price' => 10_000, 'currency_code' => 'XOF', 'buy_price' => 8_000]];

    $sent = seedAcceptedQuote($ids, overrides: ['status' => 'sent', 'accepted_at' => null]);
    postAmendment($director, $sent, $line)->assertStatus(422)->assertJsonPath('error_code', 'quotes.amendment_parent_not_accepted');

    $orphan = seedAcceptedQuote($ids);
    postAmendment($director, $orphan, $line)->assertStatus(422)->assertJsonPath('error_code', 'quotes.amendment_parent_without_shipment');

    // Dossier clos : opérations terrain finies, plus de frais imprévu (D17).
    $closed = seedDossierWithQuotedLines($ids);
    DB::table('shipments')->where('id', $closed['shipment'])->update(['closed_at' => now()]);
    $parent = (string) DB::table('shipments')->where('id', $closed['shipment'])->value('quote_id');
    postAmendment($director, $parent, $line)->assertStatus(422)->assertJsonPath('error_code', 'shipment.closed');
});
