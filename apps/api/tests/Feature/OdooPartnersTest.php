<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Silaris\Modules\OdooSync\Application\Job\PullPartnerFromOdoo;
use Silaris\Modules\OdooSync\Application\Service\PullPartners;

/*
| Étape 29, lot 2 — les tiers descendent d'Odoo : règles de reprise, webhook, verrous du CRM.
*/

uses(RefreshDatabase::class);

function partnersConnection(string $tenantId, bool $enabled = true): void
{
    DB::table('odoo_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId,
        'base_url' => 'https://saha.odoo.com', 'database' => 'saha', 'username' => 'silaris-sync',
        'api_key' => Crypt::encryptString('k'), 'odoo_version' => '19', 'is_active' => true,
        'entity_config' => json_encode(['partners_from_odoo' => $enabled]),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @return array<string, mixed> */
function odooPartner(int $id, string $name, array $tags, array $overrides = []): array
{
    return [
        'id' => $id, 'name' => $name, 'vat' => false, 'active' => true, 'category_id' => $tags,
        'customer_rank' => 0, 'supplier_rank' => 0, 'street' => false, 'street2' => false, 'city' => false,
        'zip' => false, 'country_code' => false, 'write_date' => '2026-12-17 10:00:00', ...$overrides,
    ];
}

/** Les trois champs du module Odoo `saha_partner`, tels que `fields_get` les décrit. */
const SAHA_FIELDS = ['saha_code_client' => ['type' => 'char'], 'saha_code_fournisseur' => ['type' => 'char'], 'saha_code_salarie' => ['type' => 'char']];

/**
 * Odoo simulé : étiquettes Client 1, Prospect 2, Fournisseur 3 ; fiches lues dans $partners ;
 * $fields est ce que `fields_get` renvoie (vide : pas de module saha_partner, code en tête du nom).
 */
function fakeOdooPartners(array &$partners, array $fields = []): void
{
    Http::fake([
        'saha.odoo.com/json/2/res.partner.category/search_read' => Http::response([
            ['id' => 1, 'name' => 'Client'], ['id' => 2, 'name' => 'Prospect'], ['id' => 3, 'name' => 'Fournisseur'],
        ]),
        'saha.odoo.com/json/2/res.partner/fields_get' => Http::response($fields),
        'saha.odoo.com/json/2/res.partner/search_read' => function () use (&$partners) {
            return Http::response($partners);
        },
    ]);
}

it('reprend les fiches Odoo selon les règles du plan (code, rôle, NCC, adresse, archivage)', function (): void {
    $ids = seedCore();
    partnersConnection($ids['tenant']);
    DB::table('countries')->insertOrIgnore(['code2' => 'CI', 'code3' => 'CIV', 'name_fr' => "Côte d'Ivoire", 'name_en' => 'Ivory Coast', 'created_at' => now(), 'updated_at' => now()]);

    $partners = [
        odooPartner(10, '097 ALPHA SARL', [1, 3], ['vat' => '2200989R', 'street' => 'Rue 12', 'city' => 'Abidjan', 'country_code' => 'CI']),
        odooPartner(11, '012 - TRANSPORTS BETA', [3]),
        odooPartner(12, 'GAMMA PROSPECT', [2]),
        odooPartner(13, 'Salarié Delta', []),
        odooPartner(14, '050 ANCIEN CLIENT', [], ['customer_rank' => 2, 'active' => false, 'write_date' => '2026-12-17 11:00:00']),
    ];
    fakeOdooPartners($partners);

    expect(app(PullPartners::class)->changed())->toBe(4);

    $party = fn (int $odooId) => DB::table('parties')->where('tenant_id', $ids['tenant'])->where('odoo_id', $odooId)->first();
    expect($party(10))->code->toBe('CLI-097')->name->toBe('ALPHA SARL')->type->toBe('client')->also_supplier->toBeTrue()->ncc->toBe('2200989R')
        ->and($party(11))->code->toBe('FOU-012')->name->toBe('TRANSPORTS BETA')->type->toBe('supplier')->supplier_kind->toBeNull()
        ->and($party(12))->code->toBe('ODOO-12')->type->toBe('prospect')
        ->and($party(13))->toBeNull()
        ->and($party(14))->type->toBe('client')->archived_at->not->toBeNull()
        ->and(DB::table('party_addresses')->where('party_id', $party(10)->id)->first())
        ->line1->toBe('Rue 12')->city->toBe('Abidjan')->country_code->toBe('CI');

    $config = json_decode((string) DB::table('odoo_connections')->where('tenant_id', $ids['tenant'])->value('entity_config'), true);
    expect($config)->toMatchArray(['partners_from_odoo' => true, 'partners_pulled_until' => '2026-12-17 11:00:00']);

    // Le prospect reçoit son code et l'étiquette Client ; un doublon de code est écarté et signalé.
    $partners = [
        odooPartner(12, '098 GAMMA PROSPECT', [1], ['write_date' => '2026-12-17 12:00:00']),
        odooPartner(15, '097 DOUBLON', [1], ['write_date' => '2026-12-17 12:00:00']),
    ];
    expect(app(PullPartners::class)->changed())->toBe(1)
        ->and($party(12))->code->toBe('CLI-098')->type->toBe('client')->converted_from_prospect_at->not->toBeNull()
        ->and($party(15))->toBeNull()
        ->and(DB::table('odoo_sync_logs')->where('tenant_id', $ids['tenant'])->where('status', 'conflict')->value('error'))
        ->toContain('097');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), 'res.partner/search_read')
        && in_array(['write_date', '>=', '2026-12-17 11:00:00'], $request['domain'], true)
        && ! in_array('saha_code_client', $request['fields'], true)); // champs saha absents : jamais demandés
});

