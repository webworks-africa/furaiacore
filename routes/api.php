<?php

declare(strict_types=1);

use App\Http\Controllers\V1\InternalTransferController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/transfers/internal', InternalTransferController::class);
});
