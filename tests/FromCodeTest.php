<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Http;
use Mockery;
use MyBeast\Errors\Laravel\Capture\ErrorReporter;
use MyBeast\Errors\Laravel\Capture\Scrubber;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use MyBeast\Errors\Laravel\Facades\Errors;
use Orchestra\Testbench\TestCase;
use ReflectionClass;
use ReflectionParameter;
use RuntimeException;

/**
 * What the host's own code says of a run - tags, facts, a step, a grouping key, a message, a level - and what the
 * SDK notes by itself of what the app sent out before an error.
 */
final class FromCodeTest extends TestCase
{
    private string $spool;

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/mybeast-errors-spool-'.bin2hex(random_bytes(4));
        // On, so the steps are collected; every test captures into a fake.
        $app['config']->set('mybeast-errors.url', 'https://rec.example.test');
        $app['config']->set('mybeast-errors.secret', 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc');
        $app['config']->set('mybeast-errors.spool_path', $this->spool);
        $app['config']->set('mybeast-errors.environment', 'production');
        $app['config']->set('mybeast-errors.catch_up_seconds', 0);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function tearDown(): void
    {
        Scrubber::forget();
        array_map('unlink', array_filter([...(glob($this->spool.'/*') ?: []), ...(glob($this->spool.'/.[a-z]*') ?: [])], 'is_file'));
        @rmdir($this->spool);
        parent::tearDown();
    }

    public function test_tags_and_facts_go_with_every_event_of_the_run_and_never_replace_the_sdk_s_own(): void
    {
        $fake = Errors::fake();

        Errors::tag('region', 'eu');
        Errors::tags(['plan' => 'pro', 'beta' => true, 'environment' => 'mine', 'Bad Name' => 'x', 'contact' => 'jane.doe@example.com']);
        Errors::context('import', ['file' => 'feed.xml', 'row' => 412, 'owner' => 'jane.doe@example.com', 'rows' => [1, 2, 3], 'deep' => ['more' => [1, 2]], 'handle' => fopen('php://memory', 'r')]);
        report(new RuntimeException('Boom'));

        $event = $fake->last();
        $this->assertSame('eu', $event['context']['tags']['region']);
        $this->assertSame('pro', $event['context']['tags']['plan']);
        $this->assertSame('true', $event['context']['tags']['beta']);
        $this->assertSame('production', $event['context']['tags']['environment'], 'the SDK\'s own word stands');
        $this->assertArrayNotHasKey('Bad Name', $event['context']['tags']);
        $this->assertSame('[email]', $event['context']['tags']['contact'], 'a tag is scrubbed as any text');
        // One level down is kept, deeper is counted; what is no plain value is named by its type.
        $this->assertSame(['file' => 'feed.xml', 'row' => 412, 'owner' => '[email]', 'rows' => [1, 2, 3], 'deep' => ['more' => '[array of 2]'], 'handle' => '[resource (stream)]'], $event['context']['contexts']['import']);
        $this->assertSame([], Fixtures::violations($event, 'error-event.schema.json'));

        // Taken away again.
        Errors::tag('region', null);
        Errors::context('import', null);
        report(new RuntimeException('Again'));
        $this->assertArrayNotHasKey('region', $fake->last()['context']['tags']);
        $this->assertArrayNotHasKey('contexts', $fake->last()['context']);
    }

    public function test_an_event_s_own_tags_level_and_grouping(): void
    {
        $fake = Errors::fake();

        Errors::capture(new RuntimeException('Feed timed out'), level: 'warning', tags: ['feed' => 'partners'], fingerprint: ['feed-timeout', 'partners']);

        $event = $fake->last();
        $this->assertSame('warning', $event['level']);
        $this->assertSame('partners', $event['context']['tags']['feed']);
        $this->assertSame(['feed-timeout', 'partners'], $event['fingerprint']);
        $this->assertSame([], Fixtures::violations($event, 'error-event.schema.json'));

        // The run's own grouping, until it is taken away; a level that is none is the default.
        Errors::fingerprint('checkout', 'payment');
        Errors::capture(new RuntimeException('One'), level: 'loud');
        $this->assertSame(['checkout', 'payment'], $fake->last()['fingerprint']);
        $this->assertSame('error', $fake->last()['level']);
        Errors::fingerprint(null);
        report(new RuntimeException('Two'));
        $this->assertNull($fake->last()['fingerprint']);
    }

    public function test_a_console_run_is_named_by_its_command_and_never_by_what_was_typed_after_it(): void
    {
        $fake = Errors::fake();
        $argv = $_SERVER['argv'] ?? [];

        try {
            // It failed before its command started (a provider's boot): the command's name, not the person it names.
            $_SERVER['argv'] = ['artisan', 'users:reset-password', 'jane@example.com', '--token=s3cret'];
            Errors::capture(new RuntimeException('Boot failed'));
            $this->assertSame('artisan users:reset-password', $fake->last()['transaction']);
            $this->assertStringNotContainsString('jane@example.com', (string) json_encode($fake->last()));

            // A script of the host's own, or an option first: nothing of it.
            foreach ([['deploy.php', '/srv/app/releases/2026', 'jane@example.com'], ['artisan', '--env=production', 'migrate'], ['artisan']] as $words) {
                $_SERVER['argv'] = $words;
                Errors::capture(new RuntimeException('Boot failed'));
                $this->assertSame('artisan', $fake->last()['transaction']);
            }
        } finally {
            $_SERVER['argv'] = $argv;
        }
    }

    public function test_a_message_is_an_event_with_where_it_was_said(): void
    {
        $fake = Errors::fake();

        Errors::breadcrumb('Chose the yearly plan', ['step' => 3]);
        Errors::message('The feed of jane.doe@example.com came back empty', tags: ['feed' => 'partners']);

        $event = $fake->last();
        $this->assertSame(['Message', 'warning', 'The feed of [email] came back empty'], [$event['exception_class'], $event['level'], $event['message']]);
        $this->assertSame('Message', $event['exceptions'][0]['class']);
        // Where it was said: this test, not the SDK or the facade.
        $this->assertStringEndsWith('tests/FromCodeTest.php', $event['exceptions'][0]['frames'][0]['file']);
        $this->assertSame('partners', $event['context']['tags']['feed']);
        $note = collect($event['context']['breadcrumbs'])->firstWhere('category', 'note');
        $this->assertSame(['Chose the yearly plan', ['step' => 3]], [$note['message'], $note['data']]);
        $this->assertNotNull(Errors::lastReference());
        $this->assertSame([], Fixtures::violations($event, 'error-event.schema.json'));

        Errors::message('   ');
        $this->assertCount(1, $fake->events, 'nothing said, nothing sent');
        Errors::message('Payout retried', level: 'error');
        $this->assertSame('error', $fake->last()['level']);
    }

    public function test_a_worker_s_job_starts_clean_and_a_job_run_in_place_keeps_the_request_s_steps(): void
    {
        $fake = Errors::fake();
        Errors::tag('region', 'eu');
        Errors::breadcrumb('Before the job');

        // The sync queue runs a job inside what queued it: one more step of the same run.
        dispatch(new QuietJob);
        report(new RuntimeException('After a job in place'));

        $event = $fake->last();
        $this->assertSame('eu', $event['context']['tags']['region']);
        $this->assertSame(['Before the job', 'Ran '.QuietJob::class.' in place'], collect($event['context']['breadcrumbs'])->whereIn('category', ['note', 'queue'])->pluck('message')->all());
        $this->assertSame('cli', $event['context']['tags']['handled_by'], 'the run\'s own, not a queue\'s');

        // A worker lives long: its next job knows nothing of the run before.
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn('App\\Jobs\\SendLetters');
        $job->shouldReceive('getQueue')->andReturn('letters');
        $job->shouldReceive('attempts')->andReturn(1);
        $job->shouldReceive('maxTries')->andReturn(3);
        $job->shouldReceive('uuid')->andReturn('5b6c1f0e-7f2a-4b8e-9c3d-2e1f0a9b8c7d');
        $job->shouldReceive('payload')->andReturn([]);   // Laravel's own listener reads it for its Context.
        event(new JobProcessing('database', $job));
        report(new RuntimeException('In a worker'));

        $event = $fake->last();
        $this->assertArrayNotHasKey('region', $event['context']['tags']);
        $this->assertSame('queue', $event['context']['tags']['handled_by']);
        $this->assertSame(['Started App\\Jobs\\SendLetters'], collect($event['context']['breadcrumbs'])->pluck('message')->all());
    }

    public function test_what_the_app_sent_out_stands_among_the_steps(): void
    {
        $fake = Errors::fake();
        Http::fake([
            'api.example.test/*' => Http::response(['message' => 'slow down'], 429),
            'rec.example.test/*' => Http::response([], 202),
        ]);

        Http::post('https://api.example.test/emails/9f8e7d6c5b4a39281706f5e4d3c2b1a0?to=jane.doe@example.com&campaign=7', ['to' => 'jane.doe@example.com']);
        Http::post('https://rec.example.test/v1/checkins', []);   // the SDK's own calls are no step of the app's
        // A job handed to a real queue (the sync one runs it in place and raises no such event).
        $queued = new ReflectionClass(JobQueued::class);
        event($queued->newInstanceArgs(array_map(fn (ReflectionParameter $parameter): mixed => match ($parameter->getName()) {
            'connectionName' => 'database', 'queue' => 'letters', 'id' => '1', 'job' => new QuietJob, 'payload' => '{}', default => null,
        }, $queued->getConstructor()->getParameters())));
        report(new RuntimeException('Hand-over failed'));

        $crumbs = collect($fake->last()['context']['breadcrumbs']);
        $call = $crumbs->firstWhere('category', 'call');
        $this->assertSame('POST api.example.test/emails/[token]?to=&campaign=', $call['message']);
        $this->assertSame(429, $call['data']['status']);
        $this->assertCount(1, $crumbs->where('category', 'call'));
        $this->assertTrue($crumbs->contains(fn (array $crumb): bool => $crumb['category'] === 'queue' && $crumb['message'] === 'Queued '.QuietJob::class));
        $this->assertStringNotContainsString('jane.doe', json_encode($fake->last()));
    }

    public function test_the_sdk_s_own_tags_are_the_listed_ones(): void
    {
        // What takes the person out of a report (Sending\NoPerson) leaves these alone and rewrites every other tag.
        $own = (new ReflectionClass(ErrorReporter::class))->getMethod('ownTags')->invoke(app(ErrorReporter::class), 'production', 'r1', 'leases.show', ['queue' => 'default'], false, ['route' => 'leases.show', 'action' => 'LeaseController@show'], ['component' => 'leases.table']);

        $this->assertSame(ErrorReporter::OWN_TAGS, array_keys($own));
    }
}

final class FailingJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): void
    {
        throw new RuntimeException('The job failed');
    }
}

final class QuietJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): void {}
}
