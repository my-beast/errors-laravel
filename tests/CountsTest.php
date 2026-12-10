<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use MyBeast\Errors\Laravel\Transport\CatchUp;
use MyBeast\Errors\Laravel\Transport\CountFlusher;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase;
use RuntimeException;

/**
 * Exact counts: every request by its route's pattern and status, every job attempt by its class, summed in the
 * process, written after the work into the minute's file, and sent a minute a batch - never a path, an id or a value.
 */
final class CountsTest extends TestCase
{
    private const SECRET = 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc';

    private string $spool;

    private string $counts;

    /** Counting, on here: off for the rest of the suite (phpunit.xml). countsOff runs before defineEnvironment. */
    private bool $countsOn = true;

    /** @var (\Closure(): mixed)|null what the service answers; null: 202, taken */
    private ?\Closure $answer = null;

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/mybeast-errors-spool-'.bin2hex(random_bytes(4));
        $this->counts = $this->spool.'-counts';
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        $app['config']->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]);
        $app['config']->set('queue.failed.driver', 'null');
        $app['config']->set('mybeast-errors.url', 'https://rec.example.test');
        $app['config']->set('mybeast-errors.secret', self::SECRET);
        $app['config']->set('mybeast-errors.environment', 'production');
        $app['config']->set('mybeast-errors.release', 'r-2');
        $app['config']->set('mybeast-errors.spool_path', $this->spool);
        // Off for the rest of the suite (phpunit.xml), as Performance is: their requests would count into Testbench's
        // storage, and a later test's catch-up would send those minutes.
        $app['config']->set('mybeast-errors.counts.enabled', $this->countsOn);
        $app['config']->set('mybeast-errors.counts.spool_path', $this->counts);
        $app['config']->set('mybeast-errors.webhook_secret', 'whsec_counts');
        // The ends of requests send nothing here: each test says when.
        $app['config']->set('mybeast-errors.catch_up_seconds', 0);
    }

    protected function countsOff($app): void
    {
        $this->countsOn = false;
        $app['config']->set('mybeast-errors.counts.enabled', false);
    }

    protected function sendsNothing($app): void
    {
        $app['config']->set('mybeast-errors.sends', 'nothing');
        $app['config']->set('mybeast-errors.record_channel', 'null');
    }

    protected function defineRoutes($router): void
    {
        $router->get('/', fn () => 'home');
        $router->get('posts/{post}', fn (string $post) => 'post '.$post);
        $router->post('orders', function () {
            request()->validate(['email' => 'required']);

            return response('made', 201);
        });
        $router->get('old', fn () => redirect('/'));
        $router->get('broken', fn () => abort(500));
        $router->get('peek', fn () => (string) count(glob($this->counts.'/*.counts') ?: []));
        $router->get('sync', function () {
            CountedJob::dispatchSync('ok');

            return 'ran';
        });
        $router->post('livewire/update', fn () => 'ok')->name('livewire.update');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        // A fake answers in the order fakes were made: the service's answer is this test's to change.
        Http::fake(['rec.example.test/*' => fn () => $this->answer !== null ? ($this->answer)() : Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202)]);
    }

    protected function tearDown(): void
    {
        foreach ([$this->counts.'/batches', $this->counts, $this->spool] as $directory) {
            array_map('unlink', array_filter([...(glob($directory.'/*') ?: []), ...(glob($directory.'/.[a-z]*') ?: [])], 'is_file'));
            @rmdir($directory);
        }

        parent::tearDown();
    }

    public function test_a_request_is_counted_by_its_route_s_pattern_and_status_after_its_response(): void
    {
        // Written after the response: the request that asks finds nothing of itself.
        $this->get('/peek')->assertSeeText('0');

        $this->get('/posts/7')->assertOk();
        $this->get('/posts/8')->assertOk();
        $this->postJson('/orders', [])->assertStatus(422);
        $this->postJson('/orders', ['email' => 'jane.doe@example.com'])->assertCreated();
        $this->get('/old')->assertRedirect();
        $this->get('/broken')->assertStatus(500);
        $this->get('/')->assertOk();

        $this->assertSame([
            'request 2xx r-2 GET /' => 1,
            'request 2xx r-2 GET /peek' => 1,
            'request 2xx r-2 GET /posts/{post}' => 2,
            'request 2xx r-2 POST /orders' => 1,
            'request 3xx r-2 GET /old' => 1,
            'request 422 r-2 POST /orders' => 1,
            'request 5xx r-2 GET /broken' => 1,
        ], $this->counted());
        $this->assertStringNotContainsString('jane.doe', $this->written());
    }

    public function test_requests_no_route_answered_share_one_bucket_with_no_path(): void
    {
        $this->get('/wp-login.php')->assertNotFound();
        $this->get('/users/12345/export?token=abc')->assertNotFound();
        $this->post('/posts/7')->assertStatus(405);

        $this->assertSame(['request 404 r-2 ' => 2, 'request 405 r-2 ' => 1], $this->counted());
        $this->assertStringNotContainsString('wp-login', $this->written());
        $this->assertStringNotContainsString('12345', $this->written());
    }

    public function test_the_sdk_s_own_routes_are_not_the_app_s_traffic(): void
    {
        $this->postJson('/mybeast/errors/webhook', ['event' => 'issue.notify']);

        $this->assertSame([], $this->counted());
    }

    public function test_a_livewire_call_is_its_component_and_one_it_cannot_read_is_its_route(): void
    {
        $this->postJson('/livewire/update', ['components' => [$this->posted('admin.orders-table', [['method' => 'save', 'params' => ['42']]])]])->assertOk();
        $this->postJson('/livewire/update', ['components' => [$this->posted('admin.orders-table', [['method' => 'delete', 'params' => ['43']]])]])->assertOk();
        $this->postJson('/livewire/update', ['components' => 'not what Livewire sends'])->assertOk();

        $this->assertSame(['request 2xx r-2 LIVEWIRE admin.orders-table' => 2, 'request 2xx r-2 POST /livewire/update' => 1], $this->counted());
    }

    public function test_each_attempt_of_a_worker_s_job_is_counted_by_its_class_at_once(): void
    {
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        foreach (['ok', 'throws', 'fails', 'ok'] as $how) {
            CountedJob::dispatch($how)->onConnection('database');
        }

        foreach (range(1, 4) as $run) {
            $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1])->assertSuccessful();
        }

        // A worker's job is written as it ends: no request or command ends for it.
        $this->assertSame(['job failed r-2 '.CountedJob::class => 2, 'job processed r-2 '.CountedJob::class => 2], $this->counted());
    }

    public function test_a_job_run_in_place_goes_with_the_request_that_ran_it(): void
    {
        $this->get('/sync')->assertOk();

        $this->assertSame(['job processed r-2 '.CountedJob::class => 1, 'request 2xx r-2 GET /sync' => 1], $this->counted());
        $this->assertCount(1, glob($this->counts.'/*.counts') ?: []);
    }

    public function test_an_ended_minute_goes_out_as_one_batch_that_fits_the_contract(): void
    {
        $this->get('/posts/7');
        $this->postJson('/orders', [])->assertStatus(422);
        $this->get('/posts/8');
        // Written into the file of the clock's minute: put together in one known minute, so a minute that turns while
        // the three run does not make two batches of them.
        $at = strtotime('2026-12-10 09:41:00 UTC');
        $this->intoMinute('202612100941');
        $flusher = $this->app->make(CountFlusher::class);

        $this->assertSame(0, $flusher->flush(now: $at + 30), 'This minute has not ended.');
        $this->assertSame(0, $flusher->flush(now: $at + 65), 'It ended 5 s ago: a late writer may still be adding to it.');
        $this->assertSame(1, $flusher->waiting($at + 130));
        $this->assertSame(1, $flusher->flush(now: $at + 130));

        $batches = $this->sentBatches();
        $this->assertCount(1, $batches);
        $this->assertSame([], Fixtures::violations($batches[0], 'counts.schema.json'));
        $this->assertSame('production', $batches[0]['environment']);
        $entries = collect($batches[0]['counts'])->mapWithKeys(fn (array $entry): array => [$entry['kind'].' '.$entry['status'].' '.$entry['name'] => $entry['count']])->sortKeys()->all();
        $this->assertSame(['request 2xx GET /posts/{post}' => 2, 'request 422 POST /orders' => 1], $entries);
        $this->assertSame('r-2', $batches[0]['counts'][0]['release']);
        $this->assertSame('2026-12-10T09:41:00Z', $batches[0]['counts'][0]['minute']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://rec.example.test/v1/counts'
            && $request->hasHeader('Authorization', 'Bearer '.self::SECRET)
            && $request->hasHeader('Content-Encoding', 'gzip'));

        $this->assertSame([], glob($this->counts.'/*.counts*') ?: []);
        $this->assertSame(0, $flusher->waiting($at + 130));
    }

    public function test_a_minute_taken_twice_is_the_same_batch_and_another_server_s_is_not(): void
    {
        $lines = "3\trequest\t2xx\tr-2\tGET /posts/{post}\n1\trequest\t422\tr-2\tPOST /orders\n2\trequest\t2xx\tr-2\tGET /posts/{post}\n";
        $at = strtotime('2026-12-10 09:41:00 UTC');
        $flusher = $this->app->make(CountFlusher::class);

        $this->minute('202612100941', $lines);
        $flusher->gather($at + 600);
        $first = $this->waitingBatches();

        // A process that died after keeping the batch and before removing the minute takes it again.
        array_map('unlink', glob($this->counts.'/batches/*.json') ?: []);
        $this->minute('202612100941', $lines);
        $flusher->gather($at + 600);
        $again = $this->waitingBatches();

        $this->assertSame($first[0]['id'], $again[0]['id']);
        $this->assertSame([['minute' => '2026-12-10T09:41:00Z', 'release' => 'r-2', 'kind' => 'request', 'name' => 'GET /posts/{post}', 'status' => '2xx', 'count' => 5], ['minute' => '2026-12-10T09:41:00Z', 'release' => 'r-2', 'kind' => 'request', 'name' => 'POST /orders', 'status' => '422', 'count' => 1]], $first[0]['counts']);

        // Another server (another salt beside its minutes) with the very same counts makes another batch.
        array_map('unlink', glob($this->counts.'/batches/*.json') ?: []);
        unlink($this->counts.'/batches/.salt');
        $this->minute('202612100941', $lines);
        $flusher->gather($at + 600);

        $this->assertNotSame($first[0]['id'], $this->waitingBatches()[0]['id']);
    }

    public function test_minutes_wait_while_the_service_is_away_and_go_oldest_first(): void
    {
        $this->minute('202612100941', "1\trequest\t2xx\tr-2\tGET /\n");
        $this->minute('202612100942', "1\trequest\t404\tr-2\t\n1\tjob\tfailed\tr-2\tApp\\Jobs\\Charge\n");
        $now = strtotime('2026-12-10 09:50:00 UTC');
        $this->answer = fn () => Http::response('down', 503);
        $flusher = $this->app->make(CountFlusher::class);

        $this->assertSame(0, $flusher->flush(now: $now));
        $this->assertCount(2, $this->waitingBatches());

        $this->answer = null;
        $this->assertSame(2, $flusher->flush(now: $now));
        $sent = array_slice($this->sentBatches(), 1);
        $this->assertSame(['2026-12-10T09:41:00Z', '2026-12-10T09:42:00Z'], array_map(fn (array $batch): string => $batch['counts'][0]['minute'], $sent));
        $this->assertSame([null, 'App\\Jobs\\Charge'], array_column($sent[1]['counts'], 'name'));
        $this->assertSame([], Fixtures::violations($sent[1], 'counts.schema.json'));
    }

    public function test_a_refusal_is_said_once_an_hour_and_the_batch_is_done(): void
    {
        Log::spy();
        $this->answer = fn () => Http::response(['accepted' => 0, 'duplicates' => 0, 'refused' => [['name' => 'GET /posts/{post}', 'reason' => 'no-room']]], 202);
        $this->minute('202612100941', "1\trequest\t2xx\tr-2\tGET /posts/{post}\n");
        $this->minute('202612100942', "1\trequest\t2xx\tr-2\tGET /posts/{post}\n");

        $this->assertSame(2, $this->app->make(CountFlusher::class)->flush(now: strtotime('2026-12-10 09:50:00 UTC')));

        $this->assertSame([], $this->waitingBatches());
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'refused some request counts'));
    }

    public function test_the_minutely_flush_sends_them_and_so_does_the_end_of_a_request_where_no_scheduler_runs(): void
    {
        $this->minute(gmdate('YmdHi', time() - 300), "1\tjob\tprocessed\tr-2\tApp\\Jobs\\Charge\n");

        $this->artisan('mybeast:errors-flush')->expectsOutputToContain('Sent 1 minute(s) of request and job counts.')->assertSuccessful();
        $this->assertCount(1, $this->sentBatches());

        // No scheduler: the end of a later request catches up, the counts last.
        $this->get('/posts/7');
        $catchUp = $this->app->make(CatchUp::class);
        $catchUp->run('request', time() + 130);

        $this->assertCount(2, $this->sentBatches());
    }

    #[DefineEnvironment('countsOff')]
    public function test_switched_off_nothing_is_counted(): void
    {
        $this->get('/posts/7')->assertOk();

        $this->assertSame([], $this->counted());
        $this->assertSame(0, $this->app->make(CountFlusher::class)->waiting());
    }

    #[DefineEnvironment('sendsNothing')]
    public function test_where_nothing_is_sent_nothing_is_counted(): void
    {
        $this->get('/posts/7')->assertOk();

        $this->assertSame([], $this->counted());
    }

    /** @return array<string, int> "kind status release name" => how many, every minute's file together */
    private function counted(): array
    {
        $sums = [];

        foreach (glob($this->counts.'/*.counts') ?: [] as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                [$count, $kind, $status, $release, $name] = explode("\t", $line, 5);
                $sums["{$kind} {$status} {$release} {$name}"] = ($sums["{$kind} {$status} {$release} {$name}"] ?? 0) + (int) $count;
            }
        }

        ksort($sums);

        return $sums;
    }

    private function written(): string
    {
        return implode('', array_map('file_get_contents', glob($this->counts.'/*.counts') ?: []));
    }

    /** Every minute's file the requests wrote, as one minute's. */
    private function intoMinute(string $name): void
    {
        $lines = $this->written();

        foreach (glob($this->counts.'/*.counts') ?: [] as $file) {
            unlink($file);
        }

        $this->minute($name, $lines);
    }

    private function minute(string $name, string $lines): void
    {
        @mkdir($this->counts, 0750, true);
        file_put_contents($this->counts.'/'.$name.'.counts', $lines, FILE_APPEND);
    }

    /** @return list<array<string, mixed>> */
    private function waitingBatches(): array
    {
        $files = glob($this->counts.'/batches/*.json') ?: [];
        sort($files);

        return array_map(fn (string $file): array => json_decode((string) file_get_contents($file), true), $files);
    }

    /** @return list<array<string, mixed>> what went to /v1/counts, in order */
    private function sentBatches(): array
    {
        return Http::recorded(fn (Request $request): bool => $request->url() === 'https://rec.example.test/v1/counts')
            ->map(fn (array $pair): array => json_decode((string) gzdecode($pair[0]->body()), true))
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    private function posted(string $name, array $calls): array
    {
        return [
            'snapshot' => json_encode(['data' => ['search' => 'jane.doe@example.com'], 'memo' => ['id' => 'x1', 'name' => $name, 'path' => 'admin/orders', 'method' => 'GET'], 'checksum' => 'abc']),
            'updates' => [],
            'calls' => $calls,
        ];
    }
}

final class CountedJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public string $how) {}

    public function handle(): void
    {
        if ($this->how === 'throws') {
            throw new RuntimeException('Card declined for jane.doe@example.com');
        }

        if ($this->how === 'fails') {
            $this->fail(new RuntimeException('Gave up'));
        }
    }
}
