<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\StaffReviewerController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StaffReviewerGate
{
    public function handle(Request $request, Closure $next): Response
    {
        return app(StaffReviewerController::class)->gate($request, $next);
    }
}
