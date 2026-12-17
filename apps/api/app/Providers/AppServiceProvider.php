<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Silaris\Modules\Air\Infrastructure\Persistence\Model\AirWaybillModel;
use Silaris\Modules\Billing\Domain\Accounting\AccountingLedger;
use Silaris\Modules\Billing\Infrastructure\Accounting\NullLedger;
use Silaris\Modules\Billing\Infrastructure\Accounting\OdooLedger;
use Silaris\Modules\Identity\Infrastructure\Persistence\Model\UserModel;
use Silaris\Modules\Ocean\Infrastructure\Persistence\Model\BillOfLadingModel;
use Silaris\Modules\Ocean\Infrastructure\Persistence\Model\BookingModel;
use Silaris\Modules\Ocean\Infrastructure\Persistence\Model\ContainerAssignmentModel;
use Silaris\Modules\OdooSync\Application\Job\PushShipmentToOdoo;
use Silaris\Modules\Shared\Infrastructure\Tenancy\TenantContext;
use Silaris\Modules\Shipment\Domain\Event\ShipmentClosed;
use Silaris\Modules\Shipment\Domain\Event\ShipmentCreated;
use Silaris\Modules\Shipment\Domain\Event\WorkflowStepAdvanced;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Débouché comptable : le connecteur actif se choisit par configuration,
        // pour que remplacer Odoo n'oblige qu'à changer un adaptateur.
        $this->app->singleton(AccountingLedger::class, fn ($app) => match (config('accounting.driver', 'null')) {
            'odoo' => $app->make(OdooLedger::class),
            default => $app->make(NullLedger::class),
        });
    }

    public function boot(): void
    {
        // Étape 29, D1 : le dossier part dans Odoo à l'ouverture, puis à chaque étape, clôture,
        // booking, document de transport ou conteneur. Le rattrapage horaire couvre le reste.
        Event::listen([ShipmentCreated::class, WorkflowStepAdvanced::class, ShipmentClosed::class],
            fn (ShipmentCreated|WorkflowStepAdvanced|ShipmentClosed $event) => PushShipmentToOdoo::enqueue(app(TenantContext::class)->idOrNull(), $event->shipmentId));
        foreach ([BookingModel::class, BillOfLadingModel::class, AirWaybillModel::class, ContainerAssignmentModel::class] as $model) {
            $model::saved(fn ($record) => PushShipmentToOdoo::enqueue((string) $record->tenant_id, $record->shipment_id));
        }

        // RBAC : toute vérification `can:<module>.<action>` passe par le catalogue de permissions.
        // Retourne null (et non false) pour les autres types d'utilisateurs → Gates/Policies classiques possibles.
        Gate::before(function ($user, string $ability) {
            if ($user instanceof UserModel && str_contains($ability, '.')) {
                return $user->hasPermission($ability);
            }

            return null;
        });

        // Page publique de suivi : strict, par IP.
        RateLimiter::for('public-tracking', fn (Request $request) => [
            Limit::perMinute(20)->by($request->ip()),
            Limit::perDay(300)->by($request->ip()),
        ]);

        // Login : anti brute-force par IP + email.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip().'|'.strtolower((string) $request->input('email'))),
            Limit::perMinute(20)->by($request->ip()),
        ]);

        // API interne : par utilisateur (ou IP avant auth).
        // Balises : un lot par minute et par balise suffit largement ; borne les
        // rejeux massifs sans pénaliser les remontées de tampon après coupure.
        RateLimiter::for('telematics', fn (Request $request) => Limit::perMinute(60)
            ->by((string) $request->header('X-Device-Key', $request->ip())));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()->id ?? $request->ip()));
    }
}
