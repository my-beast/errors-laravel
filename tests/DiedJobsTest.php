<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use MyBeast\Errors\Laravel\Facades\Errors;
use MyBeast\Errors\Laravel\Queue\DeadJobs;
use MyBeast\Errors\Laravel\Queue\JobMarks;
use MyBeast\Errors\Laravel\Sending\NoPerson;
use MyBeast\Errors\Laravel\Tests\Jobs\LooksAtItsMark;
use Orchestra\Testbench\TestCase;

/**
 * A queued job's mark while it runs, and the sweep that reports the marks of processes that are gone - on this
 * server by their lock, from another by their age. Real deaths, in processes of their own: DiedJobsProcessTest.
 */
final class DiedJobsTest extends TestCase
{
    private const SECRET = 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc';

    private const JOB = 'App\Jobs\ImportFeed';

    private string $spool;

    /** @var list<resource> */
    private array $held = [];

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/mybeast-errors-died-'.bin2hex(random_bytes(4));
        $app['config']->set('mybeast-errors.url', 'https://rec.example.test/');
        $app['config']->set('mybeast-errors.secret', self::SECRET);
        $app['config']->set('mybeast-errors.spool_path', $this->spool);
        $app['config']->set('mybeast-errors.environment', 'Staging');
        $app['config']->set('mybeast-errors.release', 'r-42');
        $app['config']->set('mybeast-errors.catch_up_seconds', 0);
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'after_commit' => false]);
        $app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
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

        LooksAtItsMark::$seen = null;
        LooksAtItsMark::$files = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->held as $lock) {
            @fclose($lock);
        }

        app(JobMarks::class)->shutdown(null);
        $this->remove($this->spool);
        parent::tearDown();
    }

    public function test_a_running_job_has_a_mark_and_loses_it_when_it_ends(): void
    {
        $fake = Errors::fake();
        dispatch(new LooksAtItsMark);

        $this->work();

        $mark = LooksAtItsMark::$seen;
        $this->assertNotNull($mark, 'the job saw no mark of its own');
        $this->assertSame(LooksAtItsMark::class, $mark['name']);
        $this->assertTrue(is_string($mark['uuid']) && $mark['uuid'] !== '');
        $this->assertSame([1, 'default', 'database', 90], [$mark['attempt'], $mark['queue'], $mark['connection'], $mark['retry_after']]);
        $this->assertSame([getmypid(), JobMarks::server(), 'Staging', 'r-42'], [$mark['pid'], $mark['server'], $mark['environment'], $mark['release']]);
        $this->assertIsFloat($mark['started_at']);
        $this->assertContains(app(JobMarks::class)->token().'.lock', LooksAtItsMark::$files);

        $this->assertSame([], glob($this->spool.'/running/*.json') ?: [], 'a job that ended says so: no mark');
        $fake->assertNothingCaptured();
    }

    public function test_a_dead_process_s_mark_is_reported_once_with_what_it_knew(): void
    {
        $fake = Errors::fake();
        $token = $this->mark(['started_at' => microtime(true) - 50, 'seen_at' => microtime(true) - 9, 'memory_mb' => 512.4, 'peak_mb' => 530.0, 'steps' => [['at' => '10:00:01.000', 'category' => 'query', 'message' => 'select * from "feeds" where "id" = ?']]]);
        touch($this->spool.'/running/'.$token.'.lock');

        $this->assertSame(1, $this->sweep());

        $event = $fake->last();
        $this->assertSame('JobDied', $event['exception_class']);
        $this->assertSame('Died while running App\Jobs\ImportFeed (try 2): the process was killed and raised no error. It ran at least 41 s and held 512 MB at its last step', $event['message']);
        $this->assertSame(['died', self::JOB], $event['fingerprint']);
        $this->assertSame(['name' => self::JOB, 'queue' => 'imports', 'connection' => 'database', 'attempt' => 2, 'max_tries' => 3], $event['context']['job']);
        $this->assertSame(['killed', 41.0, 512.4, 2048.0, 90, 'flush'], [$event['context']['died']['how'], $event['context']['died']['ran_seconds'], $event['context']['died']['memory_mb'], $event['context']['died']['container_memory_mb'], $event['context']['died']['retry_after'], $event['context']['died']['found_by']]);
        $this->assertSame('select * from "feeds" where "id" = ?', $event['context']['breadcrumbs'][0]['message']);
        $this->assertSame(['staging', 'r-41', 'queue', 'imports'], [$event['environment'], $event['release'], $event['context']['tags']['handled_by'], $event['context']['tags']['queue']]);
        $this->assertSame([], Fixtures::violations($event, 'error-event.schema.json'));

        // Without the person: nothing of a person was in it, and what it says stays.
        $withheld = NoPerson::event($event);
        $this->assertSame([$event['fingerprint'], $event['context']['died']], [$withheld['fingerprint'], $withheld['context']['died']]);

        $this->assertSame(0, $this->sweep(), 'reported once');
        $this->assertCount(1, $fake->events);
        $this->assertSame([], glob($this->spool.'/running/*.{json,lock,claimed}', GLOB_BRACE) ?: []);
        $this->assertSame(1, app(DeadJobs::class)->diedBefore('3f1c2b0e-0000-4000-8000-000000000001'));
    }

    public function test_a_running_job_on_another_worker_is_not_reported(): void
    {
        $fake = Errors::fake();
        $token = $this->mark();
        $lock = $this->hold($token);

        $this->assertSame(0, $this->sweep());
        $this->assertCount(1, glob($this->spool.'/running/*.json') ?: [], 'its mark is left alone');

        flock($lock, LOCK_UN); // That worker's process is gone: the kernel let go of its lock.
        $this->assertSame(1, $this->sweep());
        $this->assertCount(1, $fake->events);
    }

    public function test_another_server_s_mark_waits_for_its_timeout_and_a_minute(): void
    {
        $fake = Errors::fake();
        $this->mark(['server' => 'worker-7', 'timeout' => 120, 'started_at' => microtime(true) - 150]);

        $this->assertSame(0, $this->sweep(), 'a lock is not to be trusted across machines: it may still run');

        $this->mark(['server' => 'worker-7', 'timeout' => 120, 'started_at' => microtime(true) - 200]);
        $this->assertSame(1, $this->sweep());
        // The machine's name stays in the mark, for this rule: a laptop's is its owner's more often than not.
        $this->assertArrayNotHasKey('server', $fake->last()['context']['died']);
        $this->assertStringNotContainsString('worker-7', (string) json_encode($fake->last()));
    }

    public function test_a_died_job_names_the_server_it_ran_on_not_the_one_that_found_it(): void
    {
        // The scheduler's flush, on a server of another name, finds the mark.
        $this->app['config']->set('mybeast-errors.server', 'scheduler-1');
        $fake = Errors::fake();
        $this->mark(['server' => 'ip-10-0-3-17', 'server_name' => 'worker-3', 'timeout' => 120, 'started_at' => microtime(true) - 200]);

        $this->assertSame(1, $this->sweep());

        $event = $fake->last();
        $this->assertSame('worker-3', $event['server'], 'the name its errors carried when the job started');
        $this->assertStringNotContainsString('ip-10-0-3-17', (string) json_encode($event), 'the machine\'s own name stays in the mark');
        $this->assertSame([], Fixtures::violations($event, 'error-event.schema.json'));

        // A mark an older package left names none: the death names none either, never the sweeper's.
        $this->mark(['server' => 'ip-10-0-3-17', 'timeout' => 120, 'started_at' => microtime(true) - 200]);
        $this->assertSame(1, $this->sweep());
        $this->assertNull($fake->last()['server']);
    }

    public function test_a_running_job_s_mark_keeps_the_name_its_errors_carry(): void
    {
        $this->app['config']->set('mybeast-errors.server', 'worker-3');
        Errors::fake();
        dispatch(new LooksAtItsMark);
        $this->work();
        $this->assertSame(['worker-3', JobMarks::server()], [LooksAtItsMark::$seen['server_name'] ?? null, LooksAtItsMark::$seen['server'] ?? null]);

        // A person's own computer sends no name, whatever the machine is called.
        $this->app['config']->set('mybeast-errors.server', null);
        $this->app['config']->set('mybeast-errors.environment', 'local');
        dispatch(new LooksAtItsMark);
        $this->work();
        $this->assertIsArray(LooksAtItsMark::$seen);
        $this->assertArrayNotHasKey('server_name', LooksAtItsMark::$seen);
    }

    public function test_a_job_past_its_timeout_says_so(): void
    {
        $fake = Errors::fake();
        $this->mark(['timed_out' => true, 'timeout' => 60, 'memory_mb' => 96.0]);

        $this->sweep();

        $this->assertSame('Died while running App\Jobs\ImportFeed (try 2): it ran past its timeout of 60 s and the worker killed its process. It held 96 MB when it timed out', $fake->last()['message']);
        $this->assertSame('timed_out', $fake->last()['context']['died']['how']);
    }

    public function test_a_sweep_cut_short_is_finished_by_the_next_with_the_same_event_id(): void
    {
        $fake = Errors::fake();
        $token = $this->mark();
        $mark = (string) file_get_contents($this->spool.'/running/'.$token.'.json');
        $this->assertSame(1, $this->sweep());
        $first = $fake->last();

        // The same death, as a sweep that died after its claim left it.
        file_put_contents($this->spool.'/running/'.$token.'.claimed', $mark);
        $this->assertSame(0, $this->sweep(), 'a fresh claim is another sweep\'s');

        touch($this->spool.'/running/'.$token.'.claimed', time() - 301);
        $this->assertSame(1, $this->sweep());
        $this->assertSame($first['event_id'], $fake->last()['event_id'], 'the service counts it once');
    }

    public function test_what_ended_processes_left_is_cleared_and_a_fresh_lock_is_not(): void
    {
        Errors::fake();
        $old = $this->spool.'/running/aaaaaaaaaaaaaaaa.lock';
        $fresh = $this->spool.'/running/bbbbbbbbbbbbbbbb.lock';
        $held = $this->spool.'/running/cccccccccccccccc.lock';
        @mkdir($this->spool.'/running/died', 0750, true);
        touch($old, time() - 120);
        touch($fresh);
        $this->hold('cccccccccccccccc');
        touch($held, time() - 120);
        touch($this->spool.'/running/died/old.json', time() - 8 * 86400);

        $this->sweep();

        $this->assertSame([false, true, true], [is_file($old), is_file($fresh), is_file($held)]);
        $this->assertFileDoesNotExist($this->spool.'/running/died/old.json');
    }

    public function test_the_sync_queue_leaves_no_mark(): void
    {
        $this->app['config']->set('queue.default', 'sync');
        Errors::fake();

        dispatch(new LooksAtItsMark);

        $this->assertNull(LooksAtItsMark::$seen);
    }

    public function test_the_flush_command_sweeps_and_sends(): void
    {
        Http::fake(['rec.example.test/v1/errors' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202)]);
        $this->mark();

        $this->artisan('mybeast:errors-flush')->assertSuccessful();

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://rec.example.test/v1/errors') {
                return false;
            }

            $events = json_decode((string) gzdecode($request->body()), true)['events'];

            return $events[0]['exception_class'] === 'JobDied' && $events[0]['context']['died']['found_by'] === 'flush';
        });
    }

    public function test_none_of_it_when_the_host_turned_it_off(): void
    {
        $this->app['config']->set('mybeast-errors.died_jobs', false);
        $fake = Errors::fake();
        $this->mark();

        $this->assertSame(0, $this->sweep());
        $fake->assertNothingCaptured();
    }

    public function test_a_step_writes_the_mark_again_when_the_job_s_memory_grew(): void
    {
        $marks = new JobMarks($this->spool.'/running');
        $marks->start(['name' => self::JOB]);
        $before = $marks->running();

        $grown = str_repeat('x', 40 * 1048576);
        $marks->beat(fn (): array => [['at' => '10:00:00.000', 'category' => 'log', 'message' => 'Chunk 7']]);

        $written = json_decode((string) file_get_contents($this->spool.'/running/'.$marks->token().'.json'), true);
        $this->assertGreaterThan($before['memory_mb'] + 30, $written['memory_mb']);
        $this->assertSame('Chunk 7', $written['steps'][0]['message']);
        unset($grown);

        $marks->shutdown('exit');
        $this->assertSame('exit', json_decode((string) file_get_contents($this->spool.'/running/'.$marks->token().'.json'), true)['ended'], 'a job still running when PHP shuts down keeps its mark, saying how');
    }

    private function work(): void
    {
        $this->app['queue.worker']->runNextJob('database', 'default', new WorkerOptions(sleep: 0, maxTries: 1));
    }

    private function sweep(): int
    {
        return app(DeadJobs::class)->sweep();
    }

    /**
     * A mark as a worker on this server leaves it, its lock's file free: its process is gone.
     *
     * @param  array<string, mixed>  $facts
     */
    private function mark(array $facts = []): string
    {
        $token = bin2hex(random_bytes(8));
        @mkdir($this->spool.'/running', 0750, true);
        file_put_contents($this->spool.'/running/'.$token.'.json', (string) json_encode([
            'name' => self::JOB,
            'uuid' => '3f1c2b0e-0000-4000-8000-000000000001',
            'attempt' => 2,
            'max_tries' => 3,
            'queue' => 'imports',
            'connection' => 'database',
            'retry_after' => 90,
            'container_memory_mb' => 2048.0,
            'environment' => 'staging',
            'release' => 'r-41',
            'php' => '8.4.15',
            'laravel' => '13.0.0',
            'pid' => 4242,
            'server' => JobMarks::server(),
            'started_at' => microtime(true) - 5,
            'seen_at' => microtime(true) - 5,
            ...$facts,
        ]));

        return $token;
    }

    /** @return resource the lock, held as a running worker holds it */
    private function hold(string $token)
    {
        @mkdir($this->spool.'/running', 0750, true);
        $lock = fopen($this->spool.'/running/'.$token.'.lock', 'c');
        $this->assertIsResource($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));

        return $this->held[] = $lock;
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            foreach (scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    $this->remove($path.'/'.$name);
                }
            }

            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }
}
