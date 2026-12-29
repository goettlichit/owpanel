{{-- Server -> Mailcow (E-217): state and update of Mailcow on a Mailcow
     server; the update and its answers run as a task (E-216). --}}
<x-layouts.app :title="__('servers.mailcow.title').' · '.$server->display_name">
    <x-slot:sidebar>
        @include('servers._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('servers.mailcow.title')" :pretitle="$server->display_name" />

    <div class="row row-cards">
        @php($mailcow = $server->app_updates ?? [])
        {{-- A failed check says nothing about the present: no "available" or "up to date" then (E-267). --}}
        @php($mailcowFailed = $server->app_updates_error !== null)
        @php($mailcowUpdate = ! $mailcowFailed && (bool) ($mailcow['update'] ?? false))
        <div class="col-12">
            <x-card :title="__('servers.mailcow.state_title')" :accent="$mailcowUpdate ? 'orange' : 'blue'">
                @if ($mailcow !== [])
                    <x-slot:actions>
                        @if ($mailcowFailed)
                            <span class="badge bg-red-lt">{{ __('servers.updates.mailcow.unknown') }}</span>
                        @elseif ($mailcowUpdate)
                            <span class="badge bg-orange-lt">{{ __('servers.updates.mailcow.available') }}</span>
                        @else
                            <span class="badge bg-green-lt"><x-icon name="circle-check" class="me-1" />{{ __('servers.updates.mailcow.current') }}</span>
                        @endif
                    </x-slot:actions>
                @endif
                <dl class="row">
                    <dt class="col-sm-4">{{ __('servers.updates.mailcow.installed') }}</dt>
                    <dd class="col-sm-8">
                        @if ($mailcow !== [])
                            <code>{{ $mailcow['tag'] ?? $mailcow['commit'] }}</code>
                            <span class="text-secondary small ms-1">{{ __('servers.updates.mailcow.commit', ['commit' => $mailcow['commit'], 'branch' => $mailcow['branch']]) }}@if ($mailcow['date'] ?? null), {{ $mailcow['date'] }}@endif</span>
                        @else
                            <span class="text-secondary">–</span>
                        @endif
                    </dd>
                    <dt class="col-sm-4">{{ __('servers.updates.mailcow.latest') }}</dt>
                    <dd class="col-sm-8">
                        @if ($mailcow !== [])
                            <code>{{ substr($mailcow['latest'], 0, 12) }}</code>
                            @unless ($mailcowFailed)
                                <span class="text-secondary small ms-1">{{ __('servers.updates.mailcow.'.($mailcowUpdate ? 'latest_missing' : 'latest_included')) }}</span>
                            @endunless
                        @else
                            <span class="text-secondary">–</span>
                        @endif
                    </dd>
                    <dt class="col-sm-4">{{ __('servers.updates.mailcow.checked') }}</dt>
                    <dd class="col-sm-8 mb-0">
                        <livewire:mailcow-checked :server="$server" />
                        @if ($server->app_updates_error)
                            @php($message = \Illuminate\Support\Facades\Lang::has('tasks.errors.'.$server->app_updates_error) ? __('tasks.errors.'.$server->app_updates_error) : $server->app_updates_error)
                            <div class="small text-danger">{{ __('servers.updates.automatic.check_error', ['error' => $message]) }}</div>
                        @endif
                        <div class="small text-secondary">{{ __('servers.updates.mailcow.interval') }}</div>
                    </dd>
                </dl>
                @if ($mailcowUpdate)
                    <hr class="my-3">
                    <ol class="mb-0">
                        <li>{{ __('servers.updates.mailcow.step_snapshot') }}</li>
                        <li>{{ __('servers.updates.mailcow.step_update') }}
                            <div class="small text-secondary">{{ __('servers.updates.mailcow.step_update_hint') }}</div>
                        </li>
                        <li>{{ __('servers.updates.mailcow.step_check') }}</li>
                    </ol>
                    <div class="small text-secondary mt-2">
                        {{ __('servers.updates.mailcow.by_hand') }}
                        <code>cd {{ $mailcow['dir'] ?? '/opt/mailcow-dockerized' }} &amp;&amp; ./update.sh</code>
                    </div>
                @endif
                @can('manageSnapshots', $server)
                    <x-slot:footer>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            @can('checkUpdates', $server)
                                <form method="POST" action="{{ route('servers.mailcow.check', $server) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-outline-secondary"><x-icon name="refresh" class="me-1" />{{ __('servers.updates.automatic.check') }}</button>
                                </form>
                            @endcan
                            {{-- update.sh runs as Mailcow ships it, fetching its own newest version first (E-216). --}}
                            @if ($mailcow !== [])
                                @can('upgrade', $server)
                                    <form method="POST" action="{{ route('servers.updates.mailcow', $server) }}"
                                        onsubmit="return confirm(@js(__('servers.updates.mailcow.confirm')))">
                                        @csrf
                                        <button type="submit" @class(['btn', 'btn-primary' => $mailcowUpdate, 'btn-outline-primary' => ! $mailcowUpdate])>
                                            <x-icon name="refresh" class="me-1" />{{ __('servers.updates.mailcow.run') }}
                                        </button>
                                    </form>
                                @endcan
                            @endif
                            @if ($server->snapshot_enabled && \App\Hetzner\HetznerCloud::configured())
                                <form method="POST" action="{{ route('servers.snapshots.store', $server) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-outline-primary"><x-icon name="camera" class="me-1" />{{ __('servers.updates.mailcow.snapshot') }}</button>
                                </form>
                            @else
                                <span class="small text-secondary">{!! __('servers.updates.mailcow.snapshot_off', ['link' => '<a href="'.e(route('servers.snapshots', $server)).'">'.e(__('servers.menu.snapshots')).'</a>']) !!}</span>
                            @endif
                            {{-- Mailcow's own backup lives on Server -> Backups (E-218). --}}
                            @can('manageBackups', $server)
                                <a href="{{ route('servers.backups', $server) }}" class="btn btn-outline-secondary"><x-icon name="database-export" class="me-1" />{{ __('server_backups.mailcow.to_backups') }}</a>
                            @endcan
                        </div>
                    </x-slot:footer>
                @endcan
            </x-card>
        </div>
        <div class="col-12">
            <x-card :title="__('servers.mailcow.debian_title')">
                <p class="text-secondary mb-0">{!! __('servers.mailcow.debian', ['link' => '<a href="'.e(route('servers.updates', $server)).'">'.e(__('servers.menu.updates')).'</a>']) !!}</p>
            </x-card>
        </div>
    </div>
</x-layouts.app>
