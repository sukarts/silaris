<?php

declare(strict_types=1);

namespace Silaris\Modules\OdooSync\Application\Job;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Étape 29, lot 4 — la remise à blanc lancée depuis Paramètres › Odoo, sans accès au serveur :
 * la commande silaris:tenant:purge tourne dans le worker et son rapport est gardé pour l'écran.
 */
final class PurgeTenant implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** Jamais rejouée d'elle-même : une purge interrompue est annulée en bloc et se relance à la main. */
    public int $tries = 1;

    /** ponytail: sous le retry_after de la file (90 s) pour ne jamais tourner en double. */
    public int $timeout = 85;

    public function __construct(public readonly string $tenantId, public readonly bool $apply)
    {
        $this->onQueue('odoo');
    }

    public static function key(string $tenantId): string
    {
        return "tenant-purge:{$tenantId}";
    }

    public function handle(): void
    {
        $exit = Artisan::call('silaris:tenant:purge', array_filter([
            'tenant' => DB::table('tenants')->where('id', $this->tenantId)->value('slug'),
            '--apply' => $this->apply,
        ], fn ($value) => $value !== null && $value !== false));

        $this->report($exit === 0 ? 'done' : 'failed', Artisan::output());
    }

    public function failed(Throwable $e): void
    {
        $this->report('failed', "Remise à blanc interrompue, rien n'a été effacé : {$e->getMessage()}");
    }

    private function report(string $status, string $output): void
    {
        Cache::put(self::key($this->tenantId), [
            'status' => $status,
            'apply' => $this->apply,
            'output' => $output,
            'finished_at' => now()->toIso8601String(),
        ], now()->addDays(30));
    }
}
