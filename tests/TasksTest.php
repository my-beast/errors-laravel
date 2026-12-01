<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Exception;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use Orchestra\Testbench\TestCase;
use RuntimeException;

/**
 * The scheduler's tasks, watched by themselves: each run is noted as Laravel says it and sent with the schedule by
 * the SDK's own flush - with nothing written in the host's schedule lines.
 */
final class TasksTest extends TestCase
{
    private string $spool;

    private string $tasks;

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/mybeast-errors-spool-'.bin2hex(random_bytes(4));
        $this->tasks = $this->spool.'-tasks';
        $app['config']->set('mybeast-errors.url', 'https://rec.example.test');
        $app['config']->set('mybeast-errors.secret', 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc');
        $app['config']->set('mybeast-errors.spool_path', $this->spool);
        $app['config']->set('mybeast-errors.environment', 'production');
        $app['config']->set('mybeast-errors.release', 'r-42');
        $app['config']->set('mybeast-errors.tasks.spool_path', $this->tasks);
        $app['config']->set('app.timezone', 'UTC');
    }

    protected function tearDown(): void
    {
        foreach ([$this->spool, $this->tasks] as $directory) {
            array_map('unlink', array_filter([...(glob($directory.'/*') ?: []), ...(glob($directory.'/.[a-z]*') ?: [])], 'is_file'));
            @rmdir($directory);
        }

        parent::tearDown();
    }

    public function test_a_run_is_noted_with_its_task_s_name_cron_line_and_how_it_ended(): void
    {
        $schedule = $this->app->make(Schedule::class);

        $command = $schedule->command('genres:sync --all')->dailyAt('02:00')->timezone('Europe/Helsinki');
        event(new ScheduledTaskStarting($command));
        $command->exitCode = 0;
        event(new ScheduledTaskFinished($command, 1.25));

        $named = $schedule->call(fn () => null)->everyFiveMinutes()->description('Retry letters to jane.doe@example.com');
        event(new ScheduledTaskStarting($named));
        event(new ScheduledTaskFinished($named, 0.01));

        $closure = $schedule->call(fn () => null)->hourly();
        event(new ScheduledTaskStarting($closure));
        event(new ScheduledTaskFinished($closure, 0.0));

        $runs = $this->runs();
        $this->assertCount(3, $runs);
        $this->assertSame(['genres:sync --all', '0 2 * * *', 'Europe/Helsinki', 1250, 'ok', 0], [$runs[0]['name'], $runs[0]['cron'], $runs[0]['timezone'], $runs[0]['duration_ms'], $runs[0]['outcome'], $runs[0]['exit_code']]);
        $this->assertSame(['Retry letters to [email]', '*/5 * * * *', 'UTC'], [$runs[1]['name'], $runs[1]['cron'], $runs[1]['timezone']]);
        // A closure nobody named is named by where it is written, so two of them are two tasks.
        $this->assertMatchesRegularExpression('#^Closure (.+/)?TasksTest\.php:\d+$#', $runs[2]['name']);
        $this->assertCount(3, array_unique(array_column($runs, 'key')));
        $this->assertSame([], Fixtures::violations(['environment' => 'production', 'runs' => $runs], 'task-report.schema.json'));
    }

    public function test_a_failure_is_one_run_whichever_way_laravel_says_it(): void
    {
        $schedule = $this->app->make(Schedule::class);

        // An exit code that is not 0: Laravel says it finished, then that it failed - one run, rewritten.
        $exits = $schedule->exec('exit 3')->everyMinute()->description('Dump the database');
        event(new ScheduledTaskStarting($exits));
        $exits->exitCode = 3;
        event(new ScheduledTaskFinished($exits, 2.0));
        event(new ScheduledTaskFailed($exits, new Exception('Scheduled command [exit 3] failed with exit code [3].')));

        // One that threw: no word that it finished.
        $throws = $schedule->call(fn () => null)->everyMinute()->description('Sync stations');
        event(new ScheduledTaskStarting($throws));
        event(new ScheduledTaskFailed($throws, new RuntimeException('The feed of jane.doe@example.com timed out')));

        $runs = $this->runs();
        $this->assertCount(2, $runs);
        $this->assertSame(['failed', 3, 2000, 'Exception'], [$runs[0]['outcome'], $runs[0]['exit_code'], $runs[0]['duration_ms'], $runs[0]['error']['class']]);
        $this->assertSame(['failed', null, 'RuntimeException', 'The feed of [email] timed out'], [$runs[1]['outcome'], $runs[1]['exit_code'], $runs[1]['error']['class'], $runs[1]['error']['message']]);
        $this->assertIsNumeric($runs[1]['duration_ms']);
        $this->assertSame([], Fixtures::violations(['environment' => 'production', 'runs' => $runs], 'task-report.schema.json'));
    }

