<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use MyBeast\Errors\Laravel\Capture\Identity;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use MyBeast\Errors\Laravel\Facades\Errors;
use MyBeast\Errors\Laravel\Sending\NoPerson;
use MyBeast\Errors\Laravel\Sending\Sends;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * MYBEAST_ERRORS_SENDS and the record at home: what leaves this server, and that the whole report is kept first.
 * Each test sets the setting through $sends before the app boots (defineEnvironment reads it).
 */
final class SendsTest extends TestCase
{
    use KeepsARecord;

    private const SECRET = 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc';

    /** What the test's app is configured with; null leaves the line out. */
    private static ?string $sends = null;

    private static bool $record = true;

    private string $spool;

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/mybeast-errors-sends-'.bin2hex(random_bytes(4));
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('mybeast-errors.url', 'https://rec.example.test/');
        $app['config']->set('mybeast-errors.secret', self::SECRET);
        $app['config']->set('mybeast-errors.spool_path', $this->spool);
        $app['config']->set('mybeast-errors.sends', self::$sends);
        // The scheduler's part (Transport\CatchUp) is left to the scheduler: these tests count a report's own calls.
        $app['config']->set('mybeast-errors.catch_up_seconds', 0);
        $this->recordInto($app, self::$record);
    }

    protected function tearDown(): void
    {
        $this->forgetRecord();
        array_map('unlink', glob($this->spool.'/{,.}[!.]*', GLOB_BRACE) ?: []);
        @rmdir($this->spool);
        self::$sends = null;
        self::$record = true;
        parent::tearDown();
    }

    public function test_unset_everything_leaves_as_before_and_the_record_holds_it_first(): void
    {
        Http::fake(['rec.example.test/v1/errors' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202)]);
        Errors::identifyUsing(fn (): Identity => new Identity('u-7', 'ws-2'));

        report(new RuntimeException('Lease 4821 is gone'));

        $this->assertSame(Sends::FULL, Errors::sends());
        $this->assertSame(1, Errors::flush());
        Http::assertSent(fn (Request $request): bool => $this->sentEvents($request)[0]['subject'] === 'u-7'
            && $this->sentEvents($request)[0]['message'] === 'Lease 4821 is gone');

        $kept = $this->recorded();
        $this->assertCount(1, $kept);
        $this->assertSame(['server', 'u-7', 'Lease 4821 is gone'], [$kept[0]['source'], $kept[0]['report']['subject'], $kept[0]['report']['message']]);
    }

    public function test_no_person_sends_what_broke_and_keeps_who_at_home(): void
    {
        self::$sends = 'no_person';
        $this->refreshApplication();
        Http::fake(['rec.example.test/v1/errors' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202)]);
        Errors::identifyUsing(fn (): Identity => new Identity('u-7', 'ws-2', internal: true));
        Route::get('/leases/{lease}/tenants/{tenant}', function (): never {
            // What the app's own code says of the moment.
            Errors::tags(['region' => 'eu', 'customer' => 'cus_90211', 'seats' => 12]);
            Errors::context('lease', ['id' => 4821, 'state' => 'overdue', 'tenant' => ['number' => 90211, 'floor' => 3]]);
            Errors::breadcrumb('Opened lease 4821', ['lease' => 4821, 'step' => 2]);
            Errors::fingerprint('lease-overdue', 'tenant-90211');

            throw new RuntimeException('Tenant 90211 of lease 01a17862-0000-7000-8000-000000000001 owes 1200');
        });

        // The request's own end sends it (the terminating flush): one call, with one event.
        $this->withHeader('X-Request-Id', '01JBFX3W2KQ7S3VZ0H5M9N2P4R')->get('/leases/4821/tenants/90211')->assertStatus(500);
        Http::assertSentCount(1);

        Http::assertSent(function (Request $request): bool {
            $event = $this->sentEvents($request)[0];
            $whole = (string) json_encode($event);

            $this->assertSame([null, null, null], [$event['subject'], $event['account'], $event['request_id']]);
            $this->assertTrue($event['internal'], 'Whether it was one of the host\'s own people is no name.');
            $this->assertSame('/leases/{lease}/tenants/{tenant}', $event['request_url']);
            $this->assertSame('Tenant [n] of lease [id] owes [n]', $event['message']);
            $this->assertSame('Tenant [n] of lease [id] owes [n]', $event['exceptions'][0]['message']);
            $this->assertSame(RuntimeException::class, $event['exception_class']);
            $this->assertNotEmpty($event['exceptions'][0]['frames']);

            // What the app's own code added keeps its shape and loses its ids; the SDK's own tags stay as they are.
            $tags = $event['context']['tags'];
            $this->assertSame(['eu', 'cus_[n]', '12'], [$tags['region'], $tags['customer'], $tags['seats']]);
            $this->assertSame(['testing', 'http', 'php '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION], [$tags['environment'], $tags['handled_by'], $tags['runtime']]);
            $this->assertSame(['lease' => ['id' => '[n]', 'state' => 'overdue', 'tenant' => ['number' => '[n]', 'floor' => 3]]], $event['context']['contexts']);
            $note = collect($event['context']['breadcrumbs'])->firstWhere('category', 'note');
            $this->assertSame(['Opened lease [n]', ['lease' => '[n]', 'step' => 2]], [$note['message'], $note['data']]);
            $this->assertSame(['lease-overdue', 'tenant-[n]'], $event['fingerprint']);
            // Someone was named and is kept at home: the service is told so, and does not count the event as nobody's.
            $this->assertSame('withheld', $tags['person']);

            foreach (['u-7', 'ws-2', '4821', '90211', '01a17862', '01JBFX3W'] as $personal) {
                $this->assertStringNotContainsString($personal, $whole, "{$personal} left the server.");
            }

            $this->assertSame([], Fixtures::violations($event, 'error-event.schema.json'));

            return true;
        });

        // The record at home holds it whole.
        $kept = $this->recorded()[0]['report'];
        $this->assertSame(['u-7', 'ws-2', '01JBFX3W2KQ7S3VZ0H5M9N2P4R'], [$kept['subject'], $kept['account'], $kept['request_id']]);
        $this->assertSame('/leases/4821/tenants/90211', $kept['request_url']);
        $this->assertStringContainsString('90211', $kept['message']);
        $this->assertSame(['cus_90211', 4821, ['lease-overdue', 'tenant-90211']], [$kept['context']['tags']['customer'], $kept['context']['contexts']['lease']['id'], $kept['fingerprint']]);
        $this->assertArrayNotHasKey('person', $kept['context']['tags']);

        // An error nobody was named for is nobody's, and is not said to be anyone's kept back.
        $this->assertArrayNotHasKey('person', NoPerson::event(['subject' => null, 'account' => null, 'context' => ['tags' => ['region' => 'eu']]])['context']['tags']);
    }

    public function test_nothing_makes_no_call_at_all_and_keeps_the_record(): void
    {
        self::$sends = 'nothing';
        $this->refreshApplication();
        Http::fake();
        Errors::identifyUsing(fn (): Identity => new Identity('u-7'));

        $this->assertTrue(Errors::capturing());
        $this->assertFalse(Errors::sending());

        report(new RuntimeException('Boom'));

        $this->assertSame(0, app(Spool::class)->count(), 'Nothing waits to be sent.');
        $this->assertSame(0, Errors::flush());
        $this->assertNull(Errors::checkIn());
        $this->assertNull(Errors::eraseSubject('u-7'));
        $this->assertSame(0, Artisan::call('mybeast:errors-flush'));
        $this->assertStringContainsString('sends nothing', Artisan::output());
        $this->assertSame(0, Artisan::call('mybeast:errors-test'));
        $this->assertStringContainsString('Nothing leaves this server', Artisan::output());
        $this->assertSame(1, Artisan::call('mybeast:errors-release', ['--release' => 'r1']));
        $this->app->terminate();

        Http::assertNothingSent();
        $this->assertSame(['u-7', 'Boom'], [$this->recorded()[0]['report']['subject'], $this->recorded()[0]['report']['message']]);
    }

    public function test_nothing_with_no_record_keeps_nothing_and_says_it_is_off(): void
    {
        self::$sends = 'nothing';
        self::$record = false;
        $this->refreshApplication();
        Http::fake();

        $this->assertFalse(Errors::capturing());
        report(new RuntimeException('Boom'));

        $this->assertSame(1, Artisan::call('mybeast:errors-test'));
        $this->assertStringContainsString('needs a record', Artisan::output());
        Http::assertNothingSent();
        $this->assertSame(0, app(Spool::class)->count());
    }

    public function test_a_word_that_is_none_of_the_three_switches_it_off(): void
    {
        self::$sends = 'ful';
        $this->refreshApplication();
        Http::fake();
        // The app said so once as it booted; a fresh front door says it again, into the spy.
        Log::spy();
        $this->app->forgetInstance(\MyBeast\Errors\Laravel\Errors::class);
        Errors::clearResolvedInstances();

        $this->assertNull(Errors::sends());
        $this->assertFalse(Errors::capturing());
        report(new RuntimeException('Boom'));
        $this->assertSame(0, Errors::flush());

        Http::assertNothingSent();
        $this->assertSame(0, app(Spool::class)->count());
        $this->assertSame([], $this->recorded(), 'Off is off: no record either.');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'MYBEAST_ERRORS_SENDS is none of'))->once();
    }

    public function test_the_setting_reads_the_words_people_write(): void
    {
        $this->assertSame(Sends::FULL, Sends::read(null));
        $this->assertSame(Sends::FULL, Sends::read(''));
        $this->assertSame(Sends::NO_PERSON, Sends::read('No-Person'));
        $this->assertSame(Sends::NOTHING, Sends::read(' nothing '));
        $this->assertNull(Sends::read('none'));
        $this->assertNull(Sends::read(true));

        // Receiving asks whether it was said at all.
        $this->assertFalse(Sends::said(null));
        $this->assertFalse(Sends::said('everything'));
        $this->assertTrue(Sends::said('full'));
    }

    #[DataProvider('texts')]
    public function test_a_text_loses_its_ids(string $text, string $without): void
    {
        $this->assertSame($without, NoPerson::text($text));
    }

    /** @return array<string, array{string, string}> */
    public static function texts(): array
    {
        return [
            'two ids in one message' => ['User 48211 and user 90211 share lease 77', 'User [n] and user [n] share lease 77'],
            'a uuid' => ['No query results for model [Lease] 01a17862-0000-7000-8000-000000000001', 'No query results for model [Lease] [id]'],
            'a ulid' => ['Job 01JBFX3W2KQ7S3VZ0H5M9N2P4R failed', 'Job [id] failed'],
            'a hash' => ['Cache key 9f86d081884c7d659a2feaa0c55ad015 is stale', 'Cache key [id] is stale'],
            'an address, then a number' => ['anna@example.test paid 15000', '[email] paid [n]'],
            'small numbers stay' => ['Tried 3 times in 45 s', 'Tried 3 times in 45 s'],
            'nothing to take' => ['Call to a member function total() on null', 'Call to a member function total() on null'],
        ];
    }

    #[DataProvider('paths')]
    public function test_a_path_loses_its_ids_and_its_query(string $path, string $without): void
    {
        $this->assertSame($without, NoPerson::path($path));
    }

    /** @return array<string, array{string, string}> */
    public static function paths(): array
    {
        return [
            'a number' => ['/leases/4821/edit', '/leases/{id}/edit'],
            'a short number is an id too' => ['/users/7', '/users/{id}'],
            'a uuid and a query' => ['/tracks/01a17862-0000-7000-8000-000000000001?play=1&from=anna', '/tracks/{id}'],
            'a handle' => ['/@anna/tracks', '/@…/tracks'],
            'a slug with a number in it' => ['/tracks/summer-mix-48211', '/tracks/{id}'],
            'a version stays' => ['/v1/tracks', '/v1/tracks'],
            'a route pattern stays' => ['/leases/{lease}', '/leases/{lease}'],
            'the root' => ['/', '/'],
        ];
    }

    public function test_a_stack_keeps_its_frames_and_loses_the_ids_of_its_message(): void
    {
        $chrome = "TypeError: user 48211 has no plan\n    at open (https://app.example.com/build/assets/app-3fA9xQ1z.js:1:48211)\n    at https://app.example.com/build/assets/app-3fA9xQ1z.js:2:777";
        $firefox = "open@https://app.example.com/build/assets/app-3fA9xQ1z.js:1:48211\n@https://app.example.com/build/assets/app-3fA9xQ1z.js:2:777";

        $this->assertSame(
            "TypeError: user [n] has no plan\n    at open (https://app.example.com/build/assets/app-3fA9xQ1z.js:1:48211)\n    at https://app.example.com/build/assets/app-3fA9xQ1z.js:2:777",
            NoPerson::stack($chrome),
        );
        $this->assertSame($firefox, NoPerson::stack($firefox));
    }

    public function test_a_browser_is_cut_to_its_name_and_its_system(): void
    {
        $this->assertSame('Mac OS X; Chrome/126', NoPerson::agent('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.6478.57 Safari/537.36'));
        $this->assertSame('iPhone; Version/17', NoPerson::agent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Windows; Edg/126', NoPerson::agent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 Edg/126.0.0.0'));
        $this->assertNull(NoPerson::agent('curl/8.6.0'));
        $this->assertNull(NoPerson::agent(null));
    }

    /** @return list<array<string, mixed>> */
    private function sentEvents(Request $request): array
    {
        return json_decode((string) gzdecode($request->body()), true)['events'];
    }
}
