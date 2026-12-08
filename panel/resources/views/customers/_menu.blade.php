{{-- Side menu of the "Customers" area: customers, packages, then "New customer" below a line (E-125, E-236). --}}
<x-side-menu :title="__('customers.title')">
    <x-nav-link route="customers.index" :active="['customers.index', 'customers.show']" icon="users-group">{{ __('customers.all') }}</x-nav-link>
    @can('viewAny', App\Models\Package::class)
        <x-nav-link route="packages.index" :active="['packages.index', 'packages.edit', 'packages.create']" icon="package">{{ __('packages.title') }}</x-nav-link>
    @endcan
    @can('create', App\Models\Customer::class)
        <hr class="my-2" aria-hidden="true">
        <x-nav-link route="customers.create" icon="user-plus">{{ __('customers.create.title') }}</x-nav-link>
    @endcan
</x-side-menu>
