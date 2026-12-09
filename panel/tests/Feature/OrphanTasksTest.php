<?php

namespace Tests\Feature;

use App\Enums\ServerScript;
use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\ServerTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tasks left waiting for good after the task before them ended, e.g.
 * because an error cut off releasing them (E-106), are skipped.
 */
class OrphanTasksTest extends TestCase
{
    use RefreshDatabase;

    public function test_waiting_tasks_of_a_long_ended_task_are_skipped_with_their_followers(): void
    {
        $server = Server::factory()->create();
        $ended = ServerTask::factory()->create(['server_id' => $server->id, 'status' => TaskStatus::Succeeded, 'finished_at' => now()->subMinutes(10)]);
        $orphan = ServerTask::factory()->create(['server_id' => $server->id, 'script' => ServerScript::GatewaySite, 'after_task_id' => $ended->id]);
        $next = ServerTask::factory()->create(['server_id' => $server->id, 'script' => ServerScript::GatewaySite, 'after_task_id' => $orphan->id]);
        $recent = ServerTask::factory()->create(['server_id' => $server->id, 'status' => TaskStatus::Succeeded, 'finished_at' => now()->subMinute()]);
        $soon = ServerTask::factory()->create(['server_id' => $server->id, 'after_task_id' => $recent->id]);
        $running = ServerTask::factory()->running()->create(['server_id' => $server->id]);
        $waiting = ServerTask::factory()->create(['server_id' => $server->id, 'after_task_id' => $running->id]);

        $this->assertSame(1, ServerTask::skipOrphans());

        foreach ([$orphan, $next] as $task) {
            $task->refresh();
            $this->assertSame(TaskStatus::Failed, $task->status);
            $this->assertSame(ServerTask::SKIPPED, $task->error);
        }
        $this->assertSame(TaskStatus::Pending, $soon->fresh()->status);
        $this->assertSame(TaskStatus::Pending, $waiting->fresh()->status);
        $this->assertSame(0, ServerTask::skipOrphans());
    }
}
