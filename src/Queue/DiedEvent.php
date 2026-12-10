<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Queue;

use DateTimeImmutable;
use DateTimeZone;
use MyBeast\Errors\Laravel\Capture\Contract;
use MyBeast\Errors\Laravel\Capture\Server;

/**
 * A job that died with its process, as an error event (schemas/v1/error-event.schema.json): `exception_class`
 * `JobDied` - a word the contract keeps for it, as `Message` for a report in words -, no frames (there is no stack:
 * that is the point), the job's context as any of its errors carry it, and `context.died` with what its mark knew.
 * Grouped by the job's class: every death of App\Jobs\ImportFeed is one issue, whatever killed it.
 */
final class DiedEvent
{
    public const CLASS_NAME = 'JobDied';

    /**
     * @param  array<string, mixed>  $mark  JobMarks' mark, as the dead process left it
     * @param  'worker'|'flush'  $foundBy
     * @return array<string, mixed>
     */
    public static function from(array $mark, string $foundBy): array
    {
        $name = self::text($mark['name'] ?? null) ?? 'a job';
        $attempt = self::number($mark['attempt'] ?? null);
        $message = self::message($name, $attempt, $mark);
        $environment = Contract::environment(self::text($mark['environment'] ?? null));
        $release = self::text($mark['release'] ?? null);
        $queue = self::text($mark['queue'] ?? null);
        $startedAt = (float) ($mark['started_at'] ?? 0);
        $seenAt = max($startedAt, (float) ($mark['seen_at'] ?? $startedAt));
        $transaction = mb_substr('job '.$name, 0, 255);

        $job = array_filter([
            'name' => $name,
            'queue' => $queue,
            'connection' => self::text($mark['connection'] ?? null),
            'attempt' => $attempt,
            'max_tries' => self::number($mark['max_tries'] ?? null),
            'died_before' => self::number($mark['died_before'] ?? null),
        ], fn (mixed $value): bool => $value !== null);

        $died = array_filter([
            'how' => self::how($mark),
            'ran_seconds' => $startedAt > 0 ? round($seenAt - $startedAt, 1) : null,
            'started_at' => $startedAt > 0 ? self::moment($startedAt) : null,
            'last_seen_at' => $startedAt > 0 ? self::moment($seenAt) : null,
            'memory_start_mb' => self::size($mark['memory_start_mb'] ?? null),
            'memory_mb' => self::size($mark['memory_mb'] ?? null),
            'peak_mb' => self::size($mark['peak_mb'] ?? null),
            'memory_limit_mb' => self::size($mark['memory_limit_mb'] ?? null),
            'container_memory_mb' => self::size($mark['container_memory_mb'] ?? null),
            'worker_memory_mb' => self::size($mark['worker_memory_mb'] ?? null),
            'timeout' => self::number($mark['timeout'] ?? null),
            'retry_after' => self::number($mark['retry_after'] ?? null),
            'stopping' => self::text($mark['stopping'] ?? null),
            'pid' => self::number($mark['pid'] ?? null),
            // Not the machine's name: the mark keeps it for the sweep's rule, and a laptop's is its owner's more often
            // than not. The id below hashes it, which tells nothing of it.
            'found_by' => $foundBy,
        ], fn (mixed $value): bool => $value !== null);

        $steps = array_values(array_filter((array) ($mark['steps'] ?? []), 'is_array'));

        return [
            'event_id' => self::id($mark),
            'occurred_at' => self::moment($seenAt > 0 ? $seenAt : microtime(true)),
            'platform' => 'php',
            'level' => 'fatal',
            'exception_class' => self::CLASS_NAME,
            'message' => $message,
            'exceptions' => [['class' => self::CLASS_NAME, 'message' => $message, 'frames' => []]],
            'transaction' => $transaction,
            'request_method' => null,
            'request_url' => null,
            'request_id' => null,
            'subject' => null,
            'account' => null,
            'internal' => false,
            'environment' => $environment,
            'release' => $release === null ? null : mb_substr($release, 0, 64),
            // The server the job ran on, by the name its errors carry - written into the mark when the job started,
            // never the sweeper's (Capture\Server: none on a person's own computer).
            'server' => is_string($mark['server_name'] ?? null) ? Server::clean($mark['server_name']) : null,
            'fingerprint' => ['died', mb_substr($name, 0, 200)],
            'context' => array_filter([
                'runtime' => array_filter([
                    'php' => self::text($mark['php'] ?? null),
                    'laravel' => self::text($mark['laravel'] ?? null),
                    'sapi' => 'cli',
                    'os' => PHP_OS_FAMILY,
                    'memory_peak_mb' => self::size($mark['peak_mb'] ?? null),
                ], fn (mixed $value): bool => $value !== null),
                'breadcrumbs' => $steps === [] ? null : $steps,
                'job' => $job,
                'died' => $died,
                'tags' => array_filter([
                    'environment' => $environment,
                    'release' => $release === null ? null : mb_substr($release, 0, 64),
                    'transaction' => $transaction,
                    'runtime' => is_string($mark['php'] ?? null) ? 'php '.implode('.', array_slice(explode('.', $mark['php']), 0, 2)) : null,
                    'handled_by' => 'queue',
                    'queue' => $queue,
                ], fn (mixed $value): bool => $value !== null),
            ], fn (mixed $value): bool => $value !== null),
        ];
    }

