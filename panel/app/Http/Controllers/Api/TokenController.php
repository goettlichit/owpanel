<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/token: the token describes itself, so an external system
 * can test its connection and see its rights and expiry (E-261).
 */
class TokenController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $token = ApiToken::current();
        abort_if($token === null, 401);

        return response()->json(['data' => [
            'api_version' => 1,
            'name' => $token->name,
            'abilities' => array_values((array) $token->abilities),
            'allowed_ips' => array_values((array) $token->allowed_ips),
            'expires_at' => $token->expires_at?->toIso8601ZuluString(),
        ]]);
    }
}
