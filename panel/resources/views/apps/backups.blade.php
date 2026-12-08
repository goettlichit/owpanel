<x-layouts.app :title="__('apps.backups.title').' · '.$dockerApp->name">
    <x-slot:sidebar>
        @include('apps._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('apps.backups.title')" :pretitle="$dockerApp->name">
        <x-slot:actions>
            @if ($active)
                <form method="POST" action="{{ route('apps.backups.store', $dockerApp) }}" data-ow-busy="{{ __('apps.backups.running') }}" data-ow-task="app-backup">
                    @csrf
                    <button type="submit" class="btn btn-primary" @disabled($busy)>
                        <x-icon name="database-export" class="me-1" />{{ __('apps.backups.now') }}
                    </button>
                </form>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div class="row row-cards">
        <div class="col-lg-8">
            <x-card :title="__('apps.backups.list')" :flush="true">
                @if (! $active)
                    <div class="card-body">
                        <p class="mb-2">{{ __('apps.backups.not_ready') }}</p>
                        <a href="{{ route('servers.backups', $server) }}">{{ __('apps.backups.setup', ['server' => $server->display_name]) }}</a>
                    </div>
                @else
                    <livewire:app-backup-list :app="$dockerApp" />
                @endif
            </x-card>
        </div>

        <div class="col-lg-4">
            <form method="POST" action="{{ route('apps.backups.settings', $dockerApp) }}" novalidate>
                @csrf
                @method('PUT')
                <x-card :title="__('apps.backups.settings')">
                    <input type="hidden" name="backup_enabled" value="0">
                    <label class="form-check">
                        <input type="checkbox" class="form-check-input" name="backup_enabled" value="1" @checked($dockerApp->backup_enabled)>
                        <span class="form-check-label">{{ __('apps.backups.enabled') }}</span>
                        <span class="form-hint">{{ __('apps.backups.enabled_hint', ['server' => $server->display_name]) }}</span>
                    </label>
                    <input type="hidden" name="backup_stop" value="0">
                    <label class="form-check mt-3">
                        <input type="checkbox" class="form-check-input" name="backup_stop" value="1" @checked($dockerApp->backup_stop)>
                        <span class="form-check-label">{{ __('apps.backups.stop') }}</span>
                        <span class="form-hint">{{ __('apps.backups.stop_hint') }}</span>
                    </label>
                    @if ($last)
                        <div class="mt-3">
                            <livewire:task-badge :task="$last" :label="__('apps.backups.last')" :key="$last->id" />
                        </div>
                    @endif
                    <x-slot:footer>
                        <button type="submit" class="btn btn-primary">{{ __('apps.backups.save') }}</button>
                    </x-slot:footer>
                </x-card>
            </form>

            <x-card :title="__('apps.backups.about_title')" class="mt-3">
                <p class="text-secondary mb-0">{{ __('apps.backups.about') }}</p>
            </x-card>
        </div>
    </div>

</x-layouts.app>
