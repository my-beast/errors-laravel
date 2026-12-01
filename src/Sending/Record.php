<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Sending;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The record at home (MYBEAST_ERRORS_RECORD_CHANNEL): every report written whole to a log channel of the host's,
 * one line each (`mybeast.error`), before anything is sent. Name a channel that stays on this server or in its own
 * cloud - never one that ships its lines elsewhere.
 */
final class Record
{
    public const LINE = 'mybeast.error';

    private bool $failed = false;

    public function __construct(
        private readonly ?string $channel,
    ) {}

    public function kept(): bool
    {
        return $this->channel !== null && $this->channel !== '';
    }

    /**
     * @param  'server'|'browser'  $source
     * @param  array<string, mixed>  $report  the whole report, as captured or received
     * @return bool whether it is written
     */
    public function write(string $source, array $report): bool
    {
        if (! $this->kept()) {
            return false;
        }

        try {
            Log::channel($this->channel)->info(self::LINE, ['source' => $source, 'report' => $report]);

            return true;
        } catch (Throwable $e) {
            // Said once a process: a channel that does not exist fails on every report.
            if (! $this->failed) {
                $this->failed = true;
                Log::warning('My Beast errors: the record channel could not be written to', ['channel' => $this->channel, 'reason' => $e->getMessage()]);
            }

            return false;
        }
    }
}
