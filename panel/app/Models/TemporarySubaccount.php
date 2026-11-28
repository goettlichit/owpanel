<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A subaccount of a Storage Box the panel opened for one task only (E-202).
 * Deleted at the end of the task; leftovers go with the hourly clean-up.
 */
class TemporarySubaccount extends Model
{
    use HasUlids;

    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'box_id' => 'integer',
            'subaccount_id' => 'integer',
            'removed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ServerTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(ServerTask::class);
    }
}
