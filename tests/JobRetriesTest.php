<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use MyBeast\Errors\Laravel\Transport\Flusher;
use MyBeast\Errors\Laravel\Transport\JobFlusher;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase;
use RuntimeException;

/**
 * Flaky or broken: a failed try's event says how the try ended, and a job that works on a later try leaves a note
 * for the service - on a real database queue, run by Laravel's own worker.
 */
final class JobRetriesTest extends TestCase
{
    private const SECRET = 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc';

    private string $spool;

    private string $jobs;

    /** How the service answers at /v1/jobs: a status, 202 by default. */
    private int $door = 202;

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/mybeast-errors-spool-'.bin2hex(random_bytes(4));
        $this->jobs = $this->spool.'-jobs';
        $app['config']->set('mybeast-errors.url', 'https://rec.example.test');
        $app['config']->set('mybeast-errors.secret', self::SECRET);
        $app['config']->set('mybeast-errors.spool_path', $this->spool);
        $app['config']->set('mybeast-errors.environment', 'production');
        $app['config']->set('mybeast-errors.release', 'r-42');
        $app['config']->set('mybeast-errors.jobs.spool_path', $this->jobs);
        // The end of a job sends nothing here: the notes wait for the flush the test runs.
        $app['config']->set('mybeast-errors.catch_up_seconds', 0);
        $app['config']->set('mybeast-errors.tasks.enabled', false);
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        $app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
        $app['config']->set('database.default', 'testing');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        // The events go out as on a worker; the notes wait for the flush a test runs.
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/v1/jobs') && $this->door !== 202
            ? Http::response('no', $this->door)
            : Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202));
    }

    protected function tearDown(): void
    {
        foreach ([$this->spool, $this->jobs] as $directory) {
            array_map('unlink', array_filter([...(glob($directory.'/*') ?: []), ...(glob($directory.'/.[a-z]*') ?: [])], 'is_file'));
            @rmdir($directory);
        }

        parent::tearDown();
    }

    public function test_a_job_that_fails_its_first_try_and_works_on_the_second_says_both(): void
    {
        dispatch(new FlakyJob(failures: 1));

        $this->work();
        $this->travel(11)->seconds();
        $this->work();

        $this->assertCount(1, $this->events());
        $job = $this->events()[0]['context']['job'];
        $this->assertSame(FlakyJob::class, $job['name']);
        $this->assertSame(1, $job['attempt']);
        $this->assertSame(3, $job['max_tries']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $job['uuid']);
        $this->assertSame('retried', $job['ended']);
        $this->assertSame(10, $job['retry_in'], 'the job\'s own backoff');

        $notes = $this->notes();
        $this->assertCount(1, $notes);
        $this->assertSame($job['uuid'], $notes[0]['uuid']);
        $this->assertSame(FlakyJob::class, $notes[0]['job']);
        $this->assertSame(2, $notes[0]['try']);
        $this->assertSame('production', $notes[0]['environment']);
        $this->assertSame('r-42', $notes[0]['release']);
        $this->assertSame([], Fixtures::violations(['jobs' => $notes], 'job-recoveries.schema.json'));
    }

    public function test_a_job_that_fails_every_try_says_its_last_one_failed_and_leaves_no_note(): void
    {
        dispatch(new FlakyJob(failures: 99));

        foreach (range(1, 3) as $try) {
            $this->work();
            $this->travel(11)->seconds();
        }

        $this->assertSame([[1, 'retried'], [2, 'retried'], [3, 'failed']], array_map(
            fn (array $event): array => [$event['context']['job']['attempt'], $event['context']['job']['ended']],
            $this->events(),
        ));
        $this->assertCount(1, array_unique(array_map(fn (array $event): string => $event['context']['job']['uuid'], $this->events())), 'one job, one uuid');
        $this->assertArrayNotHasKey('retry_in', $this->events()[2]['context']['job'], 'it is not tried again');
        $this->assertSame([], $this->notes());
    }

    public function test_a_job_that_works_at_once_leaves_no_note(): void
    {
        dispatch(new FlakyJob(failures: 0));

        $this->work();

        $this->assertSame([], $this->events());
        $this->assertSame([], $this->notes());
    }

    public function test_an_error_reported_by_hand_inside_a_job_does_not_end_its_try(): void
    {
        dispatch(new ReportingJob);

        $this->work();

        $this->assertCount(1, $this->events());
        $this->assertArrayNotHasKey('ended', $this->events()[0]['context']['job'], 'the job went on and worked');
        $this->assertArrayHasKey('uuid', $this->events()[0]['context']['job']);
    }

    public function test_a_job_released_and_done_on_its_second_try_leaves_a_note_too(): void
    {
        // A rate limit's release counts as a try: the note says only that it worked on try 2, and the service,
        // which never saw an event of its uuid, drops it after a day.
        dispatch(new ReleasingJob);

        $this->work();
        $this->work();

        $this->assertSame([], $this->events());
        $this->assertSame([2], array_column($this->notes(), 'try'));
    }

    public function test_the_sync_queue_is_left_alone(): void
    {
        config(['queue.default' => 'sync']);

        try {
            dispatch(new FlakyJob(failures: 1));
        } catch (RuntimeException) {
            // The sync queue throws into what dispatched it.
        }

        $this->assertSame([], $this->notes());
        $this->assertSame([], array_filter(array_map(fn (array $event): mixed => $event['context']['job'] ?? null, $this->events())));
    }

    public function test_the_flush_sends_the_notes_and_keeps_them_while_the_service_is_away(): void
    {
        dispatch(new FlakyJob(failures: 1));
        $this->work();
        $this->travel(11)->seconds();
        $this->work();

        $this->door = 503;
        $this->assertSame(0, app(JobFlusher::class)->flush());
        $this->assertCount(1, $this->notes(), 'it waits');

        $this->door = 202;
        $this->assertSame(1, app(JobFlusher::class)->flush());

        $sent = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0])->filter(fn (Request $request): bool => str_ends_with($request->url(), '/v1/jobs'))->values();
        $this->assertCount(2, $sent, 'the one that got no answer, and the one taken');
        $sent = $sent->slice(1)->values();
        $this->assertSame('gzip', $sent[0]->header('Content-Encoding')[0]);
        $this->assertSame('Bearer '.self::SECRET, $sent[0]->header('Authorization')[0]);
        $body = json_decode((string) gzdecode($sent[0]->body()), true);
        $this->assertSame([], Fixtures::violations($body, 'job-recoveries.schema.json'));
        $this->assertSame(2, $body['jobs'][0]['try']);
        $this->assertSame([], $this->notes(), 'sent, gone');
    }

    public function test_a_service_without_the_door_drops_the_notes(): void
    {
        dispatch(new FlakyJob(failures: 1));
        $this->work();
        $this->travel(11)->seconds();
        $this->work();

        $this->door = 404;

        app(JobFlusher::class)->flush();

        $this->assertSame([], $this->notes(), 'nothing would ever take them');
    }

    public function test_a_note_older_than_a_day_is_dropped_unsent(): void
    {
        dispatch(new FlakyJob(failures: 1));
        $this->work();
        $this->travel(11)->seconds();
        $this->work();
        $this->travelBack();

        $file = glob($this->jobs.'/*.json')[0];
        $note = json_decode((string) file_get_contents($file), true);
        $note['at'] = gmdate('Y-m-d\TH:i:s\Z', time() - 90000);
        file_put_contents($file, json_encode($note));

        app(JobFlusher::class)->flush();

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/jobs'));
        $this->assertSame([], $this->notes());
    }

    public function test_the_minutely_flush_sends_the_notes(): void
    {
        dispatch(new FlakyJob(failures: 1));
        $this->work();
        $this->travel(11)->seconds();
        $this->work();

        $this->artisan('mybeast:errors-flush')->expectsOutputToContain('Sent 1 note(s) of jobs that worked on a later try.')->assertSuccessful();
    }

    #[DefineEnvironment('jobsOff')]
    public function test_switched_off_nothing_is_marked_or_noted(): void
    {
        dispatch(new FlakyJob(failures: 1));
        $this->work();
        $this->travel(11)->seconds();
        $this->work();

        $this->assertArrayNotHasKey('ended', $this->events()[0]['context']['job']);
        $this->assertSame([], $this->notes());
    }

    /**
     * One try, as a worker runs it. A failed try's event is reported after the queue's last word on the job, and
     * goes with the next send: the end of a later job, or the minutely flush - sent here at once.
     */
    private function work(): void
    {
        $this->app->make('queue.worker')->runNextJob('database', 'default', new WorkerOptions(backoff: 0, sleep: 0, maxTries: 3));
        app(Flusher::class)->flush();
    }

    /** @return list<array<string, mixed>> the error events sent, in order */
    private function events(): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/v1/errors'))
            ->flatMap(fn (Request $request): array => json_decode((string) gzdecode($request->body()), true)['events'])
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> the notes that wait */
    private function notes(): array
    {
        $files = glob($this->jobs.'/*.json') ?: [];
        sort($files);

        return array_map(fn (string $file): array => json_decode((string) file_get_contents($file), true), $files);
    }

    protected function jobsOff($app): void
    {
        $app['config']->set('mybeast-errors.jobs.enabled', false);
    }
}

final class FlakyJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(public int $failures) {}

    public function handle(): void
    {
        if ($this->attempts() <= $this->failures) {
            throw new RuntimeException('The payment provider timed out');
        }
    }
}

final class ReportingJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(): void
    {
        report(new RuntimeException('A line of the import was skipped'));
    }
}

final class ReleasingJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public function handle(): void
    {
        if ($this->attempts() === 1) {
            $this->release(0);
        }
    }
}
