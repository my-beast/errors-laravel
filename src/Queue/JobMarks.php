<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Queue;

/**
 * A queued job's mark while it runs: `<spool>/running/<process>.json`, written when the job starts and gone when it
 * ends in any way it can say so (done, thrown, released). A process that dies with the job - killed by the kernel's
 * or a container's out-of-memory killer, by the worker itself past its --timeout, by a stop that did not wait - says
 * nothing at all: no exception, no log line. Its mark stays, and DeadJobs reports it.
 *
 * Who is alive is the kernel's to say: the process holds a lock on `<process>.lock` for its whole life, and the
 * kernel lets go of it when the process ends, however it ends. Not the pid: a container's worker is pid 1 again
 * after every restart.
 *
 * Nothing here throws, and nothing here touches the database or the network: a mark that cannot be written is
 * simply not there.
 */
final class JobMarks
{
    /** A step (a query, a log line, an outgoing call) writes the mark again at most this often... */
    private const BEAT_SECONDS = 5;

    /** ...or when the job's memory grew by this much since: the last step before an out-of-memory kill is close to it. */
    private const BEAT_GROWTH = 32 * 1048576;

    /** The steps a mark keeps: the last of what the job did before it died. */
    private const STEPS = 20;

    private ?string $token = null;

    /** @var resource|null held for the process's life */
    private $lock = null;

    /** @var array<string, mixed>|null the running job's mark */
    private ?array $mark = null;

    private float $beatAt = 0.0;

    private int $beatMemory = 0;

    public function __construct(
        private readonly string $directory,
    ) {}

    /** `<spool>/running`. */
    public function directory(): string
    {
        return $this->directory;
    }

    /** This process's name among the marks, once it ran a job. */
    public function token(): ?string
    {
        return $this->token;
    }

    /** @return array<string, mixed>|null */
    public function running(): ?array
    {
        return $this->mark;
    }

    /**
     * A job starts: its mark is written - only while this process holds its lock, since a mark nobody vouches for
     * would be reported as dead.
     *
     * @param  array<string, mixed>  $mark
     */
    public function start(array $mark): void
    {
        $this->mark = null;

        if (! $this->locked()) {
            return;
        }

        $now = microtime(true);
        $memory = memory_get_usage(true);
        $this->mark = [
            ...$mark,
            'pid' => getmypid() ?: null,
            'server' => self::server(),
            'started_at' => round($now, 3),
            'seen_at' => round($now, 3),
            'memory_start_mb' => self::mb($memory),
            'memory_mb' => self::mb($memory),
            'peak_mb' => self::mb(memory_get_peak_usage(true)),
        ];
        $this->beatAt = $now;
        $this->beatMemory = $memory;
        $this->write();
    }

    /**
     * A step of the running job: the mark is written again now and then, with the time, the memory then and the last
     * steps, so a death says how long it ran and what it was doing.
     *
     * @param  \Closure(): list<array<string, mixed>>  $steps
     */
    public function beat(\Closure $steps): void
    {
        if ($this->mark === null) {
            return;
        }

        $now = microtime(true);
        $memory = memory_get_usage(true);

        if ($now - $this->beatAt < self::BEAT_SECONDS && $memory - $this->beatMemory < self::BEAT_GROWTH) {
            return;
        }

        $this->beatAt = $now;
        $this->beatMemory = $memory;
        $this->mark['steps'] = array_slice($steps(), -self::STEPS);
        $this->seen($now, $memory);
        $this->write();
    }

    /**
     * Something the dead job's report should say: it ran past its timeout, its worker was told to stop, its process
     * exited in the middle of it. Its process still runs then, so its last steps are kept with it (`$steps`): a beat
     * comes only every few seconds.
     *
     * @param  array<string, mixed>  $facts
     * @param  (\Closure(): list<array<string, mixed>>)|null  $steps
     */
    public function note(array $facts, ?\Closure $steps = null): void
    {
        if ($this->mark === null) {
            return;
        }

        $this->mark = [...$this->mark, ...$facts];

        if ($steps !== null) {
            $this->mark['steps'] = array_slice($steps(), -self::STEPS);
        }

        $this->seen(microtime(true), memory_get_usage(true));
        $this->write();
    }

    /** The job ended in a way it could say so: its mark goes. */
    public function finish(): void
    {
        if ($this->mark === null || $this->token === null) {
            return;
        }

        $this->mark = null;
        @unlink($this->file());
    }

    /**
     * The process ends while PHP still runs its shutdown: a job's mark that is still there stays, with how it ended
     * (DeadJobs reports it once the lock is let go of) - unless what ended it was reported already. With no job
     * running, the lock's file goes too.
     *
     * @param  'exit'|'fatal'|null  $ended  null: what ended it was reported
     */
    /** @param  (\Closure(): list<array<string, mixed>>)|null  $steps */
    public function shutdown(?string $ended, ?\Closure $steps = null): void
    {
        if ($this->mark !== null) {
            if ($ended !== null) {
                $this->note(['ended' => $ended], $steps);

                return;
            }

            $this->finish();
        }

        if ($this->lock !== null && $this->token !== null) {
            @unlink($this->directory.'/'.$this->token.'.lock');
            @flock($this->lock, LOCK_UN);
            @fclose($this->lock);
            $this->lock = null;
        }
    }

    /** The name of the machine, as the marks carry it: a spool shared between servers tells them apart by it. */
    public static function server(): string
    {
        return mb_substr((string) (gethostname() ?: 'unknown'), 0, 255);
    }

    public static function mb(int $bytes): float
    {
        return round($bytes / 1048576, 1);
    }

    private function seen(float $now, int $memory): void
    {
        if ($this->mark === null) {
            return;
        }

        $this->mark['seen_at'] = round($now, 3);
        $this->mark['memory_mb'] = self::mb($memory);
        $this->mark['peak_mb'] = self::mb(memory_get_peak_usage(true));
    }

    private function file(): string
    {
        return $this->directory.'/'.$this->token.'.json';
    }

    /**
     * Holds this process's lock, taking it on the first job. A lock whose file is no longer at its path (a cleanup
     * took the folder away) vouches for nothing anyone can see: it is taken again.
     */
    private function locked(): bool
    {
        if ($this->lock !== null) {
            if ($this->stillThere()) {
                return true;
            }

            @fclose($this->lock);
            $this->lock = null;
        }

        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0750, true) && ! is_dir($this->directory)) {
            return false;
        }

        $this->token ??= bin2hex(random_bytes(8));
        $lock = @fopen($this->directory.'/'.$this->token.'.lock', 'c');

        if ($lock === false) {
            return false;
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return false;
        }

        $this->lock = $lock;

        return true;
    }

    private function stillThere(): bool
    {
        if ($this->lock === null || $this->token === null) {
            return false;
        }

        $path = $this->directory.'/'.$this->token.'.lock';
        clearstatcache(true, $path);
        $held = @fstat($this->lock);
        $there = @stat($path);

        return $held !== false && $there !== false && $held['ino'] === $there['ino'] && $held['dev'] === $there['dev'];
    }

    /** Atomically: a sweeper never reads half a mark. Only while the lock is still the one at its path. */
    private function write(): void
    {
        if ($this->mark === null || $this->token === null || ! $this->stillThere()) {
            return;
        }

        $file = $this->file();
        $tmp = $file.'.tmp';

        if (@file_put_contents($tmp, json_encode($this->mark, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES)) !== false) {
            @rename($tmp, $file);
        }
    }
}
