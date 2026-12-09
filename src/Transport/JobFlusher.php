<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Transport;

use Illuminate\Support\Facades\Log;
use MyBeast\Errors\Laravel\Capture\Spool;

/**
 * Sends the notes of jobs that worked on a later try (Jobs\Retries) to POST /v1/jobs: from the SDK's minutely
 * flush, and where no scheduler runs it from the end of a job, as the rest of the scheduler's part (CatchUp). Never
 * from the job itself. They are not error events: not counted against the month, never an issue of their own.
 *
 * A service from before that door answers 404: the notes are dropped then - nothing would ever take them - and the
 * host's log says so once a day.
 */
final readonly class JobFlusher
{
    private const BATCH = 200;

    /** The day the log last said the service has no door for the notes. */
    private const NO_DOOR = 'no-door';

    /** A note older than this is dropped unsent: the service keeps one for an event of the same job a day. */
    private const KEPT_SECONDS = 86400;

    public function __construct(
        private Spool $spool,
        private ?ServiceClient $client,
    ) {}

    /** How many notes wait in the spool. */
    public function waiting(): int
    {
        return $this->client === null ? 0 : $this->spool->count();
    }

    /** @return int how many notes went out */
    public function flush(int $timeout = 15, int $maxBatches = 10): int
    {
        if ($this->client === null) {
            return 0;
        }

        $client = $this->client;
        $spool = $this->spool;

        return $this->spool->drain(function (array $notes) use ($client, $timeout, $spool): bool {
            $notes = array_values(array_filter($notes, fn (array $note): bool => self::fresh($note)));

            if ($notes === []) {
                return true;
            }

            try {
                $result = $client->sendJobs($notes, $timeout);
            } catch (TransportFailed $e) {
                if ($e->getCode() === 404) {
                    if ($spool->note(self::NO_DOOR) !== gmdate('Y-m-d')) {
                        $spool->setNote(self::NO_DOOR, gmdate('Y-m-d'));
                        Log::info('My Beast errors: the service does not take notes of jobs that worked on a later try yet; they are dropped.');
                    }

                    return true;
                }

                Log::warning('My Beast errors: notes of jobs that worked on a later try wait in the spool', ['reason' => $e->getMessage()]);

                return false;
            }

            foreach ($result['refused'] ?? [] as $refused) {
                Log::warning('My Beast errors: the service refused a note of a job that worked on a later try', is_array($refused) ? $refused : []);
            }

            return true;
        }, self::BATCH, $maxBatches);
    }

    /** @param  array<string, mixed>  $note */
    private static function fresh(array $note): bool
    {
        $at = is_string($note['at'] ?? null) ? strtotime($note['at']) : false;

        return $at !== false && $at > time() - self::KEPT_SECONDS;
    }
}
