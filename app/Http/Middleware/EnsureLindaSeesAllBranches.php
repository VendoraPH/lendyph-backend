<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\BranchAccess;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Linda needs access to all branches: anyone else gets one fixed 403, before
 * the question is read. `linda:use` is still checked by the form request. It
 * runs after the limiters, so the `linda` limiter asks allows() too and
 * doesn't count a refusal as a question; the `api` limiter still counts it.
 * Every Linda route carries this or the settings' own check
 * (LindaBranchAccessTest).
 */
class EnsureLindaSeesAllBranches
{
    public const REFUSAL = 'Linda is available only to accounts that can see all branches.';

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::allows($request->user())) {
            throw new AuthorizationException(self::REFUSAL);
        }

        return $next($request);
    }

    public static function allows(mixed $user): bool
    {
        return $user instanceof User && app(BranchAccess::class)->for($user) === null;
    }
}
