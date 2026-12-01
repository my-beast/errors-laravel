<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use JsonSchema\Constraints\Constraint;
use JsonSchema\Validator;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use MyBeast\Errors\Laravel\Facades\Errors;
use MyBeast\Errors\Laravel\Receive\BrowserReport;
use MyBeast\Errors\Laravel\Tokens\ClientTokenClaims;
use MyBeast\Errors\Laravel\Tokens\SigningKey;
use MyBeast\Errors\Laravel\Tokens\TokenSigner;
use Orchestra\Testbench\TestCase;

/**
 * Receiving at the app's own address (MYBEAST_ERRORS_RECEIVE): a page posts here what it would post to the service,
 * and this server keeps it, strips it or passes it on. Each test's settings are set before its app boots.
 */
final class ReceiveTest extends TestCase
{
    use KeepsARecord;

    private const SECRET = 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc';

    private const SIGNING_KEY = 'sig_abcdefghijklmnop.0123456789abcdef0123456789abcdef0123456';

    private const PUBLIC_KEY = 'pk_aaaaaaaaaaaaaaaaaaaaaaaa';

    private const SITE = 'https://app.example.com';

    private const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.6478.57 Safari/537.36';

    /** @var array<string, mixed> what this test's app is configured with, over the defaults */
    private static array $settings = [];

    private string $spool;

