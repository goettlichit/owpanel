{{-- Left menu of a Docker app (E-222). Expects $dockerApp. --}}
<x-side-menu :pretitle="__('apps.title')" :title="$dockerApp->name">
    <x-nav-link route="apps.show" :params="$dockerApp" icon="activity">{{ __('apps.menu.state') }}</x-nav-link>
    <x-nav-link route="apps.domains" :params="$dockerApp" icon="world">{{ __('apps.menu.domains') }}</x-nav-link>
    <x-nav-link route="apps.logs" :params="$dockerApp" icon="file-text">{{ __('apps.menu.logs') }}</x-nav-link>
    @can('update', $dockerApp)
        <x-nav-link route="apps.backups" :params="$dockerApp" icon="database-export">{{ __('apps.menu.backups') }}</x-nav-link>
    @endcan
    <x-nav-link route="apps.env" :params="$dockerApp" icon="key">{{ __('apps.menu.env') }}</x-nav-link>
    @can('delete', $dockerApp)
        <x-nav-link route="apps.delete" :params="$dockerApp" icon="trash">{{ __('apps.menu.delete') }}</x-nav-link>
    @endcan
</x-side-menu>
