@php($area = \App\Support\Area::prefix())
<x-layouts.app :title="__('sites.menu.website').' · '.$site->display_domain">
    {{-- Website: type (E-254) and owner (E-137), shared by the administration and the customer area. --}}
    <x-slot:sidebar>
        @include($area === '' ? 'sites._site-menu' : 'my.sites._menu')
    </x-slot:sidebar>

    <x-page-header :title="__('sites.menu.website')" :pretitle="$site->display_domain" />

    <div class="row row-cards">
        @can('changePhp', $site)
            @if ($site->status !== \App\Enums\SiteStatus::Active)
                <div class="col-12">
                    <x-card>
                        <p class="text-secondary mb-0">{{ __('sites.menu.not_active') }}</p>
                    </x-card>
                </div>
            @else
                @include('sites._type', ['action' => route($area.'sites.type', $site)])
            @endif
        @endcan
        {{-- Owner of the website (E-084, E-139); changes nothing on the server. --}}
        @can('assignCustomer', $site)
            <div class="col-12">
                <form method="POST" action="{{ route('sites.customer', $site) }}" class="h-100" novalidate>
                    @csrf
                    @method('PATCH')
                    <x-card :title="__('sites.customer.title')" class="h-100">
                        <p class="text-secondary">{{ __('sites.customer.text') }}</p>
                        @include('sites._owner-select', ['selected' => (string) old('customer', match ($site->owner()) {
                            \App\Models\Site::OWNER_CUSTOMER => $site->customer_id,
                            \App\Models\Site::OWNER_ADMIN => \App\Models\Site::OWNER_ADMIN,
                            default => '',
                        })])
                        @if ($customers->isEmpty())
                            <div class="form-hint"><a href="{{ route('customers.create') }}">{{ __('sites.customer.create_first') }}</a></div>
                        @endif
                        <x-slot:footer>
                            <button type="submit" class="btn btn-primary">
                                <x-icon name="device-floppy" class="me-1" />{{ __('sites.customer.submit') }}
                            </button>
                        </x-slot:footer>
                    </x-card>
                </form>
            </div>
        @endcan
    </div>
</x-layouts.app>
