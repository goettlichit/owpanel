<?php

namespace App\Servers;

use App\Enums\ServerScript;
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
        $output = mb_scrub($this->buffer, 'UTF-8');
        // update.sh of Mailcow writes to a terminal (E-216): its colours and
        // progress lines are made readable.
        if ($this->interactive()) {
            $output = self::plain($output);
        }
        $this->task->forceFill(['output' => $output])->save();
    }

    /**
     * update.sh and backup_and_restore.sh restore run in a terminal and ask
     * questions (E-216, E-218).
     */
    private function interactive(): bool
    {
        return in_array($this->task->script, [ServerScript::MailcowUpdate, ServerScript::MailcowRestore], true);
    }

    /**
     * Terminal output as plain text: no escape sequences, Windows line ends
     * become Unix ones, and of a line rewritten with \r only its last state
     * stays.
     */
    public static function plain(string $output): string
    {
        $output = (string) preg_replace('/\e\[[0-9;?]*[ -\/]*[@-~]|\e\][^\a\e]*(\a|\e\\\\)|\e[@-Z\\\\-_]/', '', $output);
        $output = str_replace("\r\n", "\n", $output);

        // Greedy up to the last \r of each line.
        return (string) preg_replace('/^[^\n]*\r/m', '', $output);
    }
}
