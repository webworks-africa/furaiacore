<?php

declare(strict_types=1);

use App\Http\Controllers\StaffReviewerController;
use App\Http\Middleware\StaffReviewerGate;
use Illuminate\Support\Facades\Route;

// Stateless reviewer preparation: no web sessions, cookies or CSRF-based bearer substitution.
Route::middleware(StaffReviewerGate::class)->group(function (): void {
    foreach (['/staff/reviewer', '/staff/callback', '/staff/signed-out'] as $path) {
        Route::get($path, [StaffReviewerController::class, 'page']);
    }
    Route::get('/staff/reviewer/config', [StaffReviewerController::class, 'configuration']);
    Route::get('/staff/reviewer/assets/{asset}', [StaffReviewerController::class, 'asset']);
    Route::post('/staff/reviewer/identity', [StaffReviewerController::class, 'identity'])->middleware('staff.auth');
});
