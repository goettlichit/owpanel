<x-layouts.app :title="__('server_backups.orphans.title')">
    <x-slot:sidebar>
        @include('apps._area-menu')
    </x-slot:sidebar>

    <x-page-header :title="__('server_backups.orphans.title')" :pretitle="__('apps.title')" />

    {{-- All application servers at one place (E-235). --}}
    <p class="text-secondary">{{ __('server_backups.orphans.text') }}</p>
    @error('name')<div class="alert alert-danger">{{ $message }}</div>@enderror
    @forelse ($servers as $server)
        <x-card :title="$server->display_name" :flush="true" class="mb-3">
            @if ($server->backupActive())
                <livewire:orphan-app-backups :server="$server" :key="'orphans-'.$server->id" />
            @else
                <div class="card-body text-secondary">
                    {{ __('apps.backups.not_ready') }}
                    <a href="{{ route('servers.backups', $server) }}">{{ __('apps.backups.setup', ['server' => $server->display_name]) }}</a>
                </div>
            @endif
        </x-card>
    @empty
        <x-card><p class="text-secondary mb-0">{{ __('apps.orphans_none') }}</p></x-card>
    @endforelse
</x-layouts.app>
