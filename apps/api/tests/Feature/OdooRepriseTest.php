<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Silaris\Modules\OdooSync\Application\Job\PushShipmentToOdoo;
use Silaris\Modules\OdooSync\Application\Job\RunOdooReprise;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Silaris\Modules\Shipment\Infrastructure\Persistence\SequenceReferenceGenerator;

/*
| Étape 29, lot 4 — reprise des tiers puis des dossiers Odoo, simulée puis écrite (D7).
*/

uses(RefreshDatabase::class);

/** Odoo SAHA simulé : 5 fiches, 4 dossiers. Renvoie le slug du tenant. */
function fakeSahaOdoo(array $ids): string
{
    DB::table('odoo_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $ids['tenant'],
        'base_url' => 'https://saha.odoo.com', 'database' => 'saha', 'username' => 'silaris-sync',
        'api_key' => Crypt::encryptString('k'), 'odoo_version' => '19', 'is_active' => true,
        'entity_config' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('branches')->where('id', $ids['branch'])->update(['locode' => 'CIABJ']);
    // Nomenclature SAHA : même numéro dans Odoo et dans SILARIS.
    DB::table('companies')->where('id', $ids['company'])->update([
        'shipment_settings' => json_encode(['reference_format' => '{DIRECTION}{YEAR}{SEQ:3}', 'road_reference_code' => 'TER']),
    ]);
    DB::table('incoterms')->insertOrIgnore(['code' => 'FOB', 'label' => 'Free On Board', 'version' => '2020', 'cost_allocation' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $partner = fn (int $id, string $name, int $customer, int $supplier) => [
        'id' => $id, 'name' => $name, 'vat' => false, 'active' => true, 'category_id' => [], 'customer_rank' => $customer, 'supplier_rank' => $supplier,
        'street' => false, 'street2' => false, 'city' => false, 'zip' => false, 'country_code' => false, 'write_date' => sprintf('2026-12-%02d 10:00:00', $id - 100),
    ];
    $account = fn (int $id, string $name, mixed $partner, int $plan, string $type, int $invoices, float $due, mixed $creator) => [
        'id' => $id, 'name' => $name, 'partner_id' => $partner, 'plan_id' => [$plan, 'Plan'], 'x_type_dossier' => $type, 'x_etape' => false,
        'x_ref_transport' => $id === 501 ? 'MEDU1234567' : false, 'x_navire' => $id === 501 ? 'MSC AURORA' : false,
        'x_date_arrivee' => $id === 501 ? '2026-12-20' : false, 'x_nb_factures' => $invoices, 'x_reste_client' => $due,
        'create_date' => '2026-06-01 08:00:00', 'create_uid' => $creator,
    ];

    Http::fake([
        'saha.odoo.com/json/2/res.partner.category/search_read' => Http::response([['id' => 1, 'name' => 'Client']]),
        'saha.odoo.com/json/2/res.partner/fields_get' => Http::response([]), // sans module saha_partner : code en tête du nom
        'saha.odoo.com/json/2/res.partner/search_read' => Http::response([
            $partner(101, '012 ACME IMPORT', 3, 0),
            $partner(102, '013 CLIENT UN', 1, 0),   // le tiers SILARIS « Client Un » (CLI1), relié par son nom
            $partner(103, 'CMA CGM', 0, 4),          // sans code à 3 chiffres
            $partner(104, '012 DOUBLON', 1, 0),      // code déjà porté
            $partner(105, 'Employé Test', 0, 0),     // ni client ni fournisseur
        ]),
        'saha.odoo.com/json/2/account.analytic.account/search_read' => Http::response([
            $account(501, 'IMP2026058', [101, '012 ACME IMPORT'], 5, 'import', 0, 0, [7, 'Agent']),
            $account(502, 'EXP2026086', [102, '013 CLIENT UN'], 5, 'export', 2, 0, [8, 'Gérante']),
            $account(503, 'TER2026064', [104, '012 DOUBLON'], 9, 'import', 0, 0, false),
            $account(504, 'IMP2026001', false, 5, 'import', 0, 0, false),
            $account(505, 'IMP2026058', [102, '013 CLIENT UN'], 5, 'import', 0, 0, false), // même nom que le 501
            $account(506, 'VEH2025003', [102, '013 CLIENT UN'], 5, 'import', 1, 0, false),  // hors nomenclature
            $account(507, 'CAUTION DOUANE SIVOP', [102, '013 CLIENT UN'], 5, 'import', 0, 0, false),
        ]),
        'saha.odoo.com/json/2/res.users/read' => Http::response([
            ['id' => 7, 'login' => 'transit_agent@test.local', 'email' => false],
            ['id' => 8, 'login' => 'gerante@saha.ci', 'email' => 'gerante@saha.ci'],
        ]),
        'saha.odoo.com/json/2/account.move/search_read' => Http::response([
            ['x_dossier_id' => [502, 'EXP2026086'], 'invoice_date' => '2026-07-01'],
            ['x_dossier_id' => [502, 'EXP2026086'], 'invoice_date' => '2026-07-15'],
        ]),
    ]);

    return (string) DB::table('tenants')->where('id', $ids['tenant'])->value('slug');
}

it('simule la reprise sans rien écrire et en signale les anomalies', function (): void {
    $ids = seedCore();
    $slug = fakeSahaOdoo($ids);
    $parties = DB::table('parties')->count();

    $this->artisan('odoo:reprise', ['tenant' => $slug, '--agent' => 'admin@test.local'])
        ->expectsOutputToContain('SIMULATION')
        ->expectsOutputToContain('Tiers : 5 fiches Odoo · 2 à créer · 0 déjà reliés · 1 reliés à un tiers SILARIS existant · 1 ignorés (ni client ni fournisseur) · 1 en conflit')
        ->expectsOutputToContain('[create] CMA CGM — Sans code à 3 chiffres : code provisoire.')
        ->expectsOutputToContain('[conflict] 012 DOUBLON — Le code CLI-012 est aussi porté par la fiche Odoo n° 101 « 012 ACME IMPORT ».')
        ->expectsOutputToContain('Dossiers : 7 comptes Odoo · 2 à créer (1 clos, 1 ouverts) · 0 déjà repris · 0 reliés à un dossier SILARIS · 2 écartés · 2 hors nomenclature · 1 en conflit · 0 en échec')
        ->expectsOutputToContain('[skipped] TER2026064 — Client « 012 DOUBLON » non repris')
        ->expectsOutputToContain('[skipped] IMP2026001 — Dossier sans client dans Odoo.')
        ->expectsOutputToContain('[conflict] IMP2026058 — Référence aussi portée par le compte Odoo n° 501 (client « 012 ACME IMPORT ») : renommez l\'un des deux dans Odoo.')
        ->expectsOutputToContain('[excluded] CAUTION DOUANE SIVOP — Hors nomenclature IMP/EXP/TER + année + n° : pas un dossier de transit, non repris.')
        ->expectsOutputToContain('IMP2026058')
        ->assertSuccessful();

    expect(DB::table('parties')->count())->toBe($parties)
        ->and(DB::table('shipments')->count())->toBe(0)
        ->and(DB::table('odoo_entity_maps')->count())->toBe(0);
});

it('reprend tiers et dossiers reliés à Odoo, sans rien y écrire, et se rejoue sans doublon', function (): void {
    $ids = seedCore();
    $slug = fakeSahaOdoo($ids);
    $run = fn () => $this->artisan('odoo:reprise', ['tenant' => $slug, '--agent' => 'admin@test.local', '--apply' => true])->assertSuccessful();

    $run();

    expect(DB::table('parties')->where('id', $ids['client'])->first(['code', 'odoo_id']))->toMatchArray(['code' => 'CLI-013', 'odoo_id' => 102])
        ->and(DB::table('parties')->where('odoo_id', 103)->value('code'))->toBe('ODOO-103')
        ->and(DB::table('parties')->where('odoo_id', 104)->exists())->toBeFalse();

    $open = DB::table('shipments')->where('reference', 'IMP2026058')->first();
    expect($open)->not->toBeNull()
        ->and($open->agent_id)->toBe($ids['user_transit_agent'])   // créateur Odoo retrouvé par son identifiant
        ->and($open->status)->toBe('creation')
        ->and($open->closed_at)->toBeNull()
        ->and(trim((string) $open->destination_locode))->toBe('CIABJ')
        ->and($open->notes)->toContain('MEDU1234567')
        ->and(substr((string) $open->eta, 0, 10))->toBe('2026-12-20');

    $closed = DB::table('shipments')->where('reference', 'EXP2026086')->first();
    expect($closed->agent_id)->toBe($ids['user_admin'])               // créatrice sans compte SILARIS : agent par défaut
        ->and($closed->status)->toBe('closure')
        ->and(substr((string) $closed->closed_at, 0, 10))->toBe('2026-07-15')
        ->and(trim((string) $closed->origin_locode))->toBe('CIABJ')
        ->and(DB::table('odoo_entity_maps')->where('entity_type', 'shipment')->pluck('odoo_id')->sort()->values()->all())->toBe([501, 502])
        ->and(DB::table('shipment_events')->where('title', "Dossier repris d'Odoo")->count())->toBe(2);

    // Rien n'est écrit dans Odoo, et rien n'y repartira tant que les dossiers ne changent pas.
    Http::assertNotSent(fn ($request) => preg_match('#/(create|write)$#', $request->url()) === 1);
    $config = json_decode((string) DB::table('odoo_connections')->value('entity_config'), true);
    expect($config)->toHaveKeys(['shipments_to_odoo_since', 'partners_pulled_until']);
    DB::table('odoo_connections')->update(['entity_config' => json_encode(['shipments_to_odoo' => true] + $config)]);
    app(TenantContext::class)->set($ids['tenant']);
    expect(PushShipmentToOdoo::queueChanged($ids['tenant']))->toBe(0);

    $run();
    expect(DB::table('shipments')->count())->toBe(2)
        ->and(DB::table('parties')->whereNotNull('odoo_id')->count())->toBe(3);

    // Même numéro des deux côtés : chaque série repart après le dernier numéro d'Odoo, repris ou non
    // (IMP2026058 en doublon, VEH2025003 hors nomenclature ne compte pas).
    $branchCode = DB::table('branches')->where('id', $ids['branch'])->value('code');
    expect(DB::table('sequences')->where('tenant_id', $ids['tenant'])->where('scope', 'like', 'shipment:%')->pluck('last_value', 'scope')->all())
        ->toBe(["shipment:{$branchCode}:EXP:2026" => 86, "shipment:{$branchCode}:IMP:2026" => 58, "shipment:{$branchCode}:TER:2026" => 64]);
    $year = date('Y');
    app(TenantContext::class)->set($ids['tenant']); // la commande rend le contexte en sortant
    expect(app(SequenceReferenceGenerator::class)->nextShipmentReference($ids['branch'], 'import'))->toBe($year === '2026' ? 'IMP2026059' : "IMP{$year}001")
        ->and(app(SequenceReferenceGenerator::class)->nextShipmentReference($ids['branch'], 'export', 'road'))->toBe($year === '2026' ? 'TER2026065' : "TER{$year}001");
});

it('exige un agent par défaut et une agence', function (): void {
    $ids = seedCore();
    $slug = fakeSahaOdoo($ids);

    $this->artisan('odoo:reprise', ['tenant' => $slug])->expectsOutputToContain('--agent')->assertFailed();
    $this->artisan('odoo:reprise', ['tenant' => $slug, '--agent' => 'admin@test.local', '--branch' => 'NOPE'])->expectsOutputToContain('--branch')->assertFailed();
    Http::assertNothingSent();
});

it('se lance depuis Paramètres › Odoo et en garde le rapport, sans accès au serveur', function (): void {
    $ids = seedCore();
    fakeSahaOdoo($ids);
    $admin = tokenFor($ids['user_admin']);

    // La file est synchrone en test : le rapport est là dès la réponse ; en production l'écran le suit.
    $this->withToken($admin)->postJson('/api/v1/odoo/reprise', ['apply' => false])
        ->assertStatus(202)->assertJsonPath('reprise.status', 'done')->assertJsonPath('reprise.apply', false);
    $output = $this->withToken($admin)->getJson('/api/v1/odoo/reprise')->assertOk()->json('reprise.output');
    expect($output)->toContain('SIMULATION')->toContain('Dossiers : 7 comptes Odoo · 2 à créer (1 clos, 1 ouverts) · 0 déjà repris · 0 reliés à un dossier SILARIS · 2 écartés · 2 hors nomenclature · 1 en conflit · 0 en échec')
        ->and(DB::table('shipments')->count())->toBe(0);

    // Agent par défaut : la personne qui lance (admin), sauf e-mail donné.
    $this->withToken($admin)->postJson('/api/v1/odoo/reprise', ['apply' => true])->assertJsonPath('reprise.status', 'done');
    expect(DB::table('shipments')->where('reference', 'EXP2026086')->value('agent_id'))->toBe($ids['user_admin']);
    Http::assertNotSent(fn ($request) => preg_match('#/(create|write)$#', $request->url()) === 1);

    // Une erreur de la commande remonte dans le rapport.
    $this->withToken($admin)->postJson('/api/v1/odoo/reprise', ['apply' => false, 'branch_code' => 'NOPE'])
        ->assertJsonPath('reprise.status', 'failed');
    expect($this->withToken($admin)->getJson('/api/v1/odoo/reprise')->json('reprise.output'))->toContain('--branch');
});

it('refuse une seconde reprise en cours et la réserve à qui configure Odoo', function (): void {
    $ids = seedCore();
    fakeSahaOdoo($ids);

    $this->withToken(tokenFor($ids['user_transit_agent']))->postJson('/api/v1/odoo/reprise', ['apply' => false])->assertForbidden();
    $this->app['auth']->forgetGuards();

    Cache::put(RunOdooReprise::key($ids['tenant']), ['status' => 'running', 'apply' => true], 60);
    $this->withToken(tokenFor($ids['user_admin']))->postJson('/api/v1/odoo/reprise', ['apply' => false])->assertStatus(409);
    Http::assertNothingSent();
});
