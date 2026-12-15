<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\Api\CustomerResource;
use App\Http\Resources\Api\SiteResource;
use App\Models\Customer;
use App\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Customers in the API (E-261). The homepage finds its customer with
 * ?external_id= (its own number) or ?number= (the panel's, "K10001" or
 * "10001"); both filters match exactly.
 */
class CustomerController extends ApiController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = $this->perPage($request);
        $filters = $request->validate([
            'external_id' => ['sometimes', 'string', 'max:191'],
            'number' => ['sometimes', 'string', 'regex:/^'.Customer::NUMBER_PREFIX.'?[0-9]{1,10}$/i'],
        ]);

        $query = self::query()->orderBy('number');
        if (isset($filters['external_id'])) {
            $query->where('external_id', $filters['external_id']);
        }
        if (isset($filters['number'])) {
            $query->where('number', (int) ltrim(strtoupper($filters['number']), Customer::NUMBER_PREFIX));
        }

        return CustomerResource::collection($query->paginate($perPage)->withQueryString());
    }

    public function show(string $customer): CustomerResource
    {
        return new CustomerResource(self::query()->findOrFail(strtolower($customer)));
    }

    /**
     * The websites of one customer; an unknown customer is a 404, not an
     * empty list.
     */
    public function sites(Request $request, string $customer): AnonymousResourceCollection
    {
        $perPage = $this->perPage($request);
        $owner = Customer::findOrFail(strtolower($customer));

        return SiteResource::collection(
            SiteController::query()->where('customer_id', $owner->id)->orderBy('domain')->paginate($perPage)->withQueryString()
        );
    }

    /**
     * Everything CustomerResource needs, in a fixed number of queries.
     *
     * @return Builder<Customer>
     */
    public static function query(): Builder
    {
        return Customer::query()
            ->with(['package', 'sites' => fn ($query) => $query->select(['id', 'customer_id', 'usage_files_bytes', 'usage_db_bytes', 'usage_measured_at'])])
            ->withCount(['sites', 'databases', 'cronJobs']);
    }
}
