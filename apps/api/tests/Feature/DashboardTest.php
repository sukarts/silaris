<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| Tableau de bord : le terrestre (mode route, référence TER) se compte à part ; les volumes couvrent
| la période demandée, mois vides compris.
*/

uses(RefreshDatabase::class);

it('compte le terrestre à part et sert les volumes sur la période demandée, mois vides compris', function (): void {
    $ids = seedCore();
    $before = DB::table('shipments')->where('tenant_id', $ids['tenant'])->whereNull('closed_at')->count();
    $import = seedShipmentFor($ids, $ids['client'], 'IMP2026001');
    $export = seedShipmentFor($ids, $ids['client'], 'EXP2026001');
    $road = seedShipmentFor($ids, $ids['client'], 'TER2026001');
    DB::table('shipments')->where('id', $export)->update(['direction' => 'export', 'created_at' => now()->subMonth()]);
    // Un dossier terrestre porte un sens, mais il n'est ni import ni export au tableau de bord. Ouvert il y a 8 mois.
    DB::table('shipments')->where('id', $road)->update(['mode' => 'road', 'direction' => 'export', 'created_at' => now()->subMonths(8)]);
    $token = tokenFor($ids['user_admin']);

    $response = $this->withToken($token)->getJson('/api/v1/dashboard')->assertOk()
        ->assertJsonPath('kpis.active_shipments', $before + 3)
        ->assertJsonPath('kpis.import', 1)->assertJsonPath('kpis.export', 1)->assertJsonPath('kpis.road', 1);
    $volumes = collect($response->json('volumes'));
    expect($volumes)->toHaveCount(6)
        ->and($volumes->last()['month'])->toBe(now()->format('Y-m'))
        ->and($volumes->last()['import'])->toBe(1)
        ->and($volumes->sum('export'))->toBe(1)
        ->and($volumes->sum('road'))->toBe(0); // ouvert il y a 8 mois : hors fenêtre
    expect($volumes->first())->toMatchArray(['month' => now()->startOfMonth()->subMonths(5)->format('Y-m'), 'import' => 0, 'export' => 0, 'road' => 0]);

    $twelve = collect($this->withToken($token)->getJson('/api/v1/dashboard?months=12')->assertOk()->json('volumes'));
    expect($twelve)->toHaveCount(12)->and($twelve->sum('road'))->toBe(1)
        ->and($twelve->firstWhere('road', 1)['month'])->toBe(now()->subMonths(8)->format('Y-m'));

    $this->withToken($token)->getJson('/api/v1/dashboard?months=7')->assertUnprocessable();

    // Période libre, du mois au mois : trois mois autour du dossier terrestre, rien d'autre dedans.
    $start = now()->startOfMonth();
    $custom = collect($this->withToken($token)
        ->getJson('/api/v1/dashboard?from='.$start->copy()->subMonths(9)->format('Y-m').'&to='.$start->copy()->subMonths(7)->format('Y-m'))
        ->assertOk()->json('volumes'));
    expect($custom)->toHaveCount(3)->and($custom->sum('road'))->toBe(1)->and($custom->sum('import'))->toBe(0)->and($custom->sum('export'))->toBe(0);
    $this->withToken($token)->getJson('/api/v1/dashboard?from=2026-05&to=2026-01')->assertUnprocessable();
    $this->withToken($token)->getJson('/api/v1/dashboard?from=2020-01&to=2026-01')->assertUnprocessable();
    $this->withToken($token)->getJson('/api/v1/dashboard?from=2026-01')->assertUnprocessable();
    expect($import)->not->toBeEmpty();
});
