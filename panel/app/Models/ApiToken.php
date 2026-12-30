<?php

namespace App\Models;

use App\Support\IpNetwork;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A token for the panel's own API (E-261). External systems such as the
 * own homepage use it; it belongs to no user account.
 *
 * Only the SHA-256 of the token is stored (docs/SICHERHEIT.md, "API und
 * Webhooks", rules 1 and 10). The plain token exists once, in the answer
 * to "create". Name, rights and addresses can change later (E-264); the
 * token, its hash and its expiry cannot.
 *
 * @property string $name
 * @property list<string> $abilities
 * @property list<string>|null $allowed_ips
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $last_used_at
 */
class ApiToken extends Model
{
    use HasUlids;

    public const PREFIX = 'owp_';

    public const RANDOM_LENGTH = 48;

    /**
     * Rights in the order the panel shows them. Reading rights end in
     * ":read", everything else changes something.
     */
    public const ABILITIES = ['customers:read', 'sites:read', 'packages:read', 'status:read', 'customers:write', 'payment-notices:write'];

    /** Choices for the expiry, in months; null means no expiry. */
    public const EXPIRY_MONTHS = [3, 6, 12];

    public const DEFAULT_EXPIRY_MONTHS = 12;

    /** Days before the expiry the panel warns (E-101). */
    public const WARN_DAYS = 14;

    /** Requests per token and minute (AppServiceProvider::apiLimits). */
    public const READ_PER_MINUTE = 120;

    public const WRITE_PER_MINUTE = 30;

    /** Most addresses or networks in one IP restriction. */
    public const MAX_IPS = 20;

    protected $hidden = ['token_hash'];

    /**
     * Nothing is mass assignable; issue() sets every column itself.
     *
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'abilities' => 'array',
            'allowed_ips' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * Creates a token and returns it with the plain text, which is shown
     * once and never stored.
     *
     * @param  list<string>  $abilities
     * @param  list<string>  $allowedIps  normalized addresses or networks
     * @return array{0: self, 1: string}
     */
    public static function issue(string $name, array $abilities, array $allowedIps, ?CarbonInterface $expiresAt, ?User $user): array
    {
        $plain = self::PREFIX.Str::random(self::RANDOM_LENGTH);

        $token = new self;
        $token->name = $name;
        $token->token_hash = self::hash($plain);
        $token->hint = substr($plain, -4);
        $token->abilities = array_values(array_intersect(self::ABILITIES, $abilities));
        $token->allowed_ips = $allowedIps === [] ? null : array_values($allowedIps);
        $token->expires_at = $expiresAt;
        $token->created_by = $user?->getKey();
        $token->save();

        return [$token, $plain];
    }

    /**
     * The token of the current API request (AuthenticateApiToken).
     */
    public static function current(): ?self
    {
        $token = request()->attributes->get('api_token');

        return $token instanceof self ? $token : null;
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * Whether the text has the form of a token at all; anything else is
     * rejected before the database is asked.
     */
    public static function wellFormed(string $plain): bool
    {
        return preg_match('/^'.preg_quote(self::PREFIX, '/').'[A-Za-z0-9]{'.self::RANDOM_LENGTH.'}$/', $plain) === 1;
    }

    /**
     * The token for this text if it exists and has not expired. Unknown
     * and expired tokens look the same to the caller (rule 11).
     */
    public static function findValid(?string $plain): ?self
    {
        if ($plain === null || ! self::wellFormed($plain)) {
            return null;
        }
        $token = self::where('token_hash', self::hash($plain))->first();

        return $token !== null && ! $token->isExpired() ? $token : null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function expiresSoon(): bool
    {
        return $this->expires_at !== null && ! $this->isExpired()
            && $this->expires_at->lessThanOrEqualTo(now()->addDays(self::WARN_DAYS));
    }

    public function allows(string $ability): bool
    {
        return in_array($ability, (array) $this->abilities, true);
    }

    /**
     * Without a restriction every address may use the token.
     */
    public function allowsIp(?string $ip): bool
    {
        $allowed = (array) $this->allowed_ips;
        if ($allowed === []) {
            return true;
        }
        if ($ip === null) {
            return false;
        }

        foreach ($allowed as $network) {
            if (IpNetwork::contains((string) $network, $ip)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remembers the last use, at most once a minute, so reading does not
     * write on every request.
     */
    public function recordUse(?string $ip): void
    {
        if ($this->last_used_at !== null && $this->last_used_at->greaterThan(now()->subMinute()) && $this->last_used_ip === $ip) {
            return;
        }
        $this->forceFill(['last_used_at' => now(), 'last_used_ip' => $ip])->saveQuietly();
    }

    public static function isWriteAbility(string $ability): bool
    {
        return ! str_ends_with($ability, ':read');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
