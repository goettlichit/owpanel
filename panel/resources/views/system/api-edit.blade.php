<x-layouts.app :title="__('api.tokens.edit_title', ['name' => $token->name])">
    <x-slot:sidebar>
        @include('system._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('api.tokens.edit_title', ['name' => $token->name])" :pretitle="__('api.title')" />

    <div class="row row-cards">
        <div class="col-lg-6">
            {{-- The token itself stays; only what it may do changes (E-264). --}}
            <form method="POST" action="{{ route('settings.api.tokens.update', $token) }}" novalidate>
                @csrf
                @method('PUT')
                <x-card :title="__('api.tokens.edit_card')" tone="warning">
                    @include('system._api-token-fields', ['token' => $token])

                    <div>
                        <div class="form-label">{{ __('api.tokens.columns.expires') }}</div>
                        <div>
                            @if ($token->expires_at === null)
                                {{ __('api.tokens.never') }}
                            @else
                                <x-time :value="$token->expires_at" />
                            @endif
                        </div>
                        <div class="form-hint">{{ __('api.tokens.edit_expiry_hint') }}</div>
                    </div>

                    <x-slot:footer>
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-warning"><x-icon name="device-floppy" class="me-1" />{{ __('api.tokens.save') }}</button>
                            <a href="{{ route('settings.api') }}" class="btn btn-outline-secondary">{{ __('api.tokens.cancel') }}</a>
                        </div>
                    </x-slot:footer>
                </x-card>
            </form>
        </div>

        <div class="col-lg-6">
            <x-card :title="__('api.tokens.edit_info_title')" tone="info">
                <p>{{ __('api.tokens.edit_info') }}</p>
                <dl class="row mb-0">
                    <dt class="col-sm-5">{{ __('api.tokens.token') }}</dt>
                    <dd class="col-sm-7 font-monospace">{{ \App\Models\ApiToken::PREFIX }}…{{ $token->hint }}</dd>
                    <dt class="col-sm-5">{{ __('api.tokens.columns.used') }}</dt>
                    <dd class="col-sm-7 mb-0">
                        @if ($token->last_used_at)
                            <x-time :value="$token->last_used_at" /> · {{ $token->last_used_ip }}
                        @else
                            {{ __('api.tokens.unused') }}
                        @endif
                    </dd>
                </dl>
            </x-card>
        </div>
    </div>
</x-layouts.app>
