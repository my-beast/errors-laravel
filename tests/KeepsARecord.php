<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Contracts\Foundation\Application;
use Monolog\Formatter\JsonFormatter;
use MyBeast\Errors\Laravel\Sending\Record;

/**
 * A test app with a record at home: a log channel of its own (`record`) writing JSON lines to a file the test reads
 * back. The record is whatever the host's channel writes, so the tests read it as the host's log store would.
 */
trait KeepsARecord
{
    private ?string $recordFile = null;

    /** Call from defineEnvironment(). */
    protected function recordInto(Application $app, bool $on = true): void
    {
        $this->recordFile = sys_get_temp_dir().'/mybeast-errors-record-'.bin2hex(random_bytes(4)).'.log';
        $app['config']->set('logging.channels.record', [
            'driver' => 'single',
            'path' => $this->recordFile,
            'formatter' => JsonFormatter::class,
        ]);
        $app['config']->set('mybeast-errors.record_channel', $on ? 'record' : null);
    }

    /**
     * The reports written so far, oldest first.
     *
     * @return list<array{source: string, report: array<string, mixed>}>
     */
    protected function recorded(): array
    {
        if ($this->recordFile === null || ! is_file($this->recordFile)) {
            return [];
        }

        $lines = array_filter(array_map(
            static fn (string $line): ?array => json_decode($line, true),
            file($this->recordFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
        ));

        return array_values(array_map(
            static fn (array $line): array => $line['context'],
            array_filter($lines, static fn (array $line): bool => ($line['message'] ?? null) === Record::LINE),
        ));
    }

    protected function forgetRecord(): void
    {
        if ($this->recordFile !== null && is_file($this->recordFile)) {
            unlink($this->recordFile);
        }
    }
}
