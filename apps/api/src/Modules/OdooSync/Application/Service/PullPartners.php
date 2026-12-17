<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Service;

use Illuminate\Support\Facades\DB;
use Silaris\Modules\Crm\Infrastructure\Persistence\Model\PartyModel;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClientFactory;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Throwable;

/**
 * Étape 29, lot 2 — les tiers descendent d'Odoo (D2). Odoo tient le code, le nom, le NCC,
 * l'adresse, le rôle et l'archivage ; SILARIS garde le reste (contacts, portail, catégorie de
 * fournisseur, conditions). Une fiche Odoo « 097 NOM » devient le tiers de code 097, nom NOM.
 */
final readonly class PullPartners
{
    /** Étiquettes posées dans Odoo à la création de chaque fiche (lot 0). */
    private const ROLE_TAGS = ['Client', 'Prospect', 'Fournisseur'];

    private const FIELDS = ['name', 'vat', 'active', 'category_id', 'customer_rank', 'supplier_rank', 'street', 'street2', 'city', 'zip', 'country_code', 'write_date'];

    public function __construct(
        private OdooClientFactory $factory,
        private TenantContext $tenant,
        private SyncLogger $logger,
    ) {}

    /**
     * Fiches signalées par le webhook : son contenu n'est jamais cru, la fiche est relue.
     *
     * @param  list<int>  $odooIds
     */
    public function ids(array $odooIds): int
    {
        return $this->pull([['id', 'in', $odooIds]]);
    }

    /** Rattrapage horaire : fiches modifiées depuis le dernier passage (toutes au premier). */
    public function changed(): int
    {
        $config = $this->config();
        $since = $config['partners_pulled_until'] ?? null;

        $until = $since;
        $count = $this->pull($since !== null ? [['write_date', '>=', $since]] : [], $until);

        if ($until !== $since) {
            DB::table('odoo_connections')->where('tenant_id', $this->tenant->id())
                ->update(['entity_config' => json_encode(['partners_pulled_until' => $until] + $config)]);
        }

        return $count;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: mixed}>  $domain
     */
    private function pull(array $domain, ?string &$until = null): int
    {
        $client = $this->factory->forCurrentTenant();

        /** @var array<int, string> $tags */
        $tags = array_column(
            $client->call('res.partner.category', 'search_read', ['domain' => [['name', 'in', self::ROLE_TAGS]], 'fields' => ['name']]),
            'name',
            'id',
        );

        // Fiches de tête seulement (les contacts rattachés restent dans Odoo), archivées comprises.
        $partners = $client->call('res.partner', 'search_read', [
            'domain' => [['parent_id', '=', false], ['active', 'in', [true, false]], ...$domain],
            'fields' => self::FIELDS,
            'order' => 'write_date asc',
        ]);

        $count = 0;
        foreach ($partners as $partner) {
            try {
                $count += $this->apply($partner, $tags) ? 1 : 0;
            } catch (Throwable $e) {
                // Une fiche en échec n'arrête pas les autres ; elle repasse à sa prochaine modification.
                $this->logger->log('party', null, 'pull', 'failed', ['odoo_id' => $partner['id']], $e->getMessage());
            }
            $until = max($until ?? '', (string) $partner['write_date']);
        }

        return $count;
    }

    /**
     * @param  array<string, mixed>  $partner
     * @param  array<int, string>  $tags
     */
    private function apply(array $partner, array $tags): bool
    {
        $roles = array_values(array_intersect_key($tags, array_flip((array) $partner['category_id'])));
        // Sans étiquette (fiches antérieures au lot 0), les rangs Odoo disent le rôle.
        $isClient = in_array('Client', $roles, true) || ($roles === [] && $partner['customer_rank'] > 0);
        $isSupplier = in_array('Fournisseur', $roles, true) || ($roles === [] && $partner['supplier_rank'] > 0);
        $isProspect = in_array('Prospect', $roles, true);
        if (! $isClient && ! $isSupplier && ! $isProspect) {
            return false; // salarié, société elle-même, contact isolé : pas un tiers commercial
        }

        $type = $isClient ? 'client' : ($isProspect ? 'prospect' : 'supplier');
        $fullName = trim((string) $partner['name']);
        // Sans code en tête (prospect, fiche hors nomenclature) : code provisoire, repris dès que
        // le nom Odoo porte ses trois chiffres.
        [$code, $name] = preg_match('/^(\d{3})[\s.\-–]+(\S.*)$/u', $fullName, $m) === 1
            ? [$m[1], trim($m[2])]
            : ['ODOO-'.$partner['id'], $fullName];

        $party = PartyModel::withTrashed()->where('odoo_id', $partner['id'])->first()
            ?? PartyModel::withTrashed()->where('code', $code)->whereNull('odoo_id')->first();

        if (PartyModel::withTrashed()->where('code', $code)->when($party, fn ($q) => $q->whereKeyNot($party->id))->exists()) {
            $this->logger->log('party', $party?->id, 'pull', 'conflict', ['odoo_id' => $partner['id']],
                "Le code {$code} est déjà porté par une autre fiche : « {$fullName} » n'est pas reprise.");

            return false;
        }

        $party ??= new PartyModel;
        $becomesClient = $party->exists && $party->type === 'prospect' && $type === 'client';

        DB::transaction(function () use ($party, $partner, $type, $isSupplier, $code, $name, $becomesClient): void {
            if ($party->trashed()) {
                $party->restore();
            }
            $party->fill([
                'odoo_id' => $partner['id'],
                'type' => $type,
                'also_supplier' => $isSupplier && $type !== 'supplier',
                'code' => $code,
                'name' => $name,
                'ncc' => $partner['vat'] ?: null,
                'archived_at' => $partner['active'] ? null : ($party->archived_at ?? now()),
            ]);
            if ($becomesClient) {
                $party->converted_from_prospect_at = now()->toImmutable();
            }
            $party->save();

            // Adresse Odoo reprise si elle est complète ; les fiches SAHA en sont presque toutes dépourvues.
            $country = strtoupper((string) ($partner['country_code'] ?: ''));
            if ($partner['street'] && $partner['city'] && DB::table('countries')->where('code2', $country)->exists()) {
                $party->addresses()->updateOrCreate(['label' => 'main'], [
                    'line1' => $partner['street'],
                    'line2' => $partner['street2'] ?: null,
                    'city' => $partner['city'],
                    'postal_code' => $partner['zip'] ?: null,
                    'country_code' => $country,
                    'is_default' => true,
                ]);
            }
        });

        return true;
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $raw = DB::table('odoo_connections')->where('tenant_id', $this->tenant->id())->value('entity_config');

        return is_string($raw) ? (array) json_decode($raw, true) : [];
    }
}
