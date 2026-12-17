<?php

namespace App\Http\Resources\Api;

use App\Api\Format;
use App\Customers\StorageQuota;
use App\Models\Customer;
use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer in the API (E-261): the panel's number, the number of the
 * external system, the package and the usage. No names, company or
 * e-mail address: the homepage keeps the master data (E-165), and a
 * leaked reading token then gives away no personal data.
 *
 * Expects the counts sites_count, databases_count and cron_jobs_count
 * and the relations package and sites (see CustomerController::query).
 *
 * @mixin Customer
 */
class CustomerResource extends JsonResource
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
        $measured = $this->sites->max(fn (Site $site) => $site->usage_measured_at);

        return [
            'id' => $this->id,
            'number' => $this->display_number,
            'external_id' => $this->external_id,
            'package' => $this->package === null ? null : ['id' => $this->package->id, 'name' => $this->package->name],
            'usage' => [
                'sites' => (int) $this->sites_count,
                'databases' => (int) $this->databases_count,
                'cron_jobs' => (int) $this->cron_jobs_count,
                'storage_used_bytes' => StorageQuota::usedBytes($this->resource),
                'storage_limit_bytes' => StorageQuota::limitBytes($this->resource),
                'measured_at' => Format::time($measured),
            ],
            // Set by the external system (E-263); null without a notice.
            'payment_notice' => $this->payment_notice_at === null ? null : [
                'since' => $this->payment_notice_since?->toDateString(),
                'reference' => $this->payment_notice_reference,
                'set_at' => Format::time($this->payment_notice_at),
            ],
            'created_at' => Format::time($this->created_at),
        ];
    }
}
