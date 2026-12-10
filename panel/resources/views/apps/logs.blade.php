<x-layouts.app :title="__('apps.logs.title').' · '.$dockerApp->name">
    <x-slot:sidebar>
        @include('apps._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('apps.logs.title')" :pretitle="$dockerApp->name">
        @if (count($services) > 1)
            <x-slot:actions>
                <div class="btn-group flex-wrap" role="group" aria-label="{{ __('logs.choose') }}">
                    @foreach (['', ...$services] as $key)
                        <a href="{{ route('apps.logs', [$dockerApp, 'log' => $key, 'lines' => $lines]) }}"
                            @class(['btn', 'btn-primary' => $service === $key, 'btn-outline-primary' => $service !== $key])
                            @if ($service === $key) aria-current="page" @endif>{{ $key === '' ? __('apps.logs.all') : $dockerApp->serviceLabelOf($key) }}</a>
                    @endforeach
                </div>
            </x-slot:actions>
        @endif
    </x-page-header>

    {{-- Read from the server after the page has loaded. --}}
    <livewire:log-viewer :target="\App\Jobs\ReadLog::APP" :subject="$dockerApp" :log="$service" :lines="$lines" route="apps.logs" :key="'app-'.$service.'-'.$lines" />
</x-layouts.app>
