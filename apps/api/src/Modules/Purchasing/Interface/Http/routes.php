<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Silaris\Modules\Purchasing\Interface\Http\Controller\PurchaseRequestController;

Route::get('/purchase-requests', [PurchaseRequestController::class, 'all'])->can('purchase_requests.read');
Route::get('/shipments/{shipmentId}/purchase-requests', [PurchaseRequestController::class, 'index'])->whereUuid('shipmentId')->can('purchase_requests.read');
Route::post('/shipments/{shipmentId}/purchase-requests', [PurchaseRequestController::class, 'store'])->whereUuid('shipmentId')->can('purchase_requests.create');
Route::patch('/purchase-requests/{purchaseRequestId}', [PurchaseRequestController::class, 'update'])->whereUuid('purchaseRequestId')->can('purchase_requests.update');
Route::delete('/purchase-requests/{purchaseRequestId}', [PurchaseRequestController::class, 'destroy'])->whereUuid('purchaseRequestId')->can('purchase_requests.delete');
Route::post('/purchase-requests/{purchaseRequestId}/proofs', [PurchaseRequestController::class, 'attachProof'])->whereUuid('purchaseRequestId')->can('purchase_requests.update');
Route::delete('/purchase-requests/{purchaseRequestId}/proofs/{documentId}', [PurchaseRequestController::class, 'detachProof'])->whereUuid('purchaseRequestId')->whereUuid('documentId')->can('purchase_requests.update');
Route::post('/purchase-requests/{purchaseRequestId}/submit', [PurchaseRequestController::class, 'submit'])->whereUuid('purchaseRequestId')->can('purchase_requests.submit');