    public function test_a_skipped_one_a_background_one_and_the_sdk_s_own_flush(): void
    {
        $schedule = $this->app->make(Schedule::class);

        $skipped = $schedule->call(fn () => null)->everyMinute()->description('Probe the chat');
        event(new ScheduledTaskSkipped($skipped));

        // In the background its start is all the scheduler knows; a failure is told by the process that ends it.
        $background = $schedule->exec('true')->everyMinute()->description('Measure loudness')->runInBackground();
        event(new ScheduledTaskStarting($background));
        event(new ScheduledTaskFinished($background, 0.0));
        $background->exitCode = 2;
        event(new ScheduledBackgroundTaskFinished($background));

        // The SDK's own flush is the scheduler's tool, not one of the host's tasks.
        $ours = collect($schedule->events())->first(fn ($task): bool => str_contains((string) $task->command, 'mybeast:errors-flush'));
        $this->assertNotNull($ours);
        event(new ScheduledTaskStarting($ours));
        event(new ScheduledTaskFinished($ours, 0.2));

        $runs = $this->runs();
        $this->assertSame([['Probe the chat', 'skipped', null], ['Measure loudness', 'ok', null], ['Measure loudness', 'failed', null]], array_map(fn (array $run): array => [$run['name'], $run['outcome'], $run['duration_ms']], $runs));
        $this->assertSame(2, $runs[2]['exit_code']);
    }

    public function test_the_scheduler_s_flush_sends_the_runs_and_the_schedule_when_it_changed(): void
    {
        Http::fake(['rec.example.test/*' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => [], 'heard' => true], 202)]);
        $schedule = $this->app->make(Schedule::class);
        $task = $schedule->command('ops:heartbeat')->everyMinute()->withoutOverlapping();
        $schedule->call(fn () => null)->dailyAt('03:30')->description('Release the holds');
        // A line for another environment only is not this one's to run: it is not in what the service expects here.
        $schedule->command('ads:send')->everyFiveMinutes()->environments(['production-only']);
        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.05));

        $this->artisan('mybeast:errors-flush --scheduled')->expectsOutputToContain('Sent 1 scheduled task run(s).')->assertSuccessful();

        $report = $this->reports()[0];
        $this->assertSame(['production', 'r-42'], [$report['environment'], $report['release']]);
        $this->assertSame(['ops:heartbeat'], array_column($report['runs'], 'name'));
        // The whole schedule, without the SDK's own line.
        $this->assertEqualsCanonicalizing(['ops:heartbeat', 'Release the holds'], array_column($report['schedule'], 'name'));
        $this->assertFalse(collect($report['schedule'])->firstWhere('name', 'ops:heartbeat')['overlapping']);
        $this->assertSame([], Fixtures::violations($report, 'task-report.schema.json'));
        $this->assertSame([], $this->runs(), 'what was sent is gone from the spool');

        // Nothing ran and nothing changed: nothing is sent.
        $this->artisan('mybeast:errors-flush --scheduled')->assertSuccessful();
        $this->assertCount(1, $this->reports());

        // A run with an unchanged schedule goes alone.
        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.05));
        $this->artisan('mybeast:errors-flush --scheduled')->assertSuccessful();
        $this->assertArrayNotHasKey('schedule', $this->reports()[1]);

        // A task added to the schedule: the schedule goes again, with no run to ride on.
        $schedule->command('radio:prune')->daily();
        $this->artisan('mybeast:errors-flush --scheduled')->assertSuccessful();
        $this->assertEqualsCanonicalizing(['ops:heartbeat', 'radio:prune', 'Release the holds'], array_column($this->reports()[2]['schedule'], 'name'));
        $this->assertArrayNotHasKey('runs', $this->reports()[2]);

        // By hand, the flush sends runs and never claims to know the schedule (it is the scheduler's to say).
        touch($this->tasks.'/.schedule', time() - 7200);
        $this->artisan('mybeast:errors-flush')->assertSuccessful();
        $this->assertCount(3, $this->reports());
    }

    public function test_a_task_that_repeats_within_the_minute_is_noted_once_a_minute_and_at_every_failure(): void
    {
        $schedule = $this->app->make(Schedule::class);
        $task = $schedule->call(fn () => null)->everyFiveSeconds()->description('Poll the relay');

        foreach (range(1, 4) as $_) {
            event(new ScheduledTaskStarting($task));
            event(new ScheduledTaskFinished($task, 0.01));
        }

        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFailed($task, new RuntimeException('The relay is away')));

        $this->assertSame(['ok', 'failed'], array_column($this->runs(), 'outcome'));
    }

    public function test_while_the_service_is_away_the_runs_wait(): void
    {
        Http::fake(['rec.example.test/v1/tasks' => Http::response('down', 503), 'rec.example.test/*' => Http::response(['heard' => true], 202)]);
        $schedule = $this->app->make(Schedule::class);
        $task = $schedule->command('ops:heartbeat')->everyMinute();
        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.05));

        $this->artisan('mybeast:errors-flush --scheduled')->assertSuccessful();
        $this->assertCount(1, $this->runs());
        $this->assertFileDoesNotExist($this->tasks.'/.schedule', 'not said: it is sent again next time');
    }

    /** @return list<array<string, mixed>> the runs that wait in the spool, oldest first */
    private function runs(): array
    {
        $files = glob($this->tasks.'/*.json') ?: [];
        sort($files);

        return array_map(fn (string $file): array => json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR), $files);
    }

    /** @return list<array<string, mixed>> what was posted to /v1/tasks */
    private function reports(): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/v1/tasks'))
            ->map(fn (Request $request): array => json_decode((string) gzdecode($request->body()), true))
            ->values()->all();
    }
}
