<?php

namespace App\Http\Controllers;

use App\Api\Endpoints;
use App\Models\ApiToken;
use App\Support\Audit;
use App\Support\IpNetwork;
use App\Webhooks\WebhookSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * System -> API: tokens with which external systems such as the own
 * homepage use the panel's API (E-123, E-261). A token is shown once,
 * right after it was created. Name, rights and allowed addresses can be
 * changed later without a new token; the expiry cannot (E-264). Below, the
 * page lists every request the API knows (E-271).
 */
class ApiTokenController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ApiToken::class);

        // No copy of the page with a fresh token in any cache.
        return response()->view('system.api', [
            'tokens' => ApiToken::with('creator')->orderBy('name')->get(),
            'webhooksOn' => WebhookSettings::configured(),
            'endpoints' => Endpoints::all(),
            'plain' => $request->session()->get('api_token_plain'),
            'plainName' => $request->session()->get('api_token_name'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ApiToken::class);

        $validated = $request->validate([
            ...$this->rules(null),
            'expiry' => ['required', Rule::in([...array_map('strval', ApiToken::EXPIRY_MONTHS), 'never'])],
        ], ['name.unique' => __('api.tokens.name_taken')]);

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

    public function edit(ApiToken $apiToken): Response
    {
        Gate::authorize('update', $apiToken);

        return response()->view('system.api-edit', ['token' => $apiToken])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Changes name, rights and allowed addresses (E-264). The token, its
     * hash and its expiry stay; the next request already uses the new
     * rights. The audit log keeps the old and the new values.
     */
    public function update(Request $request, ApiToken $apiToken): RedirectResponse
    {
        Gate::authorize('update', $apiToken);

        $validated = $request->validate($this->rules($apiToken), ['name.unique' => __('api.tokens.name_taken')]);
        $ips = $this->networks((string) ($validated['allowed_ips'] ?? ''));
        $abilities = array_values(array_intersect(ApiToken::ABILITIES, $validated['abilities']));

        $before = [
            'name' => $apiToken->name,
            'abilities' => implode(', ', (array) $apiToken->abilities),
            'allowed_ips' => implode(', ', (array) $apiToken->allowed_ips),
        ];
        $apiToken->forceFill([
            'name' => $validated['name'],
            'abilities' => $abilities,
            'allowed_ips' => $ips === [] ? null : $ips,
        ])->save();
        $after = [
            'name' => $apiToken->name,
            'abilities' => implode(', ', $abilities),
            'allowed_ips' => implode(', ', $ips),
        ];

        $changes = [];
        foreach ($before as $key => $value) {
            if ($value !== $after[$key]) {
                $changes[$key.'_before'] = $value;
                $changes[$key] = $after[$key];
            }
        }
        if ($changes !== []) {
            Audit::record('api_token.updated', $apiToken, ['name' => $apiToken->name] + $changes, $request->user());
        }

        return redirect()->route('settings.api')->with('status', __('api.tokens.updated', ['name' => $apiToken->name]));
    }

    public function destroy(Request $request, ApiToken $apiToken): RedirectResponse
    {
        Gate::authorize('delete', $apiToken);

        Audit::record('api_token.revoked', $apiToken, ['name' => $apiToken->name], $request->user());
        $apiToken->delete();

        return redirect()->route('settings.api')->with('status', __('api.tokens.revoked', ['name' => $apiToken->name]));
    }

    /**
     * Rules for name, rights and addresses; the name stays unique.
     *
     * @return array<string, list<mixed>>
     */
    private function rules(?ApiToken $token): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('api_tokens', 'name')->ignore($token?->getKey())],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in(ApiToken::ABILITIES)],
            'allowed_ips' => ['nullable', 'string', 'max:2000'],
        ];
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