it('lit le code dans les champs saha_partner quand Odoo les expose, et ignore les salariés', function (): void {
    $ids = seedCore();
    partnersConnection($ids['tenant']);

    $partners = [
        odooPartner(20, 'MOOBI', [1, 3], ['saha_code_client' => '065', 'saha_code_fournisseur' => '079', 'saha_code_salarie' => false]),
        odooPartner(21, 'TRANSPORTS GAMMA', [3], ['saha_code_client' => false, 'saha_code_fournisseur' => '097', 'saha_code_salarie' => false]),
        odooPartner(22, 'DIALLO SOUADOU', [], ['customer_rank' => 3, 'saha_code_client' => false, 'saha_code_fournisseur' => false, 'saha_code_salarie' => 'E04']),
        odooPartner(23, 'PROSPECT ZETA', [2], ['saha_code_client' => false, 'saha_code_fournisseur' => false, 'saha_code_salarie' => false]),
        odooPartner(24, '001 DIAOUNE ET FRERES', [1], ['saha_code_client' => '001', 'saha_code_fournisseur' => false, 'saha_code_salarie' => false]),
        // Archivée : le module ne la renomme pas, son numéro reste en tête du nom.
        odooPartner(25, '020 GT BANK', [1], ['active' => false, 'saha_code_client' => false, 'saha_code_fournisseur' => false, 'saha_code_salarie' => false]),
        // Client 097 et fournisseur 097 (fiche 21) : deux séries, deux tiers.
        odooPartner(26, 'ALPHA SARL', [1], ['saha_code_client' => '097', 'saha_code_fournisseur' => false, 'saha_code_salarie' => false]),
        // Odoo porte déjà la convention SILARIS : pris tel quel.
        odooPartner(27, 'OMEGA', [3], ['saha_code_client' => false, 'saha_code_fournisseur' => 'FOU-102', 'saha_code_salarie' => false]),
    ];
    fakeOdooPartners($partners, SAHA_FIELDS);

    expect(app(PullPartners::class)->changed())->toBe(7);

    $party = fn (int $odooId) => DB::table('parties')->where('tenant_id', $ids['tenant'])->where('odoo_id', $odooId)->first();
    expect($party(20))->code->toBe('CLI-065')->name->toBe('MOOBI')->type->toBe('client')->also_supplier->toBeTrue()
        ->and($party(21))->code->toBe('FOU-097')->name->toBe('TRANSPORTS GAMMA')->type->toBe('supplier')
        ->and($party(22))->toBeNull()
        ->and($party(23))->code->toBe('ODOO-23')->type->toBe('prospect')
        ->and($party(24))->code->toBe('CLI-001')->name->toBe('DIAOUNE ET FRERES') // préfixe résiduel retiré du nom
        ->and($party(25))->code->toBe('CLI-020')->name->toBe('GT BANK')->archived_at->not->toBeNull()
        ->and($party(26))->code->toBe('CLI-097')
        ->and($party(27))->code->toBe('FOU-102')->type->toBe('supplier');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), 'res.partner/search_read')
        && in_array('saha_code_salarie', $request['fields'], true));
});