    /** What ended it, as far as the mark can tell: `timed_out`, `stopped`, `exited`, `fatal`, else `killed`. */
    public static function how(array $mark): string
    {
        return match (true) {
            ($mark['timed_out'] ?? false) === true => 'timed_out',
            ($mark['ended'] ?? null) === 'exit' => 'exited',
            ($mark['ended'] ?? null) === 'fatal' => 'fatal',
            is_string($mark['stopping'] ?? null) => 'stopped',
            default => 'killed',
        };
    }

    /** @param  array<string, mixed>  $mark */
    private static function message(string $name, ?int $attempt, array $mark): string
    {
        $try = $attempt === null ? '' : ' (try '.$attempt.')';
        $timeout = self::number($mark['timeout'] ?? null);

        $what = match (self::how($mark)) {
            'timed_out' => $timeout === null
                ? 'it ran past its timeout and the worker killed its process'
                : 'it ran past its timeout of '.$timeout.' s and the worker killed its process',
            'exited' => 'the process exited in the middle of it and raised no error',
            'fatal' => 'the process ended on a fatal error that wasn\'t reported',
            'stopped' => 'its worker was told to stop and was killed before the job finished',
            default => 'the process was killed and raised no error',
        };

        $message = 'Died while running '.$name.$try.': '.$what;
        $startedAt = (float) ($mark['started_at'] ?? 0);
        $seenAt = (float) ($mark['seen_at'] ?? 0);
        $memory = self::size($mark['memory_mb'] ?? null);

        // How long it ran and its memory, from the last step its mark saw - when there was one after the start. A
        // timeout says how long already.
        if (self::how($mark) === 'timed_out') {
            $message .= $memory === null ? '' : '. It held '.self::megabytes($memory).' when it timed out';
        } elseif ($startedAt > 0 && $seenAt - $startedAt >= 1) {
            $message .= '. It ran at least '.self::duration($seenAt - $startedAt).($memory === null ? '' : ' and held '.self::megabytes($memory).' at its last step');
        }

        return mb_substr($message, 0, 2000);
    }

    /**
     * The same death always gets the same id: a sweep cut short and run again sends a duplicate, which the service
     * counts once.
     *
     * @param  array<string, mixed>  $mark
     */
    private static function id(array $mark): string
    {
        $hash = sha1(implode('|', [
            'died',
            self::text($mark['server'] ?? null) ?? '',
            (string) self::number($mark['pid'] ?? null),
            self::text($mark['uuid'] ?? null) ?? '',
            (string) self::number($mark['attempt'] ?? null),
            sprintf('%.3F', (float) ($mark['started_at'] ?? 0)),
        ]));

        // A UUID's shape (version 8: made by the sender's own rule).
        return substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-8'.substr($hash, 13, 3).'-'
            .dechex(8 | (intval($hash[16], 16) & 3)).substr($hash, 17, 3).'-'.substr($hash, 20, 12);
    }

    private static function moment(float $at): string
    {
        $moment = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $at)) ?: new DateTimeImmutable;

        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.vP');
    }

    private static function duration(float $seconds): string
    {
        $seconds = (int) floor($seconds);

        return match (true) {
            $seconds < 120 => $seconds.' s',
            $seconds < 7200 => intdiv($seconds, 60).' min',
            default => round($seconds / 3600, 1).' h',
        };
    }

    private static function megabytes(float $mb): string
    {
        return $mb >= 1024 ? round($mb / 1024, 1).' GB' : (int) round($mb).' MB';
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr($value, 0, 255) : null;
    }

    private static function number(mixed $value): ?int
    {
        return is_int($value) || (is_float($value) && is_finite($value)) ? (int) $value : null;
    }

    private static function size(mixed $value): ?float
    {
        return (is_int($value) || is_float($value)) && $value >= 0 ? round((float) $value, 1) : null;
    }
}
