<x-layouts.app :title="__('settings.ingress.menu')">
    <x-slot:sidebar>
        @include('system._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('settings.ingress.menu')" :pretitle="__('ui.nav.system')" />

    {{-- The gateway takes all visitor requests (E-161); more settings for it follow in milestone 5. --}}
    <div class="row row-cards">
        <div class="col-12">
            <form method="POST" action="{{ route('settings.gateway.update') }}" novalidate>
                @csrf
                @method('PUT')
                <x-card :title="__('settings.ingress.title')">
                    <p class="text-secondary">{{ __('settings.ingress.text') }}</p>
                    <div class="row g-3">
                        @foreach (['ipv4' => [$ingressIpv4, $panelServer?->public_ipv4, '203.0.113.10'], 'ipv6' => [$ingressIpv6, $panelServer?->public_ipv6, '2001:db8::10']] as $family => [$value, $default, $example])
                            <div class="col-md-6">
                                <label class="form-label" for="ingress_{{ $family }}">{{ __('settings.ingress.'.$family) }}</label>
                                <input type="text" id="ingress_{{ $family }}" name="ingress_{{ $family }}" value="{{ old('ingress_'.$family, $value) }}" maxlength="45"
                                    placeholder="{{ $default ?? $example }}" autocomplete="off" spellcheck="false"
                                    @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('ingress_'.$family)])>
                                @error('ingress_'.$family)<div class="invalid-feedback">{{ $message }}</div>@enderror
                                <div class="form-hint">
                                    @if ($default)
                                        {{ __('settings.ingress.default', ['address' => $default]) }}
                                    @else
                                        {{ __('settings.ingress.no_default') }}
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <div class="form-hint mt-2">{{ __('settings.ingress.hint') }}</div>
                    <x-slot:footer>
                        <button type="submit" class="btn btn-primary"><x-icon name="device-floppy" class="me-1" />{{ __('settings.submit') }}</button>
                    </x-slot:footer>
                </x-card>
            </form>
        </div>

        {{-- Own IPv6 per website (E-206): the gateway takes its whole /64. --}}
        <div class="col-12">
            <form method="POST" action="{{ route('settings.gateway.ipv6') }}" novalidate>
                @csrf
                @method('PUT')
                @php
                    $shownPrefix = $siteIpv6Prefix ?? $siteIpv6Default;
                    $ipv6State = ! $siteIpv6 ? 'off' : ($siteIpv6Wanted === null ? 'no_prefix' : ($siteIpv6Active === $siteIpv6Wanted ? 'active' : (($siteIpv6Task?->status?->value) === 'failed' ? 'failed' : 'pending')));
                    $ipv6Tone = ['off' => 'neutral', 'no_prefix' => 'warning', 'active' => 'ok', 'failed' => 'danger', 'pending' => 'info'][$ipv6State];
                @endphp
                <x-card :title="__('settings.site_ipv6.title')">
                    <x-slot:actions>
                        <x-badge :tone="$ipv6Tone">{{ __('settings.site_ipv6.states.'.$ipv6State) }}</x-badge>
                    </x-slot:actions>
                    <p class="text-secondary">{{ __('settings.site_ipv6.text') }}</p>
                    @if ($shownPrefix)
                        <p class="small">{{ __('settings.site_ipv6.example', ['example' => \App\Gateway\SiteAddresses::addressIn($shownPrefix, 'ow38217')]) }}</p>
                    @endif
                    <label class="form-check form-switch mb-3">
                        <input type="hidden" name="site_ipv6" value="0">
                        <input type="checkbox" name="site_ipv6" value="1" class="form-check-input" @checked(old('site_ipv6', $siteIpv6))>
                        <span class="form-check-label">{{ __('settings.site_ipv6.switch') }}</span>
                    </label>
                    <div class="mb-0">
                        <label class="form-label" for="site_ipv6_prefix">{{ __('settings.site_ipv6.prefix') }}</label>
                        <input type="text" id="site_ipv6_prefix" name="site_ipv6_prefix" value="{{ old('site_ipv6_prefix', $siteIpv6Prefix) }}" maxlength="64"
                            placeholder="{{ $siteIpv6Default ? $siteIpv6Default.'::/64' : '2001:db8:1:2::/64' }}" autocomplete="off" spellcheck="false"
                            @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('site_ipv6_prefix')])>
                        @error('site_ipv6_prefix')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-hint">
                            @if ($siteIpv6Default)
                                {{ __('settings.site_ipv6.default', ['prefix' => $siteIpv6Default.'::/64']) }}
                            @else
                                {{ __('settings.site_ipv6.no_default') }}
                            @endif
                        </div>
                    </div>
                    @if ($ipv6State === 'failed' && $siteIpv6Task)
                        <div class="alert alert-danger mt-3 mb-0" role="status">
                            {{ __('settings.site_ipv6.failed') }}
                            <a href="{{ route('tasks.show', $siteIpv6Task) }}">{{ __('settings.site_ipv6.task') }}</a>
                        </div>
                    @endif
                    <div class="form-hint mt-3">{{ __('settings.site_ipv6.hint') }}</div>
                    <x-slot:footer>
                        <button type="submit" class="btn btn-primary"><x-icon name="device-floppy" class="me-1" />{{ __('settings.submit') }}</button>
                    </x-slot:footer>
                </x-card>
            </form>
        </div>
    </div>
</x-layouts.app>
