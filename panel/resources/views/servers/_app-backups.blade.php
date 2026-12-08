{{-- Needs $server, $apps and $appTasks. --}}
{{--
    Backups of the Docker apps of an application server (E-233, E-234):
    the projects with their settings and last backup, then the backups of
    projects that are gone. Server -> Backups and Apps -> Backups.
--}}
<x-card :title="__('server_backups.apps.title')" :flush="true">
    <div class="card-body pb-0"><p class="text-secondary small">{{ __('server_backups.apps.text') }}</p></div>
    @if ($apps->isEmpty())
        <div class="card-body text-secondary">{{ __('server_backups.apps.empty') }}</div>
    @else
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead>
                    <tr>
                        <th scope="col">{{ __('apps.fields.project') }}</th>
                        <th scope="col">{{ __('server_backups.apps.schedule') }}</th>
                        <th scope="col">{{ __('server_backups.apps.mode') }}</th>
                        <th scope="col">{{ __('apps.backups.last') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($apps as $dockerApp)
                        <tr>
                            <td><a href="{{ route('apps.backups', $dockerApp) }}">{{ $dockerApp->name }}</a></td>
                            <td>
                                <x-badge :tone="$dockerApp->backup_enabled ? 'ok' : 'neutral'">{{ __($dockerApp->backup_enabled ? 'server_backups.apps.included' : 'server_backups.apps.excluded') }}</x-badge>
                            </td>
                            <td class="text-secondary">{{ __($dockerApp->backup_stop ? 'server_backups.apps.stopped' : 'server_backups.apps.live') }}</td>
                            <td>
                                @if ($task = $appTasks[$dockerApp->id])
                                    <livewire:task-badge :task="$task" :label="__('backups.last')" :key="'app-task-'.$task->id" />
                                @else
                                    <span class="text-secondary">–</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-card>
@if ($server->backupActive())
    <x-card :title="__('server_backups.orphans.title')" :flush="true" class="mt-3">
        <div class="card-body pb-0">
            <p class="text-secondary small">{{ __('server_backups.orphans.text') }}</p>
            {{-- "Take over" reports here when the directory cannot be read (E-235). --}}
            @error('name')<div class="alert alert-danger">{{ $message }}</div>@enderror
        </div>
        <livewire:orphan-app-backups :server="$server" />
    </x-card>
@endif
