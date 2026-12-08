<x-layouts.app :title="__('backups.title')">
    <x-slot:sidebar>
        @include('sites._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('backups.title')" :pretitle="__('ui.nav.sites')" />

    {{-- The backups of the websites of all servers at one place (E-236). --}}
    @forelse ($servers as $server)
        <h3 class="mb-3 @unless ($loop->first) mt-5 @endunless">
            <a href="{{ route('servers.backups', $server) }}" class="text-reset">{{ $server->display_name }}</a>
        </h3>
        @if ($server->backupActive())
            <x-card :title="__('server_backups.sites')" :flush="true">
                <livewire:server-site-backups :server="$server" :key="'site-backups-'.$server->id" />
            </x-card>
        @else
            <x-card>
                <p class="text-secondary mb-2">{{ __('apps.backups.not_ready') }}</p>
                <a href="{{ route('servers.backups', $server) }}">{{ __('apps.backups.setup', ['server' => $server->display_name]) }}</a>
            </x-card>
        @endif
    @empty
        <x-card><p class="text-secondary mb-0">{{ __('server_backups.sites_none') }}</p></x-card>
    @endforelse
</x-layouts.app>
