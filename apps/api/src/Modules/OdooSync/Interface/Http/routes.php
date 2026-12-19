<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Silaris\Modules\OdooSync\Interface\Http\Controller\OdooController;

Route::prefix('odoo')->group(function (): void {
    Route::get('/status', [OdooController::class, 'status'])->can('odoo.read');
    Route::put('/config', [OdooController::class, 'configure'])->can('odoo.configure');
    Route::put('/partners', [OdooController::class, 'partners'])->can('odoo.configure');
    Route::put('/shipments', [OdooController::class, 'shipments'])->can('odoo.configure');
    Route::put('/purchases', [OdooController::class, 'purchases'])->can('odoo.configure');
    Route::post('/webhook-token', [OdooController::class, 'webhookToken'])->can('odoo.configure');
    Route::get('/reprise', [OdooController::class, 'reprise'])->can('odoo.read');
    Route::post('/reprise', [OdooController::class, 'startReprise'])->can('odoo.configure');
    Route::get('/purge', [OdooController::class, 'purge'])->can('odoo.configure');
    Route::post('/purge', [OdooController::class, 'startPurge'])->can('odoo.configure');
});
