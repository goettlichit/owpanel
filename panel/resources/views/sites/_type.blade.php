{{--
    Type of a website (E-254): PHP or files only, switchable both ways. Needs
    $site, $busy and $action (the route of the form).
--}}
@php($phpVersions = $site->server->phpVersions())
<div class="col-12">
    <form data-ow-busy="{{ __('tasks.busy.type') }}" data-ow-task="site-create gateway-site" method="POST" action="{{ $action }}"
        x-data="{ type: @js($site->type) }">
        @csrf
        <x-card :title="__('sites.type.title')">
            <p class="text-secondary">{{ __('sites.type.text_'.$site->type) }}</p>
            <div class="mb-3">
                <label class="form-label" for="site-type">{{ __('sites.type.label') }}</label>
                <select id="site-type" name="type" x-model="type" class="form-select" @disabled($busy)>
                    @foreach (\App\Models\Site::TYPES as $siteType)
                        <option value="{{ $siteType }}" @selected($siteType === $site->type)>{{ __('sites.form.type_'.$siteType) }}</option>
                    @endforeach
                </select>
            </div>
            @if ($site->isStatic())
                <div class="mb-3" x-show="type === 'php'" x-cloak>
                    <label class="form-label" for="type-php">{{ __('sites.php.label') }}</label>
                    <select id="type-php" name="php" class="form-select" @disabled($busy)>
                        @foreach ($phpVersions as $version)
                            <option value="{{ $version }}" @selected($version === $site->server->defaultPhpVersion())>
                                PHP {{ $version }}@if ($version === config('owpanel.php_default')) ({{ __('sites.php.default') }})@endif
                            </option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div class="form-hint mb-0">{{ __('sites.type.hint') }}</div>
            <x-slot:footer>
                <button type="submit" class="btn btn-primary" @disabled($busy) x-bind:disabled="{{ $busy ? 'true' : 'false' }} || type === @js($site->type)">
                    <x-icon name="switch-horizontal" class="me-1" />{{ __('sites.type.submit') }}
                </button>
            </x-slot:footer>
        </x-card>
    </form>
</div>
