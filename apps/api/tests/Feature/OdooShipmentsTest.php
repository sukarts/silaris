<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Silaris\Modules\OdooSync\Application\Exception\InvoicingUnavailable;
use Silaris\Modules\OdooSync\Application\Job\PushShipmentToOdoo;
use Silaris\Modules\OdooSync\Application\Service\DossierInvoicing;
use Silaris\Modules\OdooSync\Application\Service\EntityMap;
use Silaris\Modules\OdooSync\Application\Translator\ShipmentTranslator;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Silaris\Modules\Shipment\Infrastructure\Persistence\Model\ShipmentModel;
use Silaris\Modules\Shipment\Infrastructure\Persistence\SequenceReferenceGenerator;

/*
| Étape 29, lot 3 — les dossiers SILARIS deviennent des comptes analytiques Odoo ; contrôle de crédit D13.
*/

uses(RefreshDatabase::class);

function shipmentsConnection(string $tenantId, bool $enabled = true, ?string $since = null): void
{
    DB::table('odoo_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId,
        'base_url' => 'https://saha.odoo.com', 'database' => 'saha', 'username' => 'silaris-sync',
        'api_key' => Crypt::encryptString('k'), 'odoo_version' => '19', 'is_active' => true,
        'entity_config' => json_encode(['shipments_to_odoo' => $enabled, 'shipments_to_odoo_since' => $since ?? now()->subMinute()->toIso8601String()]),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Corps des appels reçus par l'Odoo simulé pour « modèle/méthode ». */
function odooCalls(string $path): array
{
    return collect(Http::recorded())
        ->filter(fn (array $pair) => str_ends_with($pair[0]->url(), "/json/2/{$path}"))
        ->map(fn (array $pair) => $pair[0]->data())
        ->values()->all();
}

it('ouvre un dossier après le feu vert d Odoo et le crée en compte analytique', function (): void {
    $ids = seedCore();
    shipmentsConnection($ids['tenant']);
    DB::table('parties')->where('id', $ids['client'])->update(['odoo_id' => 97]);
    DB::table('companies')->where('id', $ids['company'])->update(['shipment_settings' => json_encode(['reference_format' => '{DIRECTION}{YEAR}{SEQ:3}'])]);
    Http::fake([
        'saha.odoo.com/json/2/res.partner/saha_check_credit' => Http::response(['ok' => true, 'message' => '']),
        'saha.odoo.com/json/2/account.analytic.account/search' => Http::response([]),
        'saha.odoo.com/json/2/account.analytic.account/create' => Http::response([501]),
    ]);

    $this->withToken(tokenFor($ids['user_service_manager']))->postJson('/api/v1/shipments', [
        'client_id' => $ids['client'], 'branch_id' => $ids['branch'], 'company_id' => $ids['company'],
        'agent_id' => $ids['user_transit_agent'], 'quote_id' => seedAcceptedQuote($ids),
    ])->assertCreated();

    $reference = 'IMP'.date('Y').'001';
    expect(DB::table('shipments')->value('reference'))->toBe($reference)
        ->and(odooCalls('res.partner/saha_check_credit')[0])->toMatchArray(['ids' => [97], 'amount' => 1250000, 'operation' => 'ouverture du dossier'])
        ->and(odooCalls('account.analytic.account/create')[0]['vals_list'][0])->toMatchArray([
            'name' => $reference, 'partner_id' => 97, 'plan_id' => 5, 'x_type_dossier' => 'import', 'x_etape' => 'ouvert',
        ])
        ->and(DB::table('odoo_entity_maps')->where('entity_type', 'shipment')->value('odoo_id'))->toBe(501);
});

it('refuse l ouverture que le crédit Odoo bloque, sans Odoo ou sans fiche Odoo, et en garde la trace', function (): void {
    $ids = seedCore();
    shipmentsConnection($ids['tenant']);
    DB::table('parties')->where('id', $ids['client'])->update(['odoo_id' => 97]);
    $token = tokenFor($ids['user_service_manager']);
    $open = fn () => $this->withToken($token)->postJson('/api/v1/shipments', [
        'client_id' => $ids['client'], 'branch_id' => $ids['branch'], 'company_id' => $ids['company'],
        'agent_id' => $ids['user_transit_agent'], 'quote_id' => seedAcceptedQuote($ids, overrides: ['number' => 'Q-'.Str::random(8)]),
    ]);

    $blocked = 'Client Un : encours 900 000 FCFA + opération 1 250 000 FCFA = 2 150 000 FCFA pour une limite de 1 000 000 FCFA. Opération bloquée.';
    $odoo = Http::response(['ok' => false, 'message' => $blocked]);
    Http::fake(['saha.odoo.com/json/2/res.partner/saha_check_credit' => function () use (&$odoo) {
        return $odoo;
    }]);
    $open()->assertStatus(422)->assertJsonPath('error_code', 'odoo.credit_refused')->assertJsonPath('detail', $blocked);

    // Cotation acceptée depuis l'écran des cotations : refusée de même, la cotation reste envoyée.
    $quoteId = seedAcceptedQuote($ids, overrides: ['status' => 'sent', 'accepted_at' => null, 'number' => 'Q-SENT']);
    $this->app['auth']->forgetGuards();
    $this->withToken(tokenFor($ids['user_admin']))->postJson("/api/v1/quotes/{$quoteId}/accept", [
        'create_shipment' => true, 'branch_id' => $ids['branch'], 'agent_id' => $ids['user_transit_agent'],
    ])->assertStatus(422)->assertJsonPath('detail', $blocked);
    expect(DB::table('quotes')->where('id', $quoteId)->value('status'))->toBe('sent');
    $this->app['auth']->forgetGuards();

    $odoo = Http::response(['message' => 'boom'], 500);
    $open()->assertStatus(422)->assertJsonPath('detail', fn (string $d) => str_starts_with($d, 'Contrôle de crédit indisponible'));

    // Clé refusée à l'enregistrement : la connexion est inactive, le contrôle n'est pas levé pour autant.
    DB::table('odoo_connections')->update(['is_active' => false]);
    $open()->assertStatus(422)->assertJsonPath('detail', fn (string $d) => str_starts_with($d, 'Contrôle de crédit indisponible'));
    DB::table('odoo_connections')->update(['is_active' => true]);

    DB::table('parties')->where('id', $ids['client'])->update(['odoo_id' => null]);
    $open()->assertStatus(422)->assertJsonPath('detail', fn (string $d) => str_contains($d, "n'est pas relié à sa fiche Odoo"));

    expect(DB::table('shipments')->count())->toBe(0)
        ->and(DB::table('odoo_sync_logs')->where('entity_type', 'credit')->pluck('status')->sort()->values()->all())->toBe(['conflict', 'conflict', 'failed', 'failed']);
});

it('n interroge pas Odoo quand les dossiers n y partent pas', function (): void {
    $ids = seedCore();
    shipmentsConnection($ids['tenant'], enabled: false);
    Http::fake();

    $this->withToken(tokenFor($ids['user_service_manager']))->postJson('/api/v1/shipments', [
        'client_id' => $ids['client'], 'branch_id' => $ids['branch'], 'company_id' => $ids['company'],
        'agent_id' => $ids['user_transit_agent'], 'quote_id' => seedAcceptedQuote($ids),
    ])->assertCreated();

    Http::assertNothingSent();
});

it('met Odoo à jour sans reculer l étape ni réécrire un BL inchangé, et complète les conteneurs', function (): void {
    $ids = seedCore();
    shipmentsConnection($ids['tenant']);
    DB::table('parties')->where('id', $ids['client'])->update(['odoo_id' => 97]);
    $shipmentId = seedShipmentFor($ids, $ids['client'], 'IMP2027004');
    $carrierId = (string) Str::uuid7();
    DB::table('carriers')->insert(['id' => $carrierId, 'scac' => 'MSCX', 'name' => 'MSC', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('parties')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $ids['tenant'], 'type' => 'supplier', 'code' => '044', 'name' => 'M.S.C.', 'odoo_id' => 44, 'payment_terms_days' => 0, 'notification_prefs' => '{}', 'tags' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('bookings')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $ids['tenant'], 'shipment_id' => $shipmentId, 'carrier_id' => $carrierId, 'booking_number' => 'BK-1', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('bills_of_lading')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $ids['tenant'], 'shipment_id' => $shipmentId, 'type' => 'master', 'number' => 'MEDU1234567', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('container_assignments')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $ids['tenant'], 'shipment_id' => $shipmentId, 'container_id' => seedContainer($ids), 'seal_number' => 'SL-77', 'created_at' => now(), 'updated_at' => now()]);
    app(TenantContext::class)->set($ids['tenant']);
    app(EntityMap::class)->remember('shipment', $shipmentId, 'account.analytic.account', 501, 'push');

    Http::fake([
        'saha.odoo.com/json/2/account.analytic.account/read' => Http::response([[
            'id' => 501, 'name' => 'IMP2027004', 'partner_id' => [97, 'Client Un'], 'plan_id' => [5, 'Maritime'],
            'x_type_dossier' => 'import', 'x_ref_transport' => 'medu 1234567', 'x_compagnie_id' => false, 'x_etape' => 'facture',
        ]]),
        'saha.odoo.com/json/2/x_saha_conteneur/fields_get' => Http::response(['x_type' => ['selection' => [['20', '20 pieds'], ['40hc', "40' HC"]]]]),
        'saha.odoo.com/json/2/x_saha_conteneur/search_read' => Http::response([]),
        'saha.odoo.com/json/2/account.analytic.account/write' => Http::response(true),
    ]);

    PushShipmentToOdoo::dispatchSync($ids['tenant'], $shipmentId);

    $written = odooCalls('account.analytic.account/write')[0];
    expect($written['ids'])->toBe([501])
        ->and($written['vals'])->toBe([
            'x_compagnie_id' => 44,
            'x_conteneur_ids' => [[0, 0, ['x_name' => 'MSCU1234566', 'x_plomb' => 'SL-77', 'x_type' => '40hc']]],
        ])
        ->and(DB::table('odoo_sync_logs')->where('entity_type', 'shipment')->value('status'))->toBe('success');
});

it('envoie « livré » à la clôture seulement — clos dans SILARIS, à facturer (D17)', function (): void {
    $ids = seedCore();
    DB::table('parties')->where('id', $ids['client'])->update(['odoo_id' => 97]);
    $shipmentId = seedShipmentFor($ids, $ids['client'], 'IMP2027009');
    app(TenantContext::class)->set($ids['tenant']);
    $stage = fn (): string => app(ShipmentTranslator::class)
        ->toOdoo(ShipmentModel::findOrFail($shipmentId), [])['vals']['x_etape'];

    // Livré ou à l'étape de clôture, des frais peuvent encore tomber : Odoo reste à « douane ».
    foreach (['customs' => 'douane', 'delivery' => 'douane', 'closure' => 'douane'] as $status => $expected) {
        DB::table('shipments')->where('id', $shipmentId)->update(['status' => $status]);
        expect($stage())->toBe($expected);
    }
    DB::table('shipments')->where('id', $shipmentId)->update(['closed_at' => now()]);
    expect($stage())->toBe('livre');
});

it('ignore les dossiers ouverts avant la mise en service et ne renvoie que ce qui a changé', function (): void {
    $ids = seedCore();
    shipmentsConnection($ids['tenant'], since: now()->subHour()->toIso8601String());
    DB::table('parties')->where('id', $ids['client'])->update(['odoo_id' => 97]);
    $old = seedShipmentFor($ids, $ids['client'], 'IMP2026050');
    DB::table('shipments')->where('id', $old)->update(['created_at' => now()->subDays(3)]);
    $new = seedShipmentFor($ids, $ids['client'], 'IMP2027001');
    Http::fake([
        'saha.odoo.com/json/2/account.analytic.account/search' => Http::response([]),
        'saha.odoo.com/json/2/account.analytic.account/create' => Http::response([601]),
        // Dossier modifié : le job relit le compte avant d'écrire la différence.
        'saha.odoo.com/json/2/account.analytic.account/read' => Http::response([['id' => 601, 'x_etape' => 'ouvert']]),
        'saha.odoo.com/json/2/account.analytic.account/write' => Http::response(true),
    ]);

    PushShipmentToOdoo::dispatchSync($ids['tenant'], $old);
    Http::assertNothingSent();

    // Rattrapage : le nouveau dossier part (création), puis rien tant qu'il ne change pas.
    app(TenantContext::class)->set($ids['tenant']);
    expect(PushShipmentToOdoo::queueChanged($ids['tenant']))->toBe(1)
        ->and(DB::table('odoo_entity_maps')->where('silaris_id', $new)->value('odoo_id'))->toBe(601);
    app(TenantContext::class)->set($ids['tenant']);
    expect(PushShipmentToOdoo::queueChanged($ids['tenant']))->toBe(0);

    DB::table('shipments')->where('id', $new)->update(['status' => 'closure']);
    app(TenantContext::class)->set($ids['tenant']);
    expect(PushShipmentToOdoo::queueChanged($ids['tenant']))->toBe(1);
    expect(odooCalls('account.analytic.account/write'))->toHaveCount(1)
        ->and(odooCalls('account.analytic.account/write')[0]['vals'])->toHaveKey('x_etape');
});

it('numérote le terrestre TER sur sa propre série quand la société le demande', function (): void {
    $ids = seedCore();
    DB::table('companies')->where('id', $ids['company'])->update(['shipment_settings' => json_encode([
        'reference_format' => '{DIRECTION}{YEAR}{SEQ:3}', 'road_reference_code' => 'TER',
    ])]);
    app(TenantContext::class)->set($ids['tenant']);
    $generator = app(SequenceReferenceGenerator::class);
    $year = date('Y');

    expect($generator->nextShipmentReference($ids['branch'], 'import', 'road'))->toBe("TER{$year}001")
        ->and($generator->nextShipmentReference($ids['branch'], 'export', 'road'))->toBe("TER{$year}002")
        ->and($generator->nextShipmentReference($ids['branch'], 'import', 'sea_fcl'))->toBe("IMP{$year}001")
        ->and($generator->nextShipmentReference($ids['branch'], 'export', 'air'))->toBe("EXP{$year}001");
});

it('active l envoi des dossiers depuis les paramètres et date la mise en service une fois', function (): void {
    $ids = seedCore();
    shipmentsConnection($ids['tenant'], enabled: false);
    DB::table('odoo_connections')->update(['entity_config' => json_encode(['partners_from_odoo' => true])]);
    $token = tokenFor($ids['user_admin']);

    $this->withToken($token)->putJson('/api/v1/odoo/shipments', ['enabled' => true])->assertOk()->assertJson(['shipments_to_odoo' => true]);
    $since = json_decode((string) DB::table('odoo_connections')->value('entity_config'), true)['shipments_to_odoo_since'];
    $this->travel(2)->days();
    $this->withToken($token)->putJson('/api/v1/odoo/shipments', ['enabled' => true])->assertOk();

    $config = json_decode((string) DB::table('odoo_connections')->value('entity_config'), true);
    expect($config)->toMatchArray(['shipments_to_odoo' => true, 'shipments_to_odoo_since' => $since, 'partners_from_odoo' => true]);
    $this->withToken($token)->getJson('/api/v1/odoo/status')->assertJson(['shipments_to_odoo' => true]);
    $this->app['auth']->forgetGuards();
    $this->withToken(tokenFor($ids['user_transit_agent']))->putJson('/api/v1/odoo/shipments', ['enabled' => false])->assertForbidden();
});

it('lit la facturation du dossier dans Odoo pour les contrôles d exploitation (D14)', function (): void {
    $ids = seedCore();
    app(TenantContext::class)->set($ids['tenant']);
    $invoicing = app(DossierInvoicing::class);
    [$s1, $s2, $s3] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];

    // Sans liaison Odoo : rien à vérifier.
    expect($invoicing->forShipment($s1, 'IMP2026001'))->toBeNull();

    shipmentsConnection($ids['tenant']);
    // Les stubs Http::fake se cumulent (le premier gagne) : une réponse mutable par appel.
    $search = Http::response([42]);
    Http::fake([
        'saha.odoo.com/json/2/account.analytic.account/search' => function () use (&$search) {
            return $search;
        },
        'saha.odoo.com/json/2/account.analytic.account/read' => Http::response([['id' => 42, 'x_nb_factures' => 2, 'x_reste_client' => 350000.0]]),
    ]);
    expect($invoicing->forShipment($s1, 'IMP2026001'))->toBe(['invoiced' => true, 'outstanding' => 350000.0])
        ->and(odooCalls('account.analytic.account/search')[0]['domain'])->toBe([['name', '=', 'IMP2026001']]);

    // Dossier inconnu d'Odoo : non facturé (le contrôle bloque, il ne laisse pas passer).
    $search = Http::response([]);
    expect($invoicing->forShipment($s2, 'IMP2026002'))->toBe(['invoiced' => false, 'outstanding' => 0.0]);

    // Odoo injoignable : refus explicite, tracé.
    $search = Http::response('down', 503);
    expect(fn () => $invoicing->forShipment($s3, 'IMP2026003'))->toThrow(InvoicingUnavailable::class)
        ->and(DB::table('odoo_sync_logs')->where('entity_id', $s3)->where('status', 'failed')->exists())->toBeTrue();
});
