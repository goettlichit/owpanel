<?php

namespace App\Providers;

use App\Api\ApiError;
use App\Listeners\RecordAuthenticationEvents;
use App\Models\ApiToken;
use App\Servers\ScriptRunner;
use App\Servers\SshScriptRunner;
use App\Support\MailSettings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Server scripts run over SSH (E-051). Tests swap in a fake.
        $this->app->bind(ScriptRunner::class, SshScriptRunner::class);
    }

    public function boot(): void
    {
        // At least 12 characters. No check against online leak databases:
        // the panel must not send password hashes to third parties.
        Password::defaults(fn () => Password::min(12)->max(255));

        Event::subscribe(RecordAuthenticationEvents::class);

        // SMTP server from System -> Settings (E-094); the workers pick up a
        // change before each job.
        MailSettings::apply();
        Queue::before(fn () => MailSettings::apply(fresh: true));

        // Tabler is based on Bootstrap 5.
        Paginator::useBootstrapFive();

        $this->apiLimits();
    }

    /**
     * Requests per token and minute for the API (E-261): reading 120,
     * changing 30. Failed sign-ins are limited per address in
     * AuthenticateApiToken.
     */
    private function apiLimits(): void
    {
        foreach (['api-read' => ApiToken::READ_PER_MINUTE, 'api-write' => ApiToken::WRITE_PER_MINUTE] as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($perMinute)
                ->by($name.':'.(ApiToken::current()?->getKey() ?? $request->ip()))
                ->response(fn (Request $request, array $headers) => ApiError::response(429, 'rate_limited', $request, [], $headers)));
        }
    }
}
