<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Counts;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Routing\Route;
use MyBeast\Errors\Laravel\Capture\Livewire;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Exact counts of what this process served and ran (schemas/v1/counts.schema.json): every request by its route's
 * pattern and its status, every job attempt by its class and how it ended. Summed in memory while the work runs, and
 * written after it - after the response has gone out, or after a worker's job - as one append to the file of the
 * minute: `{count}\t{kind}\t{status}\t{release}\t{name}` a line. Nothing here touches the network or the database;
 * Transport\CountFlusher sums the minutes and sends them.
 *
 * Never a path, an id or a value: a route is its method and URI pattern ("POST /orders", "GET /posts/{post}"), a
 * Livewire update its component (every Livewire call goes to one route), a request no route answered one bucket with
 * no name, a job its class.
 */
final class Counter
{
    /** The SDK's own routes (the receive, token and webhook routes) are not the app's traffic. */
    private const OWN_ROUTES = 'mybeast.errors.';

    /** @var array<string, int> "kind\tstatus\tname" => how many */
    private array $pending = [];

    private readonly string $release;

    public function __construct(
        private readonly string $directory,
        ?string $release,
    ) {
        $this->release = strtr((string) $release, "\t\r\n", '   ');
    }

    /** A request the kernel answered: by its route, once. */
    public function request(Request $request, Response $response): void
    {
        try {
            $route = $request->route();

            if ($route instanceof Route) {
                if (str_starts_with((string) $route->getName(), self::OWN_ROUTES)) {
                    return;
                }

                $livewire = Livewire::isUpdate($request) ? Livewire::called($request) : null;
                $name = $livewire !== null ? 'LIVEWIRE '.$livewire['component'] : $request->method().' /'.ltrim($route->uri(), '/');
            } else {
                // No route answered (a 404, a 405): one bucket, and never the path - it may hold anything.
                $name = '';
            }

            $this->add('request', self::status($response->getStatusCode()), $name);
        } catch (Throwable) {
            // Counting never breaks a request.
        }
    }

    /**
     * A job attempt ended: processed, or failed (it threw, or failed itself). A worker's is written at once; one run
     * on the sync queue goes with the request or command that ran it.
     */
    public function job(Job $job, bool $failed): void
    {
        try {
            $this->add('job', $failed ? 'failed' : 'processed', $job->resolveName());

            if (! $job instanceof SyncJob) {
                $this->write();
            }
        } catch (Throwable) {
            // Counting never breaks a job.
        }
    }

    /**
     * What waits in memory, appended to the minute's file. One write, a line a key; nothing when nothing waits.
     *
     * @param  int|null  $at  the moment written at (a test's clock): it names the minute's file
     */
    public function write(?int $at = null): void
    {
        if ($this->pending === []) {
            return;
        }

        $lines = '';

        foreach ($this->pending as $key => $count) {
            [$kind, $status, $name] = explode("\t", $key, 3);
            $lines .= $count."\t".$kind."\t".$status."\t".$this->release."\t".$name."\n";
        }

        $this->pending = [];
        $file = $this->directory.'/'.gmdate('YmdHi', $at ?? time()).'.counts';

        // The folder is there after the first write: one call, and a second only the first time.
        if (@file_put_contents($file, $lines, FILE_APPEND | LOCK_EX) === false && ! is_dir($this->directory)) {
            @mkdir($this->directory, 0750, true);
            @file_put_contents($file, $lines, FILE_APPEND | LOCK_EX);
        }
    }

    /** "404" for each 4xx, the class for the others: "2xx", "3xx", "5xx" ("1xx" below 200). */
    public static function status(int $code): string
    {
        return match (true) {
            $code >= 400 && $code <= 499 => (string) $code,
            $code >= 500 => '5xx',
            $code >= 300 => '3xx',
            $code >= 200 => '2xx',
            default => '1xx',
        };
    }

    private function add(string $kind, string $status, string $name): void
    {
        $key = $kind."\t".$status."\t".mb_substr(strtr($name, "\t\r\n", '   '), 0, 255);
        $this->pending[$key] = ($this->pending[$key] ?? 0) + 1;
    }
}
