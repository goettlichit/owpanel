<x-layouts.app :title="__('api.title')">
    <x-slot:sidebar>
        @include('system._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('api.title')" :pretitle="__('ui.nav.system')" />

    <div class="row row-cards">
        {{-- A new token, shown once (E-261). --}}
        @if ($plain)
            <div class="col-12">
                <x-card :title="__('api.tokens.new_title', ['name' => $plainName])" accent="orange">
                    <p>{{ __('api.tokens.new_text') }}</p>
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <code class="fs-3 text-break" id="api-token-plain">{{ $plain }}</code>
                        <x-copy-button :value="$plain" />
                    </div>
                    <div class="alert alert-warning mb-0">{{ __('api.tokens.new_once') }}</div>
                </x-card>
            </div>
        @endif

        <div class="col-12">
            <x-card :title="__('api.tokens.title')" :flush="true">
                @if ($tokens->isEmpty())
                    <div class="card-body text-secondary">{{ __('api.tokens.empty') }}</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('api.tokens.columns.name') }}</th>
                                    <th scope="col">{{ __('api.tokens.columns.abilities') }}</th>
                                    <th scope="col">{{ __('api.tokens.columns.ips') }}</th>
                                    <th scope="col">{{ __('api.tokens.columns.expires') }}</th>
                                    <th scope="col">{{ __('api.tokens.columns.used') }}</th>
                                    <th scope="col" class="w-1"><span class="visually-hidden">{{ __('api.tokens.revoke') }}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($tokens as $token)
                                    <tr>
                                        <td>
                                            <div>{{ $token->name }}</div>
                                            <div class="small text-secondary font-monospace">{{ \App\Models\ApiToken::PREFIX }}…{{ $token->hint }}</div>
                                        </td>
                                        <td>
                                            @foreach ((array) $token->abilities as $ability)
                                                <x-badge :tone="\App\Models\ApiToken::isWriteAbility($ability) ? 'warning' : 'info'" class="me-1 mb-1">{{ __('api.abilities.'.str_replace([':', '-'], '_', $ability).'.label') }}</x-badge>
                                            @endforeach
                                        </td>
                                        <td>
                                            @forelse ((array) $token->allowed_ips as $network)
                                                <code class="d-block">{{ $network }}</code>
                                            @empty
                                                <span class="text-secondary">{{ __('api.tokens.ips_any') }}</span>
                                            @endforelse
                                        </td>
                                        <td>
                                            @if ($token->expires_at === null)
                                                <span class="text-secondary">{{ __('api.tokens.never') }}</span>
                                            @else
                                                <x-time :value="$token->expires_at" />
                                                @if ($token->isExpired())
                                                    <x-badge tone="danger" class="ms-1">{{ __('api.tokens.expired') }}</x-badge>
                                                @elseif ($token->expiresSoon())
                                                    <x-badge tone="warning" class="ms-1">{{ __('api.tokens.expires_soon') }}</x-badge>
                                                @endif
                                            @endif
                                        </td>
                                        <td>
                                            @if ($token->last_used_at)
                                                <x-time :value="$token->last_used_at" />
                                                <div class="small text-secondary">{{ $token->last_used_ip }}</div>
                                            @else
                                                <span class="text-secondary">{{ __('api.tokens.unused') }}</span>
                                            @endif
                                        </td>
                                        <td class="text-end">
                                            <form method="POST" action="{{ route('settings.api.tokens.destroy', $token) }}" class="d-inline">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="{{ __('api.tokens.revoke_named', ['name' => $token->name]) }}" title="{{ __('api.tokens.revoke') }}">
                                                    <x-icon name="trash" />
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>
        </div>

        <div class="col-lg-6">
            <form method="POST" action="{{ route('settings.api.tokens.store') }}" novalidate>
                @csrf
                <x-card :title="__('api.tokens.create_title')" tone="warning">
                    <div class="mb-3">
                        <label class="form-label required" for="name">{{ __('api.tokens.name') }}</label>
                        <input type="text" id="name" name="name" value="{{ old('name') }}" maxlength="100" placeholder="{{ __('api.tokens.name_placeholder') }}"
                            @class(['form-control', 'is-invalid' => $errors->has('name')])>
                        @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="mb-3">
                        <div class="form-label required">{{ __('api.tokens.abilities') }}</div>
                        @foreach (\App\Models\ApiToken::ABILITIES as $ability)
                            @php($key = str_replace([':', '-'], '_', $ability))
                            <label class="form-check">
                                <input type="checkbox" class="form-check-input" name="abilities[]" value="{{ $ability }}" @checked(in_array($ability, (array) old('abilities', []), true))>
                                <span class="form-check-label">
                                    {{ __('api.abilities.'.$key.'.label') }} <code class="small">{{ $ability }}</code>
                                    <span class="form-check-description">{{ __('api.abilities.'.$key.'.hint') }}</span>
                                </span>
                            </label>
                        @endforeach
                        @error('abilities')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        @error('abilities.*')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>

                    <div class="mb-3">
                        <label class="form-label required" for="expiry">{{ __('api.tokens.expiry') }}</label>
                        <select id="expiry" name="expiry" @class(['form-select', 'is-invalid' => $errors->has('expiry')])>
                            @foreach (\App\Models\ApiToken::EXPIRY_MONTHS as $months)
                                <option value="{{ $months }}" @selected((string) old('expiry', \App\Models\ApiToken::DEFAULT_EXPIRY_MONTHS) === (string) $months)>{{ trans_choice('api.tokens.months', $months, ['count' => $months]) }}</option>
                            @endforeach
                            <option value="never" @selected(old('expiry') === 'never')>{{ __('api.tokens.never') }}</option>
                        </select>
                        @error('expiry')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-hint">{{ __('api.tokens.expiry_hint', ['days' => \App\Models\ApiToken::WARN_DAYS]) }}</div>
                    </div>

                    <div>
                        <label class="form-label" for="allowed_ips">{{ __('api.tokens.ips') }}</label>
                        <textarea id="allowed_ips" name="allowed_ips" rows="3" spellcheck="false" placeholder="203.0.113.10&#10;2001:db8::/64"
                            @class(['form-control font-monospace', 'is-invalid' => $errors->has('allowed_ips')])>{{ old('allowed_ips') }}</textarea>
                        @error('allowed_ips')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-hint">{{ __('api.tokens.ips_hint') }}</div>
                    </div>

                    <x-slot:footer>
                        <button type="submit" class="btn btn-warning"><x-icon name="key" class="me-1" />{{ __('api.tokens.create') }}</button>
                    </x-slot:footer>
                </x-card>
            </form>
        </div>

        <div class="col-lg-6">
            <x-card :title="__('api.usage.title')" tone="info">
                <p>{{ __('api.usage.text') }}</p>
                <label class="form-label" for="api-base">{{ __('api.usage.base') }}</label>
                <div class="d-flex align-items-center gap-2 mb-3">
                    <code id="api-base" class="text-break">{{ url('/api/v1') }}</code>
                    <x-copy-button :value="url('/api/v1')" />
                </div>
                <pre class="mb-3"><code>curl -H "Authorization: Bearer {{ \App\Models\ApiToken::PREFIX }}…" {{ url('/api/v1/token') }}</code></pre>
                <ul class="mb-0 text-secondary">
                    <li>{{ __('api.usage.header_only') }}</li>
                    <li>{{ __('api.usage.server_side') }}</li>
                    <li>{{ __('api.usage.limits', ['read' => \App\Models\ApiToken::READ_PER_MINUTE, 'write' => \App\Models\ApiToken::WRITE_PER_MINUTE]) }}</li>
                </ul>
            </x-card>
        </div>
    </div>
</x-layouts.app>
