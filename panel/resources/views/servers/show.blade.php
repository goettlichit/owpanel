<x-layouts.app :title="$server->display_name">
    <x-slot:sidebar>
        @include('servers._menu')
    </x-slot:sidebar>

    <x-page-header :title="$server->display_name" :pretitle="__('ui.nav.servers')" />

    <x-update-notice :server="$server" :link="true" />

    <div class="row row-cards">
        {{-- What the daily comparison found that the panel does not know (E-214). --}}
        @if (\App\Servers\Leftovers::count($server) > 0)
            <div class="col-12">
                <x-card :title="__('servers.leftovers.title')" tone="warning">
                    <p>{{ __('servers.leftovers.text') }}</p>
                    <dl class="row mb-2">
                        @foreach (\App\Servers\Leftovers::KINDS as $kind)
                            @if (! empty($server->leftovers[$kind]))
                                <dt class="col-sm-4">{{ __('servers.leftovers.kinds.'.$kind) }}</dt>
                                <dd class="col-sm-8">
                                    @foreach ($server->leftovers[$kind] as $name)
                                        <code class="me-2">{{ $name }}</code>
                                    @endforeach
                                </dd>
                            @endif
                        @endforeach
                    </dl>
                    <div class="small text-secondary">
                        {{ __('servers.leftovers.hint') }}
                        {{ __('servers.leftovers.checked') }} <x-time :value="$server->leftovers_checked_at" />
                    </div>
                    @can('checkUpdates', $server)
                        <x-slot:footer>
                            <form method="POST" action="{{ route('servers.leftovers.check', $server) }}">
                                @csrf
                                <button type="submit" class="btn btn-outline-primary"><x-icon name="refresh" class="me-1" />{{ __('servers.leftovers.check') }}</button>
                            </form>
                        </x-slot:footer>
                    @endcan
                </x-card>
            </div>
        @endif
        <div class="col-lg-6">
            <x-card :title="__('servers.system.title')" class="h-100"
                :accent="match ($server->onlineState()) { 'online' => 'green', 'offline' => 'red', default => 'blue' }">
                <x-slot:actions>
                    <x-server-state :server="$server" :detail="false" />
                </x-slot:actions>

                <dl class="row mb-0">
                    <dt class="col-sm-5">{{ __('servers.system.hostname') }}</dt>
                    <dd class="col-sm-7 text-break">{{ $server->hostname ?? __('servers.system.unknown') }}</dd>

                    <dt class="col-sm-5">{{ __('servers.system.os') }}</dt>
                    <dd class="col-sm-7">{{ $server->os_name ?? '–' }}</dd>

                    <dt class="col-sm-5">{{ __('servers.system.kernel') }}</dt>
                    <dd class="col-sm-7">{{ $server->kernel ?? '–' }}</dd>

                    <dt class="col-sm-5">{{ __('servers.system.scripts') }}</dt>
                    <dd class="col-sm-7">
                        {{ $server->scripts_version ?? '–' }}
                        @if ($server->scripts_version !== null && $server->scripts_version !== \App\Support\PanelRelease::installed())
                            <div class="small text-warning">{{ __('servers.system.scripts_differ', ['version' => \App\Support\PanelRelease::installed()]) }}</div>
                            <div class="small text-secondary">{{ __('servers.system.scripts_differ_hint') }}</div>
                        @endif
                    </dd>

                    @if ($server->application())
                        {{-- Docker instead of PHP on an application server (E-219). --}}
                        <dt class="col-sm-5">{{ __('servers.system.docker') }}</dt>
                        <dd class="col-sm-7">
                            @if (is_array($server->docker))
                                {{-- Only "x of y" coloured: green, orange or red (E-229). --}}
                                {{ __('servers.system.docker_version', ['version' => $server->docker['version']]) }},
                                @php([$dockerRunning, $dockerTotal] = $server->dockerCount())
                                @if ($dockerTotal > 0)
                                    {!! __('servers.system.docker_running', ['count' => \App\Models\DockerApp::runningText($dockerRunning, $dockerTotal)]) !!}
                                @else
                                    <span class="text-secondary">{{ __((int) ($server->docker['containers'] ?? 0) > 0 ? 'servers.system.docker_stopped' : 'servers.system.docker_none') }}</span>
                                @endif
                            @else
                                –
                            @endif
                        </dd>
                    @else
                        {{-- PHP versions for websites (E-172). --}}
                        <dt class="col-sm-5">{{ __('servers.system.php') }}</dt>
                        <dd class="col-sm-7">{{ is_array($server->php_versions) && $server->php_versions !== [] ? implode(', ', $server->php_versions) : '–' }}</dd>
                    @endif

                    <dt class="col-sm-5">{{ __('servers.system.release_key') }}</dt>
                    <dd class="col-sm-7">
                        @php($keyMatch = \App\Support\ReleaseKeys::matches($server->release_keys))
                        @forelse ($server->release_keys ?? [] as $fingerprint)
                            <div class="text-break">
                                @if ($keyMatch === true)
                                    <x-icon name="circle-check" class="me-1 text-green" />
                                @elseif ($keyMatch === false)
                                    <x-icon name="circle-x" class="me-1 text-red" />
                                @endif
                                <code>{{ $fingerprint }}</code>
                            </div>
                        @empty
                            {{ $server->release_keys === null ? '–' : __('servers.system.release_key_none') }}
                        @endforelse
                        @if ($keyMatch === true)
                            <div class="small text-green">{{ __('servers.system.release_key_ok') }}</div>
                        @elseif ($keyMatch === false)
                            <div class="small text-red">{{ __('servers.system.release_key_differs') }}</div>
                        @endif
                    </dd>

                    <dt class="col-sm-5">{{ __('servers.system.cores') }}</dt>
                    <dd class="col-sm-7">{{ $server->cpu_cores ?? '–' }}</dd>

                    <dt class="col-sm-5">{{ __('servers.system.booted') }}</dt>
                    <dd class="col-sm-7">
                        @if ($server->booted_at)
                            <x-time :value="$server->booted_at" />
                            <div class="small text-secondary">{{ __('servers.system.uptime', ['time' => $server->booted_at->locale(app()->getLocale())->diffForHumans(syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE)]) }}</div>
                        @else
                            –
                        @endif
                    </dd>

                    @if ($server->services)
                        <dt class="col-sm-5">{{ __('servers.system.services') }}</dt>
                        {{-- System services on the left, PHP-FPM versions on the right, each one below the other. --}}
                        @php($columns = collect($server->services)->partition(fn ($active, $name) => ! str_starts_with((string) $name, 'php')))
                        <dd class="col-sm-7">
                            <div class="d-flex flex-wrap gap-3">
                                @foreach ($columns as $column)
                                    @if ($column->isNotEmpty())
                                        <div class="d-flex flex-column align-items-start gap-1">
                                            @foreach ($column as $name => $active)
                                                <span class="badge {{ $active ? 'bg-green-lt' : 'bg-red-lt' }}" title="{{ $active ? __('servers.system.service_running') : __('servers.system.service_stopped') }}">
                                                    <x-icon :name="$active ? 'circle-check' : 'circle-x'" class="me-1" />{{ $name }}
                                                </span>
                                            @endforeach
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        </dd>
                    @endif

                    <dt class="col-sm-5">{{ __('servers.system.last_seen') }}</dt>
                    <dd class="col-sm-7 mb-0">
                        <x-time :value="$server->last_seen_at" />
                        @if ($server->check_error)
                            <div class="small text-danger">{{ $server->checkErrorMessage() }}</div>
                        @endif
                    </dd>
                </dl>

                <x-slot:footer>
                    <a href="{{ route('servers.load', $server) }}" class="btn btn-outline-primary">
                        <x-icon name="chart-line" class="me-1" />{{ __('servers.system.show_load') }}
                    </a>
                </x-slot:footer>
            </x-card>
        </div>

        <div class="col-lg-6">
            <x-card :title="__('servers.connection.title')" class="h-100">
                <dl class="row mb-0">
                    <dt class="col-sm-5">{{ __('servers.connection.name') }}</dt>
                    <dd class="col-sm-7">{{ $server->name }}</dd>

                    <dt class="col-sm-5">{{ __('servers.connection.kind') }}</dt>
                    <dd class="col-sm-7">{{ __('servers.groups.'.$server->group()) }}</dd>

                    <dt class="col-sm-5">{{ __('servers.connection.ipv4') }}</dt>
                    <dd class="col-sm-7">{{ $server->public_ipv4 ?? '–' }}</dd>

                    <dt class="col-sm-5">{{ __('servers.connection.ipv6') }}</dt>
                    <dd class="col-sm-7">{{ $server->public_ipv6 ?? '–' }}</dd>

                    <dt class="col-sm-5">{{ __('servers.connection.private_ipv4') }}</dt>
                    <dd class="col-sm-7">{{ $server->private_ipv4 ?? '–' }}</dd>

                    <dt class="col-sm-5">{{ __('servers.connection.address') }}</dt>
                    <dd class="col-sm-7">{{ $server->address }}</dd>

                    <dt class="col-sm-5">{{ __('servers.connection.user') }}</dt>
                    <dd class="col-sm-7"><code>{{ config('owpanel.ssh.user') }}</code></dd>

                    <dt class="col-sm-5">{{ __('servers.connection.host_key') }}</dt>
                    <dd class="col-sm-7 mb-0">
                        <code class="small">{{ $server->host_key_fingerprint }}</code>
                        <div class="small text-secondary mt-1">{{ __('servers.connection.host_key_hint') }}</div>
                    </dd>
                </dl>
                {{-- A new machine in place of a lost server (E-210). --}}
                @if (! $server->hostsPanel())
                    @can('create', \App\Models\Server::class)
                        <x-slot:footer>
                            <form method="POST" action="{{ route('servers.rejoin', $server) }}" class="d-flex flex-wrap gap-2 align-items-center">
                                @csrf
                                <button type="submit" class="btn btn-outline-warning"><x-icon name="plug-connected" class="me-1" />{{ __('servers.rejoin.submit') }}</button>
                                <span class="small text-secondary">{{ __('servers.rejoin.hint') }}</span>
                            </form>
                        </x-slot:footer>
                    @endcan
                @endif
            </x-card>
        </div>

        @can('runTest', $server)
            <div class="col-lg-6">
                <form data-ow-busy="{{ __('tasks.busy.test') }}" data-ow-task="panel-test" method="POST" action="{{ route('servers.test', $server) }}" class="h-100">
                    @csrf
                    <x-card :title="__('servers.test.title')" tone="info" class="h-100">
                        <p class="text-secondary">{{ __('servers.test.text') }}</p>
                        <label class="form-check mb-0">
                            <input type="hidden" name="fail" value="0">
                            <input type="checkbox" class="form-check-input" name="fail" value="1">
                            <span class="form-check-label">{{ __('servers.test.fail') }}</span>
                        </label>
                        <x-slot:footer>
                            <button type="submit" class="btn btn-primary">
                                <x-icon name="player-play" class="me-1" />{{ __('servers.test.submit') }}
                            </button>
                        </x-slot:footer>
                    </x-card>
                </form>
            </div>
        @endcan

        {{-- A website server without websites leaves the panel (E-213), an observed server too (E-215). --}}
        @if (! $server->hostsPanel())
            @can('create', \App\Models\Server::class)
                @php($removalRefusal = \App\Servers\ServerRemoval::refusal($server))
                <div class="col-12">
                    <form method="POST" action="{{ route('servers.remove', $server) }}" novalidate>
                        @csrf
                        <x-card :title="__('servers.remove.title')" tone="danger">
                            <p class="text-secondary">{{ __($server->observed() ? 'servers.remove.text_observed' : ($server->application() ? 'servers.remove.text_application' : 'servers.remove.text')) }}</p>
                            @if ($server->removal_state === \App\Servers\ServerRemoval::RUNNING)
                                <div class="alert alert-info mb-0">{{ __('servers.remove.running') }}</div>
                            @else
                                @php($removalDetached = \App\Servers\ServerRemoval::detachedTask($server) !== null)
                                @if ($server->removal_state === \App\Servers\ServerRemoval::FAILED)
                                    <div class="alert alert-danger">
                                        {{ __('servers.remove.failed') }} <code>{{ $server->removal_error }}</code>
                                        @if (str_starts_with((string) $server->removal_error, 'subaccount_failed'))
                                            <div class="mt-1">{{ __('servers.remove.subaccount_retry') }}</div>
                                        @endif
                                        @if ($removalDetached)
                                            <div class="mt-1">{{ __('servers.remove.detached') }}</div>
                                        @endif
                                    </div>
                                @endif
                                @if ($removalRefusal !== null)
                                    <div class="alert alert-warning mb-0">{{ __('servers.remove.refused.'.$removalRefusal) }}</div>
                                @else
                                    @if ($server->backupConfigured())
                                        <label class="form-check">
                                            <input type="hidden" name="backups" value="0">
                                            <input type="checkbox" class="form-check-input" name="backups" value="1" @checked(old('backups') === '1')>
                                            <span class="form-check-label">{{ __('servers.remove.backups', ['account' => $server->backup_account]) }}</span>
                                            <span class="form-check-description">{{ __('servers.remove.backups_hint') }}</span>
                                        </label>
                                    @endif
                                    @if ($server->onlineState() !== 'online' && ! $removalDetached)
                                        <label class="form-check">
                                            <input type="hidden" name="offline" value="0">
                                            <input type="checkbox" @class(['form-check-input', 'is-invalid' => $errors->has('offline')]) name="offline" value="1">
                                            <span class="form-check-label">{{ __('servers.remove.offline') }}</span>
                                            <span class="form-check-description">{{ __($server->observed() ? 'servers.remove.offline_hint_observed' : 'servers.remove.offline_hint') }}</span>
                                            @error('offline')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                        </label>
                                    @endif
                                    <label class="form-label" for="remove-confirm">{{ __('servers.remove.confirm', ['name' => $server->name]) }}</label>
                                    <input type="text" id="remove-confirm" name="confirm" autocomplete="off" spellcheck="false"
                                        @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('confirm')])>
                                    @error('confirm')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                @endif
                            @endif
                            @if ($removalRefusal === null && $server->removal_state !== \App\Servers\ServerRemoval::RUNNING)
                                <x-slot:footer>
                                    <button type="submit" class="btn btn-danger"><x-icon name="trash" class="me-1" />{{ __('servers.remove.submit') }}</button>
                                </x-slot:footer>
                            @endif
                        </x-card>
                    </form>
                </div>
            @endcan
        @endif

    </div>
</x-layouts.app>
