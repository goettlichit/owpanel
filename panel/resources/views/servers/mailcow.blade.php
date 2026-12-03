{{-- Server -> Mailcow (E-217): state and update of Mailcow on a server the
     panel only watches; the update and its answers run as a task (E-216). --}}
<x-layouts.app :title="__('servers.mailcow.title').' · '.$server->display_name">
    <x-slot:sidebar>
        @include('servers._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('servers.mailcow.title')" :pretitle="$server->display_name" />

    <div class="row row-cards">
        @php($mailcow = $server->app_updates ?? [])
        @php($mailcowUpdate = (bool) ($mailcow['update'] ?? false))
        <div class="col-12">
            <x-card :title="__('servers.mailcow.state_title')" :accent="$mailcowUpdate ? 'orange' : 'blue'">
                @if ($mailcow !== [])
                    <x-slot:actions>
                        @if ($mailcowUpdate)
                            <span class="badge bg-orange-lt">{{ __('servers.updates.mailcow.available') }}</span>
                        @else
                            <span class="badge bg-green-lt"><x-icon name="circle-check" class="me-1" />{{ __('servers.updates.mailcow.current') }}</span>
                        <div class="col-12">
            <x-card :title="__('servers.mailcow.debian_title')">
                <p class="text-secondary mb-0">{!! __('servers.mailcow.debian', ['link' => '<a href="'.e(route('servers.updates', $server)).'">'.e(__('servers.menu.updates')).'</a>']) !!}</p>
            </x-card>
        </div>
    </div>
</x-layouts.app>
