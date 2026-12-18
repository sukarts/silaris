<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Silaris\Modules\Reporting\Interface\Http\Controller\DashboardController;

// Chiffre d'affaires et marges se lisent dans Odoo, qui tient la facturation (étape 29) :
// SILARIS ne garde que le tableau de bord d'exploitation.
Route::get('/dashboard', [DashboardController::class, 'show'])->can('dashboard.read');
