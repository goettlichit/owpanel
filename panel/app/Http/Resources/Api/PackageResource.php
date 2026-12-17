<?php

namespace App\Http\Resources\Api;

use App\Api\Format;
use App\Models\Package;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A package in the API (E-261): its name and every limit; null means
 * unlimited. Prices stay in the external system (E-023).
 *
 * @mixin Package
 */
class PackageResource extends JsonResource
{
    /**
     * Lists without the HTML labels of the page navigation.
     *
     * @param  mixed  $resource
     */
    protected static function newCollection($resource): ApiCollection
    {
        return new ApiCollection($resource, static::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $limits = [];
        foreach ([...Package::LIMITS, ...Package::PHP_LIMITS] as $limit) {
            $limits[$limit] = $this->{$limit} === null ? null : (int) $this->{$limit};
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'limits' => $limits,
            'created_at' => Format::time($this->created_at),
        ];
    }
}
