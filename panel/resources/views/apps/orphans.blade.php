<x-layouts.app :title="__('apps.backups.title')">
    <x-slot:sidebar>
        @include('apps._area-menu')
    </x-slot:sidebar>

    <x-page-header :title="__('apps.backups.title')" :pretitle="__('apps.title')" />

    {{-- The backups of the apps of all application servers at one place (E-235). --}}
    @forelse ($servers as $entry)
        @php(['server' => $server, 'apps' => $apps, 'appTasks' => $appTasks] = $entry)
        <h3 class="mb-3 @unless ($loop->first) mt-5 @endunless">
            <a href="{{ route('servers.backups', $server) }}" class="text-reset">{{ $server->display_name }}</a>
        </h3>
        @if ($server->backupActive())
            @include('servers._app-backups')
        @else
            <x-card>
                <p class="text-secondary mb-2">{{ __('apps.backups.not_ready') }}</p>
                <a href="{{ route('servers.backups', $server) }}">{{ __('apps.backups.setup', ['server' => $server->display_name]) }}</a>
            </x-card>
        @endif
    @empty
        <x-card><p class="text-secondary mb-0">{{ __('apps.orphans_none') }}</p></x-card>
    @endforelse
</x-layouts.app>
