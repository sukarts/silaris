<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Silaris\Modules\OdooSync\Application\Job\PushInvoiceToOdoo;
use Silaris\Modules\OdooSync\Application\Service\EntityMap;
use Silaris\Modules\OdooSync\Application\Service\PullPaymentStatuses;
use Silaris\Modules\OdooSync\Application\Service\SyncLogger;
use Silaris\Modules\OdooSync\Application\Translator\InvoiceTranslator;
use Silaris\Modules\OdooSync\Application\Translator\PartyTranslator;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClient;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClientFactory;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooRequestFailed;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooUnavailable;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;

uses(RefreshDatabase::class);

/** Erreur JSON-2 telle qu'Odoo la renvoie. */
function odooError(string $message, int $status): PromiseInterface
{
    return Http::response(['name' => 'odoo.exceptions.UserError', 'message' => $message, 'arguments' => [$message]], $status);
}

function seedOdooFixture(): array
{
    $tenantId = (string) Str::uuid7();
    DB::table('tenants')->insert(['id' => $tenantId, 'name' => 'T', 'slug' => 't-'.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('currencies')->insert(['code' => 'XOF', 'name' => 'FCFA', 'symbol' => 'F', 'decimals' => 0, 'created_at' => now(), 'updated_at' => now()]);

    $companyId = (string) Str::uuid7();
    DB::table('companies')->insert(['id' => $companyId, 'tenant_id' => $tenantId, 'legal_name' => 'Co', 'code' => 'CO', 'currency_code' => 'XOF', 'created_at' => now(), 'updated_at' => now()]);

    $partyId = (string) Str::uuid7();
    DB::table('parties')->insert(['id' => $partyId, 'tenant_id' => $tenantId, 'type' => 'client', 'code' => 'CLI', 'name' => 'Client Test', 'created_at' => now(), 'updated_at' => now()]);

    $invoiceId = (string) Str::uuid7();
    DB::table('invoices')->insert([
        'id' => $invoiceId, 'tenant_id' => $tenantId, 'company_id' => $companyId, 'type' => 'invoice',
        'number' => 'F-TEST-0001', 'party_id' => $partyId, 'status' => 'validated', 'payment_status' => 'unpaid',
        'currency_code' => 'XOF', 'total_excl_tax' => 1000, 'total_tax' => 0, 'total_incl_tax' => 1000,
        'issue_date' => now()->toDateString(), 'validated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('invoice_lines')->insert([
        'id' => (string) Str::uuid7(), 'invoice_id' => $invoiceId, 'position' => 1,
        'service_code' => 'freight', 'description' => 'Fret test', 'quantity' => 1, 'unit' => 'flat',
        'unit_price' => 1000, 'created_at' => now(), 'updated_at' => now(),
    ]);

    DB::table('odoo_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId,
        'base_url' => 'https://saha.odoo.com', 'database' => 'testdb', 'username' => 'sync@silaris.app',
        'api_key' => Crypt::encryptString('secret-key'), 'is_active' => true,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$tenantId, $partyId, $invoiceId];
}

function runInvoicePush(string $tenantId, string $invoiceId): void
{
    (new PushInvoiceToOdoo($tenantId, $invoiceId))->handle(
        app(TenantContext::class),
        app(OdooClientFactory::class),
        app(InvoiceTranslator::class),
        app(PartyTranslator::class),
        app(EntityMap::class),
        app(SyncLogger::class),
    );
}

it('pousse une facture validée vers Odoo par l API JSON-2 (client créé à la volée, mapping persisté)', function (): void {
    [$tenantId, $partyId, $invoiceId] = seedOdooFixture();

    Http::fake([
        'saha.odoo.com/json/2/res.partner/create' => Http::response([501]),
        'saha.odoo.com/json/2/res.currency/search' => Http::response([44]),
        'saha.odoo.com/json/2/account.move/create' => Http::response([9001]),
    ]);

    runInvoicePush($tenantId, $invoiceId);

    // L'export réussi n'altère plus le statut : il inscrit l'état d'export à part.
    expect(DB::table('invoices')->where('id', $invoiceId)->value('status'))->toBe('validated')
        ->and(DB::table('invoices')->where('id', $invoiceId)->value('accounting_export_status'))->toBe('exported')
        ->and((int) DB::table('invoices')->where('id', $invoiceId)->value('odoo_id'))->toBe(9001)
        ->and((int) DB::table('odoo_entity_maps')->where('entity_type', 'invoice')->where('silaris_id', $invoiceId)->value('odoo_id'))->toBe(9001)
        ->and((int) DB::table('odoo_entity_maps')->where('entity_type', 'party')->where('silaris_id', $partyId)->value('odoo_id'))->toBe(501)
        ->and(DB::table('odoo_sync_logs')->where('entity_type', 'invoice')->where('status', 'success')->count())->toBe(1);

    // Clé en bearer, base nommée, paramètres nommés : account.move reçoit sa liste de valeurs.
    Http::assertSent(fn (Request $request) => $request->url() === 'https://saha.odoo.com/json/2/account.move/create'
        && $request->hasHeader('Authorization', 'bearer secret-key')
        && $request->hasHeader('X-Odoo-Database', 'testdb')
        && $request['vals_list'][0]['move_type'] === 'out_invoice'
        && $request['vals_list'][0]['partner_id'] === 501
        && $request['vals_list'][0]['invoice_line_ids'][0][2]['price_unit'] === 1000.0);
});

it('marque l export en échec sur dead letter d une erreur métier Odoo', function (): void {
    [$tenantId, , $invoiceId] = seedOdooFixture();

    Http::fake(['saha.odoo.com/json/2/res.partner/create' => odooError('Champ requis manquant', 422)]);

    try {
        runInvoicePush($tenantId, $invoiceId);
    } catch (Throwable) {
        // fail() lève en contexte de test — attendu
    }

    // La facture reste validée ; seul l'export est en échec, isolé du statut.
    expect(DB::table('invoices')->where('id', $invoiceId)->value('status'))->toBe('validated')
        ->and(DB::table('invoices')->where('id', $invoiceId)->value('accounting_export_status'))->toBe('failed')
        ->and(DB::table('invoices')->where('id', $invoiceId)->value('accounting_error'))->toBe('Champ requis manquant')
        ->and(DB::table('odoo_sync_logs')->where('status', 'dead_letter')->count())->toBeGreaterThanOrEqual(1);
});

it('distingue une clé refusée (liaison coupée) d une erreur métier', function (): void {
    $client = new OdooClient('https://saha.odoo.com', 'testdb', 'expired-key');

    Http::fake([
        'saha.odoo.com/json/2/res.users/context_get' => odooError('Invalid apikey', 401),
        'saha.odoo.com/json/2/res.partner/write' => odooError('Accès refusé', 403),
    ]);

    expect($client->healthcheck())->toBeFalse()
        ->and(fn () => $client->call('res.users', 'context_get'))->toThrow(OdooUnavailable::class, 'Invalid apikey')
        ->and(fn () => $client->write('res.partner', 1, ['name' => 'X']))->toThrow(OdooRequestFailed::class, 'Accès refusé');
});

it('ne suit pas une redirection renvoyée par Odoo', function (): void {
    Http::fake(['saha.odoo.com/json/2/res.users/context_get' => Http::response('', 301, ['Location' => 'http://169.254.169.254/latest/meta-data'])]);

    expect((new OdooClient('https://saha.odoo.com', 'testdb', 'k'))->healthcheck())->toBeFalse();
    Http::assertSentCount(1);
});

it('refuse d appeler un hôte qui mène à une adresse interne', function (): void {
    Http::fake();
    $client = new OdooClient('https://localhost', 'db', 'k');

    expect(fn () => $client->call('res.users', 'context_get'))->toThrow(OdooUnavailable::class, 'mène à une adresse interne')
        ->and($client->healthcheck())->toBeFalse();
    Http::assertNothingSent();
});

it('rapatrie les statuts de paiement depuis Odoo (Odoo maître)', function (): void {
    [$tenantId, , $invoiceId] = seedOdooFixture();

    app(TenantContext::class)->set($tenantId);
    DB::table('odoo_entity_maps')->insert([
        'tenant_id' => $tenantId, 'entity_type' => 'invoice', 'silaris_id' => $invoiceId,
        'odoo_model' => 'account.move', 'odoo_id' => 9001, 'created_at' => now(), 'updated_at' => now(),
    ]);

    Http::fake(['saha.odoo.com/json/2/account.move/search_read' => Http::response([['id' => 9001, 'payment_state' => 'paid']])]);

    $updated = app(PullPaymentStatuses::class)->run();

    expect($updated)->toBe(1)
        ->and(DB::table('invoices')->where('id', $invoiceId)->value('payment_status'))->toBe('paid');
});

it('n accepte qu une adresse Odoo en ligne ou un domaine client admis (pas d adresse interne)', function (): void {
    $ids = seedCore();
    $token = tokenFor($ids['user_admin']);
    // localhost : résolu par /etc/hosts sur toute machine, sans appel DNS.
    config(['accounting.odoo_extra_hosts' => ['localhost']]);
    Http::fake(['saha-test.odoo.com/json/2/res.users/context_get' => Http::response(['lang' => 'fr_FR', 'uid' => 12])]);

    foreach ([
        'http://169.254.169.254', 'https://odoo.test', 'https://evilodoo.com', 'https://x.odoo.com.evil.io', 'http://saha.odoo.com',
        'https://autre.localhost', 'https://localhost.evil.io', 'http://localhost',
    ] as $url) {
        $this->withToken($token)->putJson('/api/v1/odoo/config', [
            'base_url' => $url, 'database' => 'saha', 'username' => 'silaris-sync', 'api_key' => 'k',
        ])->assertUnprocessable()->assertJsonPath('errors.base_url.0', "L'adresse doit être celle d'une base Odoo en ligne (https://nom.odoo.com) ou un domaine admis par SILARIS.");
        freshAuth();
    }
    Http::assertNothingSent();

    // Domaine client admis par configuration : il passe la validation, mais mène à une adresse
    // interne, donc refusé avant tout appel.
    $this->withToken($token)->putJson('/api/v1/odoo/config', [
        'base_url' => 'https://localhost', 'database' => 'client', 'username' => 'silaris-sync', 'api_key' => 'k',
    ])->assertAccepted()->assertJson(['configured' => true, 'healthy' => false]);
    Http::assertNothingSent();
    freshAuth();

    $this->withToken($token)->putJson('/api/v1/odoo/config', [
        'base_url' => 'https://saha-test.odoo.com/', 'database' => 'saha-test', 'username' => 'silaris-sync', 'api_key' => 'cle-test',
    ])->assertOk()->assertJson(['configured' => true, 'healthy' => true]);

    $connection = DB::table('odoo_connections')->where('tenant_id', $ids['tenant'])->first();
    expect($connection->base_url)->toBe('https://saha-test.odoo.com')
        ->and($connection->odoo_version)->toBe('19')
        ->and(Crypt::decryptString($connection->api_key))->toBe('cle-test');
});