    private string $received;

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/mybeast-errors-receive-'.bin2hex(random_bytes(4));
        $this->received = $this->spool.'-in';
        $this->recordInto($app, self::$settings['record'] ?? true);

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('mybeast-errors', array_replace_recursive([
            'url' => 'https://rec.example.test/',
            'secret' => self::SECRET,
            'public_key' => self::PUBLIC_KEY,
            'signing_key' => self::SIGNING_KEY,
            'environment' => 'Staging',
            'spool_path' => $this->spool,
            // The scheduler's part (Transport\CatchUp) is left to the scheduler: these tests count a report's own calls.
            'catch_up_seconds' => 0,
            'record_channel' => $app['config']->get('mybeast-errors.record_channel'),
            'sends' => 'full',
            'receive' => ['enabled' => true, 'origins' => [self::SITE, 'https://www.example.com/'], 'spool_path' => $this->received],
        ], array_diff_key(self::$settings, ['record' => true])) + (array) $app['config']->get('mybeast-errors'));
    }

    protected function tearDown(): void
    {
        $this->forgetRecord();

        foreach ([$this->spool, $this->received] as $folder) {
            array_map('unlink', glob($folder.'/{,.}[!.]*', GLOB_BRACE) ?: []);
            @rmdir($folder);
        }

        self::$settings = [];
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_off_there_is_no_such_route_and_a_page_sends_to_the_service(): void
    {
        $this->with(['receive' => ['enabled' => false]]);

        $this->page($this->report())->assertNotFound();
        $this->assertSame('https://rec.example.test', Errors::guestConfig()['url']);
        $this->assertSame('https://rec.example.test', Errors::clientConfig(42)['url']);
    }

    public function test_a_page_s_error_is_recorded_whole_and_passed_on_as_the_host_describes_it(): void
    {
        Http::fake(['rec.example.test/v1/relayed/browser-errors' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202)]);
        Carbon::setTestNow($now = Carbon::parse('2026-12-01 10:00:00.250', 'UTC'));

        // The page is told to send here, and whose it is.
        $config = Errors::clientConfig(subject: 42, account: 'ws-1', internal: true);
        $this->assertSame('http://localhost/mybeast/errors', $config['url']);
        $this->assertSame('http://localhost/mybeast/errors', Errors::guestConfig()['url']);

        // The request's own end passes it on (the terminating flush).
        $this->page($this->report(), token: $config['token'])
            ->assertStatus(202)
            ->assertHeader('Access-Control-Allow-Origin', self::SITE)
            ->assertHeader('Vary', 'Origin');
        $this->assertSame('', $this->page($this->report(['event_id' => $own = (string) Str::uuid()]))->assertStatus(202)->getContent());

        Http::assertSentCount(2);
        $sent = [];
        Http::assertSent(function (Request $request) use (&$sent): bool {
            $sent = [...$sent, ...json_decode((string) gzdecode($request->body()), true)['reports']];

            return $request->url() === 'https://rec.example.test/v1/relayed/browser-errors'
                && $request->hasHeader('Authorization', 'Bearer '.self::SECRET)
                && $request->hasHeader('Content-Encoding', 'gzip');
        });

        [$someone, $guest] = $sent;
        $this->assertSame(['42', 'ws-1', true], [$someone['subject'], $someone['account'], $someone['internal']]);
        $this->assertSame([null, null, false], [$guest['subject'], $guest['account'], $guest['internal']]);
        $this->assertSame(['staging', self::SITE, self::CHROME], [$someone['environment'], $someone['origin'], $someone['agent']]);
        $this->assertTrue($now->equalTo(Carbon::parse($someone['received_at'])), 'When this server received it, to the millisecond.');
        $this->assertTrue(Str::isUuid($someone['report']['event_id']), 'A report with no id gets one here.');
        $this->assertSame($own, $guest['report']['event_id'], 'A page\'s own id is kept.');
        $this->assertSame('x is undefined', $someone['report']['message']);
        $this->assertArrayNotHasKey('person', $someone);
        $this->assertArrayNotHasKey('env', $someone['report'], 'Where it runs is this server\'s word, not the page\'s.');
        $this->assertArrayNotHasKey('made_up', $someone['report'], 'Only what the contract names is kept.');
        $this->assertSame([], $this->violations(['reports' => $sent]));

        $kept = $this->recorded();
        $this->assertSame(['browser', '42', 'x is undefined'], [$kept[0]['source'], $kept[0]['report']['subject'], $kept[0]['report']['report']['message']]);
        $this->assertCount(2, $kept);
    }

    public function test_what_a_page_s_own_code_said_is_kept_and_passed_on(): void
    {
        $sent = $this->collect();

        // A handled error as @mybeast/errors' captureException() sends it, and a captureMessage().
        $handled = $this->report([
            'kind' => 'manual',
            'level' => 'warning',
            'tags' => ['feed' => 'partners', 'seats' => 12, 'trial' => true],
            'fingerprint' => ['feed', 'empty'],
            'causes' => [['name' => 'Error', 'message' => 'Row 12 has no rent', 'stack' => "Error: Row 12 has no rent\n    at read (https://app.example.com/build/assets/app-3fA9xQ1z.js:1:42)"]],
            'breadcrumbs' => [['at' => '10:00:00.000', 'category' => 'note', 'message' => 'Chose the yearly plan', 'data' => ['plan' => 'yearly']]],
        ]);
        $this->page($handled)->assertStatus(202);
        $this->page($this->report(['name' => 'Message', 'kind' => 'message', 'level' => 'fatal', 'message' => 'The partners feed came back empty']))->assertStatus(202);

        [$first, $second] = array_column($sent->getArrayCopy(), 'report');

        foreach (['level', 'tags', 'fingerprint', 'causes', 'breadcrumbs'] as $field) {
            $this->assertSame($handled[$field], $first[$field], "The page's {$field} did not reach the service as it was sent.");
        }

        $this->assertSame(['message', 'fatal'], [$second['kind'], $second['level']]);
        $this->assertSame([], $this->violations(['reports' => $sent->getArrayCopy()]));
        $this->assertSame($handled['tags'], $this->recorded()[0]['report']['report']['tags'], 'The record at home holds it too.');
    }

    public function test_every_field_of_the_contract_is_passed_on_or_left_out_on_purpose(): void
    {
        // The page's contract grows in the service first (schemas/, a copy of its own). A field this route does not
        // know would be dropped from every report it receives, in silence: name it here, in one list or the other.
        $contract = array_keys(json_decode((string) file_get_contents(Fixtures::schemaDir().'/browser-error.schema.json'), true)['properties']);
        $known = [...BrowserReport::PASSED_ON, ...BrowserReport::NOT_PASSED_ON];

        $this->assertSame([], array_values(array_diff($contract, $known)), 'The contract names a field the receive route drops.');
        $this->assertSame([], array_values(array_diff($known, $contract)), 'The receive route keeps a field the contract does not name.');
        $this->assertSame(BrowserReport::PASSED_ON, array_keys(BrowserReport::known(array_fill_keys($contract, 'x'))));
    }

    public function test_it_answers_a_page_as_the_service_would(): void
    {
        Http::fake();

        $this->page($this->report(), origin: 'https://evil.example.com')->assertStatus(403)->assertExactJson(['message' => 'refused'])->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->page($this->report(), origin: null)->assertStatus(403);
        $this->page($this->report(), key: 'pk_'.str_repeat('b', 24))->assertStatus(403);
        $this->page($this->report(), key: '')->assertStatus(403);

        // A listed origin is told why, and may read it.
        $this->page(['name' => 'TypeError', 'message' => 'x', 'kind' => 'shout', 'url' => '/', 'release' => str_repeat('r', 65)])
            ->assertStatus(400)->assertSee('Not a browser error: release, kind')->assertHeader('Access-Control-Allow-Origin', self::SITE);
        $this->page(['name' => 'TypeError'])->assertStatus(400)->assertSee('Not a browser error: message, kind, url');
        $this->page($this->report(['level' => 'loud', 'causes' => array_fill(0, 5, ['name' => 'Error', 'message' => 'x']), 'tags' => ['a', 'b'], 'fingerprint' => 'feed']))
            ->assertStatus(400)->assertSee('Not a browser error: level, causes, fingerprint, tags');
        $this->page($this->report(['tags' => array_fill_keys(array_map(fn (int $n): string => "t{$n}", range(1, 21)), 'x')]))->assertStatus(400)->assertSee('tags');
        $this->raw('not json')->assertStatus(400)->assertSee('Not JSON.');
        $this->raw('["a list"]')->assertStatus(400);
        $this->raw((string) json_encode($this->report(['stack' => str_repeat('s', 70000)])))->assertStatus(413);

        // The second listed origin, written with a slash in the list, and a preflight.
        $this->page($this->report(), origin: 'https://www.example.com')->assertStatus(202)->assertHeader('Access-Control-Allow-Origin', 'https://www.example.com');
        $this->call('OPTIONS', '/mybeast/errors/v1/browser-errors?key='.self::PUBLIC_KEY, [], [], [], ['HTTP_ORIGIN' => self::SITE])
            ->assertStatus(204)->assertHeader('Access-Control-Allow-Methods', 'POST');

        $this->assertCount(1, $this->recorded(), 'Only the one that fit was kept.');
    }

    public function test_a_token_that_does_not_hold_makes_a_guest_and_loses_nothing(): void
    {
        $sent = $this->collect();
        $mine = Errors::clientConfig(42)['token'];
        $anothers = (new TokenSigner(SigningKey::parse('sig_abcdefghijklmnop.'.str_repeat('z', 40)), self::PUBLIC_KEY))->sign($this->claims('77'));
        $elsewhere = (new TokenSigner(SigningKey::parse(self::SIGNING_KEY), 'pk_'.str_repeat('b', 24)))->sign($this->claims('88'));

        $this->page($this->report(), token: 'not.a.token')->assertStatus(202);
        $this->page($this->report(), token: $anothers)->assertStatus(202);
        $this->page($this->report(), token: $elsewhere)->assertStatus(202);
        $this->page($this->report(), token: $mine)->assertStatus(202);
        $this->travel(31)->minutes();
        $this->page($this->report(), token: $mine)->assertStatus(202);

        $this->assertSame([null, null, null, '42', null], array_column($sent->getArrayCopy(), 'subject'));
    }

    public function test_no_person_passes_on_what_broke_and_keeps_who_at_home(): void
    {
        $this->with(['sends' => 'no_person']);
        $sent = $this->collect();

        $report = $this->report([
            'message' => 'Lease 4821 of user 90211 is gone',
            'url' => '/leases/4821/tenants/01a17862-0000-7000-8000-000000000001',
            'stack' => "TypeError: Lease 4821 of user 90211 is gone\n    at open (https://app.example.com/build/assets/app-3fA9xQ1z.js:1:4821)",
            'breadcrumbs' => [['at' => '10:00:00.000', 'category' => 'navigation', 'message' => '/leases/4821'], ['at' => '10:00:01.000', 'category' => 'ui.click', 'message' => 'link → /@anna/tracks']],
            'recording_id' => (string) Str::uuid(),
            'recording_at_ms' => 4200,
        ]);

        $this->page($report, token: Errors::clientConfig(42, 'ws-1')['token'])->assertStatus(202);
        $this->page($report)->assertStatus(202);

        [$someone, $guest] = $sent->getArrayCopy();
        $this->assertSame([null, null, 'withheld'], [$someone['subject'], $someone['account'], $someone['person']]);
        $this->assertArrayNotHasKey('person', $guest, 'Nobody was named, so nobody is kept back.');
        $this->assertSame('Mac OS X; Chrome/126', $someone['agent']);
        $this->assertSame('/leases/{id}/tenants/{id}', $someone['report']['url']);
        $this->assertSame('Lease [n] of user [n] is gone', $someone['report']['message']);
        $this->assertSame("TypeError: Lease [n] of user [n] is gone\n    at open (https://app.example.com/build/assets/app-3fA9xQ1z.js:1:4821)", $someone['report']['stack']);
        $this->assertSame(['/leases/{id}', 'link → /@…/tracks'], array_column($someone['report']['breadcrumbs'], 'message'));
        $this->assertArrayNotHasKey('recording_id', $someone['report']);
        $this->assertSame([], $this->violations(['reports' => $sent->getArrayCopy()]));

        foreach (['"42"', 'ws-1', '90211', '01a17862', 'anna', 'Intel Mac'] as $personal) {
            $this->assertStringNotContainsString($personal, (string) json_encode($someone), "{$personal} left the server.");
        }

        // The record at home holds it whole.
        $kept = $this->recorded()[0]['report'];
        $this->assertSame(['42', 'ws-1', self::CHROME], [$kept['subject'], $kept['account'], $kept['agent']]);
        $this->assertSame('/leases/4821/tenants/01a17862-0000-7000-8000-000000000001', $kept['report']['url']);
    }

    public function test_no_person_takes_the_ids_out_of_what_the_page_s_own_code_said(): void
    {
        $this->with(['sends' => 'no_person']);
        $sent = $this->collect();

        $this->page($this->report([
            'kind' => 'manual',
            'level' => 'warning',
            'tags' => ['plan' => 'pro', 'customer' => 'cus_90211', 'tenant' => 90211, 'seats' => 12, 'trial' => true],
            'fingerprint' => ['feed-empty', 'tenant-90211'],
            'causes' => [[
                'name' => 'Error',
                'message' => 'Feed 4821 of user 90211 has no rent',
                'stack' => "Error: Feed 4821 of user 90211 has no rent\n    at read (https://app.example.com/build/assets/app-3fA9xQ1z.js:1:90211)",
            ]],
            'breadcrumbs' => [
                ['at' => '10:00:00.000', 'category' => 'note', 'message' => 'Opened lease 4821', 'data' => ['lease' => 4821, 'step' => 2, 'owner' => 'user-90211']],
                ['at' => '10:00:01.000', 'category' => 'http', 'message' => '/leases/4821', 'data' => ['method' => 'GET', 'status' => 500, 'ms' => 1250]],
            ],
        ]), token: Errors::clientConfig(42, 'ws-1')['token'])->assertStatus(202);

        $report = $sent[0]['report'];
        $this->assertSame('warning', $report['level'], 'How bad it is names nobody.');
        $this->assertSame(['plan' => 'pro', 'customer' => 'cus_[n]', 'tenant' => '[n]', 'seats' => 12, 'trial' => true], $report['tags']);
        $this->assertSame(['feed-empty', 'tenant-[n]'], $report['fingerprint']);
        $this->assertSame('Feed [n] of user [n] has no rent', $report['causes'][0]['message']);
        $this->assertSame("Error: Feed [n] of user [n] has no rent\n    at read (https://app.example.com/build/assets/app-3fA9xQ1z.js:1:90211)", $report['causes'][0]['stack']);
        $this->assertSame(['Opened lease [n]', ['lease' => '[n]', 'step' => 2, 'owner' => 'user-[n]']], [$report['breadcrumbs'][0]['message'], $report['breadcrumbs'][0]['data']]);
        $this->assertSame(['/leases/{id}', ['method' => 'GET', 'status' => 500, 'ms' => 1250]], [$report['breadcrumbs'][1]['message'], $report['breadcrumbs'][1]['data']], 'The SDK\'s own step keeps its status and its time.');
        $this->assertSame([], $this->violations(['reports' => $sent->getArrayCopy()]));

        // A frame's own column apart, none of the ids left.
        $without = (string) json_encode([...$sent[0], 'report' => [...$report, 'causes' => [['message' => $report['causes'][0]['message']]]]]);

        foreach (['"42"', 'ws-1', '90211', '4821'] as $personal) {
            $this->assertStringNotContainsString($personal, $without, "{$personal} left the server.");
        }

        $this->assertSame(90211, $this->recorded()[0]['report']['report']['tags']['tenant'], 'The record at home holds it whole.');
    }

    public function test_nothing_keeps_it_in_the_record_and_calls_nobody(): void
    {
        // No address of the service and no secret at all: receiving needs neither when nothing leaves.
        $this->with(['sends' => 'nothing', 'url' => null, 'secret' => null]);
        Http::fake();

        $config = Errors::clientConfig(42);
        $this->assertSame('http://localhost/mybeast/errors', $config['url']);

        $this->page($this->report(), token: $config['token'])->assertStatus(202);
        $this->app->terminate();

        Http::assertNothingSent();
        $this->assertSame(0, (new Spool($this->received))->count());
        $this->assertSame(['browser', '42'], [$this->recorded()[0]['source'], $this->recorded()[0]['report']['subject']]);
    }

    public function test_asked_for_and_not_on_the_pages_send_nothing_and_the_reason_is_said(): void
    {
        // The line that says what leaves is missing: nothing is assumed.
        $this->with(['sends' => null]);
        $this->page($this->report())->assertNotFound();
        $this->assertNull(Errors::guestConfig(), 'A page must not fall back to the service.');
        $this->assertNull(Errors::clientConfig(42));
        $this->assertFalse(Errors::enabled());
        $this->assertStringContainsString('MYBEAST_ERRORS_SENDS', (string) Errors::receiving()->why());

        // Neither is an origin a page could have: no scheme, and plain http to a host that is not this machine.
        $this->with(['receive' => ['origins' => ['app.example.com', 'http://app.example.com']]]);
        $this->page($this->report())->assertNotFound();
        $this->assertStringContainsString('MYBEAST_ERRORS_RECEIVE_ORIGINS', (string) Errors::receiving()->why());

        $this->with(['sends' => 'nothing', 'record' => false]);
        $this->assertStringContainsString('MYBEAST_ERRORS_RECORD_CHANNEL', (string) Errors::receiving()->why());
        $this->assertNull(Errors::guestConfig());

        $this->with(['secret' => null]);
        $this->assertStringContainsString('MYBEAST_ERRORS_SECRET', (string) Errors::receiving()->why());

        $this->with(['public_key' => null]);
        $this->assertStringContainsString('MYBEAST_ERRORS_PUBLIC_KEY', (string) Errors::receiving()->why());
    }

    public function test_a_setting_that_holds_something_back_needs_receiving_or_the_pages_send_nothing(): void
    {
        // A page that sends straight to the service sends everything: without receiving, only `full` may.
        foreach (['no_person', 'nothing', 'everything'] as $sends) {
            $this->with(['sends' => $sends, 'receive' => ['enabled' => false]]);

            $this->assertNull(Errors::guestConfig(), "Under {$sends} a guest's page would still send straight to the service.");
            $this->assertNull(Errors::clientConfig(42), "Under {$sends} a person's page would still send straight to the service.");
        }

        $this->with(['sends' => 'full', 'receive' => ['enabled' => false]]);
        $this->assertSame('https://rec.example.test', Errors::guestConfig()['url']);

        // With receiving on they send here, and this server decides.
        $this->with(['sends' => 'no_person']);
        $this->assertSame('http://localhost/mybeast/errors', Errors::guestConfig()['url']);
    }

    public function test_a_flood_from_one_address_is_held(): void
    {
        $this->with(['receive' => ['per_minute' => ['address' => 2, 'key' => 100]]]);
        Http::fake(['*' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202)]);

        $this->page($this->report())->assertStatus(202);
        $this->page($this->report())->assertStatus(202);
        $this->page($this->report())->assertStatus(429);
        $this->page($this->report(), server: ['REMOTE_ADDR' => '203.0.113.9'])->assertStatus(202);

        $this->assertCount(3, $this->recorded());
    }

    public function test_with_the_line_cut_reports_wait_and_a_request_tries_once_a_minute(): void
    {
        $cut = true;
        $tries = [];
        Http::fake(function (Request $request) use (&$cut, &$tries) {
            $tries[] = array_column(json_decode((string) gzdecode($request->body()), true)['reports'], 'report');

            return $cut ? throw new ConnectionException('cut') : Http::response(['accepted' => count(end($tries)), 'duplicates' => 0, 'refused' => []], 202);
        });

        // The first report's own request tries, and learns the line is cut.
        $this->page($this->report())->assertStatus(202);
        $this->assertCount(1, $tries);

        // Within the minute no request tries again: a worker is not held three seconds for each.
        $this->page($this->report())->assertStatus(202);
        $this->page($this->report())->assertStatus(202);
        $this->assertCount(1, $tries);
        $this->assertSame(3, (new Spool($this->received))->count());

        // The minutely run tries whatever the minute says.
        $this->assertSame(0, Errors::flush());
        $this->assertCount(2, $tries);

        // The line is back: everything goes, each report with the id it was given when it came.
        $cut = false;
        $this->assertSame(3, Errors::flush());
        $this->assertSame(0, (new Spool($this->received))->count());
        $this->assertSame(array_column($tries[1], 'event_id'), array_column($tries[2], 'event_id'));
        $this->assertCount(3, array_unique(array_column($tries[2], 'event_id')));

        // And a request sends at once again.
        $this->page($this->report())->assertStatus(202);
        $this->assertCount(4, $tries);
    }

    public function test_a_report_the_service_refuses_is_not_sent_again(): void
    {
        Http::fake(['*' => Http::response(['accepted' => 0, 'duplicates' => 0, 'refused' => [['event_id' => null, 'reason' => 'monthly-limit']]], 202)]);

        $this->page($this->report())->assertStatus(202);

        $this->assertSame(0, (new Spool($this->received))->count());
        $this->assertSame(0, Errors::flush());
        Http::assertSentCount(1);
    }

    /** Boots the test's app again with these settings, and no others, over the defaults. @param  array<string, mixed>  $settings */
    private function with(array $settings): void
    {
        self::$settings = $settings;
        $this->refreshApplication();
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, string>  $server
     */
    private function page(array $report, ?string $origin = self::SITE, ?string $key = self::PUBLIC_KEY, ?string $token = null, array $server = []): TestResponse
    {
        return $this->raw((string) json_encode($report), $origin, $key, $token, $server);
    }

    /** @param  array<string, string>  $server */
    private function raw(string $body, ?string $origin = self::SITE, ?string $key = self::PUBLIC_KEY, ?string $token = null, array $server = []): TestResponse
    {
        $query = http_build_query(array_filter(['key' => $key, 't' => $token], fn (?string $value): bool => $value !== null));
        $server += ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_USER_AGENT' => self::CHROME];

        if ($origin !== null) {
            $server['HTTP_ORIGIN'] = $origin;
        }

        return $this->call('POST', '/mybeast/errors/v1/browser-errors?'.$query, [], [], [], $server, $body);
    }

    /**
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    private function report(array $over = []): array
    {
        return array_merge(['name' => 'TypeError', 'message' => 'x is undefined', 'kind' => 'error', 'url' => '/properties', 'env' => 'production', 'made_up' => 'by the page'], $over);
    }

    /** The service takes every batch; what it was sent is collected, oldest first. */
    private function collect(): \ArrayObject
    {
        $sent = new \ArrayObject;
        Http::fake(function (Request $request) use ($sent) {
            $reports = json_decode((string) gzdecode($request->body()), true)['reports'];
            array_map($sent->append(...), $reports);

            return Http::response(['accepted' => count($reports), 'duplicates' => 0, 'refused' => []], 202);
        });

        return $sent;
    }

    private function claims(string $subject): ClientTokenClaims
    {
        return new ClientTokenClaims($subject, null, 'staging', false, true, null, false, false, time(), time() + 600);
    }

    /**
     * What the batch's schema says against it; none when it fits. Read by its file's address, so its `$ref` to the
     * page's own schema is found beside it.
     *
     * @param  array<string, mixed>  $batch
     * @return list<string>
     */
    private function violations(array $batch): array
    {
        $validator = new Validator;
        $object = json_decode((string) json_encode($batch));
        $validator->validate($object, (object) ['$ref' => 'file://'.Fixtures::schemaDir().'/relayed-browser-errors.schema.json'], Constraint::CHECK_MODE_NORMAL);

        return array_map(fn (array $error): string => "{$error['property']}: {$error['message']}", $validator->getErrors());
    }
}
