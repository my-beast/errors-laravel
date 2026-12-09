<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use MyBeast\Errors\Laravel\Capture\Server;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use MyBeast\Errors\Laravel\Facades\Errors;
use Orchestra\Testbench\TestCase;
use RuntimeException;

/** Which server an error came from: MYBEAST_ERRORS_SERVER, else the host name - and none from a person's own computer. */
final class ServerTest extends TestCase
{
    private string $spool;

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/mybeast-errors-spool-'.bin2hex(random_bytes(4));
        $app['config']->set('mybeast-errors.url', 'https://rec.example.test/');
        $app['config']->set('mybeast-errors.secret', 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc');
        $app['config']->set('mybeast-errors.spool_path', $this->spool);
        $app['config']->set('mybeast-errors.tasks.spool_path', $this->spool.'-tasks');
        $app['config']->set('mybeast-errors.environment', 'production');
        $app['config']->set('mybeast-errors.release', 'r-42');
        $app['config']->set('mybeast-errors.server', 'worker-3');
    }

    protected function tearDown(): void
    {
        foreach ([$this->spool, $this->spool.'-tasks'] as $folder) {
            array_map('unlink', [...(glob($folder.'/*') ?: []), ...array_filter(array_map(fn (string $file): string => $folder.'/'.$file, ['.checkin', '.drain.lock', '.schedule']), 'is_file')]);
            @rmdir($folder);
        }
        Server::forget();
        parent::tearDown();
    }

    public function test_a_name_the_host_gives_is_sent_as_it_is_and_false_sends_none(): void
    {
        $this->assertSame('worker-3', Server::resolve('worker-3', 'production', 'Linux', 'ip-10-0-3-17'));
        $this->assertSame('api-7d9f8b6c4-x2k9p', Server::resolve('api-7d9f8b6c4-x2k9p', 'production', 'Linux', 'ip-10-0-3-17'));
        // A name given is the host's own choice, so it goes from a laptop too.
        $this->assertSame('worker-3', Server::resolve('worker-3', 'local', 'Darwin', 'Janes-MacBook-Pro.local'));
        $this->assertNull(Server::resolve(false, 'production', 'Linux', 'ip-10-0-3-17'));
    }

    public function test_without_a_name_a_server_sends_its_host_name(): void
    {
        $this->assertSame('ip-10-0-3-17', Server::resolve(null, 'production', 'Linux', 'ip-10-0-3-17'));
        $this->assertSame('ip-10-0-3-17', Server::resolve('', 'staging', 'Linux', 'ip-10-0-3-17'));
        $this->assertSame('ip-10-0-3-17', Server::resolve(true, 'production', 'Linux', 'ip-10-0-3-17'), 'MYBEAST_ERRORS_SERVER=true names nothing');
        // A container's host name is its id: sent as it is, and the service says what such names are.
        $this->assertSame(str_repeat('3f9c', 16), Server::resolve(null, 'production', 'Linux', str_repeat('3f9c', 16)));
        $this->assertNull(Server::resolve(null, 'production', 'Linux', false), 'no host name, no server');
    }

    public function test_a_person_s_own_computer_sends_no_name_by_itself(): void
    {
        // Its host name is often its owner's: "Janes-MacBook-Pro".
        $this->assertNull(Server::resolve(null, 'production', 'Darwin', 'Janes-MacBook-Pro.local'));
        $this->assertNull(Server::resolve(null, 'production', 'Windows', 'DESKTOP-JANE'));
        $this->assertNull(Server::resolve(null, 'local', 'Linux', 'jane-thinkpad'));
        $this->assertNull(Server::resolve(null, 'development', 'Linux', 'jane-thinkpad'));
    }

    public function test_a_name_is_made_to_fit_or_dropped(): void
    {
        $this->assertSame('Worker-3', Server::resolve('  Worker 3 ', 'production', 'Linux', 'x'));
        $this->assertSame('eu-west-web-2', Server::resolve('eu-west/web-2', 'production', 'Linux', 'x'));
        $this->assertSame(64, strlen((string) Server::resolve(str_repeat('a', 80), 'production', 'Linux', 'x')));
        $this->assertSame(str_repeat('a', 63), Server::resolve(str_repeat('a', 63).'-b', 'production', 'Linux', 'x'), 'no dash left at the cut');
        $this->assertNull(Server::resolve('✓✓✓', 'production', 'Linux', 'x'), 'nothing usable is no name');
        $this->assertNull(Server::clean('...'));
    }

    public function test_an_event_carries_the_server_and_fits_the_contract(): void
    {
        $fake = Errors::fake();

        report(new RuntimeException('The queue is full'));

        $event = $fake->last();
        $this->assertSame('worker-3', $event['server']);
        $this->assertSame([], Fixtures::violations($event, 'error-event.schema.json'));
    }

    public function test_an_event_from_a_person_s_own_computer_names_no_server(): void
    {
        config()->set('mybeast-errors.server', null);
        config()->set('mybeast-errors.environment', 'local');
        $fake = Errors::fake();

        report(new RuntimeException('The queue is full'));

        $event = $fake->last();
        $this->assertNull($event['server']);
        $this->assertSame([], Fixtures::violations($event, 'error-event.schema.json'));
    }

    public function test_the_check_in_says_which_server_and_fits_the_contract(): void
    {
        Http::fake(['rec.example.test/v1/checkins' => Http::response(['heard' => true, 'project' => 'shop', 'environment' => 'production'], 202)]);

        $this->artisan('mybeast:errors-test')->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://rec.example.test/v1/checkins'
            && $request->data()['server'] === 'worker-3'
            && Fixtures::violations($request->data(), 'checkin.schema.json') === []);
    }

    public function test_the_task_report_names_the_same_server(): void
    {
        Http::fake(['rec.example.test/*' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => [], 'heard' => true], 202)]);
        $task = $this->app->make(Schedule::class)->command('ops:heartbeat')->everyMinute();
        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.05));

        $this->artisan('mybeast:errors-flush --scheduled')->assertSuccessful();

        $report = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0])
            ->first(fn (Request $request): bool => str_ends_with($request->url(), '/v1/tasks'));
        $this->assertNotNull($report);
        $body = json_decode((string) gzdecode($report->body()), true);
        $this->assertSame('worker-3', $body['host']);
        $this->assertSame([], Fixtures::violations($body, 'task-report.schema.json'));
    }
}
