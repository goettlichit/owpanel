<?php

namespace App\Http\Middleware;

use App\Api\ApiError;
use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The right a route needs (E-261), e.g. "api.ability:sites:read". Runs
 * after AuthenticateApiToken; without a token nothing passes.
 */
class RequireApiAbility
{
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $token = $request->attributes->get('api_token');
        if (! $token instanceof ApiToken || ! $token->allows($ability)) {
            return ApiError::response(403, 'missing_ability', $request);
        }

        return $next($request);
    }
}
