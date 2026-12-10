<x-layouts.app :title="__('apps.create.title')">
    <x-slot:sidebar>
        @include('apps._area-menu')
    </x-slot:sidebar>

    <x-page-header :title="__('apps.create.title')" :pretitle="__('apps.title')" />

    <div class="row row-cards align-items-start">
        <div class="col-lg-8">
            <form method="POST" action="{{ route('apps.store') }}" novalidate>
                @csrf
                <x-card :title="__('apps.create.form')">
                    @if ($servers->isEmpty())
                        <div class="alert alert-info mb-0">{{ __('apps.no_servers') }}</div>
                    @else
                        {{-- A directory taken over from the server (E-226). --}}
                        @if (session('adopted'))
                            <div class="alert alert-info">
                                {{ __('apps.adopt.loaded', ['name' => session('adopted.name'), 'data' => session('adopted.data')]) }}
                                @if (session('adopted.containers') > 0)
                                    {{ trans_choice('apps.adopt.containers', session('adopted.containers'), ['count' => session('adopted.containers')]) }}
                                @endif
                            </div>
                        @endif
                        <div class="mb-3">
                            <label class="form-label required" for="app-server">{{ __('apps.fields.server') }}</label>
                            <select id="app-server" name="server" @class(['form-select', 'is-invalid' => $errors->has('server')])>
                                @foreach ($servers as $server)
                                    <option value="{{ $server->id }}" @selected(old('server') === $server->id)>{{ $server->display_name }}</option>
                                @endforeach
                            </select>
                            @error('server')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="mb-3">
                            <label class="form-label required" for="app-name">{{ __('apps.fields.name') }}</label>
                            <div class="input-group">
                                <input type="text" id="app-name" name="name" value="{{ old('name') }}" maxlength="32" autocomplete="off" spellcheck="false"
                                    @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('name')])>
                                {{-- Reads a directory with this name on the chosen server, if there is one. --}}
                                <button type="submit" formaction="{{ route('apps.adopt') }}" class="btn btn-outline-secondary">
                                    <x-icon name="folder-down" class="me-1" />{{ __('apps.adopt.button') }}
                                </button>
                            </div>
                            @error('name')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                            <div class="form-hint">{{ __('apps.create.name_hint') }} {{ __('apps.adopt.hint') }}</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label required" for="app-compose">{{ __('apps.fields.compose') }}</label>
                            <textarea id="app-compose" name="compose" rows="16" spellcheck="false"
                                @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('compose')])>{{ old('compose') }}</textarea>
                            @error('compose')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-hint">{{ __('apps.create.compose_hint') }}</div>
                        </div>
                        <div>
                            <label class="form-label" for="app-env">{{ __('apps.fields.env') }}</label>
                            <textarea id="app-env" name="env" rows="6" spellcheck="false" autocomplete="off"
                                @class(['form-control', 'font-monospace', 'is-invalid' => $errors->has('env')])>{{ old('env') }}</textarea>
                            @error('env')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-hint">{{ __('apps.create.env_hint') }}</div>
                        </div>
                        {{-- Projects needed only now and then (E-246). --}}
                        <label class="form-check mt-3 mb-0">
                            <input type="hidden" name="no_start" value="0">
                            <input type="checkbox" class="form-check-input" name="no_start" value="1" @checked(old('no_start'))>
                            <span class="form-check-label">{{ __('apps.create.no_start') }}</span>
                            <span class="form-check-description">{{ __('apps.create.no_start_hint') }}</span>
                        </label>
                    @endif
                    @if ($servers->isNotEmpty())
                        <x-slot:footer>
                            <button type="submit" class="btn btn-primary"><x-icon name="player-play" class="me-1" />{{ __('apps.create.submit') }}</button>
                        </x-slot:footer>
                    @endif
                </x-card>
            </form>
        </div>
        <div class="col-lg-4">
            @include('apps._about')
        </div>
    </div>
</x-layouts.app>
