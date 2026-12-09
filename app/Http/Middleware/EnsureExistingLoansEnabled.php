<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Existing Loans Registration wizard's backend switch
 * (`EXISTING_LOANS_ENABLED`, off by default, plan §2.8): while it is off
 * every `/existing-loans/registrations` route answers 404, exactly as a route
 * that doesn't exist, so the API never tells anyone the module is there.
 * Ahead of route-model binding (bootstrap/app.php), so no registration id is
 * ever looked up while it is off.
 */
class EnsureExistingLoansEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('existing_loans.enabled') !== true) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        return $next($request);
    }
}
