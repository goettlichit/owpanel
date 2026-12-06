<x-layouts.app :title="__('apps.env.title').' · '.$dockerApp->name">
    <x-slot:sidebar>
        @include('apps._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('apps.env.title')" :pretitle="$dockerApp->name" />

    <form method="POST" action="{{ route('apps.env.update', $dockerApp) }}" novalidate data-ow-busy="{{ __('apps.busy_text.deploy') }}" data-ow-task="app-deploy">
        @csrf
        @method('PUT')
        <x-card :title="__('apps.env.title')" tone="warning">
            <textarea name="env" rows="14" spellcheck="false" autocomplete="off" aria-label="{{ __('apps.env.title') }}"
                @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('env')]) @cannot('update', $dockerApp) readonly @endcannot>{{ old('env', $dockerApp->env) }}</textarea>
            @error('env')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-hint">{{ __('apps.create.env_hint') }}</div>
            @can('update', $dockerApp)
                <x-slot:footer>
                    <button type="submit" class="btn btn-warning"><x-icon name="device-floppy" class="me-1" />{{ __('apps.env.submit') }}</button>
                </x-slot:footer>
            @endcan
        </x-card>
    </form>
</x-layouts.app>
