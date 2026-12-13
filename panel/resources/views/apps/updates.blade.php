<x-layouts.app :title="__('apps.updates.title')">
    <x-slot:sidebar>
        @include('apps._area-menu')
    </x-slot:sidebar>

    <x-page-header :title="__('apps.updates.title')" :pretitle="__('apps.title')" />

    {{-- How the images of the apps are updated, for all application servers (E-255). --}}
    <div class="row row-cards">
        <div class="col-12">
            <form method="POST" action="{{ route('apps.updates.settings') }}">
                @csrf
                @method('PUT')
                <x-card :title="__('apps.updates.settings')">
                    <p class="text-secondary">{{ __('apps.updates.intro') }}</p>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label" for="interval">{{ __('apps.updates.interval') }}</label>
                            <select id="interval" name="interval" class="form-select" aria-describedby="interval-hint">
                                @foreach (\App\Models\DockerApp::IMAGE_INTERVALS as $hours)
                                    <option value="{{ $hours }}" @selected($interval === $hours)>{{ __('apps.updates.interval_option', ['hours' => $hours]) }}</option>
                                @endforeach
                            </select>
                            <div class="form-hint" id="interval-hint">{{ __('apps.updates.interval_hint') }}</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="hour">{{ __('apps.updates.hour') }}</label>
                            <select id="hour" name="hour" class="form-select" aria-describedby="hour-hint">
                                @foreach (range(0, 23) as $option)
                                    <option value="{{ $option }}" @selected($hour === $option)>{{ __('apps.updates.hour_option', ['hour' => sprintf('%02d', $option)]) }}</option>
                                @endforeach
                            </select>
                            <div class="form-hint" id="hour-hint">{{ __('apps.updates.hour_hint') }}</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="rhythm">{{ __('apps.updates.rhythm') }}</label>
                            <select id="rhythm" name="rhythm" class="form-select" aria-describedby="rhythm-hint">
                                @foreach (\App\Models\DockerApp::UPDATE_RHYTHMS as $option)
                                    <option value="{{ $option }}" @selected($rhythm === $option)>{{ __('apps.updates.rhythms.'.$option) }}</option>
                                @endforeach
                            </select>
                            <div class="form-hint" id="rhythm-hint">{{ __('apps.updates.rhythm_hint') }}</div>
                        </div>
                    </div>
                    <x-slot:footer>
                        <button type="submit" class="btn btn-primary"><x-icon name="device-floppy" class="me-1" />{{ __('apps.updates.save') }}</button>
                    </x-slot:footer>
                </x-card>
            </form>
        </div>

        <div class="col-12">
            <form method="POST" action="{{ route('apps.updates.modes') }}">
                @csrf
                @method('PUT')
                <x-card :title="__('apps.updates.projects')" :flush="true">
                    <div class="card-body border-bottom text-secondary small">
                        <p class="mb-2">{{ __('apps.updates.projects_hint') }}</p>
                        <p class="mb-0">{{ __('apps.updates.legend') }}</p>
                    </div>
                    @if ($apps->isEmpty())
                        <div class="card-body text-secondary">{{ __('apps.updates.none') }}</div>
                    @else
                        <div class="table-responsive">
                            <table class="table table-vcenter card-table">
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('apps.updates.columns.project') }}</th>
                                        <th scope="col">{{ __('apps.updates.columns.server') }}</th>
                                        <th scope="col">{{ __('apps.updates.columns.state') }}</th>
                                        <th scope="col">{{ __('apps.updates.columns.mode') }}</th>
                                        <th scope="col">{{ __('apps.updates.columns.rhythm') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($apps as $app)
                                        @php($images = is_array($app->images) ? $app->images : null)
                                        @php($floating = collect($images ?? [])->contains(fn ($image) => ! str_contains((string) \Illuminate\Support\Str::afterLast($image['image'], '/'), ':') || str_ends_with($image['image'], ':latest')))
                                        <tr>
                                            <td><a href="{{ route('apps.show', $app) }}">{{ $app->name }}</a></td>
                                            <td class="text-secondary">{{ $app->server?->display_name }}</td>
                                            <td>
                                                @if ($images === null)
                                                    <span class="text-secondary">{{ __('apps.updates.not_checked') }}</span>
                                                @elseif ($app->imageUpdates() === [])
                                                    <x-badge tone="ok">{{ __('apps.updates.current') }}</x-badge>
                                                    @if ($app->images_checked_at)
                                                        <span class="text-secondary small ms-1">{{ __('apps.updates.checked', ['time' => $app->images_checked_at->diffForHumans()]) }}</span>
                                                    @endif
                                                @else
                                                    @foreach ($images as $image)
                                                        @continue(($image['state'] ?? '') !== 'update')
                                                        <div class="small">
                                                            <span class="font-monospace">{{ $image['service'] }}</span>
                                                            @if (($image['version'] ?? '') !== '' && ($image['latest'] ?? '') !== '')
                                                                {{ __('apps.updates.version_change', ['from' => $image['version'], 'to' => $image['latest']]) }}
                                                            @endif
                                                            <x-badge tone="warning">{{ __('apps.updates.changes.'.$app->imageChange($image['service'])) }}</x-badge>
                                                        </div>
                                                    @endforeach
                                                @endif
                                            </td>
                                            <td style="min-width: 16rem">
                                                <select name="modes[{{ $app->id }}]" class="form-select form-select-sm" aria-label="{{ __('apps.updates.columns.mode') }}: {{ $app->name }}">
                                                    @foreach (\App\Models\DockerApp::UPDATE_MODES as $mode)
                                                        <option value="{{ $mode }}" @selected($app->update_mode === $mode)>{{ __('apps.updates.modes.'.$mode) }}</option>
                                                    @endforeach
                                                </select>
                                                @if ($floating && $app->update_mode !== \App\Models\DockerApp::UPDATE_MANUAL)
                                                    <div class="text-warning small mt-1">{{ __('apps.updates.latest_warning', ['tag' => ':latest', 'example' => ':2']) }}</div>
                                                @endif
                                            </td>
                                            <td style="min-width: 12rem">
                                                <select name="rhythms[{{ $app->id }}]" class="form-select form-select-sm" aria-label="{{ __('apps.updates.columns.rhythm') }}: {{ $app->name }}">
                                                    <option value="" @selected($app->update_rhythm === null)>{{ __('apps.updates.rhythm_general', ['rhythm' => __('apps.updates.rhythms.'.$rhythm)]) }}</option>
                                                    @foreach (\App\Models\DockerApp::UPDATE_RHYTHMS as $option)
                                                        <option value="{{ $option }}" @selected($app->update_rhythm === $option)>{{ __('apps.updates.rhythms.'.$option) }}</option>
                                                    @endforeach
                                                </select>
                                                @php($next = $app->update_mode !== \App\Models\DockerApp::UPDATE_MANUAL ? $app->nextAutomaticUpdate() : null)
                                                @if ($next && $next->isFuture())
                                                    <div class="text-secondary small mt-1">{{ __('apps.updates.next', ['date' => $next->copy()->setTimezone((string) config('owpanel.timezone'))->isoFormat('L')]) }}</div>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                    @if ($apps->isNotEmpty())
                        <x-slot:footer>
                            <button type="submit" class="btn btn-primary"><x-icon name="device-floppy" class="me-1" />{{ __('apps.updates.save_modes') }}</button>
                        </x-slot:footer>
                    @endif
                </x-card>
            </form>
        </div>
    </div>
</x-layouts.app>
