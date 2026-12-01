<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use MyBeast\Errors\Laravel\Errors;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use Orchestra\Testbench\TestCase;

/** Whether Errors hears this app: an hourly check-in, and mybeast:errors-test saying so in words. */
final class CheckInTest extends TestCase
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
        $app['config']->set('mybeast-errors.environment', 'Local');
        $app['config']->set('mybeast-errors.release', 'r-42');
    }

    protected function tearDown(): void
    {
        array_map('unlink', [...(glob($this->spool.'/*') ?: []), ...array_filter([$this->spool.'/.checkin', $this->spool.'/.drain.lock'], 'is_file')]);
        @rmdir($this->spool);
        parent::tearDown();
    }

    public function test_the_test_command_checks_in_and_says_who_was_heard(): void
    {
        Http::fake(['rec.example.test/v1/checkins' => Http::response(['heard' => true, 'project' => 'shop', 'environment' => 'local'], 202)]);

        $this->artisan('mybeast:errors-test')
            ->expectsOutputToContain('Environment       local')
            ->expectsOutput('Errors heard shop (local). Its overview says so under "What arrives".')
            ->assertSuccessful();

        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->url() === 'https://rec.example.test/v1/checkins'
                && $request->hasHeader('Authorization', 'Bearer sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc')
                && $body['environment'] === 'local' && $body['sdk'] === 'laravel' && $body['release'] === 'r-42' && $body['test'] === true
                && str_starts_with($body['runtime'], 'php '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.' · laravel ')
                && Fixtures::violations($body, 'checkin.schema.json') === [];
        });
    }

    public function test_a_refused_secret_is_said_in_words(): void
    {
        Http::fake(['rec.example.test/v1/checkins' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $this->artisan('mybeast:errors-test')
            ->expectsOutputToContain('Errors refused this server secret')
            ->assertFailed();
    }

    public function test_the_scheduler_s_flush_checks_in_once_an_hour(): void
    {
        Http::fake(['rec.example.test/v1/checkins' => Http::response(['heard' => true], 202)]);

        $this->artisan('mybeast:errors-flush --scheduled')->assertSuccessful();
        $this->artisan('mybeast:errors-flush --scheduled')->assertSuccessful();

        Http::assertSentCount(1);
        $body = Http::recorded()[0][0]->data();
        $this->assertArrayNotHasKey('test', $body, 'the scheduler\'s is no test');
        $this->assertSame('schedule', $body['by'], 'a beat the service may expect again in an hour');
        $this->assertSame([], Fixtures::violations($body, 'checkin.schema.json'));
    }

    public function test_a_new_release_checks_in_at_once(): void
    {
        Http::fake(['rec.example.test/v1/checkins' => Http::response(['heard' => true], 202)]);

        $this->artisan('mybeast:errors-flush --scheduled')->assertSuccessful();

        // A deploy: the next flush does not wait for the hour, so the service hears the release within a minute.
        config(['mybeast-errors.release' => 'r-43']);
        $this->app->forgetInstance(Errors::class);
        $this->artisan('mybeast:errors-flush --scheduled')->assertSuccessful();
        $this->artisan('mybeast:errors-flush --scheduled')->assertSuccessful();

        Http::assertSentCount(2);
        $this->assertSame(['r-42', 'r-43'], [Http::recorded()[0][0]->data()['release'], Http::recorded()[1][0]->data()['release']]);
    }

    public function test_the_scheduler_runs_the_flush_as_its_own(): void
    {
        $lines = collect($this->app->make(Schedule::class)->events())->map(fn ($event): string => (string) $event->command);

        $this->assertTrue($lines->contains(fn (string $line): bool => str_ends_with($line, 'mybeast:errors-flush --scheduled')), $lines->implode(' | '));
    }

    public function test_a_flush_run_by_hand_is_not_the_scheduler_s_beat(): void
    {
        Http::fake(['rec.example.test/v1/checkins' => Http::response(['heard' => true], 202)]);

        $this->artisan('mybeast:errors-flush')->assertSuccessful();

        $this->assertSame('command', Http::recorded()[0][0]->data()['by']);
        $this->assertFileDoesNotExist($this->spool.'/.scheduled');
    }
}
