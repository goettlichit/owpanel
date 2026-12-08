<x-layouts.app :title="__('apps.networks.title')">
    <x-slot:sidebar>
        @include('apps._area-menu')
    </x-slot:sidebar>

    <x-page-header :title="__('apps.networks.title')" :pretitle="__('apps.title')" />

    {{-- The Docker networks of every application server (E-239). --}}
    @forelse ($servers as $server)
        <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3 @unless ($loop->first) mt-5 @endunless">
            <h3 class="mb-0 me-2"><a href="{{ route('servers.show', $server) }}" class="text-reset">{{ $server->display_name }}</a></h3>
            <span class="text-secondary small">
                {{ __('apps.networks.host') }} <span class="font-monospace">{{ $server->host }}</span>
                @if ($server->public_ipv4)
                    · IPv4 <span class="font-monospace">{{ $server->public_ipv4 }}</span>
                @endif
                @if ($server->public_ipv6)
                    · IPv6 <span class="font-monospace">{{ $server->public_ipv6 }}</span>
                @endif
            </span>
        </div>
        <livewire:app-networks :server="$server" :key="'networks-'.$server->id" />
    @empty
        <x-card><p class="text-secondary mb-0">{{ __('apps.no_servers') }}</p></x-card>
    @endforelse
</x-layouts.app>
