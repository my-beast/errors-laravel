<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use MyBeast\Errors\Laravel\Facades\Errors;
use Orchestra\Testbench\TestCase;
use RuntimeException;

/**
 * A server with no scheduler: the end of a request, a job or a command does what the minutely flush would have -
 * what waits in the spool, the performance samples, the hourly check-in - and a server with one leaves it alone.
 */
final class CatchUpTest extends TestCase
{
    private const SECRET = 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc';

    private string $spool;

    private string $samples;

    private string $received;

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/mybeast-errors-spool-'.bin2hex(random_bytes(4));
        $this->samples = $this->spool.'-performance';
        $this->received = $this->spool.'-received';
        $app['config']->set('mybeast-errors.url', 'https://rec.example.test/');
        $app['config']->set('mybeast-errors.secret', self::SECRET);
        $app['config']->set('mybeast-errors.spool_path', $this->spool);
        $app['config']->set('mybeast-errors.environment', 'production');
        $app['config']->set('mybeast-errors.performance.enabled', true);
        $app['config']->set('mybeast-errors.performance.spool_path', $this->samples);
        $app['config']->set('mybeast-errors.receive.spool_path', $this->received);
    }

    protected function tearDown(): void
    {
        foreach ([$this->spool, $this->samples, $this->received] as $directory) {
            array_map('unlink', array_filter([...(glob($directory.'/*') ?: []), ...(glob($directory.'/.[a-z]*') ?: [])], 'is_file'));
            @rmdir($directory);
        }

        parent::tearDown();
    }

    public function test_a_later_request_sends_what_an_earlier_one_left(): void
    {
        Http::fake($this->service());
        // Left by a request that died, or one the service did not answer.
        app(Spool::class)->write(['event_id' => 'left', 'message' => 'left behind']);

        $this->app->terminate();

        $this->assertSame(0, app(Spool::class)->count());
        $this->assertSame(['left behind'], $this->sentErrors());
    }

    public function test_the_end_of_a_request_checks_in_and_says_what_ended(): void
    {
        Http::fake($this->service());
        Route::get('/ok', fn () => 'ok');

        $this->get('/ok')->assertOk();

        $checkins = $this->sent('/v1/checkins');
        $this->assertCount(1, $checkins);
        $this->assertSame('request', $checkins[0]['by'], 'not the scheduler\'s beat: this environment speaks only when used');
        $this->assertSame('production', $checkins[0]['environment']);
        $this->assertSame([], Fixtures::violations($checkins[0], 'checkin.schema.json'));
    }

    public function test_it_looks_once_in_a_while_not_at_every_request(): void
    {
        Http::fake($this->service());

        $this->app->terminate();
        $before = count(Http::recorded());
        app(Spool::class)->write(['event_id' => 'left', 'message' => 'left behind']);
        $this->app->terminate();

        $this->assertCount($before, Http::recorded(), 'the second request found it done a moment ago');
        $this->assertSame(1, app(Spool::class)->count());

        // A quarter of a minute later the next request sends it.
        touch($this->spool.'/.caught-up', time() - 16);
        $this->app->terminate();

        $this->assertSame(['left behind'], $this->sentErrors());
    }

    public function test_the_pages_errors_this_app_received_are_passed_on_without_a_scheduler(): void
    {
        Http::fake($this->service());
        // Received by a request the service did not answer: it waits in the spool of its own.
        (new Spool($this->received))->write(['report' => ['event_id' => 'p1', 'name' => 'TypeError', 'message' => 'x is undefined'], 'received_at' => '2026-12-01T10:00:00+00:00', 'environment' => 'production']);

        $this->app->terminate();

        $this->assertSame(['p1'], array_column(array_column($this->sentBatch('/v1/relayed/browser-errors', 'reports'), 'report'), 'event_id'));
        $this->assertSame(0, (new Spool($this->received))->count());
    }

    public function test_performance_samples_leave_without_a_scheduler(): void
    {
        Http::fake($this->service());
        (new Spool($this->samples))->write(['id' => 't1', 'kind' => 'request', 'name' => 'GET /']);

        $this->app->terminate();

        $this->assertSame(['t1'], array_column($this->sentBatch('/v1/transactions', 'transactions'), 'id'));
        $this->assertSame(0, (new Spool($this->samples))->count());
    }

    public function test_where_the_scheduler_flushes_the_requests_leave_it_alone(): void
    {
        Http::fake($this->service());

        $this->artisan('mybeast:errors-flush --scheduled')->assertSuccessful();
        $before = count(Http::recorded());
        app(Spool::class)->write(['event_id' => 'left', 'message' => 'left behind']);
        (new Spool($this->samples))->write(['id' => 't1', 'kind' => 'request', 'name' => 'GET /']);
        $this->app->terminate();

        $this->assertCount($before, Http::recorded(), 'the scheduler\'s next minute sends them, as before');

        // The scheduler stopped (three minutes without its flush): requests take over.
        touch($this->spool.'/.scheduled', time() - 181);
        $this->app->terminate();

        $this->assertSame(['left behind'], $this->sentErrors());
    }

    public function test_while_the_service_is_away_it_tries_once_a_minute(): void
    {
        Http::fake(['rec.example.test/*' => Http::response('down', 503)]);
        app(Spool::class)->write(['event_id' => 'left', 'message' => 'left behind']);

        $this->app->terminate();
        $this->assertCount(1, Http::recorded(), 'one try, and not the check-in or the samples after it');

        // Its own turn come round again, and the quiet minute after a send with no answer (Away) still holds.
        touch($this->spool.'/.caught-up', min(time() - 16, (int) filemtime($this->spool.'/.caught-up')));
        $this->app->terminate();
        $this->assertCount(1, Http::recorded(), 'not within the quiet minute');

        app(Spool::class)->setNote('away-until', (string) (time() - 1));
        $this->app->terminate();
        $this->assertCount(2, Http::recorded(), 'a stamp and a note moved back by the test are a minute gone by');

        $this->app->terminate();
        $this->assertCount(2, Http::recorded(), 'and not again before the next minute');
        $this->assertGreaterThan(time() + 30, (int) filemtime($this->spool.'/.caught-up'));
        $this->assertSame(1, app(Spool::class)->count());
    }

    public function test_a_request_whose_own_error_was_not_taken_does_not_ask_twice(): void
    {
        Http::fake(['rec.example.test/*' => Http::response('down', 503)]);

        report(new RuntimeException('boom'));
        $this->app->terminate();

        $this->assertCount(1, Http::recorded());
        $this->assertGreaterThan(time() + 30, (int) filemtime($this->spool.'/.caught-up'));
    }

    public function test_the_end_of_a_job_catches_up_too(): void
    {
        Http::fake($this->service());
        app(Spool::class)->write(['event_id' => 'left', 'message' => 'left behind']);

        dispatch(fn () => null);

        $this->assertSame(['left behind'], $this->sentErrors());
        $this->assertSame('job', $this->sent('/v1/checkins')[0]['by']);
    }

    public function test_set_to_zero_everything_is_left_to_the_scheduler(): void
    {
        config(['mybeast-errors.catch_up_seconds' => 0]);
        Http::fake($this->service());
        app(Spool::class)->write(['event_id' => 'left', 'message' => 'left behind']);

        $this->app->terminate();

        Http::assertNothingSent();
    }

    public function test_a_test_s_fake_sends_nothing(): void
    {
        Http::fake($this->service());
        Errors::fake();
        app(Spool::class)->write(['event_id' => 'left', 'message' => 'left behind']);

        $this->app->terminate();

        Http::assertNothingSent();
    }

    /** @return array<string, mixed> */
    private function service(): array
    {
        return [
            'rec.example.test/v1/errors' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202),
            'rec.example.test/v1/relayed/browser-errors' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202),
            'rec.example.test/v1/transactions' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202),
            'rec.example.test/v1/checkins' => Http::response(['heard' => true, 'project' => 'shop', 'environment' => 'production'], 202),
        ];
    }

    /** @return list<array<string, mixed>> the bodies sent to a path */
    private function sent(string $path): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $request): bool => str_ends_with($request->url(), $path))
            ->map(fn (Request $request): array => $request->data())
            ->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function sentBatch(string $path, string $key): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $request): bool => str_ends_with($request->url(), $path))
            ->flatMap(fn (Request $request): array => json_decode((string) gzdecode($request->body()), true)[$key])
            ->values()->all();
    }

    /** @return list<string> */
    private function sentErrors(): array
    {
        return array_column($this->sentBatch('/v1/errors', 'events'), 'message');
    }
}
