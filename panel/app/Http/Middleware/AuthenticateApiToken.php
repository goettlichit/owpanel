<?php

namespace App\Http\Middleware;

use App\Api\ApiError;
use App\Models\ApiToken;
use App\Support\Audit;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a request to the API in with its token (E-261, docs/SICHERHEIT.md
 * "API und Webhooks", rules 1, 2, 10 and 11).
 *
 * - The token comes only in "Authorization: Bearer"; one in the address
 *   would end up in access logs and is rejected.
 * - Unknown, expired and revoked tokens get the same answer.
 * - Every refused request counts against the address: after
 *   FAILED_PER_MINUTE the address waits, and the audit log notes it once.
 *
 * The token is available to the controllers as the request attribute
 * "api_token" (ApiToken::current()).
 *
 * The marker interface AuthenticatesRequests puts this middleware where
 * Laravel puts sign-in in its priority list: before the rate limiters,
 * which count per token, and before route model binding, so an unknown
 * caller learns nothing about which IDs exist.
 */
class AuthenticateApiToken implements AuthenticatesRequests
{
    public const FAILED_PER_MINUTE = 10;

    /** Names under which clients commonly put a token into the address. */
    private const QUERY_NAMES = ['token', 'api_token', 'access_token'];

    public function handle(Request $request, Closure $next): Response
    {
        $key = 'api-failed:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::FAILED_PER_MINUTE)) {
            return ApiError::response(429, 'rate_limited', $request, [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        foreach (self::QUERY_NAMES as $name) {
            if ($request->query->has($name)) {
                $this->failed($request, $key);

                return ApiError::response(400, 'token_in_url', $request);
            }
        }

        $token = ApiToken::findValid($request->bearerToken());
        if ($token === null) {
            $this->failed($request, $key);

            return ApiError::response(401, 'unauthenticated', $request, [], ['WWW-Authenticate' => 'Bearer']);
        }

        if (! $token->allowsIp($request->ip())) {
            $this->failed($request, $key);

            return ApiError::response(403, 'ip_not_allowed', $request);
        }

        $token->recordUse($request->ip());
        $request->attributes->set('api_token', $token);

        return $next($request);
    }

    /**
     * Counts a refused request; the one that reaches the limit is noted in
     * the audit log, the following ones within the minute are not.
     */
    private function failed(Request $request, string $key): void
    {
        RateLimiter::hit($key, 60);
        if (RateLimiter::attempts($key) === self::FAILED_PER_MINUTE) {
            Audit::record('api.lockout', null, ['path' => mb_substr($request->path(), 0, 100)]);
        }
    }
}
