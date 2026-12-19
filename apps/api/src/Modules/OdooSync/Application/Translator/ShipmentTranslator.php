<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Translator;

use Illuminate\Support\Facades\DB;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooRequestFailed;
use Silaris\Modules\Shipment\Infrastructure\Persistence\Model\ShipmentModel;

/**
 * Dossier SILARIS → compte analytique Odoo SAHA (étape 29, lot 3 ; champs relevés le 15/12/2026).
 * Seuls les champs que SILARIS connaît sont rendus : un champ vide ici n'efface jamais Odoo.
 */
final class ShipmentTranslator
{
    /** Plan analytique par mode : 5 maritime, 7 aérien, 9 terrestre, 10 divers. entity_config.analytic_plans les remplace. */
    public const PLANS = ['sea_fcl' => 5, 'sea_lcl' => 5, 'air' => 7, 'road' => 9, 'multimodal' => 10];

    /**
     * Étape SILARIS → x_etape ; les autres étapes valent « ouvert ». entity_config.step_map les remplace.
     * « livré » dans Odoo signifie « clos dans SILARIS, à facturer » (D17) : la livraison et l'étape de
     * clôture restent « douane » tant que le dossier n'est pas clos, car des frais peuvent encore tomber.
     */
    private const STEPS = ['customs' => 'douane', 'delivery' => 'douane', 'closure' => 'douane'];

    /** Ordre des étapes Odoo : SILARIS ne fait jamais reculer un dossier (« facture » se pose dans Odoo). */
    public const STAGES = ['ouvert', 'douane', 'livre', 'facture', 'solde'];

    /**
     * @param  array<string, mixed>  $config  odoo_connections.entity_config du tenant
     * @return array{vals: array<string, mixed>, containers: list<array{x_name: string, x_plomb: ?string, size_type: ?string}>}
     */
    public function toOdoo(ShipmentModel $shipment, array $config): array
    {
        $partnerId = tenantTable('parties')->where('id', $shipment->client_id)->value('odoo_id');
        if ($partnerId === null) {
            throw new OdooRequestFailed("Le client du dossier {$shipment->reference} n'est pas relié à sa fiche Odoo.");
        }

        $booking = tenantTable('bookings')->where('shipment_id', $shipment->id)->orderByDesc('created_at')
            ->first(['booking_number', 'carrier_id', 'voyage_id']);
        $mode = $shipment->mode->value;
        $air = $mode === 'air';
        // Le document de transport du transporteur (master) prime sur celui du transitaire (house).
        $document = tenantTable($air ? 'air_waybills' : 'bills_of_lading')->where('shipment_id', $shipment->id)
            ->orderByRaw("type = 'master' DESC")->orderBy('created_at')->value('number');
        $export = $shipment->direction->value === 'export';
        $bookingNumber = $booking->booking_number ?? null;

        $vals = [
            'name' => $shipment->reference,
            'partner_id' => (int) $partnerId,
            'plan_id' => (int) ((array) ($config['analytic_plans'] ?? []) + self::PLANS)[$mode],
            'x_type_dossier' => $export ? 'export' : 'import',
            // Import : le BL ; export : le booking, puis le BL définitif à part.
            'x_ref_transport' => $export ? ($bookingNumber ?? $document) : ($document ?? $bookingNumber),
            'x_bl_definitif' => $export ? $document : null,
            'x_navire' => $booking?->voyage_id === null ? null
                : DB::table('voyages')->join('vessels', 'vessels.id', '=', 'voyages.vessel_id')->where('voyages.id', $booking->voyage_id)->value('vessels.name'),
            'x_compagnie_id' => $this->carrierPartner($air
                ? DB::table('airlines')->whereIn('id', tenantTable('air_waybills')->where('shipment_id', $shipment->id)->select('airline_id'))->value('name')
                : ($booking?->carrier_id === null ? null : DB::table('carriers')->where('id', $booking->carrier_id)->value('name'))),
            'x_date_arrivee' => ($shipment->ata ?? $shipment->eta)?->format('Y-m-d'),
            'x_etape' => $shipment->closed_at !== null ? 'livre'
                : (((array) ($config['step_map'] ?? [])) + self::STEPS)[$shipment->status] ?? 'ouvert',
        ];

        $containers = tenantTable('container_assignments')
            ->join('containers', 'containers.id', '=', 'container_assignments.container_id')
            ->where('container_assignments.shipment_id', $shipment->id)
            ->orderBy('containers.number')
            ->get(['containers.number', 'container_assignments.seal_number', 'containers.size_type'])
            ->map(fn ($c) => ['x_name' => (string) $c->number, 'x_plomb' => $c->seal_number, 'size_type' => $c->size_type])
            ->all();

        return ['vals' => array_filter($vals, fn ($v) => $v !== null && $v !== ''), 'containers' => $containers];
    }

    /** Référence BL telle qu'Odoo la normalise (action 837) : majuscules, sans espace ni ponctuation. */
    public static function normalizeRef(mixed $value): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $value));
    }

    /**
     * La compagnie est un fournisseur Odoo ; SILARIS la connaît par son nom (référentiel des transporteurs).
     * ponytail: rapprochement par nom exact normalisé ; une table de correspondance si les noms divergent.
     */
    private function carrierPartner(?string $name): ?int
    {
        if ($name === null || self::normalizeRef($name) === '') {
            return null;
        }

        $id = tenantTable('parties')->whereNotNull('odoo_id')
            ->where(fn ($q) => $q->where('type', 'supplier')->orWhere('also_supplier', true))
            ->whereRaw("regexp_replace(upper(name), '[^A-Z0-9]', '', 'g') = ?", [self::normalizeRef($name)])
            ->value('odoo_id');

        return $id === null ? null : (int) $id;
    }
}
