<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Transport;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** The host server talking to the service with its server secret (MYBEAST_ERRORS_SECRET). */
final readonly class ServiceClient
{
    public function __construct(
        private string $url,
        private string $secret,
    ) {}

    /**
     * One batch to POST /v1/errors, gzip. The service answers per event: refused ones are named (they never fit
     * and are not sent again).
     *
     * @param  list<array<string, mixed>>  $events
     * @return array{accepted: int, duplicates: int, refused: list<array{event_id: ?string, reason: string}>}
     */
    public function sendErrors(array $events, int $timeout): array
    {
        $body = (string) gzencode((string) json_encode(['events' => $events], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return $this->batch(fn (PendingRequest $http) => $http
            ->withHeaders(['Content-Encoding' => 'gzip'])
            ->withBody($body, 'application/json')
            ->post($this->url.'/v1/errors'), $timeout);
    }

    /**
     * Pages' errors this app received itself, to POST /v1/relayed/browser-errors, gzip
     * (schemas/v1/relayed-browser-errors.schema.json); answered like errors, per report.
     *
     * @param  list<array<string, mixed>>  $reports
     * @return array{accepted: int, duplicates: int, refused: list<array{event_id: ?string, reason: string}>}
     */
    public function sendRelayed(array $reports, int $timeout): array
    {
        $body = (string) gzencode((string) json_encode(['reports' => $reports], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return $this->batch(fn (PendingRequest $http) => $http
            ->withHeaders(['Content-Encoding' => 'gzip'])
            ->withBody($body, 'application/json')
            ->post($this->url.'/v1/relayed/browser-errors'), $timeout);
    }

    /**
     * One batch of performance samples to POST /v1/transactions, gzip; answered like errors, per transaction.
     *
     * @param  list<array<string, mixed>>  $transactions
     * @return array{accepted: int, duplicates: int, refused: list<array{id: ?string, reason: string}>}
     */
    public function sendTransactions(array $transactions, int $timeout): array
    {
        $body = (string) gzencode((string) json_encode(['transactions' => $transactions], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return $this->batch(fn (PendingRequest $http) => $http
            ->withHeaders(['Content-Encoding' => 'gzip'])
            ->withBody($body, 'application/json')
            ->post($this->url.'/v1/transactions'), $timeout);
    }

    /**
     * What the scheduler ran and what its schedule holds, to POST /v1/tasks, gzip (schemas/v1/task-report.schema.json);
     * answered like errors, per run.
     *
     * @param  array<string, mixed>  $report
     * @return array{accepted: int, duplicates: int, refused: list<array{id: ?string, reason: string}>}
     */
    public function sendTasks(array $report, int $timeout): array
    {
        $body = (string) gzencode((string) json_encode($report, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return $this->batch(fn (PendingRequest $http) => $http
            ->withHeaders(['Content-Encoding' => 'gzip'])
            ->withBody($body, 'application/json')
            ->post($this->url.'/v1/tasks'), $timeout);
    }

    /**
     * Notes of jobs that worked on a later try, to POST /v1/jobs, gzip (schemas/v1/job-recoveries.schema.json):
     * answered 202 with how many were taken and the ones refused. A service from before that door answers 404.
     *
     * @param  list<array<string, mixed>>  $notes
     * @return array{accepted: int, refused: list<array{uuid: ?string, reason: string}>}
     */
    public function sendJobs(array $notes, int $timeout): array
    {
        $body = (string) gzencode((string) json_encode(['jobs' => $notes], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return $this->batch(fn (PendingRequest $http) => $http
            ->withHeaders(['Content-Encoding' => 'gzip'])
            ->withBody($body, 'application/json')
            ->post($this->url.'/v1/jobs'), $timeout);
    }

    /**
     * A minute's exact counts of requests and jobs to POST /v1/counts, gzip (schemas/v1/counts.schema.json); answered
     * like errors, per entry - a batch whose id the service took before is all duplicates.
     *
     * @param  array<string, mixed>  $batch
     * @return array{accepted: int, duplicates: int, refused: list<array{name: ?string, reason: string}>}
     */
    public function sendCounts(array $batch, int $timeout): array
    {
        $body = (string) gzencode((string) json_encode($batch, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return $this->batch(fn (PendingRequest $http) => $http
            ->withHeaders(['Content-Encoding' => 'gzip'])
            ->withBody($body, 'application/json')
            ->post($this->url.'/v1/counts'), $timeout);
    }

    /**
     * POST /v1/checkins (schemas/v1/checkin.schema.json): this host can reach the service. It answers who it heard,
     * {"heard": true, "project": slug, "environment": name}.
     *
     * @param  array<string, mixed>  $checkin
     * @return array<string, mixed>
     */
    public function checkIn(array $checkin, int $timeout): array
    {
        return $this->call(fn (PendingRequest $http) => $http->post($this->url.'/v1/checkins', $checkin), $timeout);
    }

    /**
     * @param  array<string, mixed>|null  $packages  schemas/v1/release.schema.json's `packages`
     * @return array<string, mixed>
     */
    public function deployed(string $version, string $environment, ?array $packages = null): array
    {
        if ($packages === null) {
            return $this->call(fn (PendingRequest $http) => $http->post($this->url.'/api/v1/releases', ['version' => $version, 'environment' => $environment]), 30);
        }

        // With what the release runs (Packages\Lockfiles). A list the service does not take - too large for it or
        // what is in front of it, or one its rules refuse - left the release as it was: PackagesRefused, and the
        // caller says it again without the list.
        $refused = null;

        try {
            return $this->call(function (PendingRequest $http) use ($version, $environment, $packages, &$refused): Response {
                $response = $http->post($this->url.'/api/v1/releases', ['version' => $version, 'environment' => $environment, 'packages' => $packages]);

                if ($response->status() === 413 || ($response->status() === 422 && $response->json('field') === 'packages')) {
                    $refused = $response;
                }

                return $response;
            }, 30);
        } catch (TransportFailed $e) {
            if ($refused instanceof Response) {
                $said = $refused->json('message');

                throw new PackagesRefused(is_string($said) ? $said : 'It answered '.$refused->status().'.', $refused->status(), $e);
            }

            throw $e;
        }
    }

    /** @return array<string, mixed> */
    public function putReleaseFile(string $version, string $kind, string $name, string $bytes): array
    {
        return $this->call(fn (PendingRequest $http) => $http
            ->withBody($bytes, $kind === 'sourcemap' ? 'application/json' : 'font/woff2')
            ->put($this->url.'/api/v1/releases/'.rawurlencode($version).'/files/'.$kind.'/'.rawurlencode($name)), 60);
    }

    /**
     * DELETE /api/v1/subjects/{id} or /api/v1/accounts/{id}: everything the service keeps of one of the host's people
     * or accounts, erased. It answers {"erased": n}.
     *
     * @param  'subjects'|'accounts'  $what
     * @return array<string, mixed>
     */
    public function erase(string $what, string $id): array
    {
        return $this->call(fn (PendingRequest $http) => $http->delete($this->url.'/api/v1/'.$what.'/'.rawurlencode($id)), 30);
    }

    /**
     * A batch its door answers item by item ({accepted, duplicates, refused}). An answer without its count is not
     * that door's, whatever its status: what was sent waits.
     *
     * @param  callable(PendingRequest): Response  $request
     * @return array<string, mixed>
     */
    private function batch(callable $request, int $timeout): array
    {
        $answer = $this->call($request, $timeout);

        if (! is_int($answer['accepted'] ?? null)) {
            throw new TransportFailed('The service did not say what it took: '.mb_substr((string) json_encode($answer), 0, 200));
        }

        return $answer;
    }

    /**
     * Only the service's own answer is a yes. A redirect is never followed - where it leads is not the service -
     * and a 2xx that is no JSON is a page of something in front of it (a gate, a captive portal, a host's "moved"
     * page): nothing was taken, so what was sent waits.
     *
     * @param  callable(PendingRequest): Response  $request
     * @return array<string, mixed>
     */
    private function call(callable $request, int $timeout): array
    {
        try {
            $response = $request(Http::withToken($this->secret)->acceptJson()->withoutRedirecting()->timeout($timeout)->connectTimeout(min(5, $timeout)));
        } catch (Throwable $e) {
            throw new TransportFailed('The service could not be reached: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new TransportFailed('The service answered '.$response->status().': '.mb_substr($response->body(), 0, 300), $response->status());
        }

        $answer = $response->json();

        if (! is_array($answer)) {
            throw new TransportFailed('The answer was not the service\'s ('.$response->status().' '.mb_substr((string) $response->header('Content-Type'), 0, 60).'): '.mb_substr($response->body(), 0, 120));
        }

        return $answer;
    }
}
