<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClient;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooRequestFailed;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooUnavailable;

uses(RefreshDatabase::class);

/** Erreur JSON-2 telle qu'Odoo la renvoie. */
function odooError(string $message, int $status): PromiseInterface
{
    return Http::response(['name' => 'odoo.exceptions.UserError', 'message' => $message, 'arguments' => [$message]], $status);
}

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
