<?php

declare(strict_types=1);

namespace Silaris\Modules\Pricing\Interface\Http\Controller;

use Barryvdh\DomPDF\Facade\Pdf;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Silaris\Modules\OdooSync\Application\Service\ClientCredit;
use Silaris\Modules\Pricing\Domain\Exception\QuoteAmendmentRefused;
use Silaris\Modules\Pricing\Domain\Exception\QuoteNotApproved;
use Silaris\Modules\Pricing\Domain\Service\CargoSpec;
use Silaris\Modules\Pricing\Domain\Service\QuoteCalculator;
use Silaris\Modules\Pricing\Infrastructure\Persistence\Model\QuoteModel;
use Silaris\Modules\Shared\Application\Bus\CommandBus;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Silaris\Modules\Shipment\Application\Command\CreateShipment\CreateShipmentCommand;
use Silaris\Modules\Shipment\Domain\Exception\ShipmentAlreadyClosed;
use Silaris\Modules\Tenancy\Application\Service\BrandingResolver;
use Silaris\Modules\Tenancy\Infrastructure\Persistence\Model\CompanyModel;
use Symfony\Component\HttpFoundation\Response;

class QuoteController
{
    public function __construct(
        private readonly QuoteCalculator $calculator,
        private readonly CommandBus $commands,
        private readonly TenantContext $tenant,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'sent', 'accepted', 'rejected', 'expired'])],
            'party_id' => ['sometimes', 'uuid'],
        ]);

        return response()->json(
            QuoteModel::with(['party:id,name,code', 'parent:id,number'])
                ->when($validated['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
                ->when($validated['party_id'] ?? null, fn ($q, $p) => $q->where('party_id', $p))
                ->orderByDesc('created_at')
                ->cursorPaginate(25),
        );
    }

    public function show(string $quoteId): JsonResponse
    {
        $quote = QuoteModel::with(['lines', 'party:id,name,code', 'parent:id,number', 'shipment:id,reference'])->findOrFail($quoteId);
        // Dossier ouvert sur cette cotation (D16 : c'est lui qu'un avenant complète).
        $quote->setAttribute('dossier_id', $quote->shipment_id ?? DB::table('shipments')->where('quote_id', $quote->id)->value('id'));

        return response()->json($quote);
    }

    /** POST /v1/quotes/calculate — simulation sans persistance (moteur de cotation). */
    public function calculate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['sea_fcl', 'sea_lcl', 'air', 'road'])],
            'origin_locode' => ['required', 'size:5'],
            'destination_locode' => ['required', 'size:5'],
            'party_id' => ['nullable', 'uuid', tenantExists('parties')],
            'containers' => ['sometimes', 'array'],
            'gross_weight_kg' => ['sometimes', 'numeric', 'min:0'],
            'volume_m3' => ['sometimes', 'numeric', 'min:0'],
            'declared_value' => ['sometimes', 'numeric', 'min:0'],
        ]);

        $lines = $this->calculator->calculate(
            mode: $data['mode'],
            originLocode: strtoupper($data['origin_locode']),
            destinationLocode: strtoupper($data['destination_locode']),
            cargo: new CargoSpec(
                containers: $data['containers'] ?? [],
                grossWeightKg: (float) ($data['gross_weight_kg'] ?? 0),
                volumeM3: (float) ($data['volume_m3'] ?? 0),
                declaredValue: (float) ($data['declared_value'] ?? 0),
            ),
            date: new DateTimeImmutable,
            partyId: $data['party_id'] ?? null,
        );

        return response()->json(['lines' => $lines]);
    }

    public function store(Request $request): JsonResponse
    {
        // Avenant (D16) : l'en-tête vient de la cotation d'origine, seules les lignes se saisissent.
        $amendment = $request->filled('parent_quote_id');
        $header = $amendment ? 'sometimes' : 'required';
        $data = $request->validate([
            'parent_quote_id' => ['sometimes', 'nullable', 'uuid', tenantExists('quotes')],
            'company_id' => [$header, 'uuid', tenantExists('companies')],
            'party_id' => [$header, 'uuid', tenantExists('parties')],
            'owner_id' => [$header, 'uuid', tenantExists('users')],
            'mode' => [$header, Rule::in(['sea_fcl', 'sea_lcl', 'air', 'road', 'multimodal'])],
            'direction' => [$header, Rule::in(['import', 'export', 'transit'])],
            'origin_locode' => [$header, 'size:5'],
            'destination_locode' => [$header, 'size:5'],
            'incoterm_code' => [$header, 'size:3', 'exists:incoterms,code'],
            'currency_code' => [$header, 'size:3', 'exists:currencies,code'],
            'cargo_summary' => ['sometimes', 'array'],
            'valid_until' => [$header, 'date'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.service_code' => ['required', 'string', 'max:32'],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'lines.*.unit' => ['required', Rule::in(['container', 'kg', 'm3', 'wm', 'flat', 'percent', 'unit'])],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.currency_code' => ['required', 'size:3', 'exists:currencies,code'],
            'lines.*.buy_price' => ['nullable', 'numeric', 'min:0'],
            'lines.*.category' => ['sometimes', Rule::in(['customs', 'other'])],
            // Position tarifaire et valeur CAF : conservées pour que les droits
            // restent recalculables à l'identique.
            'hs_code' => ['sometimes', 'nullable', 'string', 'max:12'],
            'customs_value' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        if ($amendment) {
            $data = [...$this->amendmentHeader((string) $data['parent_quote_id']), ...$data];
        }

        $quote = DB::transaction(function () use ($data) {
            $sequence = DB::selectOne('SELECT next_sequence(?, ?) AS value', [$this->tenant->id(), 'quote:'.date('Y')])->value;

            $lines = $data['lines'];
            unset($data['lines']);

            $quote = QuoteModel::create([
                ...$data,
                'number' => sprintf('Q-%d-%04d', date('Y'), $sequence),
                'total_amount' => collect($lines)->sum(fn ($l) => round($l['quantity'] * $l['unit_price'], 2)),
                'total_buy_amount' => collect($lines)->whereNotNull('buy_price')->sum(fn ($l) => round($l['quantity'] * $l['buy_price'], 2)),
            ]);
            foreach ($lines as $i => $line) {
                $quote->lines()->create([...$line, 'position' => $i + 1]);
            }

            return $quote;
        });

        return response()->json($quote->fresh(['lines', 'parent:id,number']), 201);
    }

    /**
     * En-tête d'un avenant : celui de la cotation acceptée d'origine, rattaché à son dossier.
     *
     * @return array<string, mixed>
     */
    private function amendmentHeader(string $parentQuoteId): array
    {
        $parent = QuoteModel::findOrFail($parentQuoteId);
        if ($parent->status !== 'accepted') {
            throw QuoteAmendmentRefused::parentNotAccepted((string) $parent->number);
        }
        $shipment = DB::table('shipments')->where('quote_id', $parent->id)->first(['id', 'reference', 'closed_at']);
        if ($shipment === null) {
            throw QuoteAmendmentRefused::parentWithoutShipment((string) $parent->number);
        }
        // Dossier clos : opérations finies, plus de frais imprévu possible (D17).
        if ($shipment->closed_at !== null) {
            throw ShipmentAlreadyClosed::for((string) $shipment->reference);
        }

        return [
            'parent_quote_id' => $parent->id,
            'shipment_id' => (string) $shipment->id,
            'company_id' => $parent->company_id,
            'party_id' => $parent->party_id,
            'owner_id' => Auth::id() ?? $parent->owner_id,
            'mode' => $parent->mode,
            'direction' => $parent->direction,
            'origin_locode' => $parent->origin_locode,
            'destination_locode' => $parent->destination_locode,
            'incoterm_code' => $parent->incoterm_code,
            'currency_code' => $parent->currency_code,
            'cargo_summary' => $parent->cargo_summary ?? [],
            'valid_until' => now()->addDays(30)->toDateString(),
        ];
    }

    /**
     * PATCH /v1/quotes/{id} — reprise d'un brouillon.
     *
     * Réservée au brouillon : une cotation transmise ou acceptée est figée, sa
     * reprise passe par une nouvelle version. Toute modification remet la
     * validation à zéro — sans quoi on pourrait relever le prix après l'aval du
     * responsable et transmettre au client un montant que personne n'a validé.
     */
    public function update(Request $request, string $quoteId): JsonResponse
    {
        $quote = QuoteModel::where('status', 'draft')->findOrFail($quoteId);

        $data = $request->validate([
            'incoterm_code' => ['sometimes', 'size:3', 'exists:incoterms,code'],
            'valid_until' => ['sometimes', 'date'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.service_code' => ['required', 'string', 'max:32'],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'lines.*.unit' => ['required', Rule::in(['container', 'kg', 'm3', 'wm', 'flat', 'percent', 'unit'])],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.currency_code' => ['required', 'size:3', 'exists:currencies,code'],
            'lines.*.buy_price' => ['nullable', 'numeric', 'min:0'],
            'lines.*.category' => ['sometimes', Rule::in(['customs', 'other'])],
        ]);

        DB::transaction(function () use ($quote, $data): void {
            $lines = $data['lines'];
            unset($data['lines']);

            $quote->update([
                ...$data,
                'total_amount' => collect($lines)->sum(fn ($l) => round($l['quantity'] * $l['unit_price'], 2)),
                'total_buy_amount' => collect($lines)->whereNotNull('buy_price')->sum(fn ($l) => round($l['quantity'] * $l['buy_price'], 2)),
                // La reprise invalide l'aval précédent : le prix a changé.
                'approved_by' => null,
                'approved_at' => null,
            ]);

            $quote->lines()->delete();
            foreach ($lines as $i => $line) {
                $quote->lines()->create([...$line, 'position' => $i + 1]);
            }
        });

        return response()->json($quote->fresh(['lines']));
    }

    /** POST /v1/quotes/{id}/send */
    public function send(string $quoteId): JsonResponse
    {
        $quote = QuoteModel::where('status', 'draft')->findOrFail($quoteId);

        // Une cotation partie ne se reprend pas : elle ne quitte la maison
        // qu'une fois validée en interne.
        if ($quote->approved_at === null) {
            throw QuoteNotApproved::make($quote->number);
        }

        $quote->update(['status' => 'sent', 'sent_at' => now()]);
        // Notification email au client : module Notifications (listener sur quote.sent).

        return response()->json($quote->fresh());
    }

    /**
     * POST /v1/quotes/{id}/approve — validation interne du prix proposé.
     * Réservée au directeur, à l'administration et au responsable commercial.
     */
    public function approve(string $quoteId): JsonResponse
    {
        $quote = QuoteModel::where('status', 'draft')->findOrFail($quoteId);

        if ($quote->approved_at !== null) {
            return response()->json(['message' => "La cotation {$quote->number} est déjà validée."], 422);
        }

        $quote->update(['approved_by' => Auth::id(), 'approved_at' => now()]);

        return response()->json($quote->fresh());
    }

    /** POST /v1/quotes/{id}/accept — conversion optionnelle en dossier. */
    public function accept(Request $request, string $quoteId): JsonResponse
    {
        $quote = QuoteModel::where('status', 'sent')->findOrFail($quoteId);
        $data = $request->validate([
            'create_shipment' => ['sometimes', 'boolean'],
            'branch_id' => ['required_if:create_shipment,true', 'uuid', tenantExists('branches')],
            'agent_id' => ['required_if:create_shipment,true', 'uuid', tenantExists('users')],
        ]);

        // Un avenant (D16) complète le dossier de sa cotation d'origine, il n'en ouvre pas.
        if (($data['create_shipment'] ?? false) && $quote->parent_quote_id !== null) {
            throw QuoteAmendmentRefused::noShipmentFromAmendment();
        }
        // D13 : un client bloqué par Odoo n'ouvre pas de dossier ; la cotation reste envoyée.
        if ($data['create_shipment'] ?? false) {
            app(ClientCredit::class)->assertOpenable($quote->party_id, ClientCredit::quoteAmount($quote->id));
        }

        $quote->update(['status' => 'accepted', 'accepted_at' => now()]);

        $shipmentId = null;
        if ($data['create_shipment'] ?? false) {
            $shipmentId = $this->commands->dispatch(new CreateShipmentCommand(
                clientId: $quote->party_id,
                branchId: $data['branch_id'],
                companyId: $quote->company_id,
                agentId: $data['agent_id'],
                direction: $quote->direction,
                mode: $quote->mode,
                incotermCode: $quote->incoterm_code,
                originLocode: $quote->origin_locode,
                destinationLocode: $quote->destination_locode,
                quoteId: $quote->id,
            ));
        }

        return response()->json(['quote' => $quote->fresh(), 'shipment_id' => $shipmentId]);
    }

    /** POST /v1/quotes/{id}/reject */
    public function reject(Request $request, string $quoteId): JsonResponse
    {
        $quote = QuoteModel::where('status', 'sent')->findOrFail($quoteId);
        $quote->update([
            'status' => 'rejected',
            'rejected_at' => now(),
            'rejection_reason' => $request->validate(['reason' => ['nullable', 'string', 'max:255']])['reason'] ?? null,
        ]);

        return response()->json($quote->fresh());
    }

    /** GET /v1/quotes/{id}/pdf — cotation imprimable. */
    public function pdf(string $quoteId): Response
    {
        $quote = QuoteModel::with(['lines', 'party'])->findOrFail($quoteId);
        $company = CompanyModel::findOrFail($quote->company_id);

        return Pdf::loadView('pdf.quote', ['quote' => $quote, 'company' => $company, 'logo' => app(BrandingResolver::class)->logoDataUri($company)])
            ->download('cotation-'.$quote->number.'.pdf');
    }
}
