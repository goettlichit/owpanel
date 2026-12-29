<x-layouts.app :title="$customer->display_name">
    <x-slot:sidebar>
        @include('customers._customer-menu')
    </x-slot:sidebar>

    <x-page-header :title="$customer->display_name" :pretitle="__('customers.title').' · '.$customer->display_number" />

    @php
        $package = $customer->package;
        $maxSites = $package?->max_sites;
        $accessState = match (true) {
            $access === null => 'none',
            $access->isLocked() => 'locked',
            $access->hasOpenInvitation() => 'invited',
            $access->invitation_token !== null => 'expired',
            $access->password_change_required => 'start_password',
            default => 'active',
        };
    @endphp

    <div class="row row-cards">
        @if ($customer->hasPaymentNotice())
            {{-- Set by the external system through the API (E-263). --}}
            <div class="col-12">
                <x-card :title="__('customers.payment_notice.title')" accent="orange">
                    <p class="mb-2">{{ __('customers.payment_notice.text', ['date' => $customer->payment_notice_at->copy()->setTimezone(config('owpanel.timezone'))->isoFormat('L')]) }}</p>
                    @if ($customer->payment_notice_since || $customer->payment_notice_reference)
                        <dl class="row mb-2">
                            @if ($customer->payment_notice_since)
                                <dt class="col-sm-4 col-lg-3">{{ __('customers.payment_notice.since') }}</dt>
                                <dd class="col-sm-8 col-lg-9">{{ $customer->payment_notice_since->isoFormat('L') }}</dd>
                            @endif
                            @if ($customer->payment_notice_reference)
                                <dt class="col-sm-4 col-lg-3">{{ __('customers.payment_notice.reference') }}</dt>
                                <dd class="col-sm-8 col-lg-9"><code>{{ $customer->payment_notice_reference }}</code></dd>
                            @endif
                        </dl>
                    @endif
                    <p class="text-secondary mb-0">{{ __('customers.payment_notice.hint') }}</p>
                    @can('update', $customer)
                        <x-slot:footer>
                            <form method="POST" action="{{ route('customers.payment_notice.destroy', $customer) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-secondary"><x-icon name="x" class="me-1" />{{ __('customers.payment_notice.clear') }}</button>
                            </form>
                        </x-slot:footer>
                    @endcan
                </x-card>
            </div>
        @endif

        @if ($customer->hasApiConflict())
            {{-- The external system tried to create the customer again (E-266). --}}
            <div class="col-12">
                <x-card :title="__('customers.api_conflict.title')" accent="orange">
                    <p class="mb-2">{{ __('customers.api_conflict.text', ['external' => $customer->external_id, 'date' => $customer->api_conflict_at->copy()->setTimezone(config('owpanel.timezone'))->isoFormat('L')]) }}</p>
                    <p class="mb-2">{{ __('customers.api_conflict.fields') }}
                        <strong>{{ collect($customer->api_conflict_fields)->map(fn ($field) => __('customers.fields.'.($field === 'package_id' ? 'package' : $field)))->implode(', ') }}</strong></p>
                    <p class="text-secondary mb-0">{{ __('customers.api_conflict.hint') }}</p>
                    @can('update', $customer)
                        <x-slot:footer>
                            <form method="POST" action="{{ route('customers.api_conflict.destroy', $customer) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-secondary"><x-icon name="x" class="me-1" />{{ __('customers.api_conflict.clear') }}</button>
                            </form>
                        </x-slot:footer>
                    @endcan
                </x-card>
            </div>
        @endif

        {{-- Key figures; each leads to its page in the left menu. --}}
        <div class="col-sm-6 col-lg-4">
            <x-stat-card :label="__('customers.overview.sites')" :value="$usage['sites']"
                :tone="$maxSites !== null && $usage['sites'] > $maxSites ? 'warning' : 'info'"
                :hint="$package === null ? __('customers.overview.no_limit') : ($maxSites === null ? __('packages.unlimited') : __('customers.overview.of', ['max' => $maxSites]))" />
        </div>
        <div class="col-sm-6 col-lg-4">
            <x-stat-card :label="__('customers.overview.package')" :value="$package?->name ?? __('customers.package.none')"
                :tone="$package === null || $customer->exceededLimits($usage) !== [] ? 'warning' : 'ok'"
                :hint="$package === null ? __('customers.overview.no_package') : ($customer->exceededLimits($usage) !== [] ? __('customers.package.over') : __('customers.overview.within'))"
                :href="route('customers.package.show', $customer)" />
        </div>
        <div class="col-sm-6 col-lg-4">
            <x-stat-card :label="__('customers.overview.access')"
                :value="$accessState === 'none' ? __('customers.overview.no_access') : __('customers.access.states.'.$accessState)"
                :tone="['locked' => 'danger', 'expired' => 'warning', 'active' => 'ok'][$accessState] ?? 'info'"
                :hint="$access?->email ?? __('customers.overview.access_hint')"
                :href="route('customers.access', $customer)" />
        </div>

        <div class="col-12">
            <x-card :title="__('customers.sites.title')" :flush="true">
                <x-slot:actions>
                    @can('create', App\Models\Site::class)
                        <a href="{{ route('sites.create', ['customer' => $customer->id]) }}" class="btn btn-sm btn-outline-primary">
                            <x-icon name="plus" class="me-1" />{{ __('customers.sites.create') }}
                        </a>
                    @endcan
                </x-slot:actions>
                @if ($sites->isEmpty())
                    <div class="card-body text-secondary">{{ __('customers.sites.empty') }}</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('sites.columns.domain') }}</th>
                                    <th scope="col">{{ __('sites.columns.status') }}</th>
                                    <th scope="col">{{ __('sites.columns.tls') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($sites as $site)
                                    <tr>
                                        <td><a href="{{ route('sites.show', $site) }}" class="text-break">{{ $site->display_domain }}</a></td>
                                        <td><x-status-badge :status="$site->badgeStatus()" /></td>
                                        <td class="text-nowrap">@include('sites._tls', ['site' => $site])</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>
        </div>
    </div>
</x-layouts.app>
