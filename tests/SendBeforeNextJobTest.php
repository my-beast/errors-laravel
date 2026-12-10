<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use Orchestra\Testbench\TestCase;
use RuntimeException;

/**
 * A job's own error leaves before the worker takes the next job. Laravel reports a failed job's exception after the
 * job's last event, so the send after each job came too early for it: it went with the end of the next job, or the
 * minutely flush - and on a quiet queue with no scheduler, a job that failed for good waited for the next one. On a
 * real database queue, in Laravel's own worker loop, as `queue:work --stop-when-empty` runs it.
 */
final class SendBeforeNextJobTest extends TestCase
{
    private const SECRET = 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc';

    private string $spool;

    /** @var list<string> in order: each time the worker went for a job, each call that took errors to the service */
    private array $seen = [];

    /** How the service answers. */
    private int $status = 202;

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/mybeast-errors-spool-'.bin2hex(random_bytes(4));
        $app['config']->set('mybeast-errors.url', 'https://rec.example.test');
        $app['config']->set('mybeast-errors.secret', self::SECRET);
        $app['config']->set('mybeast-errors.spool_path', $this->spool);
        $app['config']->set('mybeast-errors.jobs.spool_path', $this->spool.'-jobs');
        $app['config']->set('mybeast-errors.environment', 'production');
        // No catching up at a job's end: what goes, goes for the job.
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

        Event::listen(JobPopping::class, function (): void {
            $this->seen[] = 'pop';
        });
        Http::fake(function (Request $request) {
            if (! str_ends_with($request->url(), '/v1/errors')) {
                return Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202);
            }

            $events = json_decode((string) gzdecode($request->body()), true)['events'];
            // Each event by how its try ended: "retried", or "failed" for good.
            $this->seen[] = 'sent '.implode(', ', array_map(fn (array $event): string => $event['context']['job']['ended'] ?? '?', $events));

            return $this->status === 202
                ? Http::response(['accepted' => count($events), 'duplicates' => 0, 'refused' => []], 202)
                : Http::response('away', $this->status);
        });
    }

    protected function tearDown(): void
    {
        foreach ([$this->spool, $this->spool.'-jobs'] as $directory) {
            array_map('unlink', array_filter([...(glob($directory.'/*') ?: []), ...(glob($directory.'/.[a-z]*') ?: [])], 'is_file'));
            @rmdir($directory);
        }

        parent::tearDown();
    }

    public function test_a_job_that_failed_for_good_sends_its_error_before_the_worker_goes_for_the_next_job(): void
    {
        dispatch(new BrokenJob(tries: 1));

        $this->loop();

        // A quiet queue: until 10.12.2026 the worker stopped here, or slept, with the error in the spool.
        $this->assertSame(['pop', 'sent failed', 'pop'], $this->seen);
    }

    public function test_each_failed_try_goes_before_the_next_pop_not_with_the_next_job(): void
    {
        dispatch(new BrokenJob(tries: 2));
        dispatch(new FineJob);

        $this->loop();

        // A try released goes to the back of the queue. Until 10.12.2026: pop, pop, sent retried, pop, pop - the first
        // try's error with the job after it, the last try's not at all.
        $this->assertSame(['pop', 'sent retried', 'pop', 'pop', 'sent failed', 'pop'], $this->seen);
    }

    public function test_between_jobs_nothing_goes_when_nothing_waits(): void
    {
        dispatch(new FineJob);
        dispatch(new FineJob);

        $this->loop();

        $this->assertSame(['pop', 'pop', 'pop'], $this->seen);
        Http::assertNothingSent();
    }

    public function test_while_the_service_is_away_the_worker_does_not_ask_it_again_before_each_job(): void
    {
        $this->status = 503;
        dispatch(new BrokenJob(tries: 1));
        dispatch(new BrokenJob(tries: 1));
        dispatch(new BrokenJob(tries: 1));

        $this->loop();

        // The send that got no answer starts the quiet minute (Away): the minutely flush tries again after it.
        $this->assertSame(['pop', 'sent failed', 'pop', 'pop', 'pop'], $this->seen);
    }

    /**
     * Laravel's own worker loop, as `queue:work --stop-when-empty` runs it - without the signals it takes over, which
     * would leave this process's Ctrl-C to a worker that has ended, and without a memory limit: this memory is the
     * suite's.
     */
    private function loop(): void
    {
        $worker = new class($this->app['queue'], $this->app['events'], $this->app->make(ExceptionHandler::class), fn (): bool => false) extends Worker
        {
            protected function supportsAsyncSignals()
            {
                return false;
            }
        };

        $worker->daemon('database', 'default', new WorkerOptions(memory: PHP_INT_MAX, sleep: 0, maxTries: 3, stopWhenEmpty: true));
    }
}

final class BrokenJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $backoff = 0;

    public function __construct(public int $tries) {}

    public function handle(): void
    {
        throw new RuntimeException('The payment provider timed out');
    }
}

final class FineJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function handle(): void {}
}
