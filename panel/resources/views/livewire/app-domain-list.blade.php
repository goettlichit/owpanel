{{-- Domains of a Docker app with their progress (App\Livewire\AppDomainList, E-227). --}}
<div @if ($settling) wire:poll.3s @endif>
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
                            @php($step = $steps[$domain->id] ?? null)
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
                                    <x-badge :tone="['active' => 'ok', 'failed' => 'danger', 'waiting_dns' => 'warning'][$domain->status] ?? 'info'">{{ __('apps.domains.statuses.'.$domain->status) }}</x-badge>
                                    @if ($step)
                                        <div class="small text-secondary">
                                            <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>{{ __('apps.domains.steps.'.$step) }}
                                            @if ($step === 'dns' && $domain->dns_wait_since)
                                                · <span class="font-monospace" data-ow-uptime="{{ $domain->dns_wait_since->toIso8601String() }}">{{ App\Models\DockerApp::uptime($domain->dns_wait_since) }}</span>
                                            @endif
                                        </div>
                                    @endif
                                    @if ($domain->error && in_array($domain->status, [App\Models\AppDomain::STATUS_FAILED, App\Models\AppDomain::STATUS_ACTIVE], true))
                                        <div @class(['small', 'text-danger' => $domain->status === App\Models\AppDomain::STATUS_FAILED, 'text-warning' => $domain->status !== App\Models\AppDomain::STATUS_FAILED])>{{ Illuminate\Support\Facades\Lang::has('apps.domains.errors.'.$domain->error) ? __('apps.domains.errors.'.$domain->error) : (Illuminate\Support\Facades\Lang::has('tasks.errors.'.$domain->error) ? __('tasks.errors.'.$domain->error) : $domain->error) }}</div>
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
                                        @foreach ($check['rows'] ?? [] as $row)
                                            <div class="small font-monospace {{ ['ok' => 'text-success', 'waiting' => 'text-success', 'missing' => 'text-danger', 'wrong' => 'text-danger'][$row['state']] ?? 'text-secondary' }}">{{ $row['type'] }} {{ $row['expected'] }}</div>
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
                                            @if (! $domain->settling() && (! $domain->tls || $domain->status === App\Models\AppDomain::STATUS_FAILED))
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
