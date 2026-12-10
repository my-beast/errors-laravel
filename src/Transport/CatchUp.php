<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Transport;

use Illuminate\Support\Facades\Log;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\Errors;
use Throwable;

/**
 * The scheduler's part, where no scheduler does it. Every minute `mybeast:errors-flush` sends what a request could
 * not (the service was away, a burst past its two batches, another request was sending) - this server's events and
 * the pages' errors it received (ReceivedFlusher) -, the performance samples and the hourly check-in. A server with no scheduler - or one whose scheduler runs on another disk, an `api` container
 * beside a `worker` one - never ran it: errors waited for the next request that had an error of its own, performance
 * was never sent, and Errors stopped hearing the environment between its errors.
 *
 * So the end of a request, a job or a command does that part instead: at most once in `catch_up_seconds`, after the
 * response has gone out, each call with a 3 second limit. Where the scheduler's flush ran in the last three minutes
 * it does nothing - there a request never holds its worker for the service, as before. While the service is away it
 * tries once a minute, and never within the quiet minute after a send that got no answer (Away).
 */
final class CatchUp
{
    /** Stamped by the scheduler's own flush: its minutely beat. */
    private const SCHEDULED = 'scheduled';

    private const LAST = 'caught-up';

    private const SCHEDULER_SEEN_SECONDS = 180;

    private const AFTER_A_FAILURE_SECONDS = 60;

    private const TIMEOUT = 3;

    public function __construct(
        private readonly Errors $errors,
        private readonly Spool $spool,
        private readonly Flusher $flusher,
        private readonly TransactionFlusher $transactions,
        private readonly ReceivedFlusher $received,
        private readonly int $every,
        /** Notes of jobs that worked on a later try (Jobs\Retries). */
        private readonly ?JobFlusher $jobs = null,
        /** Minutes of exact counts (Counts\Counting). */
        private readonly ?CountFlusher $counts = null,
    ) {}

    /** The scheduler runs the flush here: the ends of requests leave the rest to it. */
    public function scheduled(): void
    {
        $this->spool->stamp(self::SCHEDULED);
    }

    /** Two looks at a file's time: what every request's end costs where there is nothing to do. */
    public function due(?int $now = null): bool
    {
        if ($this->every < 1 || ! $this->errors->sending() || Away::holds($this->spool)) {
            return false;
        }

        $now ??= time();
        $scheduled = $this->spool->stamped(self::SCHEDULED);

        if ($scheduled !== null && $scheduled > $now - self::SCHEDULER_SEEN_SECONDS) {
            return false;
        }

        $last = $this->spool->stamped(self::LAST);

        return $last === null || $last <= $now - $this->every;
    }

    /** The service did not take what this process just tried to send: the next try is a minute away. */
    public function wait(?int $now = null): void
    {
        $this->spool->stamp(self::LAST, ($now ?? time()) + self::AFTER_A_FAILURE_SECONDS - max(1, $this->every));
    }

    /**
     * @param  'request'|'job'|'command'  $by  what ended (the check-in says so: the service then knows this
     *                                         environment speaks only when used, and its silence is no alarm)
     */
    public function run(string $by, ?int $now = null): void
    {
        $now ??= time();
        // First: the requests ending beside this one find it done.
        $this->spool->stamp(self::LAST, $now);

        try {
            if ($this->flusher->waiting() > 0 && $this->flusher->flush(self::TIMEOUT, maxBatches: 2) === 0) {
                // Away, or another process is sending them now.
                $this->wait($now);

                return;
            }

            if ($this->received->waiting() > 0 && $this->received->flush(self::TIMEOUT, maxBatches: 2) === 0) {
                $this->wait($now);

                return;
            }

            if ($this->errors->checkInDue()) {
                $this->errors->checkIn(timeout: self::TIMEOUT, by: $by);
            }

            if ($this->errors->measuring() && $this->transactions->waiting() > 0 && $this->transactions->flush(self::TIMEOUT, maxBatches: 2) === 0) {
                $this->wait($now);

                return;
            }

            if ($this->jobs !== null && $this->jobs->waiting() > 0 && $this->jobs->flush(self::TIMEOUT, maxBatches: 2) === 0) {
                $this->wait($now);

                return;
            }

            // The minutes of counts that ended (Counts\Counter): two at most.
            if ($this->counts !== null && $this->counts->waiting($now) > 0 && $this->counts->flush(self::TIMEOUT, maxBatches: 2, now: $now) === 0) {
                $this->wait($now);
            }
        } catch (TransportFailed $e) {
            Log::warning('My Beast errors: could not check in - its errors may not be arriving either. php artisan mybeast:errors-test says why.', ['reason' => $e->getMessage()]);
            $this->wait($now);
        } catch (Throwable) {
            // Catching up never breaks what just ended.
        }
    }
}
