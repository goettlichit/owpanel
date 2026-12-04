<div>
    @if ($answer === null)
        <div class="card-body text-secondary">{{ __('server_backups.mailcow.not_ready') }}</div>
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
                        <th scope="col"><span class="visually-hidden">{{ __('server_backups.mailcow.restore') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($page as $snapshot)
                        <tr wire:key="mailcow-{{ $snapshot['id'] }}">
                            <td><code>{{ $snapshot['id'] }}</code></td>
                            <td>
                                @php($tone = ['manual' => 'green', 'restore' => 'orange'][$snapshot['kind']] ?? 'blue')
                                <span class="badge bg-{{ $tone }}-lt">{{ __('backups.kinds.'.$snapshot['kind']) }}</span>
                            </td>
                            <td>@if ($snapshot['time'])<x-time :value="\Illuminate\Support\Carbon::parse($snapshot['time'])" />@endif</td>
                            <td class="text-secondary">{{ $snapshot['size'] !== null ? \Illuminate\Support\Number::fileSize((int) $snapshot['size'], 1) : '–' }}</td>
                            <td class="text-end">
                                {{-- Restoring stops Mailcow; backup_and_restore.sh asks first (E-218). --}}
                                <form method="POST" action="{{ route('servers.backups.mailcow.restore', [$server, $snapshot['id']]) }}"
                                    onsubmit="return confirm(@js(__('server_backups.mailcow.restore_confirm')))">
                                    @csrf
                                    <input type="hidden" name="confirm" value="1">
                                    <button type="submit" class="btn btn-sm btn-outline-warning">
                                        <x-icon name="history" class="me-1" />{{ __('server_backups.mailcow.restore') }}
                                    </button>
                                </form>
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
