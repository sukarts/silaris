<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Interface\Http\Controller;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Silaris\Modules\OdooSync\Application\Job\PurgeTenant;
use Silaris\Modules\OdooSync\Application\Job\RunOdooReprise;
use Silaris\Modules\OdooSync\Application\Service\PartnersFromOdoo;
use Silaris\Modules\OdooSync\Application\Service\PurchasesToOdoo;
use Silaris\Modules\OdooSync\Application\Service\ShipmentsToOdoo;
use Silaris\Modules\OdooSync\Infrastructure\Transport\OdooClient;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;

class OdooController
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** GET /v1/odoo/status — santé, backlog, derniers échanges. */
    public function status(): JsonResponse
    {
        $connection = DB::table('odoo_connections')->where('tenant_id', $this->tenant->id())->first(
            ['base_url', 'database', 'username', 'odoo_version', 'is_active', 'health_status', 'last_healthcheck_at'],
        );

        return response()->json([
            'connection' => $connection,
            'partners_from_odoo' => PartnersFromOdoo::enabled($this->tenant->id()),
            'shipments_to_odoo' => ShipmentsToOdoo::enabled($this->tenant->id()),
            'purchases_to_odoo' => PurchasesToOdoo::enabled($this->tenant->id()),
            'webhook_configured' => DB::table('odoo_connections')->where('tenant_id', $this->tenant->id())->whereNotNull('webhook_token_hash')->exists(),
            'health' => DB::table('v_odoo_sync_health')->where('tenant_id', $this->tenant->id())->get(),
            'dead_letters' => DB::table('odoo_sync_logs')
                ->where('tenant_id', $this->tenant->id())
                ->where('status', 'dead_letter')
                ->orderByDesc('created_at')->limit(10)
                ->get(['id', 'entity_type', 'entity_id', 'error', 'created_at']),
            'recent' => DB::table('odoo_sync_logs')
                ->where('tenant_id', $this->tenant->id())
                ->orderByDesc('created_at')->limit(20)
                ->get(['entity_type', 'entity_id', 'direction', 'status', 'attempts', 'duration_ms', 'created_at']),
        ]);
    }

    /** PUT /v1/odoo/config — configuration de la connexion (credentials chiffrés). */
    public function configure(Request $request): JsonResponse
    {
        $extraHosts = array_map(fn (string $host): string => '|'.preg_quote(strtolower($host), '#'), config('accounting.odoo_extra_hosts'));
        $data = $request->validate([
            // Le serveur appelle cette adresse : l'offre Odoo (en ligne, Odoo.sh) ou un domaine client admis, jamais une adresse interne.
            'base_url' => ['required', 'regex:#^https://(([a-z0-9-]+\.)+odoo\.com'.implode('', $extraHosts).')/?$#'],
            'database' => ['required', 'string', 'max:128'],
            'username' => ['required', 'string', 'max:128'],
            'api_key' => ['required', 'string', 'max:256'],
            // L'API JSON-2 n'existe qu'à partir d'Odoo 19.
            'odoo_version' => ['sometimes', 'integer', 'min:19'],
        ], ['base_url.regex' => "L'adresse doit être celle d'une base Odoo en ligne (https://nom.odoo.com) ou un domaine admis par SILARIS."]);

        // Test de connexion avant enregistrement.
        $client = new OdooClient(rtrim($data['base_url'], '/'), $data['database'], $data['api_key']);
        $healthy = $client->healthcheck();

        DB::table('odoo_connections')->updateOrInsert(
            ['tenant_id' => $this->tenant->id()],
            [
                'id' => DB::table('odoo_connections')->where('tenant_id', $this->tenant->id())->value('id') ?? (string) Str::uuid7(),
                'base_url' => rtrim($data['base_url'], '/'),
                'database' => $data['database'],
                'username' => $data['username'],
                'api_key' => Crypt::encryptString($data['api_key']),
                'odoo_version' => (string) ($data['odoo_version'] ?? 19),
                'is_active' => $healthy,
                'health_status' => $healthy ? 'healthy' : 'down',
                'last_healthcheck_at' => now(),
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );

        return response()->json(['configured' => true, 'healthy' => $healthy], $healthy ? 200 : 202);
    }

    /**
     * PUT /v1/odoo/partners — tiers tenus dans Odoo (D2). Activé après la reprise des tiers :
     * SILARIS ferme alors leur création et ne laisse plus modifier ce qu'Odoo porte.
     */
    public function partners(Request $request): JsonResponse
    {
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $this->mergeConfig(['partners_from_odoo' => (bool) $enabled]);

        return response()->json(['partners_from_odoo' => (bool) $enabled]);
    }

    /** PUT /v1/odoo/shipments — D1 : les dossiers partent dans Odoo ; seuls ceux ouverts ensuite y sont créés. */
    public function shipments(Request $request): JsonResponse
    {
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $this->mergeConfig(['shipments_to_odoo' => $enabled], $enabled ? ['shipments_to_odoo_since' => now()->toIso8601String()] : []);

        return response()->json(['shipments_to_odoo' => $enabled]);
    }

    /** PUT /v1/odoo/purchases — D4/D14 : les demandes d'achat soumises deviennent des bons de commande Odoo. */
    public function purchases(Request $request): JsonResponse
    {
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $this->mergeConfig(['purchases_to_odoo' => $enabled]);

        return response()->json(['purchases_to_odoo' => $enabled]);
    }

    /** GET /v1/odoo/reprise — dernier rapport de reprise (lot 4), en cours ou terminé. */
    public function reprise(): JsonResponse
    {
        return response()->json(['reprise' => Cache::get(RunOdooReprise::key($this->tenant->id()))]);
    }

    /**
     * POST /v1/odoo/reprise — reprise des tiers puis des dossiers Odoo (D7), simulée sauf apply.
     * Elle tourne dans le worker ; l'écran suit son rapport. Rien n'est jamais écrit dans Odoo.
     */
    public function startReprise(Request $request): JsonResponse
    {
        $data = $request->validate([
            'apply' => ['required', 'boolean'],
            // Reçoit les dossiers dont le créateur Odoo n'a pas de compte SILARIS ; à défaut, la personne qui lance.
            'agent_email' => ['nullable', 'email', 'max:255'],
            'branch_code' => ['nullable', 'string', 'max:32'],
        ]);
        $key = RunOdooReprise::key($this->tenant->id());
        $current = Cache::get($key);
        abort_if(is_array($current) && $current['status'] === 'running', 409, 'Une reprise est déjà en cours.');

        Cache::put($key, ['status' => 'running', 'apply' => (bool) $data['apply'], 'started_at' => now()->toIso8601String()], now()->addMinutes(10));
        RunOdooReprise::dispatch($this->tenant->id(), (bool) $data['apply'], $data['agent_email'] ?? (string) $request->user()?->email, $data['branch_code'] ?? null);

        return response()->json(['reprise' => Cache::get($key)], 202);
    }

    /** GET /v1/odoo/purge — état de la remise à blanc et slug du tenant, à taper pour confirmer l'effacement. */
    public function purge(): JsonResponse
    {
        return response()->json([
            'purge' => Cache::get(PurgeTenant::key($this->tenant->id())),
            'slug' => DB::table('tenants')->where('id', $this->tenant->id())->value('slug'),
        ]);
    }

    /**
     * POST /v1/odoo/purge — remise à blanc avant la reprise : efface les données saisies, garde la structure.
     * Simulée sauf apply, qui exige le slug du tenant en confirmation. Tourne dans le worker ; l'écran suit son rapport.
     */
    public function startPurge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'apply' => ['required', 'boolean'],
            'confirm' => ['nullable', 'string', 'max:64'],
        ]);
        $slug = (string) DB::table('tenants')->where('id', $this->tenant->id())->value('slug');
        if ($data['apply'] && ($data['confirm'] ?? null) !== $slug) {
            throw ValidationException::withMessages(['confirm' => "Tapez l'identifiant du tenant pour confirmer l'effacement."]);
        }
        $key = PurgeTenant::key($this->tenant->id());
        $current = Cache::get($key);
        abort_if(is_array($current) && $current['status'] === 'running', 409, 'Une remise à blanc est déjà en cours.');

        if ($data['apply']) {
            Log::warning('Remise à blanc du tenant lancée', ['tenant' => $slug, 'by' => $request->user()?->email]);
        }
        Cache::put($key, ['status' => 'running', 'apply' => (bool) $data['apply'], 'started_at' => now()->toIso8601String()], now()->addMinutes(10));
        PurgeTenant::dispatch($this->tenant->id(), (bool) $data['apply']);

        return response()->json(['purge' => Cache::get($key)], 202);
    }

    /**
     * @param  array<string, mixed>  $values  valeurs imposées
     * @param  array<string, mixed>  $defaults  valeurs posées une fois, jamais remplacées
     */
    private function mergeConfig(array $values, array $defaults = []): void
    {
        $config = DB::table('odoo_connections')->where('tenant_id', $this->tenant->id())->value('entity_config');
        abort_if($config === null, 422, "Configurer d'abord la connexion Odoo.");

        DB::table('odoo_connections')->where('tenant_id', $this->tenant->id())->update([
            'entity_config' => json_encode($values + (array) json_decode((string) $config, true) + $defaults),
            'updated_at' => now(),
        ]);
    }

    /**
     * POST /v1/odoo/webhook-token — nouvelle adresse pour l'automatisation « webhook » d'Odoo.
     * Affichée une seule fois : seule son empreinte est gardée, l'ancienne adresse cesse aussitôt.
     */
    public function webhookToken(): JsonResponse
    {
        $token = Str::random(48);
        $updated = DB::table('odoo_connections')->where('tenant_id', $this->tenant->id())
            ->update(['webhook_token_hash' => hash('sha256', $token), 'updated_at' => now()]);
        abort_if($updated === 0, 422, "Configurer d'abord la connexion Odoo.");

        return response()->json(['webhook_url' => url("/api/v1/webhooks/odoo/{$token}")], 201);
    }
}
