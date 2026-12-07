<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A DNS record the panel set for a domain of a Docker app (E-228).
 */
class AppDomainDnsRecord extends Model
{
    use HasUlids;

    protected $fillable = ['zone_id', 'zone_name', 'name', 'type', 'value', 'ttl'];

    /**
     * @return BelongsTo<AppDomain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(AppDomain::class, 'app_domain_id');
    }
}
