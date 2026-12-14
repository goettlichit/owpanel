<?php

namespace App\Http\Controllers;

use App\Models\ApiToken;
use App\Support\Audit;
use App\Support\IpNetwork;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * System -> API: tokens with which external systems such as the own
 * homepage use the panel's API (E-123, E-261). A token is shown once,
 * right after it was created; changing rights means a new token.
 */
class ApiTokenController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ApiToken::class);

        // No copy of the page with a fresh token in any cache.
        return response()->view('system.api', [
            'tokens' => ApiToken::with('creator')->orderBy('name')->get(),
            'plain' => $request->session()->get('api_token_plain'),
            'plainName' => $request->session()->get('api_token_name'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ApiToken::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('api_tokens', 'name')],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in(ApiToken::ABILITIES)],
            'expiry' => ['required', Rule::in([...array_map('strval', ApiToken::EXPIRY_MONTHS), 'never'])],
            'allowed_ips' => ['nullable', 'string', 'max:2000'],
        ], [
            'name.unique' => __('api.tokens.name_taken'),
        ]);

        $ips = $this->networks((string) ($validated['allowed_ips'] ?? ''));
        $expiresAt = $validated['expiry'] === 'never' ? null : now()->addMonths((int) $validated['expiry']);

        [$token, $plain] = ApiToken::issue($validated['name'], $validated['abilities'], $ips, $expiresAt, $request->user());
        Audit::record('api_token.created', $token, [
            'name' => $token->name,
            'abilities' => implode(', ', (array) $token->abilities),
            'allowed_ips' => implode(', ', $ips),
            'expires_at' => $token->expires_at?->toIso8601String(),
        ], $request->user());

        // Shown once; the next page load no longer has it.
        return redirect()->route('settings.api')
            ->with('api_token_plain', $plain)->with('api_token_name', $token->name);
    }

    public function destroy(Request $request, ApiToken $apiToken): RedirectResponse
    {
        Gate::authorize('delete', $apiToken);

        Audit::record('api_token.revoked', $apiToken, ['name' => $apiToken->name], $request->user());
        $apiToken->delete();

        return redirect()->route('settings.api')->with('status', __('api.tokens.revoked', ['name' => $apiToken->name]));
    }

    /**
     * Addresses and networks, one per line or separated by commas or
     * spaces, in their canonical form (as for fail2ban, E-090).
     *
     * @return list<string>
     */
    private function networks(string $input): array
    {
        $parts = preg_split('/[\s,]+/', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $networks = [];
        foreach ($parts as $part) {
            $network = IpNetwork::normalize($part);
            if ($network === null) {
                throw ValidationException::withMessages(['allowed_ips' => __('api.tokens.ip_invalid', ['value' => mb_substr($part, 0, 60)])]);
            }
            $networks[$network] = $network;
        }
        if (count($networks) > ApiToken::MAX_IPS) {
            throw ValidationException::withMessages(['allowed_ips' => __('api.tokens.ip_too_many', ['max' => ApiToken::MAX_IPS])]);
        }

        return array_values($networks);
    }
}
