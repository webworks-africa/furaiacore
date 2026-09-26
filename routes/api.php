<?php

declare(strict_types=1);

use App\Http\Controllers\V1\AccountController;
use App\Http\Controllers\V1\CollectionController;
use App\Http\Controllers\V1\InternalTransferController;
use App\Http\Controllers\V1\OperationController;
use App\Http\Controllers\V1\PayoutController;
use App\Http\Controllers\V1\WebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/accounts', [AccountController::class, 'index']);
    Route::get('/accounts/{id}/statement', [AccountController::class, 'statement']);

    Route::post('/transfers/internal', InternalTransferController::class);

    Route::get('/operations', [OperationController::class, 'index']);
    Route::get('/operations/{id}', [OperationController::class, 'show']);
    Route::post('/payouts', PayoutController::class);
    Route::post('/webhooks/{provider}', WebhookController::class);
    Route::post('/collections', CollectionController::class);
});
