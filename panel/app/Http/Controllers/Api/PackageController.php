<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\Api\PackageResource;
use App\Models\Package;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Packages with their limits in the API (E-261).
 */
class PackageController extends ApiController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return PackageResource::collection(Package::orderBy('name')->paginate($this->perPage($request))->withQueryString());
    }

    public function show(string $package): PackageResource
    {
        return new PackageResource(Package::findOrFail(strtolower($package)));
    }
}
