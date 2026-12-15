<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('affecte un service à un utilisateur et le renvoie dans la liste', function (): void {
    $ids = seedCore();
    $serviceId = (string) Str::uuid7();
    DB::table('services')->insert([
        'id' => $serviceId, 'tenant_id' => $ids['tenant'], 'code' => 'MAR', 'name' => 'Maritime',
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $token = tokenFor($ids['user_admin']);
    $target = $ids['user_transit_agent'];

    $this->withToken($token)->patchJson("/api/v1/admin/users/{$target}", [
        'service_id' => $serviceId,
    ])->assertOk();

    // Le service doit revenir dans la liste — sans quoi il paraît « ne pas se fixer ».
    $users = collect($this->withToken($token)->getJson('/api/v1/admin/users')->assertOk()->json('data'));
    $row = $users->firstWhere('id', $target);

    expect($row['service']['id'])->toBe($serviceId)
        ->and($row['service']['name'])->toBe('Maritime');
});

it('coupe les sessions ouvertes d\'un utilisateur désactivé', function (): void {
    $ids = seedCore();
    $target = $ids['user_transit_agent'];
    $agentToken = tokenFor($target);
    $this->withToken($agentToken)->getJson('/api/v1/auth/me')->assertOk();

    freshAuth();
    $this->withToken(tokenFor($ids['user_admin']))
        ->patchJson("/api/v1/admin/users/{$target}", ['is_active' => false])->assertOk();

    expect(DB::table('personal_access_tokens')->where('tokenable_id', $target)->count())->toBe(0);
    freshAuth();
    $this->withToken($agentToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('refuse un jeton encore valide d\'un compte désactivé en base', function (): void {
    $ids = seedCore();
    $target = $ids['user_transit_agent'];
    $token = tokenFor($target);
    DB::table('users')->where('id', $target)->update(['is_active' => false]);

    $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    expect(DB::table('personal_access_tokens')->where('tokenable_id', $target)->count())->toBe(0);
});
