<?php

declare(strict_types=1);

use App\Http\Controllers\SandboxPortalSessionController;
use App\Http\Controllers\V1\AccountController;
use App\Http\Controllers\V1\BusinessFinanceController;
use App\Http\Controllers\V1\CollectionController;
use App\Http\Controllers\V1\CustomerController;
use App\Http\Controllers\V1\InternalTransferController;
use App\Http\Controllers\V1\MeController;
use App\Http\Controllers\V1\OpenAccountController;
use App\Http\Controllers\V1\OperationController;
use App\Http\Controllers\V1\PayoutController;
use App\Http\Controllers\V1\QuotationController;
use App\Http\Controllers\V1\QuotationRecipientController;
use App\Http\Controllers\V1\SandboxVerificationController;
use App\Http\Controllers\V1\WebhookController;
use App\Http\Middleware\QuotationRecipientMiddleware;
use Illuminate\Support\Facades\Route;

Route::post('/partner/v1/sessions', [SandboxPortalSessionController::class, 'login'])->middleware('throttle:10,1');
Route::get('/partner/v1/sessions', [SandboxPortalSessionController::class, 'restore']);
Route::delete('/partner/v1/sessions', [SandboxPortalSessionController::class, 'logout']);
Route::get('/session', [SandboxPortalSessionController::class, 'projection']);
Route::get('/accounts', [SandboxPortalSessionController::class, 'accounts']);
Route::get('/accounts/{account}/statement', [SandboxPortalSessionController::class, 'statement']);

Route::prefix('v1')->group(function (): void {
    // Public provider callbacks: HMAC signature, not sandbox auth.
    Route::post('/webhooks/{provider}', WebhookController::class);

    // Customer-facing routes: sandbox auth (or real auth later).
    Route::middleware('sandbox.auth')->group(function (): void {
        Route::get('/me', MeController::class);

        Route::post('/customers', [CustomerController::class, 'store']);
        Route::post('/sandbox/customers/{id}/verify', SandboxVerificationController::class);

        Route::get('/accounts', [AccountController::class, 'index']);
        Route::post('/accounts', OpenAccountController::class);
        Route::get('/accounts/{id}/statement', [AccountController::class, 'statement']);

        Route::post('/transfers/internal', InternalTransferController::class);
        Route::post('/collections', CollectionController::class);
        Route::post('/payouts', PayoutController::class);

        Route::get('/operations', [OperationController::class, 'index']);
        Route::get('/operations/{id}', [OperationController::class, 'show']);
    });
});

// Business Finance remains a sandbox account-holder surface; no public checkout or staff bypass.
Route::prefix('v1/businesses/{business}/finance')->middleware('sandbox.auth')->group(function (): void {
    $controller = BusinessFinanceController::class;
    Route::get('/settings', $controller)->defaults('finance_action', 'settings.read');
    Route::patch('/settings', $controller)->defaults('finance_action', 'settings');
    Route::get('/contacts', $controller)->defaults('finance_action', 'contacts.read');
    Route::post('/contacts', $controller)->defaults('finance_action', 'contact.create');
    Route::patch('/contacts/{contact}', $controller)->defaults('finance_action', 'contact.update');
    Route::post('/contacts/{contact}/archive', $controller)->defaults('finance_action', 'contact.archive');
    Route::post('/calculations', $controller)->defaults('finance_action', 'preview');
});

// BF2a private quotation lifecycle. Recipient sharing/acceptance are a later batch.
Route::prefix('v1/businesses/{business}/finance/quotations')->middleware('sandbox.auth')->group(function (): void {
    $controller = QuotationController::class;
    Route::get('/', $controller)->defaults('quote_action', 'read');
    Route::post('/', $controller)->defaults('quote_action', 'create');
    Route::get('/{quotation}', $controller)->defaults('quote_action', 'read');
    Route::get('/{quotation}/revisions/{revision}', $controller)->defaults('quote_action', 'read');
    Route::put('/{quotation}', $controller)->defaults('quote_action', 'edit');
    Route::post('/{quotation}/issue', $controller)->defaults('quote_action', 'issue');
    Route::post('/{quotation}/revise', $controller)->defaults('quote_action', 'revise');
    Route::post('/{quotation}/cancel', $controller)->defaults('quote_action', 'cancel');
});

Route::prefix('v1/businesses/{business}/finance/quotations/{quotation}/shares')->middleware('sandbox.auth')->group(function (): void {
    Route::post('/', QuotationRecipientController::class)->defaults('recipient_action', 'share');
    Route::post('/revoke', QuotationRecipientController::class)->defaults('recipient_action', 'revoke');
});
Route::prefix('v1/public/finance/quotations')->middleware(QuotationRecipientMiddleware::class)->group(function (): void {
    Route::post('/view', QuotationRecipientController::class)->defaults('recipient_action', 'view');
    Route::post('/decision', QuotationRecipientController::class)->defaults('recipient_action', 'decision');
});
