<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Database\QueryException;
use MyBeast\Errors\Laravel\Capture\KeyShapes;
use MyBeast\Errors\Laravel\Capture\Scrubber;
use MyBeast\Errors\Laravel\Capture\StackTraceBuilder;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use MyBeast\Errors\Laravel\Facades\Errors;
use Orchestra\Testbench\TestCase;
use PDOException;
use RuntimeException;

/**
 * A key in what an error carries leaves the app as its kind's marker, never as itself: the examples every scrubber of
 * the family runs (schemas/v1/fixtures/secrets.json), each key put together here from its parts.
 */
final class KeyShapesTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('mybeast-errors.environment', 'production');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    public function test_the_patterns_are_the_fixture_s_word_for_word_and_in_its_order(): void
    {
        $this->assertSame(Fixtures::secrets()['patterns'], KeyShapes::PATTERNS);
    }

    public function test_every_example_key_becomes_its_kind_s_marker_and_nothing_of_it_is_left(): void
    {
        foreach (Fixtures::secrets()['examples'] as $example) {
            $key = Fixtures::keyOf($example['key']);
            $text = str_replace('{key}', $key, $example['text']);
            $marked = str_replace('{key}', '[secret:'.$example['kind'].']', $example['text']);

            $this->assertSame($marked, KeyShapes::mark($text), $example['kind']);
            $this->assertSame($marked, Scrubber::text($text), $example['kind']);
            $this->assertStringNotContainsString(substr($key, -8), Scrubber::text($text), $example['kind']);
        }
    }

    public function test_what_is_not_a_key_is_never_called_one_and_a_commit_id_stays_token(): void
    {
        foreach (Fixtures::secrets()['not_secrets'] as $example) {
            $this->assertStringNotContainsString('[secret:', Scrubber::text(str_replace('{key}', Fixtures::keyOf($example['key']), $example['text'])), $example['what']);
        }

        $commit = Fixtures::keyOf(Fixtures::secrets()['not_secrets'][0]['key']);
        $this->assertSame('deployed [token] to production', Scrubber::text("deployed {$commit} to production"));
    }

    public function test_a_key_in_an_address_s_path_is_named_its_query_values_gone_as_ever(): void
    {
        foreach (Fixtures::secrets()['addresses'] as $example) {
            $this->assertSame($example['path'], Scrubber::url(str_replace('{key}', Fixtures::keyOf($example['key']), $example['url'])), $example['kind']);
        }
    }

    public function test_an_error_s_message_and_a_job_s_fact_carry_the_markers_and_never_the_keys(): void
    {
        $stripe = $this->example('stripe');
        $aws = $this->example('aws');
        $fake = Errors::fake();

        Errors::context('aws', ['key' => $aws, 'region' => 'eu-north-1']);
        Errors::breadcrumb("charging with {$stripe}");
        Errors::tag('deploy', $stripe);
        report(new RuntimeException("Invalid API Key provided: {$stripe}"));

        $event = $fake->last();
        $this->assertSame('Invalid API Key provided: [secret:stripe]', $event['message']);
        $this->assertSame(['key' => '[secret:aws]', 'region' => 'eu-north-1'], $event['context']['contexts']['aws']);
        $this->assertSame('charging with [secret:stripe]', collect($event['context']['breadcrumbs'])->last()['message']);
        $this->assertSame('[secret:stripe]', $event['context']['tags']['deploy']);
        $whole = json_encode($event, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(substr($stripe, -8), $whole);
        $this->assertStringNotContainsString(substr($aws, -8), $whole);
        $this->assertSame([], Fixtures::violations($event, 'error-event.schema.json'));
    }

    public function test_a_database_s_quoted_key_is_named_where_any_other_value_is_a_question_mark(): void
    {
        $stripe = $this->example('stripe');
        $fake = Errors::fake();

        report(new QueryException('mysql', 'insert into settings (value) values (?)', [$stripe], new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '{$stripe}' for key 'settings_value_unique'")));

        $this->assertStringStartsWith('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry [secret:stripe] for key ?', $fake->last()['message']);
        $this->assertSame('insert into settings (value, note, n) values ([secret:stripe], ?, ?)', Scrubber::sql("insert into settings (value, note, n) values ('{$stripe}', 'plain', 42)"));
    }

    public function test_a_key_written_in_the_code_is_named_in_the_line_that_holds_it(): void
    {
        $stripe = $this->example('stripe');
        // Its real path: the temporary folder may be a link (macOS's /var), and a frame names the file as PHP ran it.
        $root = realpath(sys_get_temp_dir()).'/key-shapes-'.bin2hex(random_bytes(4));

        mkdir($root.'/app', 0o777, true);
        file_put_contents($root.'/app/Pay.php', "<?php\n\nfunction keyShapesPay(): void\n{\n    \$key = '{$stripe}'; throw new \\RuntimeException('declined');\n}\n");

        try {
            require $root.'/app/Pay.php';
            keyShapesPay();
            $this->fail('It throws.');
        } catch (RuntimeException $e) {
            $exceptions = (new StackTraceBuilder($root))->exceptions($e);
        } finally {
            unlink($root.'/app/Pay.php');
            rmdir($root.'/app');
            rmdir($root);
        }

        $frame = $exceptions[0]['frames'][0];
        $this->assertSame('app/Pay.php', $frame['file']);
        $this->assertSame("    \$key = '[secret:stripe]'; throw new \\RuntimeException('declined');", $frame['context']['line']);
        $this->assertStringNotContainsString(substr($stripe, -8), json_encode($exceptions, JSON_THROW_ON_ERROR));
    }

    private function example(string $kind): string
    {
        foreach (Fixtures::secrets()['examples'] as $example) {
            if ($example['kind'] === $kind) {
                return Fixtures::keyOf($example['key']);
            }
        }

        throw new RuntimeException("No example of {$kind}.");
    }
}
