<x-layouts.app :title="__('apps.title')">
    <x-slot:sidebar>
        @include('apps._area-menu')
    </x-slot:sidebar>

    <x-page-header :title="__('apps.title')" :pretitle="__('apps.pretitle')">
        <x-slot:actions>
            @if ($servers > 0)
                @can('create', App\Models\DockerApp::class)
                    <a href="{{ route('apps.create') }}" class="btn btn-primary">
                        <x-icon name="plus" class="me-1" />{{ __('apps.create.title') }}
                    </a>
                @endcan
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-card :flush="true">
        @if ($apps->isEmpty())
            <div class="card-body">
                <p class="fw-medium mb-1">{{ __('apps.empty') }}</p>
                <p class="text-secondary mb-0">{{ $servers > 0 ? __('apps.empty_hint') : __('apps.no_servers') }}</p>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('apps.fields.project') }}</th>
                            <th scope="col">{{ __('apps.fields.status') }}</th>
                            <th scope="col">{{ __('apps.domains.dns') }}</th>
                            <th scope="col">{{ __('apps.fields.since') }}</th>
                            <th scope="col">{{ __('apps.fields.services') }}</th>
                            <th scope="col">{{ __('apps.fields.usage') }}</th>
                            <th scope="col">{{ __('apps.fields.server') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($apps as $dockerApp)
                            @php([$running, $total] = $dockerApp->runningCount())
                            <tr>
                                <td><a href="{{ route('apps.show', $dockerApp) }}" class="fw-medium">{{ $dockerApp->name }}</a></td>
                                <td>@include('apps._status')</td>
                                <td>
                                    @if ($dns[$dockerApp->id] === null)
                                        <span class="text-secondary">–</span>
                                    @else
                                        <a href="{{ route('apps.domains', $dockerApp) }}" class="text-reset text-decoration-none">
                                            <x-badge :tone="['ok' => 'ok', 'waiting' => 'info', 'missing' => 'danger', 'wrong' => 'danger'][$dns[$dockerApp->id]] ?? 'neutral'">{{ __('dns.states.'.$dns[$dockerApp->id]) }}</x-badge>
                                        </a>
                                    @endif
                                </td>
                                <td class="text-nowrap">@include('apps._since', ['since' => $dockerApp->runningSince()])</td>
                                <td>{!! $total > 0 ? \App\Models\DockerApp::runningText($running, $total) : '–' !!}</td>
                                <td><livewire:app-usage-cell :app="$dockerApp" :key="'usage-'.$dockerApp->id" /></td>
                                <td><a href="{{ route('servers.show', $dockerApp->server) }}">{{ $dockerApp->server->display_name }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>
</x-layouts.app>
