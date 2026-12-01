<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Transport;

use Illuminate\Support\Facades\Log;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\Receive\Inbox;

/**
 * Sends the pages' reports this app received on to the service (POST /v1/relayed/browser-errors): right after the
 * response that took one in, and every minute (mybeast:errors-flush) for what is left. While the service is away
 * they wait in their spool; a report it refuses never fits and is not sent again.
 */
final readonly class ReceivedFlusher
{
    public function __construct(
        private Spool $spool,
        private Inbox $inbox,
        private ?ServiceClient $client,
        /** The errors spool: the quiet minute's note is one for both. */
        private Spool $notes,
    ) {}

    /** After a response: only when this process received something, and not within a minute of a send with no answer. */
    public function flushIfPending(): void
    {
        if ($this->inbox->pending() && ! Away::holds($this->notes)) {
            $this->flush(timeout: 3, maxBatches: 2);
        }
    }

    /** How many received reports wait to be passed on. */
    public function waiting(): int
    {
        return $this->client === null ? 0 : $this->spool->count();
    }

    /** @return int how many reports went out */
    public function flush(int $timeout = 15, int $maxBatches = 20): int
    {
        if ($this->client === null) {
            return 0;
        }

        $client = $this->client;
        $limit = new MonthlyLimit($this->spool, 'error events');

        $sent = $this->spool->drain(function (array $reports) use ($client, $timeout, $limit): bool {
            try {
                $result = $client->sendRelayed($reports, $timeout);
            } catch (TransportFailed $e) {
                Away::start($this->notes);
                Log::warning('My Beast errors: pages\' errors wait in the spool', ['reason' => $e->getMessage()]);

                return false;
            }

            Away::end($this->notes);

            foreach ($limit->sort($result['refused'] ?? [], ($result['accepted'] ?? 0) + ($result['duplicates'] ?? 0)) as $refused) {
                Log::warning('My Beast errors: the service refused a page\'s error', is_array($refused) ? $refused : []);
            }

            return true;
        }, maxBatches: $maxBatches);

        if ($this->spool->count() === 0) {
            $this->inbox->sent();
        }

        return $sent;
    }
}
