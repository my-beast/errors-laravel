<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Queue;

use Illuminate\Contracts\Foundation\Application;
use MyBeast\Errors\Laravel\Capture\EventSink;
use Throwable;

/**
 * The sweep: the marks of jobs whose process is gone (JobMarks), each reported once as an error event (DiedEvent).
 * Run when a worker starts (and on a process's first job, which is how `queue:listen` runs them) and by
 * `mybeast:errors-flush` every minute.
 *
 * Gone means: on this server, nobody holds the mark's lock (the kernel let go of it when the process ended, however
 * it ended); from another server sharing the spool, nobody holds it either and the job started longer ago than its
 * timeout (else the queue's retry_after, an hour at least) and a minute - a lock across machines is not to be
 * trusted. A mark is claimed by renaming it before it is reported: two sweeps never report one death twice.
 */
final class DeadJobs
{
    /** A claim this old was cut short (the sweeping process died too): it is taken again. */
    private const CLAIM_STALE = 300;

    /** A lock's file with no mark beside it, free and this old, is left over from a process that ended between jobs. */
    private const LEFTOVER = 60;

    /** Under a job with no timeout of its own, another server's mark waits at least this long. */
    private const NO_TIMEOUT = 3600;

    private const MARGIN = 60;

    /** How long a job's earlier deaths are kept for its later tries' reports. */
    private const KEEP_DEATHS = 7 * 86400;

    public function __construct(
        private readonly Application $app,
    ) {}

    /** `<spool>/running`. */
    public function directory(): string
    {
        return rtrim((string) $this->app['config']->get('mybeast-errors.spool_path'), '/').'/running';
    }

    /**
     * @param  'worker'|'flush'  $by
     * @return int how many dead jobs were reported
     */
    public function sweep(string $by = 'flush'): int
    {
        $directory = $this->directory();

        if ($this->app['config']->get('mybeast-errors.died_jobs', true) === false || ! is_dir($directory)) {
            return 0;
        }

        $reported = 0;
        $here = JobMarks::server();
        $own = $this->app->bound(JobMarks::class) ? $this->app->make(JobMarks::class)->token() : null;

        foreach (glob($directory.'/*.json') ?: [] as $file) {
            $token = basename($file, '.json');

            if ($token === $own || preg_match('/^[a-f0-9]{16}$/', $token) !== 1) {
                continue;
            }

            $mark = self::read($file);

            if ($mark === null) {
                // Half a file, or none: a mark is written whole (by a rename), so this is no mark of a running job.
                if (self::olderThan($file, 3600)) {
                    @unlink($file);
                }

                continue;
            }

            $lock = $this->free($directory, $token);

            if ($lock === false) {
                continue; // Held: its process runs.
            }

            if (($mark['server'] ?? null) !== $here && ! self::overdue($mark)) {
                self::let($lock);

                continue;
            }

            $claimed = $directory.'/'.$token.'.claimed';

            if (! @rename($file, $claimed)) {
                self::let($lock);

                continue; // Another sweep took it.
            }

            @touch($claimed);
            $reported += $this->report($directory, $token, $mark, $claimed, $lock, $by) ? 1 : 0;
        }

        // A sweep that died between its claim and its report: the claim is taken again, with the same event id.
        foreach (glob($directory.'/*.claimed') ?: [] as $claimed) {
            $mark = self::olderThan($claimed, self::CLAIM_STALE) ? self::read($claimed) : null;

            if ($mark !== null && @touch($claimed)) {
                $reported += $this->report($directory, basename($claimed, '.claimed'), $mark, $claimed, null, $by) ? 1 : 0;
            }
        }

        $this->tidy($directory);

        return $reported;
    }

    /**
     * How many earlier tries of this job died here, as a later try's reports say ("its earlier tries died without
     * finishing"). Null when none did - or none this spool saw.
     */
    public function diedBefore(?string $uuid): ?int
    {
        $file = $this->deathsFile($uuid);
        $deaths = $file === null ? null : self::read($file);

        return is_int($deaths['count'] ?? null) && $deaths['count'] > 0 ? $deaths['count'] : null;
    }

