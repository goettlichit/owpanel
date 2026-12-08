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
                                @if (in_array($app['name'], $deleting, true))
                                    <span class="text-secondary small"><span class="spinner-border spinner-border-sm me-1" role="status"></span>{{ __('server_backups.orphans.deleting') }}</span>
                                @else
                                    {{-- All backups of the app, after typing its name (E-234). --}}
                                    <form method="POST" action="{{ route('servers.backups.apps.destroy', $server) }}" data-ow-busy="{{ __('server_backups.orphans.deleting') }}" class="d-flex gap-2 justify-content-end">
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="name" value="{{ $app['name'] }}">
                                        <input type="text" name="confirm" class="form-control form-control-sm font-monospace w-auto" autocomplete="off" spellcheck="false"
                                            placeholder="{{ $app['name'] }}" aria-label="{{ __('server_backups.orphans.confirm', ['name' => $app['name']]) }}" title="{{ __('server_backups.orphans.confirm', ['name' => $app['name']]) }}" required>
                                        <button type="submit" class="btn btn-sm btn-outline-danger text-nowrap">
                                            <x-icon name="trash" class="me-1" />{{ __('server_backups.orphans.delete') }}
                                        </button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
