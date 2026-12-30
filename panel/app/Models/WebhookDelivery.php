<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One event for the external system and its delivery (E-269). Removed after
 * 30 days by model:prune.
 *
 * @property string $id
 * @property string $type
 * @property string $payload
 * @property string $status
 * @property int $attempts
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $last_attempt_at
 * @property int|null $http_status
 * @property string|null $error
 * @property int|null $duration_ms
 * @property Carbon|null $created_at
 */
class WebhookDelivery extends Model
{
    use HasUlids;
    use MassPrunable;

    public const KEEP_DAYS = 30;

    public const PENDING = 'pending';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    /** The webhook was removed before the event got through. */
    public const CANCELLED = 'cancelled';

    public const TEST = 'webhook.test';

    /**
     * Seconds until the next attempt after the first, second ... failed one;
     * after the last, about 14.6 hours in all, the delivery has failed.
     */
    public const RETRIES = [60, 300, 1800, 7200, 43200];

    protected $fillable = ['type', 'payload', 'status', 'next_attempt_at'];

    protected function casts(): array
    {
        return [
            'next_attempt_at' => 'datetime',
            'last_attempt_at' => 'datetime',
        ];
    }

    public function scopeDue(Builder $query): void
    {
        $query->where('status', self::PENDING)->where('next_attempt_at', '<=', now());
    }

    /**
     * What the event is about, for the log: the domain, or the customer
     * number of the external system.
     */
    public function subject(): ?string
    {
        $data = json_decode($this->payload, true)['data'] ?? [];
        $subject = $data['domain'] ?? $data['external_id'] ?? null;

        return is_string($subject) ? $subject : null;
    }

    public function canResend(): bool
    {
        return $this->type !== self::TEST && $this->status !== self::DELIVERED;
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }
}
