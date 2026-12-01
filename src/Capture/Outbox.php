<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Capture;

use MyBeast\Errors\Laravel\Sending\NoPerson;
use MyBeast\Errors\Laravel\Sending\Record;
use MyBeast\Errors\Laravel\Sending\Sends;

/**
 * Where a captured event goes in a running app: into the record at home first, whole (when the host named one), then
 * into the spool as far as the setting lets it leave - whole, without the person, or not at all.
 */
final readonly class Outbox implements EventSink
{
    public function __construct(
        private SpoolSink $spool,
        private Record $record,
        private string $sends,
    ) {}

    public function put(array $event): void
    {
        $this->record->write('server', $event);

        match ($this->sends) {
            Sends::NOTHING => null,
            Sends::NO_PERSON => $this->spool->put(NoPerson::event($event)),
            default => $this->spool->put($event),
        };
    }
}
