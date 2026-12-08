<x-layouts.app :title="__('apps.remove.title').' · '.$dockerApp->name">
    <x-slot:sidebar>
        @include('apps._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('apps.remove.title')" :pretitle="$dockerApp->name" />

    {{-- Its own page like "Delete website": what goes away, the name to type. --}}
    <div class="row row-cards align-items-start">
        <div class="col-lg-8">
            <form method="POST" action="{{ route('apps.destroy', $dockerApp) }}" novalidate data-ow-busy="{{ __('apps.busy_text.remove') }}" data-ow-task="app-control">
                @csrf
                @method('DELETE')
                <x-card :title="__('apps.remove.really', ['name' => $dockerApp->name])" tone="danger">
                    <p class="text-secondary">{{ __('apps.remove.text') }}</p>
                    <label class="form-check">
                        <input type="hidden" name="keep_data" value="0">
                        <input type="checkbox" class="form-check-input" name="keep_data" value="1" @checked(old('keep_data') === '1')>
                        <span class="form-check-label">{{ __('apps.remove.keep_data') }}</span>
                    </label>
                    @if ($dockerApp->server->backupActive())
                        {{-- Off by default; kept backups are listed under Apps → Backups (E-234, E-235). --}}
                        <label class="form-check">
                            <input type="hidden" name="delete_backups" value="0">
                            <input type="checkbox" class="form-check-input" name="delete_backups" value="1" @checked(old('delete_backups') === '1')>
                            <span class="form-check-label">{{ __('apps.remove.delete_backups') }}</span>
                            <span class="form-hint">{{ __('apps.remove.delete_backups_hint') }}</span>
                        </label>
                    @endif
                    <label class="form-label" for="remove-confirm">{{ __('apps.remove.confirm') }}</label>
                    <input type="text" id="remove-confirm" name="confirm" autocomplete="off" spellcheck="false"
                        @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('confirm')])>
                    @error('confirm')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <x-slot:footer>
                        <button type="submit" class="btn btn-danger" @disabled($busy)><x-icon name="trash" class="me-1" />{{ __('apps.remove.submit') }}</button>
                    </x-slot:footer>
                </x-card>
            </form>
        </div>
    </div>
</x-layouts.app>