    /**
     * @param  resource|null  $lock  held by this sweep while the dead process's lock file is still there
     * @param  array<string, mixed>  $mark
     * @param  'worker'|'flush'  $by
     */
    private function report(string $directory, string $token, array $mark, string $claimed, $lock, string $by): bool
    {
        try {
            $this->app->make(EventSink::class)->put(DiedEvent::from($mark, $by));
        } catch (Throwable) {
            self::let($lock);

            return false; // Claimed still: the next sweep after CLAIM_STALE tries it again.
        }

        $this->noteDeath($mark);
        @unlink($claimed);
        @unlink($directory.'/'.$token.'.lock');
        self::let($lock);

        return true;
    }

    /** @param  array<string, mixed>  $mark */
    private function noteDeath(array $mark): void
    {
        $file = $this->deathsFile(is_string($mark['uuid'] ?? null) ? $mark['uuid'] : null);

        if ($file === null || (! is_dir(dirname($file)) && ! @mkdir(dirname($file), 0750, true) && ! is_dir(dirname($file)))) {
            return;
        }

        $deaths = self::read($file) ?? [];
        $count = (is_int($deaths['count'] ?? null) ? $deaths['count'] : 0) + 1;

        if (@file_put_contents($file.'.tmp', (string) json_encode(['count' => $count, 'last_attempt' => $mark['attempt'] ?? null])) !== false) {
            @rename($file.'.tmp', $file);
        }
    }

    private function deathsFile(?string $uuid): ?string
    {
        if ($uuid === null || preg_match('/^[A-Za-z0-9-]{1,64}$/', $uuid) !== 1) {
            return null;
        }

        return $this->directory().'/died/'.$uuid.'.json';
    }

    /** What processes that ended between jobs left, files a write cut short left, and deaths kept long enough. */
    private function tidy(string $directory): void
    {
        foreach (glob($directory.'/*.lock') ?: [] as $file) {
            $token = basename($file, '.lock');

            if (is_file($directory.'/'.$token.'.json') || is_file($directory.'/'.$token.'.claimed') || ! self::olderThan($file, self::LEFTOVER)) {
                continue;
            }

            $lock = $this->free($directory, $token);

            if (is_resource($lock)) {
                @unlink($file);
                self::let($lock);
            }
        }

        foreach (glob($directory.'/*.tmp') ?: [] as $file) {
            if (self::olderThan($file, 3600)) {
                @unlink($file);
            }
        }

        foreach (glob($directory.'/died/*.json') ?: [] as $file) {
            if (self::olderThan($file, self::KEEP_DEATHS)) {
                @unlink($file);
            }
        }
    }

    /**
     * The mark's lock, taken: its process is gone. False while someone holds it; null when its file is not there.
     *
     * @return resource|false|null
     */
    private function free(string $directory, string $token)
    {
        $lock = @fopen($directory.'/'.$token.'.lock', 'r');

        if ($lock === false) {
            return null;
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return false;
        }

        return $lock;
    }

    /** @param  resource|false|null  $lock */
    private static function let($lock): void
    {
        if (is_resource($lock)) {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * Another server's mark: its job cannot be running any more - the worker would have killed it at its timeout -,
     * or with no timeout it has outlived the queue's retry_after (by then another worker ran it again anyway).
     *
     * @param  array<string, mixed>  $mark
     */
    private static function overdue(array $mark): bool
    {
        $timeout = is_int($mark['timeout'] ?? null) && $mark['timeout'] > 0 ? $mark['timeout'] : null;
        $retryAfter = is_int($mark['retry_after'] ?? null) ? $mark['retry_after'] : 0;
        $limit = $timeout ?? max($retryAfter, self::NO_TIMEOUT);

        return (float) ($mark['started_at'] ?? 0) + $limit + self::MARGIN < microtime(true);
    }

    /** @return array<string, mixed>|null */
    private static function read(string $file): ?array
    {
        $content = @file_get_contents($file);
        $value = $content === false ? null : json_decode($content, true);

        return is_array($value) ? $value : null;
    }

    private static function olderThan(string $file, int $seconds): bool
    {
        clearstatcache(true, $file);
        $at = @filemtime($file);

        return $at !== false && $at < time() - $seconds;
    }
}
