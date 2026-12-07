<x-layouts.app :title="__('apps.domains.title').' · '.$dockerApp->name">
    <x-slot:sidebar>
        @include('apps._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('apps.domains.title')" :pretitle="$dockerApp->name" />

    <div class="row row-cards">
        <div class="col-12">
            {{-- Reads again every few seconds while a domain is on its way (E-227). --}}
            <livewire:app-domain-list :app="$dockerApp" />
        </div>

        @can('update', $dockerApp)
            <div class="col-lg-8">
                <form method="POST" action="{{ route('apps.domains.store', $dockerApp) }}" novalidate data-ow-busy="{{ __('apps.domains.busy') }}" data-ow-task="app-deploy">
                    @csrf
                    <x-card :title="__('apps.domains.add')">
                        <div class="row g-3">
                            <div class="col-md-12">
                                <label class="form-label required" for="domain">{{ __('apps.domains.domain') }}</label>
                                <input type="text" id="domain" name="domain" value="{{ old('domain') }}" maxlength="253" autocomplete="off" spellcheck="false" placeholder="id.example.de"
                                    @class(['form-control', 'is-invalid' => $errors->has('domain')])>
                                @error('domain')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-6">
                                <label class="form-label required" for="service">{{ __('apps.domains.service') }}</label>
                                @if ($services !== [])
                                    <select id="service" name="service" @class(['form-select', 'font-monospace', 'is-invalid' => $errors->has('service')])>
                                        @foreach ($services as $service)
                                            <option value="{{ $service }}" @selected(old('service') === $service)>{{ $service }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <input type="text" id="service" name="service" value="{{ old('service') }}" autocomplete="off" spellcheck="false"
                                        @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('service')])>
                                @endif
                                @error('service')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-6">
                                <label class="form-label required" for="port">{{ __('apps.domains.port') }}</label>
                                <input type="number" id="port" name="port" value="{{ old('port', 80) }}" min="1" max="65535"
                                    @class(['form-control', 'is-invalid' => $errors->has('port')])>
                                @error('port')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                <div class="form-hint">{{ __('apps.domains.port_hint') }}</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label required" for="body">{{ __('apps.domains.body') }}</label>
                                <input type="number" id="body" name="body" value="{{ old('body', 100) }}" min="1" max="9999"
                                    @class(['form-control', 'is-invalid' => $errors->has('body')])>
                                @error('body')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-6">
                                <label class="form-label required" for="timeout">{{ __('apps.domains.timeout') }}</label>
                                <input type="number" id="timeout" name="timeout" value="{{ old('timeout', 300) }}" min="1" max="86400"
                                    @class(['form-control', 'is-invalid' => $errors->has('timeout')])>
                                @error('timeout')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-12">
                                <label class="form-check">
                                    <input type="hidden" name="tls" value="0">
                                    <input type="checkbox" class="form-check-input" name="tls" value="1" @checked(old('tls', '1') === '1')>
                                    <span class="form-check-label">{{ __('apps.domains.tls') }}</span>
                                </label>
                                @if ($hetzner)
                                    <label class="form-check mb-0">
                                        <input type="hidden" name="dns" value="0">
                                        <input type="checkbox" class="form-check-input" name="dns" value="1" @checked(old('dns', '1') === '1')>
                                        <span class="form-check-label">{{ __('apps.domains.dns_create') }}</span>
                                    </label>
                                @endif
                            </div>
                        </div>
                        <x-slot:footer>
                            <button type="submit" class="btn btn-primary" @disabled($busy)><x-icon name="world-plus" class="me-1" />{{ __('apps.domains.submit') }}</button>
                        </x-slot:footer>
                    </x-card>
                </form>
            </div>
            <div class="col-lg-4">
                <x-card :title="__('apps.domains.about_title')">
                    <p class="text-secondary mb-0">{{ __('apps.domains.about') }}</p>
                </x-card>
            </div>
        @endcan
    </div>
</x-layouts.app>
