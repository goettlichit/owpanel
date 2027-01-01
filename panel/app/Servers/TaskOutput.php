<?php

namespace App\Servers;

use App\Models\ServerTask;

/**
 * Collects the output of a running task and writes it to the database at
 * most every half second, so the task view can follow it (E-049) without a
 * write for every few bytes. The stored log is limited in size.
 */
class TaskOutput
{
    public const MAX_BYTES = 1048576;

    private const FLUSH_INTERVAL = 0.5;

    private string $buffer = '';

    private bool $truncated = false;

    private float $lastFlush = 0.0;

    public function __construct(private readonly ServerTask $task) {}

    public function append(string $chunk): void
    {
        if (! $this->truncated) {
            $room = self::MAX_BYTES - strlen($this->buffer);
            if (strlen($chunk) > $room) {
                $chunk = substr($chunk, 0, max(0, $room))."\n[output truncated by the panel]\n";
                $this->truncated = true;
            }
            $this->buffer .= $chunk;
        }

        // update.sh waits for an answer after its question, so nothing may
        // stay in the buffer until the next piece (E-216).
        if ($this->interactive() || microtime(true) - $this->lastFlush >= self::FLUSH_INTERVAL) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        $this->lastFlush = microtime(true);
        // A chunk may end inside a multibyte character; the database only
        // accepts valid UTF-8. The raw buffer stays intact for the next flush.
        // A terminal gets only what is new (E-276), so what it has must not
        // change any more: an unfinished character waits for its rest.
        $output = $this->interactive()
            ? mb_scrub((string) preg_replace('/(?:[\xC2-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF4][\x80-\xBF]{0,2})\z/', '', $this->buffer), 'UTF-8')
            : mb_scrub($this->buffer, 'UTF-8');
        $this->task->forceFill(['output' => $output])->save();
    }

    /**
     * update.sh and backup_and_restore.sh restore run in a terminal and ask
     * questions (E-216, E-218). Their output is kept as they wrote it, with
     * colours and rewritten lines; the browser shows it in a terminal.
     */
    private function interactive(): bool
    {
        return $this->task->script->hasTerminal();
    }
}
