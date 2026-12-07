<x-layouts.app :title="__('apps.domains.title').' · '.$dockerApp->name">
    <x-slot:sidebar>
        @include('apps._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('apps.domains.title')" :pretitle="$dockerApp->name" />

    <div class="row row-cards">
        <div class="col-12">
            <x-card :title="__('apps.domains.title')" :flush="true">
                @if ($domains->isEmpty())
                    <div class="card-body text-secondary">{{ __('apps.domains.empty') }}</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('apps.domains.domain') }}</th>
                                    <th scope="col">{{ __('apps.domains.target') }}</th>
                                    <th scope="col">{{ __('apps.domains.state') }}</th>
                                    <th scope="col">{{ __('apps.domains.certificate') }}</th>
                                    <th scope="col">{{ __('apps.domains.dns') }}</th>
                                    <th scope="col" class="w-1"><span class="visually-hidden">{{ __('apps.domains.actions') }}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($domains as $domain)
                                    @php($check = $dns[$domain->id] ?? null)
                                    <tr>
                                        <td>
                                            @if ($domain->status === App\Models\AppDomain::STATUS_ACTIVE)
                                                <a href="{{ $domain->url() }}" target="_blank" rel="noopener" class="fw-medium">{{ $domain->domain }}</a>
                                            @else
                                                <span class="fw-medium">{{ $domain->domain }}</span>
                                            @endif
                                        </td>
                                        <td class="font-monospace small">{{ $domain->service }}:{{ $domain->port }}
                                            <div class="text-secondary">127.0.0.1:{{ $domain->host_port }}</div></td>
                                        <td>
                                            <x-badge :tone="['active' => 'ok', 'failed' => 'danger'][$domain->status] ?? 'info'">{{ __('apps.domains.statuses.'.$domain->status) }}</x-badge>
                                            @if ($domain->status === App\Models\AppDomain::STATUS_FAILED && $domain->error)
                                                <div class="small text-danger">{{ Illuminate\Support\Facades\Lang::has('tasks.errors.'.$domain->error) ? __('tasks.errors.'.$domain->error) : $domain->error }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($domain->tls)
                                                <x-badge tone="ok">HTTPS</x-badge>
                                                @if ($domain->certificate_expires_at)
                                                    <div class="small text-secondary">{{ __('apps.domains.until', ['date' => $domain->certificate_expires_at->format('d.m.Y')]) }}</div>
                                                @endif
                                            @else
                                                <x-badge tone="neutral">{{ __('apps.domains.no_certificate') }}</x-badge>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($check)
                                                <x-badge :tone="['ok' => 'ok', 'waiting' => 'info', 'missing' => 'danger', 'wrong' => 'danger'][$check['state']] ?? 'neutral'">{{ __('dns.states.'.$check['state']) }}</x-badge>
                                                @foreach ($check['rows'] as $row)
                                                    <div class="small text-secondary font-monospace">{{ $row['type'] }} {{ $row['expected'] }}</div>
                                                @endforeach
                                            @endif
                                        </td>
                                        <td class="text-nowrap">
                                            @can('update', $dockerApp)
                                                <div class="d-flex gap-1">
                                                    @if ($hetzner && $check && $check['state'] !== 'ok' && $check['state'] !== 'waiting')
                                                        <form method="POST" action="{{ route('apps.domains.dns', [$dockerApp, $domain]) }}">
                                                            @csrf
                                                            <button type="submit" class="btn btn-sm btn-outline-secondary">{{ __('apps.domains.set_dns') }}</button>
                                                        </form>
                                                    @endif
                                                    @if ($domain->status !== App\Models\AppDomain::STATUS_REMOVING && (! $domain->tls || $domain->status === App\Models\AppDomain::STATUS_FAILED))
                                                        <form method="POST" action="{{ route('apps.domains.connect', [$dockerApp, $domain]) }}" data-ow-busy="{{ __('apps.domains.busy') }}" data-ow-task="gateway-site">
                                                            @csrf
                                                            <button type="submit" class="btn btn-sm btn-outline-primary" @disabled($busy)>{{ __('apps.domains.connect') }}</button>
                                                        </form>
                                                    @endif
                                                    @if ($domain->status !== App\Models\AppDomain::STATUS_REMOVING)
                                                        <form method="POST" action="{{ route('apps.domains.destroy', [$dockerApp, $domain]) }}" data-ow-busy="{{ __('apps.domains.busy') }}" data-ow-task="gateway-site">
                                                            @csrf
                                                            @method('DELETE')
                                                            <button type="submit" class="btn btn-sm btn-outline-danger" @disabled($busy) aria-label="{{ __('apps.domains.remove', ['domain' => $domain->domain]) }}"><x-icon name="trash" /></button>
                                                        </form>
                                                    @endif
                                                </div>
                                            @endcan
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>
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
