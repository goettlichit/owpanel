<div>
    @if ($error)
        <div class="card-body text-danger">{{ __('backups.list.error', ['error' => \Illuminate\Support\Facades\Lang::has('tasks.errors.'.$error) ? __('tasks.errors.'.$error) : $error]) }}</div>
    @elseif ($apps === [])
        <div class="card-body text-secondary">{{ __('server_backups.orphans.empty') }}</div>
    @else
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('apps.fields.project') }}</th>
                        <th scope="col">{{ __('server_backups.orphans.count') }}</th>
                        <th scope="col">{{ __('server_backups.orphans.latest') }}</th>
                        <th scope="col"><span class="visually-hidden">{{ __('server_backups.orphans.delete') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($apps as $app)
                        <tr wire:key="orphan-{{ $app['name'] }}">
                            <td class="font-monospace">{{ $app['name'] }}</td>
                            <td>{{ (int) ($app['count'] ?? 0) }}</td>
                            <td>@if (! empty($app['latest']))<x-time :value="\Illuminate\Support\Carbon::parse($app['latest'])" />@endif</td>
                            <td class="text-end">
                                @php($recover = $recovered[$app['name']] ?? null)
                                @if (in_array($app['name'], $deleting, true))
                                    <span class="text-secondary small"><span class="spinner-border spinner-border-sm me-1" role="status"></span>{{ __('server_backups.orphans.deleting') }}</span>
                                @elseif (in_array($recover, [\App\Enums\TaskStatus::Pending, \App\Enums\TaskStatus::Running], true))
                                    <span class="text-secondary small"><span class="spinner-border spinner-border-sm me-1" role="status"></span>{{ __('server_backups.orphans.recovering') }}</span>
                                @else
                                    <div class="d-flex flex-wrap gap-2 justify-content-end align-items-center">
                                        @if ($recover === \App\Enums\TaskStatus::Succeeded)
                                            {{-- The directory is back: take it over like a kept one (E-226, E-235). --}}
                                            <form method="POST" action="{{ route('apps.adopt') }}">
                                                @csrf
                                                <input type="hidden" name="name" value="{{ $app['name'] }}">
                                                <input type="hidden" name="server" value="{{ $server->id }}">
                                                <button type="submit" class="btn btn-sm btn-primary text-nowrap">
                                                    <x-icon name="folder-down" class="me-1" />{{ __('server_backups.orphans.adopt') }}
                                                </button>
                                            </form>
                                        @else
                                            {{-- The newest backup back into its directory (E-235). --}}
                                            <form method="POST" action="{{ route('servers.backups.apps.recover', $server) }}" data-ow-busy="{{ __('server_backups.orphans.recovering') }}" data-ow-task="app-recover">
                                                @csrf
                                                <input type="hidden" name="name" value="{{ $app['name'] }}">
                                                <button type="submit" class="btn btn-sm btn-outline-primary text-nowrap">
                                                    <x-icon name="restore" class="me-1" />{{ __('server_backups.orphans.recover') }}
                                                </button>
                                            </form>
                                        @endif
                                        {{-- All backups of the app, after typing its name (E-234). --}}
                                        <form method="POST" action="{{ route('servers.backups.apps.destroy', $server) }}" data-ow-busy="{{ __('server_backups.orphans.deleting') }}" class="d-flex gap-2">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="name" value="{{ $app['name'] }}">
                                            <input type="text" name="confirm" class="form-control form-control-sm font-monospace w-auto" autocomplete="off" spellcheck="false"
                                                placeholder="{{ $app['name'] }}" aria-label="{{ __('server_backups.orphans.confirm', ['name' => $app['name']]) }}" title="{{ __('server_backups.orphans.confirm', ['name' => $app['name']]) }}" required>
                                            <button type="submit" class="btn btn-sm btn-outline-danger text-nowrap">
                                                <x-icon name="trash" class="me-1" />{{ __('server_backups.orphans.delete') }}
                                            </button>
                                        </form>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
