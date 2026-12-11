{{-- Left menu of the apps area, like websites, customers and servers. --}}
<x-side-menu :title="__('ui.nav.apps')">
    <x-nav-link route="apps.index" icon="brand-docker">{{ __('apps.all') }}</x-nav-link>
    @can('create', \App\Models\DockerApp::class)
        <x-nav-link route="apps.orphans" icon="database-export">{{ __('apps.menu.backups') }}</x-nav-link>
        <x-nav-link route="apps.networks" icon="network">{{ __('apps.menu.networks') }}</x-nav-link>
        <x-nav-link route="apps.updates" icon="refresh">{{ __('apps.menu.updates') }}</x-nav-link>
        <hr class="my-2" aria-hidden="true">
        <x-nav-link route="apps.create" icon="plus">{{ __('apps.create.title') }}</x-nav-link>
    @endcan
</x-side-menu>
