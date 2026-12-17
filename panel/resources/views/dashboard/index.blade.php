<x-layouts.app :title="__('dashboard.title')">
    <x-slot:sidebar>
        <x-side-menu :title="__('ui.nav.dashboard')">
            <x-nav-link route="dashboard" icon="home">{{ __('dashboard.menu.summary') }}</x-nav-link>
        </x-side-menu>
    </x-slot:sidebar>

    <x-page-header :title="__('dashboard.title')" :pretitle="__('dashboard.pretitle')" />

    <div class="row row-cards mb-3">
        <div class="col-12">
            <x-card :title="__('dashboard.welcome.title')">
                <p class="text-secondary mb-3">{{ __('dashboard.welcome.text', ['name' => auth()->user()->name]) }}</p>
                <div class="d-flex flex-wrap gap-2">
                    <a href="{{ route('sites.create') }}" class="btn btn-outline-primary"><x-icon name="world" class="me-1" />{{ __('dashboard.welcome.site') }}</a>
                    <a href="{{ route('customers.create') }}" class="btn btn-outline-primary"><x-icon name="users" class="me-1" />{{ __('dashboard.welcome.customer') }}</a>
                    @if ($apps !== null)
                        <a href="{{ route('apps.create') }}" class="btn btn-outline-primary"><x-icon name="brand-docker" class="me-1" />{{ __('dashboard.welcome.app') }}</a>
                    @endif
                </div>
            </x-card>
        </div>
    </div>

    @if ($stats)
        <div class="row row-cards mb-3">
            <div class="col-sm-6 col-xl-3">
                <x-stat-card :label="__('dashboard.stats.users')" :value="$stats['users']"
                    :hint="trans_choice('dashboard.stats.admins_hint', $stats['admins'], ['count' => $stats['admins']])"
                    :href="route('users.index')" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <x-stat-card :label="__('dashboard.stats.sites')" :value="$stats['sites']"
                    :hint="trans_choice('dashboard.stats.sites_hint', $stats['databases'], ['tls' => $stats['sites_tls'], 'count' => $stats['databases']])"
                    :href="route('sites.index')" />
            </div>
            <div class="col-sm-6 col-xl-3">
                @php($failedTone = $stats['lockouts'] > 0 ? 'danger' : ($stats['failed_logins'] > 0 ? 'warning' : 'ok'))
                <x-stat-card :label="__('dashboard.stats.failed_logins')" :value="$stats['failed_logins']"
                    :tone="$failedTone"
                    :badge="$failedTone === 'danger' ? __('dashboard.stats.check') : null"
                    :hint="$stats['lockouts'] > 0
                        ? trans_choice('dashboard.stats.lockouts_hint', $stats['lockouts'], ['count' => $stats['lockouts']])
                        : __('dashboard.stats.failed_logins_hint')"
                    :href="route('audit-log.index')" />
            </div>
            <div class="col-sm-6 col-xl-3">
                @php($missing = $stats['admins_without_2fa'])
                <x-stat-card :label="__('dashboard.stats.two_factor')" :value="$missing === 0 ? __('dashboard.stats.all_set') : $missing"
                    :tone="$missing === 0 ? 'ok' : 'danger'"
                    :badge="$missing === 0 ? null : __('dashboard.stats.action_needed')"
                    :hint="$missing === 0
                        ? __('dashboard.stats.two_factor_ok')
                        : trans_choice('dashboard.stats.two_factor_missing', $missing, ['count' => $missing])" />
            </div>
        </div>
    @endif

    <div class="row row-cards">
        @if ($servers !== null)
            {{-- The central hint on servers, updates and certificates (E-076). --}}
            @php($attention = $servers->filter(fn ($server) => $server->onlineState() !== 'online' || $server->updateState() !== 'current'))
            @php($good = $servers->isNotEmpty() && $attention->isEmpty() && $expiring->isEmpty())
            <div class="col-xl-6">
                <x-card :title="__('dashboard.servers.title')" :flush="true" class="h-100"
                    :accent="$servers->isEmpty() ? 'blue' : ($good ? 'green' : 'orange')">
                    <x-slot:actions>
                        <a href="{{ route('servers.index') }}" class="btn btn-sm btn-outline-primary">
                            <x-icon name="server" class="me-1" />{{ __('dashboard.servers.all') }}
                        </a>
                    </x-slot:actions>
                    <div class="card-body">
                        @if ($servers->isEmpty())
                            <p class="text-secondary mb-0">{{ __('dashboard.servers.none') }}</p>
                        @elseif ($good)
                            <p class="mb-0 text-success"><x-icon name="circle-check" class="me-1" />{{ __('dashboard.servers.all_good') }}</p>
                        @else
                            <p class="mb-0 text-warning"><x-icon name="alert-triangle" class="me-1" />{{ __('dashboard.servers.attention') }}</p>
                        @endif
                    </div>
                    @if ($servers->isNotEmpty())
                        <div class="list-group list-group-flush">
                            {{-- Grouped like the server list (E-200), empty groups left out. --}}
                            @foreach (collect(\App\Models\Server::GROUPS)->flatten() as $group)
                                @php($members = $servers->filter(fn ($server) => $server->group() === $group))
                                @continue($members->isEmpty())
                                <div class="list-group-item py-2">
                                    <span class="fw-bold">{{ __('servers.groups.'.$group) }}</span>
                                    <span class="text-secondary small ms-1">{{ trans_choice('servers.groups.count', $members->count(), ['count' => $members->count()]) }}</span>
                                </div>
                                @foreach ($members as $server)
                                    <a href="{{ route('servers.updates', $server) }}" class="list-group-item list-group-item-action d-flex flex-wrap align-items-center gap-2 ps-5">
                                        <span class="me-auto text-break">{{ $server->display_name }}</span>
                                        <x-update-state :server="$server" />
                                        <x-server-state :server="$server" :detail="false" />
                                    </a>
                                @endforeach
                            @endforeach
                        </div>
                    @endif
                    @if ($expiring->isNotEmpty())
                        <div class="card-body border-top">
                            <div class="subheader mb-2">{{ __('dashboard.servers.certificates') }}</div>
                            <ul class="list-unstyled mb-0">
                                @foreach ($expiring as $certificate)
                                    @php($expired = $certificate['expires']->isPast())
                                    <li class="d-flex flex-wrap gap-2">
                                        <a href="{{ $certificate['href'] }}" class="me-auto text-break">{{ $certificate['name'] }}</a>
                                        <span @class(['badge', 'bg-red-lt' => $expired, 'bg-orange-lt' => ! $expired])>
                                            <x-icon name="certificate" class="me-1" />{{ __($expired ? 'dashboard.servers.expired' : 'dashboard.servers.expires', ['date' => $certificate['expires']->copy()->setTimezone(config('owpanel.timezone'))->isoFormat('L')]) }}
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </x-card>
            </div>
        @endif
        @if ($paymentNotices->isNotEmpty())
            {{-- Payment notices of the external system (E-263). --}}
            <div class="col-xl-6">
                <x-card :title="__('customers.payment_notice.dashboard_title').' ('.$paymentNotices->count().')'" :flush="true" class="h-100" accent="orange">
                    <div class="card-body">
                        <p class="text-secondary mb-0">{{ __('customers.payment_notice.dashboard_text') }}</p>
                    </div>
                    <div class="list-group list-group-flush">
                        @foreach ($paymentNotices as $noticeCustomer)
                            <a href="{{ route('customers.show', $noticeCustomer) }}" class="list-group-item list-group-item-action d-flex flex-wrap gap-2">
                                <span class="me-auto text-break">{{ $noticeCustomer->display_number }} · {{ $noticeCustomer->display_name }}</span>
                                <span class="text-secondary small">
                                    @if ($noticeCustomer->payment_notice_since)
                                        {{ __('customers.payment_notice.since') }} {{ $noticeCustomer->payment_notice_since->isoFormat('L') }}
                                    @else
                                        <x-time :value="$noticeCustomer->payment_notice_at" />
                                    @endif
                                </span>
                            </a>
                        @endforeach
                    </div>
                </x-card>
            </div>
        @endif
        @if ($apps !== null)
            {{-- Docker apps (E-237): whether all run and whether new images wait. --}}
            @php($appAttention = $apps->filter(fn ($dockerApp) => $dockerApp->status === App\Models\DockerApp::STATUS_FAILED || $dockerApp->servicesDown() !== []))
            @php($appUpdates = $apps->filter(fn ($dockerApp) => $dockerApp->imageUpdates() !== []))
            <div class="col-xl-6">
                <x-card :title="__('dashboard.apps.title')" :flush="true" class="h-100"
                    :accent="$apps->isEmpty() ? 'blue' : ($appAttention->isEmpty() && $appUpdates->isEmpty() ? 'green' : 'orange')">
                    <x-slot:actions>
                        <a href="{{ route('apps.index') }}" class="btn btn-sm btn-outline-primary">
                            <x-icon name="brand-docker" class="me-1" />{{ __('dashboard.apps.all') }}
                        </a>
                    </x-slot:actions>
                    <div class="card-body">
                        @if ($apps->isEmpty())
                            <p class="text-secondary mb-0">{{ __('dashboard.apps.none') }}</p>
                        @elseif ($appAttention->isNotEmpty())
                            <p class="mb-0 text-warning"><x-icon name="alert-triangle" class="me-1" />{{ trans_choice('dashboard.apps.attention', $appAttention->count(), ['count' => $appAttention->count()]) }}</p>
                        @else
                            <p class="mb-0 text-success"><x-icon name="circle-check" class="me-1" />{{ __('dashboard.apps.all_good') }}</p>
                        @endif
                        @if ($appUpdates->isNotEmpty())
                            <p class="mb-0 mt-1 text-warning"><x-icon name="download" class="me-1" />{{ trans_choice('dashboard.apps.updates', $appUpdates->count(), ['count' => $appUpdates->count()]) }}</p>
                        @endif
                    </div>
                    @if ($apps->isNotEmpty())
                        <div class="list-group list-group-flush">
                            @foreach ($apps as $dockerApp)
                                @php([$running, $total] = $dockerApp->runningCount())
                                <a href="{{ route('apps.show', $dockerApp) }}" class="list-group-item list-group-item-action d-flex flex-wrap align-items-center gap-2">
                                    <span class="me-auto text-break">{{ $dockerApp->name }} <span class="text-secondary small">{{ $dockerApp->server?->display_name }}</span></span>
                                    @if ($dockerApp->imageUpdates() !== [])
                                        <x-badge tone="warning">{{ __('apps.show.images_states.update') }}</x-badge>
                                    @endif
                                    @if ($total > 0)
                                        <span class="small">{{ $dockerApp->runningText($running, $total) }}</span>
                                    @elseif ($dockerApp->stoppedOnPurpose())
                                        <span class="small text-secondary">{{ __('apps.statuses.stopped') }}</span>
                                    @endif
                                    @include('apps._status')
                                </a>
                            @endforeach
                        </div>
                    @endif
                </x-card>
            </div>
        @endif
    </div>
</x-layouts.app>
