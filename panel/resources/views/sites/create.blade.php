<x-layouts.app :title="__('sites.create')">
    <x-slot:sidebar>
        @include('sites._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('sites.create')" :pretitle="__('sites.title')" />

    @if ($servers->isEmpty())
        <div class="row row-cards">
            <div class="col-lg-6">
                <x-card>
                    <p class="text-secondary mb-0">{{ __('sites.no_server') }}</p>
                </x-card>
            </div>
        </div>
    @else
        {{-- Info box top right (docs/DESIGN.md, "Info-Boxen"). --}}
        <div class="row row-cards align-items-start">
            <div class="col-lg-8">
                <form method="POST" action="{{ route('sites.store') }}" novalidate data-ow-busy="{{ __('sites.form.working') }}">
                    @csrf
                    <x-card :title="__('sites.form.title')">
                        <div class="mb-3">
                            <label class="form-label required" for="domain">{{ __('sites.form.domain') }}</label>
                            <input type="text" id="domain" name="domain" value="{{ old('domain') }}" required autofocus
                                maxlength="253" autocomplete="off" autocapitalize="none" spellcheck="false" inputmode="url"
                                placeholder="example.de" aria-describedby="domain-hint"
                                @class(['form-control', 'is-invalid' => $errors->has('domain')])>
                            @error('domain')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                            <div class="form-hint" id="domain-hint">{{ __('sites.form.domain_hint') }}</div>
                        </div>

                        @if ($servers->count() > 1)
                            <div class="mb-3">
                                <label class="form-label required" for="server">{{ __('sites.form.server') }}</label>
                                {{-- Suggestion by reserve, offline servers greyed out (E-201). --}}
                                <select id="server" name="server" required aria-describedby="server-hint" @class(['form-select', 'is-invalid' => $errors->has('server')])>
                                    <option value="">{{ __('sites.form.server_choose') }}</option>
                                    @foreach ($options as $option)
                                        @php($server = $option['server'])
                                        <option value="{{ $server->id }}" @selected(old('server', $suggested?->id) === $server->id) @disabled($option['offline'])
                                            data-ow-free="{{ $option['free_bytes'] }}">
                                            {{ $server->display_name }} –
                                            @if ($option['offline'])
                                                {{ __('sites.form.server_offline_label') }}
                                            @elseif ($option['reserve'] === null)
                                                {{ __('sites.form.server_no_metrics') }}
                                            @else
                                                {{ __('sites.form.server_reserve', ['reserve' => $option['reserve'], 'disk' => $option['disk'] ?? '–', 'memory' => $option['memory'] ?? '–', 'cpu' => $option['cpu'] ?? '–']) }}
                                            @endif
                                            @if ($suggested?->is($server))
                                                · {{ __('sites.form.server_suggested') }}
                                            @endif
                                        </option>
                                    @endforeach
                                </select>
                                @error('server')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <div class="form-hint" id="server-hint">{{ __('sites.form.server_hint') }}</div>
                                {{-- Less free disk than the customer may still fill (E-201). --}}
                                <div class="form-hint text-warning" x-data="owServerSpace" @change.window="update($event)" x-show="short" x-cloak
                                    data-ow-text="{{ __('sites.form.server_space') }}" x-text="text"></div>
                            </div>
                        @endif

                        {{-- PHP or files only (E-254); the PHP version only for PHP. --}}
                        <div x-data="{ type: @js(old('type', \App\Models\Site::TYPE_PHP)) }">
                        <div class="mb-3">
                            <label class="form-label" for="type">{{ __('sites.form.type') }}</label>
                            <select id="type" name="type" x-model="type" aria-describedby="type-hint" @class(['form-select', 'is-invalid' => $errors->has('type')])>
                                @foreach (\App\Models\Site::TYPES as $siteType)
                                    <option value="{{ $siteType }}" @selected(old('type', \App\Models\Site::TYPE_PHP) === $siteType)>{{ __('sites.form.type_'.$siteType) }}</option>
                                @endforeach
                            </select>
                            @error('type')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                            <div class="form-hint" id="type-hint">{{ __('sites.form.type_hint') }}</div>
                        </div>

                        {{-- PHP version (E-172); the server checks that it has it. --}}
                        <div class="mb-3" x-show="type === 'php'">
                            <label class="form-label" for="php">{{ __('sites.php.label') }}</label>
                            <select id="php" name="php" aria-describedby="php-create-hint" @class(['form-select', 'is-invalid' => $errors->has('php')])>
                                @foreach (config('owpanel.php_versions') as $version)
                                    <option value="{{ $version }}" @selected(old('php', config('owpanel.php_default')) === $version)>
                                        PHP {{ $version }}@if ($version === config('owpanel.php_default')) ({{ __('sites.php.default') }})@endif
                                    </option>
                                @endforeach
                            </select>
                            @error('php')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                            <div class="form-hint" id="php-create-hint">{{ __('sites.php.create_hint') }}</div>
                        </div>
                        </div>

                        {{-- www.<domain> too (E-110), only for main domains like example.de, not for subdomains like shop.example.de (E-120). --}}
                        @php($oldDomain = \App\Sites\Domain::normalize((string) old('domain', '')))
                        @php($oldMain = $oldDomain === null || \App\Models\Site::wwwOffered($oldDomain))
                        <div x-data="owWww" @input.window="domainInput($event)"
                             data-ow-touched="{{ old('www') !== null ? '1' : '0' }}" data-ow-www="{{ $oldMain && old('www', '1') === '1' ? '1' : '0' }}"
                             data-ow-main="{{ $oldMain ? '1' : '0' }}" data-ow-suffixes="{{ json_encode(\App\Sites\Domain::MULTI_PART_SUFFIXES) }}">
                            <label class="form-check mb-1">
                                <input type="hidden" name="www" value="0">
                                <input type="checkbox" class="form-check-input" name="www" value="1" x-model="www" @change="touch()" :disabled="sub"
                                    @checked($oldMain && old('www', '1') === '1') @disabled(! $oldMain) aria-describedby="www-hint" @class(['is-invalid' => $errors->has('www')])>
                                <span class="form-check-label">{{ __('sites.form.www') }}</span>
                            </label>
                            @error('www')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                            <div class="form-hint mb-3" id="www-hint">
                                <span x-show="main" @if (! $oldMain) style="display: none" @endif>{{ __('sites.form.www_hint') }}</span>
                                <span x-show="sub" @if ($oldMain) style="display: none" @endif>{{ __('sites.www.subdomain_off') }}</span>
                            </div>
                        </div>

                        @if ($dnsAvailable)
                            {{-- Create missing A and AAAA records in the Hetzner zone before the certificate (E-116). --}}
                            <label class="form-check mb-1">
                                <input type="hidden" name="dns" value="0">
                                <input type="checkbox" class="form-check-input" name="dns" value="1" @checked(old('dns', '1') === '1') aria-describedby="dns-hint">
                                <span class="form-check-label">{{ __('sites.form.dns') }}</span>
                            </label>
                            <div class="form-hint mb-3" id="dns-hint">{{ __('sites.form.dns_hint') }}</div>
                        @endif

                        <label class="form-check mb-1">
                            <input type="hidden" name="tls" value="0">
                            <input type="checkbox" class="form-check-input" name="tls" value="1" @checked(old('tls', '1') === '1') aria-describedby="tls-hint">
                            <span class="form-check-label">{{ __('sites.form.tls') }}</span>
                        </label>
                        <div class="form-hint" id="tls-hint">{{ __('sites.form.tls_hint') }}</div>

                        {{-- Owner (E-084, E-139): unassigned, administration or a customer. --}}
                        <div class="mt-3">
                            @include('sites._owner-select', ['selected' => (string) old('customer', $preselected ?? ''), 'needed' => $needed])
                        </div>

                        <x-slot:footer>
                            <button type="submit" class="btn btn-primary">
                                <x-icon name="plus" class="me-1" />{{ __('sites.form.submit') }}
                            </button>
                        </x-slot:footer>
                    </x-card>
                </form>
            </div>

            <div class="col-lg-4">
                <x-card :title="__('sites.before.title')" tone="info">
                    <p class="mb-2">{{ __('sites.before.dns') }}</p>
                    {{-- A new website gets its own IPv6 once the gateway takes the prefix (E-206). --}}
                    @php($ownPrefix = \App\Gateway\SiteAddresses::active() !== null && \App\Gateway\SiteAddresses::active() === \App\Gateway\SiteAddresses::wanted() ? \App\Gateway\SiteAddresses::active() : null)
                    @php($ingress = ['A' => \App\Gateway\Ingress::ipv4(), 'AAAA' => $ownPrefix !== null ? __('sites.before.own_ipv6', ['prefix' => $ownPrefix.'::/64']) : \App\Gateway\Ingress::ipv6()])
                    @if (array_filter($ingress) === [])
                        <p class="text-secondary">{{ __('sites.before.dns_unknown') }}</p>
                    @else
                        <ul class="mb-3">
                            @foreach (array_filter($ingress) as $record => $address)
                                <li><code class="text-break">{{ $record }} {{ $address }}</code></li>
                            @endforeach
                        </ul>
                    @endif
                    <p>{{ __('sites.before.firewall') }}</p>
                    <p>{{ __('sites.before.user') }}</p>
                    <p class="mb-0">{{ __('sites.before.root') }}</p>
                </x-card>
            </div>
        </div>
    @endif
</x-layouts.app>
