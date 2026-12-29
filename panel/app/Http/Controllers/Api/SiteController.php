<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\Api\SiteResource;
use App\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Websites of customers in the API (E-261). The IDs come as plain
 * strings and are looked up within Site::forApi(), so a website of the
 * administration or without a customer is a 404 like an unknown ID.
 */
class SiteController extends ApiController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = $this->perPage($request);
        $filters = $request->validate([
            'customer' => ['sometimes', 'string', 'ulid'],
        ]);

        $query = self::query()->orderBy('domain');
        if (isset($filters['customer'])) {
            $query->where('customer_id', strtolower($filters['customer']));
        }

        return SiteResource::collection($query->paginate($perPage)->withQueryString());
    }

    public function show(string $site): SiteResource
    {
        return new SiteResource(self::query()->findOrFail(strtolower($site)));
    }

    /**
     * @return Builder<Site>
     */
    public static function query(): Builder
    {
        return Site::query()->forApi()->with('server')->withCount('databases');
    }
}
