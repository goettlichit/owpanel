{{-- A customer with a payment notice of the external system sees it on
     every page of the customer area (E-263). The text is the panel's own;
     the notice suspends nothing. --}}
@php($customer = auth()->user()?->isCustomer() ? auth()->user()->customer : null)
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
