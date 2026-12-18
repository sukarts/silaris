<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
| Étape 29, lot 4 — remise à blanc d'un tenant avant la reprise Odoo.
| Tout ce qui a été saisi part, la structure reste, les autres tenants ne bougent pas.
*/

uses(RefreshDatabase::class);

/** Un tenant garni : dossier coté, demande d'achat avec sa pièce PDF, liaison Odoo active, grilles tarifaires ; plus un second tenant témoin. */
function seedTenantToPurge(): array
{
    Storage::fake(config('filesystems.documents_disk', 'local'));
    $ids = seedCore();
    $d = seedDossierWithQuotedLines($ids);
    $token = tokenFor($ids['user_transit_agent']);
    $request = test()->withToken($token)->postJson("/api/v1/shipments/{$d['shipment']}/purchase-requests", [
        'supplier_id' => $d['supplier'], 'quote_line_id' => $d['acconage'], 'label' => 'Acconage', 'amount' => 100_000,
    ])->assertCreated()->json('id');
    test()->withToken($token)->postJson("/api/v1/purchase-requests/{$request}/proofs", ['document_id' => uploadProof($ids, $d['shipment'], $token)])->assertOk();

    DB::table('odoo_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $ids['tenant'], 'base_url' => 'https://saha.odoo.com', 'database' => 'saha',
        'username' => 'silaris-sync', 'api_key' => Crypt::encryptString('k'), 'odoo_version' => '19', 'is_active' => true,
        'entity_config' => json_encode(['partners_from_odoo' => true, 'shipments_to_odoo' => true, 'shipments_to_odoo_since' => '2026-12-01T00:00:00+00:00', 'webhook_token' => 'w']),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('odoo_entity_maps')->insert(['tenant_id' => $ids['tenant'], 'entity_type' => 'shipment', 'silaris_id' => $d['shipment'], 'odoo_model' => 'account.analytic.account', 'odoo_id' => 7, 'created_at' => now(), 'updated_at' => now()]);
    DB::select('SELECT next_sequence(?, ?)', [$ids['tenant'], 'quote:2026']);

    // Grille générale (reste) et grille propre au client (part avec lui).
    $tariff = fn (?string $partyId) => DB::table('tariffs')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $ids['tenant'], 'party_id' => $partyId, 'name' => $partyId ? 'Client' : 'Générale',
        'mode' => 'sea_fcl', 'side' => 'sell', 'valid_from' => '2026-01-01', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    // Tenant témoin : rien ne doit y bouger.
    $other = (string) Str::uuid7();
    DB::table('tenants')->insert(['id' => $other, 'name' => 'Autre', 'slug' => 'autre-'.Str::random(4), 'settings' => '{}', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('parties')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $other, 'type' => 'client', 'code' => 'CLI-X', 'name' => 'Témoin', 'payment_terms_days' => 0, 'notification_prefs' => '{}', 'tags' => '[]', 'created_at' => now(), 'updated_at' => now()]);

    return ['ids' => $ids, 'other' => $other, 'slug' => DB::table('tenants')->where('id', $ids['tenant'])->value('slug'), 'tariff' => $tariff];
}

it('simule sans rien effacer, puis efface les données saisies en gardant la structure et les autres tenants', function (): void {
    $t = seedTenantToPurge();
    $tenantId = $t['ids']['tenant'];
    $t['tariff'](null);
    $t['tariff']($t['ids']['client']);
    $users = DB::table('users')->where('tenant_id', $tenantId)->count();
    $roleLinks = DB::table('user_roles')->count();
    $before = fn (string $table) => DB::table($table)->where('tenant_id', $tenantId)->count();
    expect($before('shipments'))->toBe(1)->and($before('documents'))->toBe(1)->and($before('parties'))->toBeGreaterThan(1);
    expect(Storage::disk(config('filesystems.documents_disk', 'local'))->allFiles("tenants/{$tenantId}"))->toHaveCount(1);

    $this->artisan('silaris:tenant:purge', ['tenant' => $t['slug']])
        ->expectsOutputToContain('SIMULATION')->expectsOutputToContain('shipments')->expectsOutputToContain('quote_lines')
        ->expectsOutputToContain('purchase_request_proofs')->expectsOutputToContain('tariffs (grilles propres à un tiers)')->assertSuccessful();
    expect($before('shipments'))->toBe(1)->and(DB::table('quote_lines')->count())->toBe(2);

    $this->artisan('silaris:tenant:purge', ['tenant' => $t['slug'], '--apply' => true])->expectsOutputToContain('Données effacées')->assertSuccessful();

    foreach (['shipments', 'quotes', 'parties', 'documents', 'document_versions', 'purchase_requests', 'odoo_entity_maps', 'sequences', 'notifications', 'audit_logs'] as $table) {
        expect(DB::table($table)->where('tenant_id', $tenantId)->count())->toBe(0, $table);
    }
    expect(DB::table('quote_lines')->count())->toBe(0)->and(DB::table('purchase_request_proofs')->count())->toBe(0)
        ->and(DB::table('tariffs')->where('tenant_id', $tenantId)->pluck('name')->all())->toBe(['Générale'])
        ->and(Storage::disk(config('filesystems.documents_disk', 'local'))->allFiles("tenants/{$tenantId}"))->toBe([]);

    // Structure intacte, liaison Odoo gardée mais ramenée d'avant la reprise.
    expect(DB::table('users')->where('tenant_id', $tenantId)->count())->toBe($users)
        ->and(DB::table('tenants')->where('id', $tenantId)->exists())->toBeTrue()
        ->and(DB::table('branches')->where('tenant_id', $tenantId)->exists())->toBeTrue()
        ->and(DB::table('workflow_definitions')->where('tenant_id', $tenantId)->exists())->toBeTrue()
        ->and(DB::table('user_roles')->count())->toBe($roleLinks);
    $config = json_decode((string) DB::table('odoo_connections')->where('tenant_id', $tenantId)->value('entity_config'), true);
    expect($config)->toMatchArray(['partners_from_odoo' => false, 'shipments_to_odoo' => false, 'webhook_token' => 'w'])->not->toHaveKey('shipments_to_odoo_since');

    // L'autre tenant n'a pas bougé.
    expect(DB::table('parties')->where('tenant_id', $t['other'])->count())->toBe(1);

    // Rejouable : plus rien à effacer.
    $this->artisan('silaris:tenant:purge', ['tenant' => $t['slug'], '--apply' => true])->assertSuccessful();
    $this->artisan('silaris:tenant:purge', ['tenant' => 'inconnu'])->assertFailed();
});

it('se lance depuis Paramètres › Odoo, exige le slug pour effacer et se réserve à qui configure Odoo', function (): void {
    $t = seedTenantToPurge();
    $tenantId = $t['ids']['tenant'];
    $admin = tokenFor($t['ids']['user_admin']);

    app('auth')->forgetGuards();
    $this->withToken($admin)->getJson('/api/v1/odoo/purge')->assertOk()->assertJsonPath('purge', null)->assertJsonPath('slug', $t['slug']);

    // La file est synchrone en test : le rapport est là dès la réponse.
    $this->withToken($admin)->postJson('/api/v1/odoo/purge', ['apply' => false])
        ->assertStatus(202)->assertJsonPath('purge.status', 'done')->assertJsonPath('purge.apply', false);
    expect($this->withToken($admin)->getJson('/api/v1/odoo/purge')->json('purge.output'))->toContain('SIMULATION')
        ->and(DB::table('shipments')->where('tenant_id', $tenantId)->count())->toBe(1);

    $this->withToken($admin)->postJson('/api/v1/odoo/purge', ['apply' => true])->assertStatus(422)->assertJsonValidationErrors('confirm');
    $this->withToken($admin)->postJson('/api/v1/odoo/purge', ['apply' => true, 'confirm' => 'autre'])->assertStatus(422);
    expect(DB::table('shipments')->where('tenant_id', $tenantId)->count())->toBe(1);

    $this->withToken($admin)->postJson('/api/v1/odoo/purge', ['apply' => true, 'confirm' => $t['slug']])
        ->assertStatus(202)->assertJsonPath('purge.status', 'done')->assertJsonPath('purge.apply', true);
    expect(DB::table('shipments')->where('tenant_id', $tenantId)->count())->toBe(0)
        ->and(DB::table('users')->where('tenant_id', $tenantId)->exists())->toBeTrue();

    app('auth')->forgetGuards();
    $this->withToken(tokenFor($t['ids']['user_transit_agent']))->postJson('/api/v1/odoo/purge', ['apply' => false])->assertForbidden();
});
