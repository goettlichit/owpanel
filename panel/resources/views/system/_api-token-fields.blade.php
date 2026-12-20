{{-- Name, rights and allowed addresses of an API token, for "create" and
     "edit" (E-261, E-264). $token is null when creating. --}}
@php($current = $token === null ? [] : (array) $token->abilities)
@php($currentIps = $token === null ? '' : implode("\n", (array) $token->allowed_ips))
<div class="mb-3">
    <label class="form-label required" for="name">{{ __('api.tokens.name') }}</label>
    <input type="text" id="name" name="name" value="{{ old('name', $token?->name) }}" maxlength="100" placeholder="{{ __('api.tokens.name_placeholder') }}"
        @class(['form-control', 'is-invalid' => $errors->has('name')])>
    @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>

<div class="mb-3">
    <div class="form-label required">{{ __('api.tokens.abilities') }}</div>
    @foreach (\App\Models\ApiToken::ABILITIES as $ability)
        @php($key = str_replace([':', '-'], '_', $ability))
        <label class="form-check">
            <input type="checkbox" class="form-check-input" name="abilities[]" value="{{ $ability }}" @checked(in_array($ability, (array) old('abilities', $current), true))>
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
    <label class="form-label" for="allowed_ips">{{ __('api.tokens.ips') }}</label>
    <textarea id="allowed_ips" name="allowed_ips" rows="3" spellcheck="false" placeholder="203.0.113.10&#10;2001:db8::/64"
        @class(['form-control font-monospace', 'is-invalid' => $errors->has('allowed_ips')])>{{ old('allowed_ips', $currentIps) }}</textarea>
    @error('allowed_ips')<div class="invalid-feedback">{{ $message }}</div>@enderror
    <div class="form-hint">{{ __('api.tokens.ips_hint') }}</div>
</div>
