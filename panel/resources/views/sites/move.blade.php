<x-layouts.app :title="__('sites.move.title').' · '.$site->display_domain">
    <x-slot:sidebar>
        @include('sites._site-menu')
    </x-slot:sidebar>

    <x-page-header :title="__('sites.move.title')" :pretitle="$site->display_domain" />

    {{-- Moving to another server (E-203): choose the target, then follow the steps. --}}
    @php
        $report = (array) $site->move_report;
        $state = $site->move_state;
        $check = $report['check'] ?? null;
        $tone = match ($state) {
            'done', 'returned' => 'success',
            'failed', 'kept' => 'warning',
            default => null,
        };
    @endphp
    <div class="row row-cards align-items-start">
        <div class="col-lg-8">
            {{-- The form stays on top; below it the last move with its steps. --}}
            @unless ($site->isMoving())
                @if ($refusal !== null)
                    <div class="alert alert-info mb-3" role="status">{{ __('sites.move.refused.'.$refusal, ['php' => $site->php_version]) }}</div>
                @else
                    <form method="POST" action="{{ route('sites.move.store', $site) }}" novalidate data-ow-task="site-backup" data-ow-busy="{{ __('sites.move.working') }}">
                        @csrf
                        <x-card :title="__('sites.move.title')" tone="warning" class="mb-3">
                            <div class="mb-3">
                                <label class="form-label required" for="server">{{ __('sites.move.target') }}</label>
                                {{-- Suggestion by reserve, impossible servers greyed out (E-201). --}}
                                <select id="server" name="server" required aria-describedby="server-hint" @class(['form-select', 'is-invalid' => $errors->has('server')])>
                                    <option value="">{{ __('sites.move.target_choose') }}</option>
                                    @foreach ($options as $id => $option)
                                        @php
                                            $server = $option['server'];
                                            $reason = $refusals[$id] ?? null;
                                        @endphp
                                        <option value="{{ $server->id }}" @selected(old('server', $suggested?->id) === $server->id) @disabled($reason !== null)>
                                            {{ $server->display_name }} –
                                            @if ($reason !== null)
                                                {{ __('sites.move.refused_label') }}: {{ __('sites.move.refused.'.$reason, ['php' => $site->php_version]) }}
                                            @elseif ($option['reserve'] === null)
                                                {{ __('sites.form.server_no_metrics') }}
                                            @else
                                                {{ __('sites.form.server_reserve', ['reserve' => $option['reserve'], 'disk' => $option['disk'] ?? '–', 'memory' => $option['memory'] ?? '–', 'cpu' => $option['cpu'] ?? '–']) }}
                                            @endif
                                            @if ($suggested?->is($server))
                                                · {{ __('sites.form.server_suggested') }}
                                            @endif
                                        </option>
                                    @endforeach
                                </select>
                                @error('server')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                                <div class="form-hint" id="server-hint">{{ __('sites.move.target_hint') }}</div>
                                {{-- Less free disk than the website takes: a hint, no lock (E-201). --}}
                                @foreach ($options as $option)
                                    @if ($needed !== null && $option['free_bytes'] !== null && $option['free_bytes'] < $needed)
                                        <div class="form-hint text-warning">{{ __('sites.move.space', ['size' => \App\Support\Units::bytes($needed), 'server' => $option['server']->display_name, 'free' => \App\Support\Units::bytes($option['free_bytes'])]) }}</div>
                                    @endif
                                @endforeach
                            </div>
                            <label class="form-check mb-0">
                                <input type="checkbox" name="confirm" value="1" @class(['form-check-input', 'is-invalid' => $errors->has('confirm')]) @checked(old('confirm'))>
                                <span class="form-check-label">{{ __('sites.move.confirm') }}</span>
                            </label>

                            <x-slot:footer>
                                <button type="submit" class="btn btn-warning"><x-icon name="truck-delivery" class="me-1" />{{ __('sites.move.submit') }}</button>
                            </x-slot:footer>
                        </x-card>
                    </form>
                @endif
            @endunless
            @if ($state !== null)
                <x-card :title="__('sites.move.state_title')" :tone="$tone" class="mb-3">
                    <p @class(['fw-medium', 'mb-2'])>
                        @if ($state === 'failed' && $site->isMoving())
                            {{ __('sites.move.state.failed_running') }}
                        @else
                            {{ __('sites.move.state.'.$state) }}
                        @endif
                    </p>
                    <dl class="row mb-0">
                        <dt class="col-sm-4">{{ __('sites.move.title') }}</dt>
                        <dd class="col-sm-8">{{ __('sites.move.from_to', ['source' => $report['source'] ?? '–', 'target' => $report['target'] ?? '–']) }}</dd>
                        @foreach (['started_at', 'switched_at', 'finished_at'] as $moment)
                            @if (isset($report[$moment]))
                                <dt class="col-sm-4">{{ __('sites.move.'.$moment) }}</dt>
                                <dd class="col-sm-8"><x-time :value="\Illuminate\Support\Carbon::parse($report[$moment])" /></dd>
                            @endif
                        @endforeach
                    </dl>
                    @isset($report['failed_step'])
                        <div class="alert alert-warning mt-3 mb-0" role="status">
                            {{ __('sites.move.failed_step', ['script' => __('tasks.scripts.'.$report['failed_step']['script']), 'server' => $report['failed_step']['server'] ?? '–']) }}
                            @php
                                $code = $report['failed_step']['error'] ?? null;
                            @endphp
                            @if (is_string($code) && \Illuminate\Support\Facades\Lang::has('tasks.errors.'.$code))
                                {{ __('tasks.errors.'.$code) }}
                            @endif
                        </div>
                    @endisset
                    @isset($report['failed_back_step'])
                        <div class="alert alert-danger mt-3 mb-0" role="status">
                            {{ __('sites.move.failed_back_step', ['script' => __('tasks.scripts.'.$report['failed_back_step']['script']), 'server' => $report['failed_back_step']['server'] ?? '–']) }}
                        </div>
                    @endisset
                </x-card>

                @if (is_array($check))
                    <x-card :title="__('sites.move.check.title')" :accent="($check['ok'] ?? false) ? 'green' : 'orange'" class="mb-3">
                        @php
                            $badge = fn (bool $ok) => '<span class="badge '.($ok ? 'bg-green-lt' : 'bg-orange-lt').'">'.e(__('sites.move.check.'.($ok ? 'ok' : 'differs'))).'</span>';
                        @endphp
                        <dl class="row mb-0">
                            <dt class="col-sm-4">{{ __('sites.move.check.backups') }}</dt>
                            <dd class="col-sm-8">{!! $badge((bool) ($check['checks']['backups'] ?? false)) !!}
                                {{ __('sites.move.check.backups_value', ['source' => $check['backups']['source'] ?? '–', 'target' => $check['backups']['target'] ?? '–']) }}</dd>
                            <dt class="col-sm-4">{{ __('sites.move.check.files') }}</dt>
                            <dd class="col-sm-8">{!! $badge((bool) ($check['checks']['files'] ?? false)) !!}
                                @foreach (['source' => 'old', 'target' => 'new'] as $side => $label)
                                    <div class="small">{{ __('sites.move.check.'.$label) }}:
                                        {{ __('sites.move.check.files_value', ['files' => $check['files'][$side]['files'] ?? '–', 'size' => isset($check['files'][$side]['bytes']) ? \App\Support\Units::bytes((int) $check['files'][$side]['bytes']) : '–']) }}</div>
                                @endforeach
                            </dd>
                            <dt class="col-sm-4">{{ __('sites.move.check.databases') }}</dt>
                            <dd class="col-sm-8">{!! $badge((bool) ($check['checks']['databases'] ?? false)) !!}
                                {{ trans_choice('sites.move.check.databases_value', (int) ($check['tables'] ?? 0), ['tables' => $check['tables'] ?? 0]) }}
                                @if (($check['differences'] ?? []) !== [])
                                    <div class="small mt-1">{{ __('sites.move.check.differences') }}:</div>
                                    <ul class="small mb-0 ps-3">
                                        @foreach ($check['differences'] as $difference)
                                            <li class="text-break">{{ $difference['database'] }}.{{ $difference['table'] }}: {{ $difference['source'] ?? '–' }} → {{ $difference['target'] ?? '–' }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </dd>
                            <dt class="col-sm-4">{{ __('sites.move.check.http') }}</dt>
                            <dd class="col-sm-8 mb-0">{!! $badge((bool) ($check['checks']['http'] ?? false)) !!}
                                {{ __('sites.move.check.http_value', [
                                    'before' => ($check['http']['before'] ?? 0) ?: __('sites.move.check.no_answer'),
                                    'after' => ($check['http']['after'] ?? 0) ?: __('sites.move.check.no_answer'),
                                ]) }}</dd>
                        </dl>
                    </x-card>
                @endif

                @if ($state === 'kept' && ! $site->hasOpenTasks())
                    <x-card :title="__('sites.move.state.kept')" tone="warning" class="mb-3">
                        <p class="mb-3">{{ __('sites.move.kept_text', ['source' => $site->moveSource?->display_name ?? '–', 'target' => $site->server?->display_name ?? '–']) }}</p>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <form method="POST" action="{{ route('sites.move.remove', $site) }}" data-ow-task="site-delete" data-ow-busy="{{ __('sites.move.remove_working') }}">
                                    @csrf
                                    <label class="form-check mb-2">
                                        <input type="checkbox" name="confirm" value="1" class="form-check-input" required>
                                        <span class="form-check-label">{{ __('sites.move.remove_confirm') }}</span>
                                    </label>
                                    <button type="submit" class="btn btn-danger"><x-icon name="trash" class="me-1" />{{ __('sites.move.remove') }}</button>
                                </form>
                            </div>
                            <div class="col-md-6">
                                <form method="POST" action="{{ route('sites.move.return', $site) }}" data-ow-task="site-suspend site-unsuspend gateway-site site-delete" data-ow-busy="{{ __('sites.move.return_working') }}">
                                    @csrf
                                    <label class="form-check mb-2">
                                        <input type="checkbox" name="confirm" value="1" class="form-check-input" required>
                                        <span class="form-check-label">{{ __('sites.move.return_confirm') }}</span>
                                    </label>
                                    <button type="submit" class="btn btn-outline-secondary"><x-icon name="arrow-back-up" class="me-1" />{{ __('sites.move.return', ['server' => $site->moveSource?->display_name ?? '–']) }}</button>
                                </form>
                            </div>
                        </div>
                    </x-card>
                @endif

                @if ($tasks->isNotEmpty())
                    <x-card :title="__('sites.move.steps')" :flush="true" class="mb-3">
                        <div class="table-responsive">
                            <table class="table table-vcenter card-table">
                                <tbody>
                                    @foreach ($tasks as $task)
                                        <tr>
                                            <td><a href="{{ route('tasks.show', $task) }}">{{ __('tasks.scripts.'.$task->script->value) }}</a></td>
                                            <td class="text-secondary">{{ $task->server?->display_name }}</td>
                                            <td class="text-end"><x-status-badge :status="$task->status->value" /></td>
                                        </tr>
                                    @endforeach
                                    {{-- The steps of the next phases, which start once this one ends. --}}
                                    @foreach ($planned as $step)
                                        <tr>
                                            <td class="text-secondary">{{ __('tasks.scripts.'.$step['script']->value) }}</td>
                                            <td class="text-secondary">{{ $step['server']?->display_name }}</td>
                                            <td class="text-end"><x-status-badge status="pending" /></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </x-card>
                @endif
            @endif

        </div>
        <div class="col-lg-4">
            <x-card :title="__('sites.move.title')" tone="info">
                <ul class="mb-0 ps-3">
                    @foreach (__('sites.move.about') as $point)
                        <li>{{ $point }}</li>
                    @endforeach
                </ul>
            </x-card>
        </div>
    </div>
</x-layouts.app>
