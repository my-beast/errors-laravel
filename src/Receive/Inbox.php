<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Receive;

use Illuminate\Support\Facades\Log;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\Sending\NoPerson;
use MyBeast\Errors\Laravel\Sending\Record;
use MyBeast\Errors\Laravel\Sending\Sends;

/**
 * Where a page's report goes once this app received it: into the record at home first, whole, then into a spool of
 * its own as far as the setting lets it leave (Transport\ReceivedFlusher sends it on from there).
 */
final class Inbox
{
    private bool $pending = false;

    public function __construct(
        private readonly Spool $spool,
        private readonly Record $record,
        private readonly string $sends,
    ) {}

    /**
     * @param  array<string, mixed>  $item  Receiving::item()
     * @return bool whether it is kept anywhere: in the record, in the spool, or both
     */
    public function take(array $item): bool
    {
        $recorded = $this->record->write('browser', $item);

        if ($this->sends === Sends::NOTHING) {
            return $recorded;
        }

        if ($this->spool->write($this->sends === Sends::NO_PERSON ? NoPerson::report($item) : $item)) {
            $this->pending = true;

            return true;
        }

        Log::warning('My Beast errors: a page\'s error is not passed on (the spool is full or not writable).', ['recorded' => $recorded]);

        return $recorded;
    }

    public function pending(): bool
    {
        return $this->pending;
    }

    public function sent(): void
    {
        $this->pending = false;
    }
}
