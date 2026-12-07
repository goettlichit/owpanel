<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A domain of a Docker app (E-227): gateway (certificate, HTTP/3) →
 * backend NGINX of the application server (TLS, pinned certificate) →
 * 127.0.0.1:<host_port> → <service>:<port> of the app.
 *
 * @property string $id
 * @property string $app_id
 * @property string $domain
 * @property string $service
 * @property int $port
 * @property int $host_port
 * @property int $body
 * @property int $timeout
 * @property string $status
 */
class AppDomain extends Model
{
    use HasUlids;

    public const STATUS_PENDING = 'pending';

    /** Reachable over HTTP, waiting until DNS points to the gateway for the certificate. */
    public const STATUS_WAITING_DNS = 'waiting_dns';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REMOVING = 'removing';

    /** The ports the panel gives out on 127.0.0.1 of application servers (E-220). */
    public const FIRST_PORT = 20000;

    public const LAST_PORT = 29999;

    /** Service names as Docker Compose takes them; also in app-deploy. */
    public const SERVICE_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/';

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'host_port' => 'integer',
            'body' => 'integer',
            'timeout' => 'integer',
            'want_tls' => 'boolean',
            'tls' => 'boolean',
            'certificate_expires_at' => 'datetime',
            'dns_wait_since' => 'datetime',
            'dns_state' => 'array',
            'dns_checked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<DockerApp, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(DockerApp::class, 'app_id');
    }

    /**
     * Name of the domain's files at gateway and backend: owa<host port>,
     * next to the owNNNNN of websites, so domains stay unique there.
     */
    public function key(): string
    {
        return 'owa'.$this->host_port;
    }

    /**
     * Whether something is still happening, so the page keeps reading.
     */
    public function settling(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_WAITING_DNS, self::STATUS_REMOVING], true);
    }

    public function url(): string
    {
        return ($this->tls ? 'https://' : 'http://').$this->domain;
    }

    /**
     * The next free port on 127.0.0.1 for a new domain, null if all are taken.
     */
    public static function freePort(): ?int
    {
        $taken = self::query()->pluck('host_port')->all();
        for ($port = self::FIRST_PORT; $port <= self::LAST_PORT; $port++) {
            if (! in_array($port, $taken, true)) {
                return $port;
            }
        }

        return null;
    }

    /**
     * Whether a website or another app domain uses the name already.
     */
    public static function nameTaken(string $domain): bool
    {
        return self::query()->where('domain', $domain)->exists();
    }

    /**
     * The domain from a key, e.g. from the arguments of a task.
     */
    public static function findByKey(string $key): ?self
    {
        return preg_match('/^owa(2[0-9]{4})$/', $key, $match) === 1 ? self::query()->where('host_port', (int) $match[1])->first() : null;
    }

    /**
     * The DNS records the panel set for it (E-228).
     *
     * @return HasMany<AppDomainDnsRecord, $this>
     */
    public function dnsRecords(): HasMany
    {
        return $this->hasMany(AppDomainDnsRecord::class);
    }

}
