<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A one-time code for "Add server" (E-166, E-196): valid 15 minutes, used
 * once. Only its SHA-256 is stored; the code is shown once.
 *
 * @property string $id
 * @property string $token_hash
 * @property string $name
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property string|null $server_id
 * @property bool $replace_key
 * @property string $mode
 * @property string|null $user_id
 */
class ServerJoinToken extends Model
{
    use HasUlids;

    public const MINUTES = 15;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'backup' => 'boolean',
            'replace_key' => 'boolean',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /**
     * Creates a code for a server of that name; returns the code once.
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(string $name, ?User $user, bool $backup = false, string $mode = Server::MODE_MANAGED): array
    {
        $code = Str::random(48);
        $token = new self;
        $token->forceFill([
            'token_hash' => hash('sha256', $code),
            'name' => $name,
            'mode' => in_array($mode, Server::MODES, true) ? $mode : Server::MODE_MANAGED,
            // A Mailcow server backs up Mailcow to it (E-218).
            'backup' => $backup,
            'expires_at' => now()->addMinutes(self::MINUTES),
            'user_id' => $user?->getKey(),
        ])->save();

        return [$token, $code];
    }

    /**
     * A code to join an existing server again after a total loss (E-210):
     * the machine is new, so the code may replace the pinned host key, but
     * only for this server. The backup target stays and gets the key of the
     * new machine. The server keeps its mode (E-215).
     *
     * @return array{0: self, 1: string}
     */
    public static function issueReplacement(Server $server, ?User $user): array
    {
        [$token, $code] = self::issue($server->name, $user, $server->backupConfigured(), (string) $server->mode);
        $token->forceFill(['server_id' => $server->getKey(), 'replace_key' => true])->save();

        return [$token, $code];
    }

    /**
     * Whether the code joins a server the panel only watches (E-215).
     */
    public function observed(): bool
    {
        return $this->mode === Server::MODE_OBSERVED;
    }

    /**
     * Whether the code joins an application server (E-219).
     */
    public function application(): bool
    {
        return $this->mode === Server::MODE_APPLICATION;
    }

    /**
     * The kind of server the installer sets up: "web", "observed" or
     * "application" (E-215, E-219).
     */
    public function installMode(): string
    {
        return match ($this->mode) {
            Server::MODE_OBSERVED => 'observed',
            Server::MODE_APPLICATION => 'application',
            default => 'web',
        };
    }

    /**
     * The open token for a code, or null if it is wrong, used or expired.
     */
    public static function findOpen(?string $code): ?self
    {
        if (! is_string($code) || preg_match('/^[A-Za-z0-9_-]{32,128}$/', $code) !== 1) {
            return null;
        }

        return self::where('token_hash', hash('sha256', $code))
            ->whereNull('used_at')->where('expires_at', '>', now())->first();
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
