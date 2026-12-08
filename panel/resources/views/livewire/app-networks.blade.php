<div>
    @if ($error)
        <x-card>
            <p class="text-danger mb-2">{{ __('apps.networks.error', ['error' => \Illuminate\Support\Facades\Lang::has('tasks.errors.'.$error) ? __('tasks.errors.'.$error) : $error]) }}</p>
            <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="reload"><x-icon name="refresh" class="me-1" />{{ __('apps.networks.reload') }}</button>
        </x-card>
    @else
        {{-- host and none have neither addresses nor a subnet of their own. --}}
        @php($shown = array_values(array_filter($networks, fn ($network) => ! in_array($network['driver'], ['host', 'null'], true))))
        <div class="d-flex align-items-center gap-2 mb-3">
            <span class="text-secondary small me-auto">{{ __('apps.networks.hint') }}</span>
            <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="reload" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="reload"><x-icon name="refresh" class="me-1" /></span>
                <span wire:loading wire:target="reload" class="spinner-border spinner-border-sm me-1" role="status"></span>
                {{ __('apps.networks.reload') }}
            </button>
        </div>
        <div class="row row-cards">
            @forelse ($shown as $network)
                @php($ipv6 = collect($network['containers'])->contains(fn ($container) => $container['ipv6'] !== ''))
                <div class="col-12" wire:key="network-{{ $network['name'] }}">
                    <x-card :flush="true" :accent="$network['project'] !== '' ? 'blue' : 'green'">
                        <x-slot:title>
                            <span class="font-monospace">{{ $network['name'] }}</span>
                        </x-slot:title>
                        <x-slot:actions>
                            @if ($network['project'] !== '')
                                @if (isset($apps[$network['project']]))
                                    <a href="{{ route('apps.show', $apps[$network['project']]) }}" class="badge bg-blue-lt">{{ __('apps.networks.project', ['name' => $network['project']]) }}</a>
                                @else
                                    <x-badge tone="warning">{{ __('apps.networks.project_unknown', ['name' => $network['project']]) }}</x-badge>
                                @endif
                            @else
                                <x-badge tone="neutral">{{ __('apps.networks.docker') }}</x-badge>
                            @endif
                            @if ($network['internal'])
                                <x-badge tone="info">{{ __('apps.networks.internal') }}</x-badge>
                            @endif
                        </x-slot:actions>
                        <div class="card-body py-2">
                            <dl class="row mb-0 small">
                                <dt class="col-sm-3">{{ __('apps.networks.driver') }}</dt>
                                <dd class="col-sm-9 mb-1">{{ $network['driver'] ?: '–' }}</dd>
                                @forelse ($network['subnets'] as $subnet)
                                    <dt class="col-sm-3">{{ __('apps.networks.subnet') }}</dt>
                                    <dd class="col-sm-9 mb-1 font-monospace">{{ $subnet['subnet'] }}@if ($subnet['gateway'] !== '') <span class="text-secondary">· {{ __('apps.networks.gateway') }}</span> {{ $subnet['gateway'] }}@endif</dd>
                                @empty
                                    <dt class="col-sm-3">{{ __('apps.networks.subnet') }}</dt>
                                    <dd class="col-sm-9 mb-1">–</dd>
                                @endforelse
                            </dl>
                        </div>
                        @if ($network['containers'] === [])
                            <div class="card-body border-top py-2 text-secondary small">{{ __('apps.networks.no_containers') }}</div>
                        @else
                            <div class="table-responsive border-top">
                                <table class="table table-vcenter card-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('apps.networks.container') }}</th>
                                            <th scope="col">{{ __('apps.networks.service') }}</th>
                                            <th scope="col">IPv4</th>
                                            @if ($ipv6)
                                                <th scope="col">IPv6</th>
                                            @endif
                                            <th scope="col">{{ __('apps.networks.ports') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($network['containers'] as $container)
                                            <tr>
                                                <td class="font-monospace small text-break">{{ $container['name'] ?: '–' }}</td>
                                                <td>
                                                    @if ($container['project'] !== '' && isset($apps[$container['project']]) && $container['service'] !== '')
                                                        <a href="{{ route('apps.logs', [$apps[$container['project']], 'log' => $container['service']]) }}" class="font-monospace">{{ $container['service'] }}</a>
                                                        <span class="text-secondary small">{{ $container['project'] }}</span>
                                                    @else
                                                        <span class="font-monospace">{{ $container['service'] ?: '–' }}</span>
                                                    @endif
                                                </td>
                                                <td class="font-monospace">{{ $container['ipv4'] ?: '–' }}</td>
                                                @if ($ipv6)
                                                    <td class="font-monospace small">{{ $container['ipv6'] ?: '–' }}</td>
                                                @endif
                                                <td class="font-monospace small">
                                                    @forelse ($container['ports'] as $port)
                                                        <div>{{ $port }}</div>
                                                    @empty
                                                        <span class="text-secondary">{{ __('apps.networks.no_ports') }}</span>
                                                    @endforelse
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </x-card>
                </div>
            @empty
                <div class="col-12"><x-card><p class="text-secondary mb-0">{{ __('apps.networks.none') }}</p></x-card></div>
            @endforelse
        </div>
    @endif
</div>
