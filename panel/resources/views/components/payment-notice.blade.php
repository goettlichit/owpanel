{{-- A customer with a payment notice of the external system sees it on
     every page of the customer area (E-263). The text is the panel's own;
     the notice suspends nothing.
     An administrator sees it on every page of a website of that customer,
     as a slim bar with a link to the customer (E-265). --}}
@php($user = auth()->user())
@php($customer = $user?->isCustomer() ? $user->customer : null)
@php($routeSite = request()->route()?->parameter('site'))
@php($routeDatabase = request()->route()?->parameter('database'))
@php($routeSite = $routeSite instanceof \App\Models\Site ? $routeSite : ($routeDatabase instanceof \App\Models\Database ? $routeDatabase->site : null))
@php($siteCustomer = $user?->isAdmin() && $routeSite instanceof \App\Models\Site ? $routeSite->customer : null)
@if ($siteCustomer?->hasPaymentNotice())
    <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2 py-2" role="status">
        <x-icon name="receipt" />
        <div class="me-auto">
            {{ __('customers.payment_notice.site_bar', ['customer' => $siteCustomer->display_number.' · '.$siteCustomer->display_name]) }}
            @if ($siteCustomer->payment_notice_since)
                <span class="text-secondary">({{ __('customers.payment_notice.since') }} {{ $siteCustomer->payment_notice_since->isoFormat('L') }})</span>
            @endif
        </div>
        <a href="{{ route('customers.show', $siteCustomer) }}" class="btn btn-sm btn-outline-warning">{{ __('customers.payment_notice.to_customer') }}</a>
    </div>
@endif
@if ($customer?->hasPaymentNotice())
    @php($portal = \App\Models\Setting::get(\App\Models\Setting::PORTAL_URL))
    <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" role="status">
        <x-icon name="receipt" />
        <div class="me-auto">
            <div class="fw-bold">{{ __('my.payment_notice.title') }}</div>
            <div>{{ __('my.payment_notice.text') }}</div>
        </div>
        @if ($portal)
            <a href="{{ $portal }}" class="btn btn-warning" rel="noopener" target="_blank">{{ __('my.payment_notice.portal') }}<x-icon name="external-link" class="ms-1" /></a>
        @endif
    </div>
@endif
