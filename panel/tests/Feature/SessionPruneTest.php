<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Expired sessions go once a night, not during requests (E-247).
 */
class SessionPruneTest extends TestCase
{
    use RefreshDatabase;

    public function test_sessions_are_swept_by_the_scheduler_only(): void
    {
        $this->assertSame([0, 100], config('session.lottery'));

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => $event instanceof CallbackEvent && $event->description === 'owpanel:prune-sessions');
        $this->assertNotNull($event);
        $this->assertSame('27 3 * * *', $event->expression);

        $lifetime = (int) config('session.lifetime') * 60;
        DB::table('sessions')->insert([
            ['id' => 'old', 'payload' => '', 'last_activity' => now()->subSeconds($lifetime + 60)->getTimestamp()],
            ['id' => 'new', 'payload' => '', 'last_activity' => now()->getTimestamp()],
        ]);
        config(['session.driver' => 'database']);
        app('session')->forgetDrivers();

        $event->run($this->app);

        $this->assertSame(['new'], DB::table('sessions')->pluck('id')->all());
    }
}
