<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message as an administrator got it by mail or push, kept to read it
 * again under Nachrichten (E-253). Removed after 90 days by model:prune.
 *
 * @property string $id
 * @property string $user_id
 * @property string $event
 * @property string $state
 * @property string $key
 * @property array<string, string|int>|null $params
 * @property string|null $url
 * @property \Illuminate\Support\Carbon|null $read_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class InboxMessage extends Model
{
    use HasUlids;
    use MassPrunable;

    public const KEEP_DAYS = 90;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'event', 'state', 'key', 'params', 'url'];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'read_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The message in the form MessageText reads.
     *
     * @return array<string, mixed>
     */
    public function message(): array
    {
        return [
            'event' => $this->event,
            'state' => $this->state,
            'key' => $this->key,
            'params' => $this->params ?? [],
            'url' => $this->url,
            'at' => ($this->created_at ?? now())->toIso8601String(),
        ];
    }

    /**
     * Only a link into the panel itself is offered as "Öffnen".
     */
    public function panelUrl(): ?string
    {
        $base = rtrim(url('/'), '/').'/';

        return $this->url !== null && ($this->url === rtrim($base, '/') || str_starts_with($this->url, $base)) ? $this->url : null;
    }

    public static function unreadCount(User $user): int
    {
        return static::where('user_id', $user->getKey())->whereNull('read_at')->count();
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(self::KEEP_DAYS));
    }
}
