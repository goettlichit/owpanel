<?php

namespace App\Api;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Error answers of the API (E-261) in one form:
 * {"error": {"code": "...", "message": "..."}}. The code is stable and
 * meant for programs; the message is English, or German with
 * "Accept-Language: de".
 */
final class ApiError
{
    /** HTTP status and its code. */
    private const CODES = [
        400 => 'bad_request',
        401 => 'unauthenticated',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        422 => 'invalid',
        409 => 'conflict',
        429 => 'rate_limited',
        503 => 'unavailable',
    ];

    /**
     * @param  array<string, list<string>>  $fields
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $extra  further values next to code and message, e.g. the ID of an existing object
     */
    public static function response(int $status, ?string $code = null, ?Request $request = null, array $fields = [], array $headers = [], array $extra = []): JsonResponse
    {
        $code ??= self::CODES[$status] ?? ($status >= 500 ? 'server_error' : 'bad_request');
        $locale = ($request ?? request())->getPreferredLanguage(['en', 'de']) ?? 'en';
        $key = 'api.errors.'.$code;

        $error = ['code' => $code, 'message' => __($key, [], $locale)] + $extra;
        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return new JsonResponse(['error' => $error], $status, $headers);
    }

    /**
     * Turns any exception under /api into the error form. Details of
     * unexpected errors never leave the panel; they go to its log.
     */
    public static function fromException(Throwable $e, Request $request): SymfonyResponse
    {
        // A finished answer, e.g. 429 from a rate limiter, already has the form.
        if ($e instanceof HttpResponseException) {
            return $e->getResponse();
        }
        if ($e instanceof ValidationException) {
            return self::response(422, 'invalid', $request, $e->errors());
        }
        if ($e instanceof HttpExceptionInterface) {
            return self::response($e->getStatusCode(), null, $request, [], $e->getHeaders());
        }

        return self::response(500, 'server_error', $request);
    }
}
