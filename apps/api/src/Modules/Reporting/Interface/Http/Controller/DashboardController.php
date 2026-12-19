<?php

declare(strict_types=1);

namespace Silaris\Modules\Reporting\Interface\Http\Controller;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Silaris\Modules\Shared\Infrastructure\Auth\CurrentUser;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;

/**
 * Tableau de bord — agrégat unique pour limiter les allers-retours.
 * S'appuie sur les vues métier (v_shipments_list, v_demurrage_alerts, v_active_delays).
 */
class DashboardController
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly CurrentUser $currentUser,
    ) {}

    /**
     * GET /v1/dashboard?months=6 — volumes sur 3, 6, 12 ou 24 mois glissants (6 par défaut),
     * ou sur une période libre du mois au mois : ?from=2026-01&to=2026-06 (36 mois au plus).
     */
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'months' => ['sometimes', 'integer', 'in:3,6,12,24'],
            'from' => ['required_with:to', 'date_format:Y-m'],
            'to' => ['required_with:from', 'date_format:Y-m', 'after_or_equal:from'],
        ]);
        if (isset($data['from'], $data['to'])) {
            // Le jour est fixé au 1er : « 2026-02 » lu au 31 du mois glisserait en mars.
            $from = Carbon::createFromFormat('Y-m-d', $data['from'].'-01')->startOfMonth();
            $months = (int) $from->diffInMonths(Carbon::createFromFormat('Y-m-d', $data['to'].'-01')->startOfMonth()) + 1;
            if ($months > 36) {
                throw ValidationException::withMessages(['to' => 'La période ne peut pas dépasser 36 mois.']);
            }
        } else {
            $months = (int) ($data['months'] ?? 6);
            $from = now()->startOfMonth()->subMonths($months - 1);
        }
        $tenantId = $this->tenant->id();

        $shipments = DB::table('v_shipments_list')
            ->where('tenant_id', $tenantId)
            ->whereNull('closed_at');

        // Scope agences identique à la liste des dossiers.
        if (($branchIds = $this->currentUser->branchScope()) !== null) {
            $shipments->whereIn('branch_code', DB::table('branches')->whereIn('id', $branchIds)->pluck('code'));
        }

        $open = $shipments->get();

        // ——— KPIs ———
        $kpis = [
            'active_shipments' => $open->count(),
            // Le terrestre (mode route, référence TER) se compte à part, quel que soit son sens.
            'import' => $open->where('mode', '!=', 'road')->where('direction', 'import')->count(),
            'export' => $open->where('mode', '!=', 'road')->where('direction', 'export')->count(),
            'road' => $open->where('mode', 'road')->count(),
            'containers_active' => (int) $open->sum('active_containers'),
            'delays' => $open->where('is_delayed', true)->count(),
            'missing_documents' => (int) $open->sum('missing_documents'),
        ];

        // ——— Volumes (dossiers créés par mois) : import, export, terrestre ; mois vides à zéro ———
        $counts = DB::table('shipments')
            ->where('tenant_id', $tenantId)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $from->copy()->addMonths($months))
            ->selectRaw("to_char(date_trunc('month', created_at), 'YYYY-MM') AS month, CASE WHEN mode = 'road' THEN 'road' ELSE direction END AS kind, count(*) AS cnt")
            ->groupByRaw('1, 2')
            ->get()
            ->groupBy('month');
        $volumes = [];
        for ($i = 0; $i < $months; $i++) {
            $month = $from->copy()->addMonths($i)->format('Y-m');
            $rows = $counts->get($month, collect());
            $volumes[] = [
                'month' => $month,
                'import' => (int) ($rows->firstWhere('kind', 'import')->cnt ?? 0),
                'export' => (int) ($rows->firstWhere('kind', 'export')->cnt ?? 0),
                'road' => (int) ($rows->firstWhere('kind', 'road')->cnt ?? 0),
            ];
        }

        // ——— Alertes ———
        $alerts = [];

        foreach (DB::table('v_demurrage_alerts')->where('tenant_id', $tenantId)->where('days_remaining', '<=', 3)->orderBy('days_remaining')->limit(5)->get() as $row) {
            $reference = DB::table('shipments')->where('id', $row->shipment_id)->value('reference');
            $label = ($row->kind ?? 'demurrage') === 'detention' ? 'Détention' : 'Surestaries';
            $alerts[] = [
                'severity' => $row->days_remaining < 0 ? 'critical' : 'warning',
                'title' => $row->days_remaining < 0
                    ? "{$label} dépassée ({$row->container_number})"
                    : "{$label} — franchise expire dans {$row->days_remaining} j ({$row->container_number})",
                'context' => $reference,
                'shipment_id' => $row->shipment_id,
            ];
        }

        $cutoffs = DB::table('bookings')
            ->join('shipments', 'shipments.id', '=', 'bookings.shipment_id')
            ->where('bookings.tenant_id', $tenantId)
            ->whereIn('bookings.status', ['requested', 'confirmed'])
            ->where(function ($query): void {
                $window = [now(), now()->addHours(48)];
                $query->whereBetween('vgm_cutoff', $window)
                    ->orWhereBetween('doc_cutoff', $window)
                    ->orWhereBetween('port_cutoff', $window);
            })
            ->limit(5)
            ->get(['bookings.id', 'bookings.booking_number', 'bookings.vgm_cutoff', 'bookings.doc_cutoff', 'bookings.port_cutoff', 'shipments.reference', 'shipments.id AS shipment_id']);
        foreach ($cutoffs as $row) {
            $next = collect([['VGM', $row->vgm_cutoff], ['documentaire', $row->doc_cutoff], ['portuaire', $row->port_cutoff]])
                ->filter(fn ($c) => $c[1] !== null && $c[1] >= now()->toDateTimeString())
                ->sortBy(fn ($c) => $c[1])
                ->first();
            if ($next !== null) {
                $alerts[] = [
                    'severity' => 'warning',
                    'title' => "Cut-off {$next[0]} imminent — booking {$row->booking_number}",
                    'context' => $row->reference,
                    'shipment_id' => $row->shipment_id,
                ];
            }
        }

        foreach (DB::table('v_active_delays')->where('tenant_id', $tenantId)->orderByDesc('delay_days')->limit(5)->get() as $row) {
            $alerts[] = [
                'severity' => $row->delay_days >= 5 ? 'critical' : 'warning',
                'title' => "Retard +{$row->delay_days} j — nouvelle ETA ".substr((string) $row->eta, 0, 10),
                'context' => $row->reference,
                'shipment_id' => $row->id,
            ];
        }

        // ——— Dossiers récents (uuid v7 = tri temporel) ———
        $recent = $open->sortByDesc('id')->take(6)->values();

        return response()->json([
            'kpis' => $kpis,
            'volumes' => $volumes,
            'alerts' => array_slice($alerts, 0, 8),
            'recent_shipments' => $recent,
            'generated_at' => now()->toIso8601String(),
        ]);
    }
}
