<?php

namespace App\Support;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Writes the audit log (E-053).
 *
 * Context values are stored as given, so callers pass only what is needed
 * to understand an action: never passwords, tokens, codes or e-mail
 * addresses of people who are not logged in.
 *
 * A change through the API names its token instead of a user (E-261); the
 * token's name goes into the context so the entry stays readable after the
 * token was revoked.
 */
class Audit
{
    /**
     * @param  array<string, scalar|null>  $context
     */
    public static function record(string $action, ?Model $subject = null, array $context = [], ?User $user = null, ?ApiToken $token = null): AuditLog
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
        // The API has no session; nobody is signed in there.
        $user ??= $token === null && ! (bool) $request?->is('api/*') ? Auth::user() : null;
        if ($token !== null) {
            $context = ['token_name' => $token->name] + $context;
        }

        return AuditLog::create([
            'user_id' => $user?->getKey(),
            'customer_id' => $user?->customer_id,
            'api_token_id' => $token?->getKey(),
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
            'context' => $context ?: null,
        ]);
    }
}
