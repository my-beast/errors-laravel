<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Transport;

use Illuminate\Support\Facades\Log;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\Capture\SpoolSink;

/**
 * Sends the spool to the service: right after a response went out (the request's terminating callbacks), after each
 * queued job, when a process ends on a fatal error, and every minute (mybeast:errors-flush) for whatever is left -
 * or, where no scheduler runs that, from the end of a later request (CatchUp). A request's flush is short - it must
 * never hold a PHP worker for long; the minutely run takes its time.
 */
final readonly class Flusher
{
    public function __construct(
        private Spool $spool,
        private SpoolSink $sink,
        private ?ServiceClient $client,
    ) {}

    /**
     * After a response or a job: only when this process captured something, and not within a minute of a send that
     * got no answer (Away) - the minutely run tries then, or where no scheduler runs it the end of a later request
     * (CatchUp).
     *
     * @return bool false when nothing went: the service is away, or another process is sending
     */
    public function flushIfPending(): bool
    {
        if (! $this->sink->pending()) {
            return true;
        }

        if (Away::holds($this->spool)) {
            return false;
        }

        return $this->flush(timeout: 3, maxBatches: 2) > 0 || $this->waiting() === 0;
    }

    /** How many events wait in the spool. */
    public function waiting(): int
    {
        return $this->client === null ? 0 : $this->spool->count();
    }

    /** @return int how many events went out */
    public function flush(int $timeout = 15, int $maxBatches = 20): int
    {
        if ($this->client === null) {
            return 0;
        }

        $client = $this->client;
        $limit = new MonthlyLimit($this->spool, 'error events');
        $sent = $this->spool->drain(function (array $events) use ($client, $timeout, $limit): bool {
            try {
                $result = $client->sendErrors($events, $timeout);
            } catch (TransportFailed $e) {
                Away::start($this->spool);
                Log::warning('My Beast errors: errors wait in the spool', ['reason' => $e->getMessage()]);

                return false;
            }

            Away::end($this->spool);

            foreach ($limit->sort($result['refused'] ?? [], ($result['accepted'] ?? 0) + ($result['duplicates'] ?? 0)) as $refused) {
                Log::warning('My Beast errors: the service refused an error event', is_array($refused) ? $refused : []);
            }

            return true;
        }, maxBatches: $maxBatches);

        if ($this->spool->count() === 0) {
            $this->sink->sent();
        }

        return $sent;
    }
}
