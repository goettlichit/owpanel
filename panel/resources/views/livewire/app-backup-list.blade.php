<div>
    @if ($answer === null)
        <div class="card-body text-secondary">{{ __('apps.backups.not_ready') }}</div>
    @elseif (isset($answer['error']))
        <div class="card-body text-danger">{{ __('backups.list.error', ['error' => \Illuminate\Support\Facades\Lang::has('tasks.errors.'.$answer['error']) ? __('tasks.errors.'.$answer['error']) : $answer['error']]) }}</div>
    @elseif ($answer['snapshots'] === [])
        <div class="card-body text-secondary">{{ __('backups.list.empty') }}</div>
    @else
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('settings.panel_backup.id') }}</th>
                        <th scope="col">{{ __('backups.list.kind') }}</th>
                        <th scope="col">{{ __('backups.list.time') }}</th>
                        <th scope="col">{{ __('server_backups.mailcow.size') }}</th>
                        <th scope="col"><span class="visually-hidden">{{ __('apps.backups.restore') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($page as $snapshot)
                        <tr wire:key="app-backup-{{ $snapshot['id'] }}">
                            <td><code>{{ $snapshot['id'] }}</code></td>
                            <td>
                                @php($tone = ['manual' => 'green', 'restore' => 'orange', 'update' => 'purple'][$snapshot['kind']] ?? 'blue')
                                <span class="badge bg-{{ $tone }}-lt">{{ __('backups.kinds.'.$snapshot['kind']) }}</span>
                            </td>
                            <td>@if ($snapshot['time'])<x-time :value="\Illuminate\Support\Carbon::parse($snapshot['time'])" />@endif</td>
                            <td class="text-secondary">{{ $snapshot['size'] !== null ? \Illuminate\Support\Number::fileSize((int) $snapshot['size'], 1) : '–' }}</td>
                            <td class="text-end">
                                <div class="d-flex gap-1 justify-content-end">
                                    {{-- Puts back data/ after a safety backup (E-233). --}}
                                    <form method="POST" action="{{ route('apps.backups.restore', $dockerApp) }}" data-ow-busy="{{ __('apps.backups.restoring') }}"
                                        onsubmit="return confirm(@js(__('apps.backups.restore_confirm', ['name' => $dockerApp->name])))">
                                        @csrf
                                        <input type="hidden" name="snapshot" value="{{ $snapshot['id'] }}">
                                        <button type="submit" class="btn btn-sm btn-outline-warning" @disabled($busy)>
                                            <x-icon name="history" class="me-1" />{{ __('apps.backups.restore') }}
                                        </button>
                                    </form>
                                    {{-- One backup, for good (E-238). --}}
                                    <form method="POST" action="{{ route('apps.backups.destroy', $dockerApp) }}" data-ow-busy="{{ __('apps.backups.deleting') }}"
                                        onsubmit="return confirm(@js(__('apps.backups.delete_confirm', ['id' => $snapshot['id']])))">
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="snapshot" value="{{ $snapshot['id'] }}">
                                        <button type="submit" class="btn btn-sm btn-outline-danger btn-icon" title="{{ __('apps.backups.delete') }}" aria-label="{{ __('apps.backups.delete') }}" @disabled($busy)>
                                            <x-icon name="trash" />
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($pages > 1)
            <div class="card-footer d-flex align-items-center justify-content-between gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="newer" @disabled($current <= 1)>
                    <x-icon name="chevron-left" class="me-1" />{{ __('backups.list.newer') }}
                </button>
                <span class="small text-secondary">{{ __('backups.list.page', ['page' => $current, 'pages' => $pages]) }}</span>
                <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="older" @disabled($current >= $pages)>
                    {{ __('backups.list.older') }}<x-icon name="chevron-right" class="ms-1" />
                </button>
            </div>
        @endif
    @endif
</div>