it('le webhook n accepte qu un jeton connu et ne retient que l identifiant de la fiche', function (): void {
    $ids = seedCore();
    partnersConnection($ids['tenant']);
    Queue::fake();

    $url = $this->withToken(tokenFor($ids['user_admin']))->postJson('/api/v1/odoo/webhook-token')
        ->assertCreated()->json('webhook_url');
    $path = parse_url($url, PHP_URL_PATH);
    freshAuth();

    $this->postJson('/api/v1/webhooks/odoo/'.Str::random(48), ['_model' => 'res.partner', '_id' => 10])->assertNotFound();
    $this->postJson($path, ['_model' => 'account.move', '_id' => 10])->assertAccepted()->assertJson(['status' => 'ignored']);
    $this->postJson($path, ['_model' => 'res.partner', '_id' => 'x'])->assertAccepted()->assertJson(['status' => 'ignored']);
    Queue::assertNothingPushed();

    $this->postJson($path, ['_model' => 'res.partner', '_id' => 10, 'name' => '999 FAUX'])->assertAccepted()->assertJson(['status' => 'queued']);
    Queue::assertPushed(PullPartnerFromOdoo::class, fn ($job) => $job->tenantId === $ids['tenant'] && $job->odooId === 10);

    // Une nouvelle adresse remplace l'ancienne.
    $this->withToken(tokenFor($ids['user_admin']))->postJson('/api/v1/odoo/webhook-token')->assertCreated();
    freshAuth();
    $this->postJson($path, ['_model' => 'res.partner', '_id' => 10])->assertNotFound();
});

it('le webhook est ignoré tant que les tiers ne sont pas tenus dans Odoo', function (): void {
    $ids = seedCore();
    partnersConnection($ids['tenant'], enabled: false);
    Queue::fake();

    $path = parse_url($this->withToken(tokenFor($ids['user_admin']))->postJson('/api/v1/odoo/webhook-token')->json('webhook_url'), PHP_URL_PATH);
    freshAuth();

    $this->postJson($path, ['_model' => 'res.partner', '_id' => 10])->assertAccepted()->assertJson(['status' => 'ignored']);
    Queue::assertNothingPushed();
});

it('ferme la création et les champs Odoo des tiers une fois l option activée', function (): void {
    $ids = seedCore();
    partnersConnection($ids['tenant'], enabled: false);
    $token = tokenFor($ids['user_admin']);

    $this->withToken($token)->getJson('/api/v1/auth/me')->assertJson(['parties_from_odoo' => false]);
    $this->withToken($token)->putJson('/api/v1/odoo/partners', ['enabled' => true])->assertOk()->assertJson(['partners_from_odoo' => true]);
    freshAuth();
    $this->withToken($token)->getJson('/api/v1/auth/me')->assertJson(['parties_from_odoo' => true]);
    freshAuth();

    $this->withToken($token)->postJson('/api/v1/parties', ['type' => 'client', 'name' => 'Nouveau'])
        ->assertUnprocessable()->assertJsonPath('title', 'Les tiers se créent dans Odoo : la fiche apparaît ici dès sa création.');
    freshAuth();
    $this->withToken($token)->patchJson("/api/v1/parties/{$ids['client']}", ['name' => 'Autre nom'])
        ->assertUnprocessable()->assertJsonPath('title', 'Modifier le nom dans Odoo : la fiche SILARIS suit.');
    freshAuth();
    // Le formulaire renvoie le nom inchangé avec les données propres à SILARIS : accepté.
    $this->withToken($token)->patchJson("/api/v1/parties/{$ids['client']}", ['name' => 'Client Un', 'payment_terms_days' => 45])->assertOk();
    freshAuth();
    $this->withToken($token)->deleteJson("/api/v1/parties/{$ids['client']}")->assertUnprocessable();

    expect(DB::table('parties')->where('id', $ids['client'])->value('payment_terms_days'))->toBe(45);
});

it('liste un client aussi fournisseur parmi les fournisseurs et écarte les fiches archivées', function (): void {
    $ids = seedCore();
    $token = tokenFor($ids['user_admin']);
    DB::table('parties')->where('id', $ids['client'])->update(['also_supplier' => true]);
    $archived = (string) Str::uuid7();
    DB::table('parties')->insert(['id' => $archived, 'tenant_id' => $ids['tenant'], 'type' => 'client', 'code' => 'ARCH', 'name' => 'Archivé', 'archived_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    $suppliers = $this->withToken($token)->getJson('/api/v1/parties?type=supplier')->assertOk()->json('data.*.id');
    freshAuth();
    $clients = $this->withToken($token)->getJson('/api/v1/parties?type=client')->assertOk()->json('data.*.id');

    expect($suppliers)->toContain($ids['client'])
        ->and($clients)->toContain($ids['client'])->not->toContain($archived);
});
