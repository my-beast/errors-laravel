<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Support\Facades\Route;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use MyBeast\Errors\Laravel\Facades\Errors;
use Orchestra\Testbench\TestCase;
use RuntimeException;

/**
 * Every Livewire page - a whole Filament back office - posts to one route. An error and a measured request there
 * are named by the component and the method the request is for, read from its body by name: never its state.
 */
final class LivewireTest extends TestCase
{
    private string $spool;

    private string $samples;

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spool = sys_get_temp_dir().'/mybeast-errors-spool-'.bin2hex(random_bytes(4));
        $this->samples = $this->spool.'-performance';
        $app['config']->set('mybeast-errors.url', 'https://rec.example.test');
        $app['config']->set('mybeast-errors.secret', 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc');
        $app['config']->set('mybeast-errors.spool_path', $this->spool);
        $app['config']->set('mybeast-errors.catch_up_seconds', 0);
        $app['config']->set('mybeast-errors.performance', ['enabled' => true, 'sample_rate' => 1.0, 'slow_ms' => 60_000, 'n_plus_one' => 5, 'spool_path' => $this->samples]);
    }

    protected function defineRoutes($router): void
    {
        // Livewire 3 names its one route livewire.update; Livewire 4 default-livewire.update, at an address of its own.
        $router->post('livewire/update', fn () => throw new RuntimeException('Cannot delete the last audience'))->name('livewire.update');
        $router->post('livewire-15e30521/update', fn () => 'ok')->name('default-livewire.update');
        $router->post('other', fn () => throw new RuntimeException('Elsewhere'))->name('other');
    }

    protected function tearDown(): void
    {
        foreach ([$this->spool, $this->samples] as $directory) {
            array_map('unlink', array_filter([...(glob($directory.'/*') ?: []), ...(glob($directory.'/.[a-z]*') ?: [])], 'is_file'));
            @rmdir($directory);
        }

        parent::tearDown();
    }

    public function test_an_error_names_the_component_and_the_method_never_what_the_page_held(): void
    {
        $fake = Errors::fake();

        $this->postJson('/livewire/update', ['_token' => 't', 'components' => [$this->posted('app.filament.resources.audiences.pages.list-audiences', calls: [['path' => '', 'method' => 'mountTableAction', 'params' => ['delete', '42']]])]])->assertStatus(500);

        $event = $fake->last();
        $this->assertSame('livewire app.filament.resources.audiences.pages.list-audiences::mountTableAction', $event['transaction']);
        $this->assertSame(['component' => 'app.filament.resources.audiences.pages.list-audiences', 'method' => 'mountTableAction', 'more' => 0], $event['context']['livewire']);
        $this->assertSame('app.filament.resources.audiences.pages.list-audiences', $event['context']['tags']['livewire']);
        $this->assertTrue(collect($event['context']['breadcrumbs'])->contains(fn (array $crumb): bool => $crumb['category'] === 'livewire' && $crumb['message'] === 'app.filament.resources.audiences.pages.list-audiences::mountTableAction'));
        $this->assertSame([], Fixtures::violations($event, 'error-event.schema.json'));
        // Its state and what it was called with travel in the same body, and stay there.
        $this->assertStringNotContainsString('jane.doe', json_encode($event));
        $this->assertStringNotContainsString('Private note', json_encode($event));
    }

    public function test_a_field_that_changed_is_named_not_what_was_typed(): void
    {
        $fake = Errors::fake();

        $this->postJson('/livewire/update', ['components' => [
            $this->posted('admin.waitlist-table', updates: ['tableSearch' => 'jane.doe@example.com']),
            $this->posted('admin.sidebar'),
        ]])->assertStatus(500);

        $this->assertSame('livewire admin.waitlist-table::set tableSearch', $fake->last()['transaction']);
        $this->assertSame(1, $fake->last()['context']['livewire']['more']);
        $this->assertStringNotContainsString('jane.doe', json_encode($fake->last()));
    }

    public function test_a_measured_livewire_request_is_named_by_its_component(): void
    {
        $this->postJson('/livewire-15e30521/update', ['components' => [$this->posted('admin.waitlist-table', calls: [['method' => '$refresh', 'params' => []]])]])->assertOk();

        $files = glob($this->samples.'/*.json') ?: [];
        $this->assertCount(1, $files);
        $this->assertSame('LIVEWIRE admin.waitlist-table $refresh', json_decode((string) file_get_contents($files[0]), true)['name']);
    }

    public function test_a_body_it_cannot_read_falls_back_to_the_route(): void
    {
        $fake = Errors::fake();

        // No components, a snapshot with no name, a name that is no name: the route's own name, as before.
        foreach ([[], ['components' => 'x'], ['components' => [['snapshot' => '{"data":{}}']]], ['components' => [['snapshot' => json_encode(['memo' => ['name' => 'not a name <script>']])]]]] as $body) {
            $this->postJson('/livewire/update', $body)->assertStatus(500);
            $this->assertSame('livewire.update', $fake->last()['transaction']);
            $this->assertArrayNotHasKey('livewire', $fake->last()['context']);
        }

        // And a route that is not Livewire's is never read as one, whatever it is sent.
        $this->postJson('/other', ['components' => [$this->posted('admin.waitlist-table')]])->assertStatus(500);
        $this->assertSame('other', $fake->last()['transaction']);
        $this->assertSame(0, (new Spool($this->spool))->count());
    }

    /**
     * A component as Livewire posts it: its snapshot a JSON string - the page's state first, then `memo`.
     *
     * @param  array<string, mixed>  $updates
     * @param  list<array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    private function posted(string $name, array $updates = [], array $calls = []): array
    {
        return [
            'snapshot' => json_encode([
                'data' => ['search' => 'jane.doe@example.com', 'note' => 'Private note', 'rows' => array_fill(0, 50, ['name' => 'Jane Doe'])],
                'memo' => ['id' => 'x1y2', 'name' => $name, 'path' => 'admin/waitlist', 'method' => 'GET', 'children' => [], 'errors' => [], 'locale' => 'en'],
                'checksum' => 'abc',
            ]),
            'updates' => $updates,
            'calls' => $calls,
        ];
    }
}
