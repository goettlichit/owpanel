<x-layouts.app :title="$dockerApp->name">
    <x-slot:sidebar>
        @include('apps._menu')
    </x-slot:sidebar>

    <x-page-header :title="$dockerApp->name" :pretitle="__('apps.title')">
        <x-slot:actions>
            @can('update', $dockerApp)
                {{-- One form per action, so the spinner shows on the right button (E-152). --}}
                @php($actions = $dockerApp->status === App\Models\DockerApp::STATUS_RUNNING
                    ? ['restart' => ['refresh', 'btn-outline-primary', 'app-control'], 'stop' => ['player-stop', 'btn-outline-danger', 'app-control']]
                    : ['start' => ['player-play', 'btn-primary', 'app-control']])
                <div class="d-flex flex-wrap gap-2">
                    @foreach ($actions + ['refresh' => ['activity', 'btn-outline-secondary', 'app-status']] as $action => [$icon, $class, $script])
                        <form method="POST" action="{{ route('apps.action', $dockerApp) }}" data-ow-busy="{{ __('apps.busy_text.'.$action) }}" data-ow-task="{{ $script }}">
                            @csrf
                            <input type="hidden" name="action" value="{{ $action }}">
                            <button type="submit" class="btn {{ $class }}" @disabled($busy)><x-icon :name="$icon" class="me-1" />{{ __('apps.actions.'.$action) }}</button>
                        </form>
                    @endforeach
                </div>
            @endcan
        </x-slot:actions>
    </x-page-header>

    <div class="row row-cards">
        <div class="col-lg-5">
            <x-card :title="__('apps.show.state')">
                <dl class="row mb-0">
                    <dt class="col-sm-5">{{ __('apps.fields.status') }}</dt>
                    <dd class="col-sm-7">@include('apps._status')</dd>
                    <dt class="col-sm-5">{{ __('apps.show.server') }}</dt>
                    <dd class="col-sm-7"><a href="{{ route('servers.show', $dockerApp->server) }}">{{ $dockerApp->server->display_name }}</a></dd>
                    <dt class="col-sm-5">{{ __('apps.domains.title') }}</dt>
                    <dd class="col-sm-7">
                        @forelse ($dockerApp->domains as $domain)
                            <div><a href="{{ $domain->status === App\Models\AppDomain::STATUS_ACTIVE ? $domain->url() : route('apps.domains', $dockerApp) }}" @if ($domain->status === App\Models\AppDomain::STATUS_ACTIVE) target="_blank" rel="noopener" @endif>{{ $domain->domain }}</a></div>
                        @empty
                            <a href="{{ route('apps.domains', $dockerApp) }}">{{ __('apps.domains.add') }}</a>
                        @endforelse
                    </dd>
                    <dt class="col-sm-5">{{ __('apps.show.directory') }}</dt>
                    <dd class="col-sm-7"><code>/srv/owpanel/apps/{{ $dockerApp->name }}/</code></dd>
                    <dt class="col-sm-5">{{ __('apps.fields.usage') }}</dt>
                    <dd class="col-sm-7"><livewire:app-usage-cell :app="$dockerApp" /></dd>
                    <dt class="col-sm-5">{{ __('apps.show.checked') }}</dt>
                    <dd class="col-sm-7">@if ($dockerApp->checked_at)<x-time :value="$dockerApp->checked_at" />@else – @endif</dd>
                    {{-- Newer images in the registries (E-237). --}}
                    @php($imageUpdates = $dockerApp->imageUpdates())
                    <dt class="col-sm-5">{{ __('apps.show.images') }}</dt>
                    <dd class="col-sm-7">
                        @if (! is_array($dockerApp->images))
                            <span class="text-secondary">{{ __('apps.show.images_none') }}</span>
                        @elseif ($imageUpdates !== [])
                            <span class="text-warning">{{ __('apps.show.images_updates', ['services' => implode(', ', $imageUpdates)]) }}</span>
                        @else
                            <span class="text-success">{{ __('apps.show.images_current') }}</span>
                        @endif
                        @php($unknownImages = count(array_filter((array) $dockerApp->images, fn (array $image): bool => $image['state'] === 'unknown')))
                        @if ($unknownImages > 0)
                            <div class="small text-secondary">{{ trans_choice('apps.show.images_unknown', $unknownImages, ['count' => $unknownImages]) }}</div>
                        @endif
                        <div class="d-flex align-items-center gap-2 small text-secondary">
                            @if ($dockerApp->images_checked_at)
                                <span>{{ __('apps.show.images_checked') }} <x-time :value="$dockerApp->images_checked_at" /></span>
                            @endif
                            @can('update', $dockerApp)
                                <form method="POST" action="{{ route('apps.action', $dockerApp) }}" data-ow-busy="{{ __('apps.busy_text.images') }}" data-ow-task="app-images">
                                    @csrf
                                    <input type="hidden" name="action" value="images">
                                    <button type="submit" class="btn btn-sm btn-link p-0" @disabled($busy)>{{ __('apps.actions.images') }}</button>
                                </form>
                            @endcan
                        </div>
                    </dd>
                    @if ($lastTask)
                        <dt class="col-sm-5">{{ __('apps.show.last_task') }}</dt>
                        <dd class="col-sm-7"><a href="{{ route('tasks.show', $lastTask) }}">{{ __('tasks.scripts.'.$lastTask->script->value) }}</a></dd>
                    @endif
                </dl>
                @if ($imageUpdates !== [])
                    @can('update', $dockerApp)
                        @php($withBackup = $dockerApp->server->backupActive())
                        <div class="alert alert-info mt-3 mb-0">
                            <p class="mb-2">{{ __('apps.show.update_hint') }}@unless ($withBackup) {{ __('apps.show.update_hint_no_backup') }}@endunless</p>
                            <form method="POST" action="{{ route('apps.action', $dockerApp) }}" data-ow-busy="{{ __('apps.busy_text.update') }}" data-ow-task="app-backup app-update"
                                onsubmit="return confirm(@js(__($withBackup ? 'apps.show.update_confirm' : 'apps.show.update_confirm_no_backup', ['name' => $dockerApp->name])))">
                                @csrf
                                <input type="hidden" name="action" value="update">
                                <button type="submit" class="btn btn-primary" @disabled($busy)><x-icon name="download" class="me-1" />{{ __('apps.actions.update') }}</button>
                            </form>
                        </div>
                    @endcan
                @endif
                @if ($dockerApp->status === App\Models\DockerApp::STATUS_FAILED && $dockerApp->error)
                    <div class="alert alert-danger mt-3 mb-0">
                        {{ __('apps.show.error', ['error' => Illuminate\Support\Facades\Lang::has('tasks.errors.'.$dockerApp->error) ? __('tasks.errors.'.$dockerApp->error) : $dockerApp->error]) }}
                    </div>
                @endif
            </x-card>
        </div>
        <div class="col-lg-7">
            <x-card :title="__('apps.fields.services')" :flush="true">
                @if (empty($dockerApp->services))
                    <div class="card-body text-secondary">{{ __('apps.show.no_services') }}</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('apps.show.service') }}</th>
                                    <th scope="col">{{ __('apps.show.state_col') }}</th>
                                    <th scope="col">{{ __('apps.show.since') }}</th>
                                    <th scope="col">{{ __('apps.show.image') }}</th>
                                    @can('update', $dockerApp)
                                        <th scope="col" class="w-1"><span class="visually-hidden">{{ __('apps.show.service_actions') }}</span></th>
                                    @endcan
                                </tr>
                            </thead>
                            {{-- Two lines per container: the state, below it the usage (E-231). --}}
                            @foreach ($dockerApp->services as $service)
                                <tbody class="ow-service-block">
                                    <tr>
                                        <td rowspan="2" class="align-top"><a href="{{ route('apps.logs', [$dockerApp, 'log' => $service['service']]) }}" class="font-monospace">{{ $service['service'] }}</a></td>
                                        <td>
                                            <x-badge :tone="$service['state'] === 'running' ? 'ok' : ($service['state'] === 'exited' && $service['exit_code'] !== 0 ? 'danger' : 'neutral')">{{ $service['state'] ?: '–' }}</x-badge>
                                            @if ($service['health'] !== '')
                                                <x-badge :tone="$service['health'] === 'healthy' ? 'ok' : ($service['health'] === 'unhealthy' ? 'danger' : 'info')">{{ $service['health'] }}</x-badge>
                                            @endif
                                            @if ($service['state'] === 'exited')
                                                <span class="text-secondary small">{{ __('apps.show.exit_code', ['code' => $service['exit_code']]) }}</span>
                                            @endif
                                        </td>
                                        <td class="text-nowrap">@include('apps._since', ['since' => ($service['started_at'] ?? null) ? \Illuminate\Support\Carbon::parse($service['started_at']) : null])</td>
                                        <td class="text-secondary small font-monospace text-break">
                                            {{ $service['image'] }}
                                            @if ($dockerApp->imageState($service['service']) === 'update')
                                                <x-badge tone="warning">{{ __('apps.show.images_states.update') }}</x-badge>
                                            @endif
                                        </td>
                                        @can('update', $dockerApp)
                                            {{-- One container on its own (E-229). --}}
                                            <td class="text-nowrap">
                                                <div class="d-flex gap-1 justify-content-end">
                                                    @foreach ($service['state'] === 'running' ? ['restart' => ['refresh', 'btn-outline-primary'], 'stop' => ['player-stop', 'btn-outline-danger']] : ['start' => ['player-play', 'btn-primary']] as $serviceAction => [$icon, $buttonClass])
                                                        {{-- Without data-ow-task: only the pressed button turns busy. --}}
                                                        <form method="POST" action="{{ route('apps.action', $dockerApp) }}" data-ow-busy="{{ __('apps.busy_text.'.$serviceAction) }}">
                                                            @csrf
                                                            <input type="hidden" name="action" value="{{ $serviceAction }}">
                                                            <input type="hidden" name="service" value="{{ $service['service'] }}">
                                                            <button type="submit" class="btn btn-sm {{ $buttonClass }} btn-icon" title="{{ __('apps.service_title.'.$serviceAction, ['service' => $service['service']]) }}" aria-label="{{ __('apps.service_title.'.$serviceAction, ['service' => $service['service']]) }}" @disabled($busy)><x-icon :name="$icon" /></button>
                                                        </form>
                                                    @endforeach
                                                </div>
                                            </td>
                                        @endcan
                                    </tr>
                                    <tr>
                                        <td colspan="{{ auth()->user()->can('update', $dockerApp) ? 4 : 3 }}" class="pt-0">
                                            <div class="d-flex align-items-baseline gap-2">
                                                <span class="text-secondary small">{{ __('apps.fields.usage') }}</span>
                                                <livewire:app-usage-cell :app="$dockerApp" :service="$service['service']" :key="'usage-'.$dockerApp->id.'-'.$service['service']" />
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            @endforeach
                        </table>
                    </div>
                @endif
            </x-card>
        </div>

        <div class="col-12">
            <form method="POST" action="{{ route('apps.compose', $dockerApp) }}" novalidate data-ow-busy="{{ __('apps.busy_text.deploy') }}" data-ow-task="app-deploy">
                @csrf
                @method('PUT')
                <x-card :title="__('apps.compose.title')">
                    <textarea name="compose" rows="18" spellcheck="false" aria-label="{{ __('apps.compose.title') }}"
                        @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('compose')]) @cannot('update', $dockerApp) readonly @endcannot>{{ old('compose', $dockerApp->compose) }}</textarea>
                    @error('compose')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-hint">{{ __('apps.compose.hint') }}</div>
                    @can('update', $dockerApp)
                        <x-slot:footer>
                            <button type="submit" class="btn btn-primary" @disabled($busy)><x-icon name="device-floppy" class="me-1" />{{ __('apps.compose.submit') }}</button>
                        </x-slot:footer>
                    @endcan
                </x-card>
            </form>
        </div>

        <div class="col-12">
            <x-card :title="__('apps.env.title')">
                @php($variables = $dockerApp->variableCount())
                <p class="text-secondary mb-2">{{ trans_choice('apps.env.count', $variables, ['count' => $variables]) }} {{ __('apps.env.hidden') }}</p>
                <a href="{{ route('apps.env', $dockerApp) }}" class="btn btn-outline-secondary"><x-icon name="key" class="me-1" />{{ __('apps.env.show') }}</a>
            </x-card>
        </div>

        @can('delete', $dockerApp)
            <div class="col-12">
                <form method="POST" action="{{ route('apps.destroy', $dockerApp) }}" novalidate data-ow-busy="{{ __('apps.busy_text.remove') }}" data-ow-task="app-control">
                    @csrf
                    @method('DELETE')
                    <x-card :title="__('apps.remove.title')" tone="danger">
                        <p class="text-secondary">{{ __('apps.remove.text') }}</p>
                        <label class="form-check">
                            <input type="hidden" name="keep_data" value="0">
                            <input type="checkbox" class="form-check-input" name="keep_data" value="1" @checked(old('keep_data') === '1')>
                            <span class="form-check-label">{{ __('apps.remove.keep_data') }}</span>
                        </label>
                        @if ($dockerApp->server->backupActive())
                            {{-- Off by default; kept backups are listed under Server → Backups (E-234). --}}
                            <label class="form-check">
                                <input type="hidden" name="delete_backups" value="0">
                                <input type="checkbox" class="form-check-input" name="delete_backups" value="1" @checked(old('delete_backups') === '1')>
                                <span class="form-check-label">{{ __('apps.remove.delete_backups') }}</span>
                                <span class="form-hint">{{ __('apps.remove.delete_backups_hint') }}</span>
                            </label>
                        @endif
                        <label class="form-label" for="remove-confirm">{{ __('apps.remove.confirm') }}</label>
                        <input type="text" id="remove-confirm" name="confirm" autocomplete="off" spellcheck="false"
                            @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('confirm')])>
                        @error('confirm')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <x-slot:footer>
                            <button type="submit" class="btn btn-danger" @disabled($busy)><x-icon name="trash" class="me-1" />{{ __('apps.remove.submit') }}</button>
                        </x-slot:footer>
                    </x-card>
                </form>
            </div>
        @endcan
    </div>
</x-layouts.app>
