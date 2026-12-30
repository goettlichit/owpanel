<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Webhooks\WebhookSender;
use App\Webhooks\WebhookSettings;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends the events that are due (E-269), in the queue of the short jobs.
 * Started by each new event and once a minute by the scheduler, which finds
 * the repetitions in the table: delayed jobs would look like a backlog under
 * System -> Services.
 *
 * Ends at the first failure, so an address that does not answer holds up
 * the queue for one attempt a minute at most.
 */
class DeliverWebhooks implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Seconds after which the rest waits for the next minute. */
    private const MAX_SECONDS = 30;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 600;

    public function __construct()
    {
        $this->onQueue(RunDatabaseQuery::QUEUE);
    }

    public function handle(): void
    {
        $end = microtime(true) + self::MAX_SECONDS;
        while (WebhookSettings::configured() && microtime(true) < $end) {
            $delivery = WebhookDelivery::query()->due()->orderBy('next_attempt_at')->orderBy('id')->first();
            if ($delivery === null || ! WebhookSender::attempt($delivery)) {
                return;
            }
        }
    }
}
