<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Silaris\Modules\OdooSync\Interface\Http\Controller\OdooWebhookController;
use Silaris\Modules\Road\Interface\Http\Controller\TelematicsController;
use Silaris\Modules\Tracking\Interface\Http\Controller\ShipsGoWebhookController;

/*
|--------------------------------------------------------------------------
| API SILARIS — /api/v1
|--------------------------------------------------------------------------
| Espaces :
|   /v1/auth/*        authentification interne (throttle:login)
|   /v1/portal/auth/* authentification portail client
|   /v1/public/*      sans auth, throttle strict
|   /v1/portal/*      portail client (token portail + tenant)
|   /v1/*             interne (token utilisateur + tenant)
*/

Route::prefix('v1')->group(function (): void {
    // La version en service est publique à dessein : c'est la seule façon de
    // savoir du dehors quel commit tourne réellement, et donc de distinguer un
    // déploiement effectif d'un conteneur resté sur l'image précédente.
    Route::get('/health', fn () => response()->json([
        'status' => 'ok',
        'release' => config('app.release'),
        'time' => now()->toIso8601String(),
    ]));
    Route::get('/ready', function () {
        $checks = ['database' => false];
        try {
            DB::select('SELECT 1');
            $checks['database'] = true;
        } catch (Throwable) {
        }
        $ready = ! in_array(false, $checks, true);

        return response()->json(['ready' => $ready, 'checks' => $checks], $ready ? 200 : 503);
    });

    // Authentification interne
    Route::prefix('auth')->middleware('throttle:login')->group(
        base_path('src/Modules/Identity/Interface/Http/auth_routes.php'),
    );

    // Authentification portail
    Route::prefix('portal/auth')->middleware('throttle:login')->group(
        base_path('src/Modules/Crm/Interface/Http/portal_auth_routes.php'),
    );

    // Ingestion télématique — authentifiée par clé de balise (pas de session).
    Route::middleware('throttle:telematics')->post(
        '/telematics/positions',
        [TelematicsController::class, 'store'],
    );

    // Notifications de l'agrégateur de suivi — authentifiées par signature
    // HMAC sur le corps brut, jamais par session : l'appelant est une machine.
    Route::middleware('throttle:telematics')->post(
        '/webhooks/shipsgo',
        ShipsGoWebhookController::class,
    );

    // Fiches tiers modifiées dans Odoo (étape 29) — secret dans l'adresse, fiche relue par l'API.
    Route::middleware('throttle:telematics')->post(
        '/webhooks/odoo/{token}',
        OdooWebhookController::class,
    )->where('token', '[A-Za-z0-9]{40,64}');

    // Routes publiques — throttle strict
    Route::middleware('throttle:public-tracking')->prefix('public')->group(function (): void {
        foreach (glob(base_path('src/Modules/*/Interface/Http/public_routes.php')) as $publicRoutes) {
            require $publicRoutes;
        }
    });

    // Routes portail client (données) — Étape 18
    Route::prefix('portal')->middleware(['auth:sanctum', 'portal-user', 'tenant'])->group(function (): void {
        foreach (glob(base_path('src/Modules/*/Interface/Http/portal_routes.php')) as $portalRoutes) {
            require $portalRoutes;
        }
    });

    // Routes internes — token utilisateur + tenant
    Route::middleware(['auth:sanctum', 'internal', 'tenant', 'throttle:api'])->group(function (): void {
        foreach (glob(base_path('src/Modules/*/Interface/Http/routes.php')) as $moduleRoutes) {
            require $moduleRoutes;
        }
    });
});
