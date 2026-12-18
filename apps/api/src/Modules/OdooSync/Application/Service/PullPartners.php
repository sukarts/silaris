<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Service;

use Illuminate\Support\Facades\DB;
use Silaris\Modules\Crm\Application\Service\PartyCodeGenerator;
use Silaris\Modules\Crm\Infrastructure\Persistence\Model\PartyModel;
use Silaris\Modules\OdooSync\Application\Translator\ShipmentTranslator;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClient;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClientFactory;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Throwable;

/**
 * Étape 29, lot 2 — les tiers descendent d'Odoo (D2). Odoo tient le code, le nom, le NCC,
 * l'adresse, le rôle et l'archivage ; SILARIS garde le reste (contacts, portail, catégorie de
 * fournisseur, conditions). Une fiche Odoo « 097 NOM » devient le tiers de code CLI-097 (FOU-097
 * pour un fournisseur pur), nom NOM.
 */
final readonly class PullPartners
{
    /** Étiquettes posées dans Odoo à la création de chaque fiche (lot 0). */
    private const ROLE_TAGS = ['Client', 'Prospect', 'Fournisseur'];

    private const FIELDS = ['name', 'vat', 'active', 'category_id', 'customer_rank', 'supplier_rank', 'street', 'street2', 'city', 'zip', 'country_code', 'write_date'];

    /**
     * Module Odoo `saha_partner` : le code sort du nom pour trois champs (série clients, série
     * fournisseurs, salariés E01…). Lus seulement si l'instance les expose ; sinon le code reste en
     * tête du nom (« 065 MOOBI »), comme dans la production tant qu'elle n'a pas le module.
     */
    private const SAHA_FIELDS = ['saha_code_client', 'saha_code_fournisseur', 'saha_code_salarie'];

    private const CODE_PREFIX = '/^(\d{3})[\s.\-–]+(\S.*)$/u';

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
     * Reprise (lot 4) : toutes les fiches de tête, simulées ou écrites. Rejouable : une fiche déjà
     * reliée est mise à jour. Le rattrapage horaire repart de la dernière fiche lue.
     *
     * @return list<array{odoo_id: int, odoo_name: string, action: string, code: ?string, party_id: ?string, message: ?string}>
     */
    public function reprise(bool $write): array
    {
        $client = $this->factory->forCurrentTenant();
        $tags = $this->tags($client);
        $saha = $this->hasSahaCodes($client);
        $rows = [];
        $codes = [];   // code => fiche Odoo qui le porte dans cette reprise
        $parties = []; // tiers SILARIS déjà attribués dans cette reprise
        $until = null;

        foreach ($this->fetch($client, [], $saha) as $partner) {
            $until = max($until ?? '', (string) $partner['write_date']);
            $row = ['odoo_id' => (int) $partner['id'], 'odoo_name' => trim((string) $partner['name']), 'action' => 'ignored', 'code' => null, 'party_id' => null, 'message' => null];

            try {
                $plan = $this->plan($partner, $tags, $saha);
                if ($plan !== null) {
                    if ($plan['party'] !== null && isset($parties[$plan['party']->id])) {
                        $plan['party'] = null; // deux fiches Odoo pour un même tiers SILARIS : la seconde est créée
                    }
                    $row['code'] = $plan['code'];
                    $taken = $codes[$plan['code']] ?? null;
                    $duplicate = $taken !== null && $taken['id'] !== $row['odoo_id'];
                    $row['message'] = $plan['conflict'] ?? ($duplicate
                        ? "Le code {$plan['code']} est aussi porté par la fiche Odoo n° {$taken['id']} « {$taken['name']} »."
                        : (str_starts_with($plan['code'], 'ODOO-') ? 'Sans code à 3 chiffres : code provisoire.' : null));
                    $row['action'] = match (true) {
                        $plan['conflict'] !== null, $duplicate => 'conflict',
                        $plan['party'] === null => 'create',
                        $plan['party']->odoo_id === $row['odoo_id'] => 'update',
                        default => 'link',
                    };
                    $codes[$plan['code']] ??= ['id' => $row['odoo_id'], 'name' => $row['odoo_name']];
                    if ($plan['party'] !== null) {
                        $parties[$plan['party']->id] = true;
                        $row['party_id'] = (string) $plan['party']->id;
                    }
                    if ($write && $row['action'] !== 'conflict') {
                        $this->write($partner, $plan);
                    }
                }
            } catch (Throwable $e) {
                [$row['action'], $row['message']] = ['failed', $e->getMessage()];
            }
            $rows[] = $row;
        }

        if ($write && $until !== null) {
            $config = $this->config();
            DB::table('odoo_connections')->where('tenant_id', $this->tenant->id())
                ->update(['entity_config' => json_encode(['partners_pulled_until' => $until] + $config)]);
        }

        return $rows;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: mixed}>  $domain
     */
    private function pull(array $domain, ?string &$until = null): int
    {
        $client = $this->factory->forCurrentTenant();
        $tags = $this->tags($client);
        $saha = $this->hasSahaCodes($client);

        $count = 0;
        foreach ($this->fetch($client, $domain, $saha) as $partner) {
            try {
                $count += $this->apply($partner, $tags, $saha) ? 1 : 0;
            } catch (Throwable $e) {
                // Une fiche en échec n'arrête pas les autres ; elle repasse à sa prochaine modification.
                $this->logger->log('party', null, 'pull', 'failed', ['odoo_id' => $partner['id']], $e->getMessage());
            }
            $until = max($until ?? '', (string) $partner['write_date']);
        }

        return $count;
    }

    /** @return array<int, string> */
    private function tags(OdooClient $client): array
    {
        return array_column(
            $client->call('res.partner.category', 'search_read', ['domain' => [['name', 'in', self::ROLE_TAGS]], 'fields' => ['name']]),
            'name',
            'id',
        );
    }

    /** Les trois champs du module `saha_partner` existent-ils sur cette instance ? Décidé une fois par passage. */
    private function hasSahaCodes(OdooClient $client): bool
    {
        $fields = (array) $client->call('res.partner', 'fields_get', ['allfields' => self::SAHA_FIELDS, 'attributes' => ['type']]);

        return array_diff(self::SAHA_FIELDS, array_keys($fields)) === [];
    }

    /**
     * Fiches de tête seulement (les contacts rattachés restent dans Odoo), archivées comprises.
     *
     * @param  list<array{0: string, 1: string, 2: mixed}>  $domain
     * @return list<array<string, mixed>>
     */
    private function fetch(OdooClient $client, array $domain, bool $saha): array
    {
        return $client->call('res.partner', 'search_read', [
            'domain' => [['parent_id', '=', false], ['active', 'in', [true, false]], ...$domain],
            'fields' => [...self::FIELDS, ...($saha ? self::SAHA_FIELDS : [])],
            'order' => 'write_date asc',
        ]);
    }

    /**
     * @param  array<string, mixed>  $partner
     * @param  array<int, string>  $tags
     */
    private function apply(array $partner, array $tags, bool $saha): bool
    {
        $plan = $this->plan($partner, $tags, $saha);
        if ($plan === null) {
            return false;
        }
        if ($plan['conflict'] !== null) {
            $this->logger->log('party', $plan['party']?->id, 'pull', 'conflict', ['odoo_id' => $partner['id']], $plan['conflict']);

            return false;
        }
        $this->write($partner, $plan);

        return true;
    }

    /**
     * Ce que devient la fiche Odoo dans SILARIS ; null si ce n'est pas un tiers commercial.
     *
     * @param  array<string, mixed>  $partner
     * @param  array<int, string>  $tags
     * @return array{type: string, supplier: bool, code: string, name: string, party: ?PartyModel, conflict: ?string}|null
     */
    private function plan(array $partner, array $tags, bool $saha): ?array
    {
        $sahaCode = fn (string $field): ?string => $saha ? (trim((string) ($partner[$field] ?: '')) ?: null) : null;
        if ($sahaCode('saha_code_salarie') !== null && $sahaCode('saha_code_client') === null) {
            return null; // salarié : ses avances lui donnent un rang client dans Odoo, pas un tiers commercial
        }

        $roles = array_values(array_intersect_key($tags, array_flip((array) $partner['category_id'])));
        // Sans étiquette (fiches antérieures au lot 0), les rangs Odoo disent le rôle.
        $isClient = in_array('Client', $roles, true) || ($roles === [] && $partner['customer_rank'] > 0);
        $isSupplier = in_array('Fournisseur', $roles, true) || ($roles === [] && $partner['supplier_rank'] > 0);
        $isProspect = in_array('Prospect', $roles, true);
        if (! $isClient && ! $isSupplier && ! $isProspect) {
            return null; // salarié, société elle-même, contact isolé : pas un tiers commercial
        }

        $type = $isClient ? 'client' : ($isProspect ? 'prospect' : 'supplier');
        $fullName = trim((string) $partner['name']);
        [$prefix, $name] = preg_match(self::CODE_PREFIX, $fullName, $m) === 1 ? [$m[1], trim($m[2])] : [null, $fullName];
        // Numéro dans la série du rôle : champ saha_partner, sinon tête du nom (production sans le
        // module, fiches archivées que le module ne renomme pas). Les séries clients et fournisseurs
        // se recoupent dans Odoo (client 016 ≠ fournisseur 016) : SILARIS les sépare par son préfixe
        // (CLI-016, FOU-016) ; Odoo peut aussi porter ce préfixe lui-même, il est alors pris tel quel.
        // Sans numéro (prospect, fiche hors nomenclature) : code provisoire, repris dès que la fiche
        // Odoo porte ses trois chiffres.
        $digits = ($type === 'client' ? $sahaCode('saha_code_client') : null)
            ?? ($type === 'supplier' ? $sahaCode('saha_code_fournisseur') : null)
            ?? $prefix;
        $code = match (true) {
            $digits === null => 'ODOO-'.$partner['id'],
            preg_match('/^(CLI|PRO|FOU)-/', $digits) === 1 => $digits,
            default => PartyCodeGenerator::PREFIXES[$type].'-'.$digits,
        };

        // Fiche déjà reliée, sinon tiers SILARIS non relié de même code, puis de même nom (tiers
        // saisis dans SILARIS avant la liaison, sous un code CLI-… ou fournisseur).
        $party = PartyModel::withTrashed()->where('odoo_id', $partner['id'])->first()
            ?? PartyModel::withTrashed()->where('code', $code)->whereNull('odoo_id')->first()
            ?? (ShipmentTranslator::normalizeRef($name) === '' ? null : PartyModel::withTrashed()->whereNull('odoo_id')->orderBy('created_at')
                ->whereRaw("regexp_replace(upper(name), '[^A-Z0-9]', '', 'g') = ?", [ShipmentTranslator::normalizeRef($name)])->first());

        $conflict = PartyModel::withTrashed()->where('code', $code)->when($party, fn ($q) => $q->whereKeyNot($party->id))->exists()
            ? "Le code {$code} est déjà porté par une autre fiche : « {$fullName} » n'est pas reprise."
            : null;

        return ['type' => $type, 'supplier' => $isSupplier, 'code' => $code, 'name' => $name, 'party' => $party, 'conflict' => $conflict];
    }

    /**
     * @param  array<string, mixed>  $partner
     * @param  array{type: string, supplier: bool, code: string, name: string, party: ?PartyModel, conflict: ?string}  $plan
     */
    private function write(array $partner, array $plan): void
    {
        ['type' => $type, 'supplier' => $isSupplier, 'code' => $code, 'name' => $name] = $plan;
        $party = $plan['party'] ?? new PartyModel;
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
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $raw = DB::table('odoo_connections')->where('tenant_id', $this->tenant->id())->value('entity_config');

        return is_string($raw) ? (array) json_decode($raw, true) : [];
    }
}
