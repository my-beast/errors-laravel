<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use Orchestra\Testbench\TestCase;

/**
 * The release step with the packages the release runs (schemas/v1/release.schema.json): read from the app's lock
 * files, said in one line, and never a reason for a deploy to stop - a list the service does not take goes again
 * without it.
 */
final class ReleasePackagesCommandTest extends TestCase
{
    private const LIVE = 'rec.example.test/api/v1/releases';

    private string $folder = '';

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('mybeast-errors.url', 'https://rec.example.test');
        $app['config']->set('mybeast-errors.secret', 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc');
        $app['config']->set('mybeast-errors.sourcemaps_path', null);
    }

    protected function tearDown(): void
    {
        if ($this->folder !== '') {
            foreach (glob($this->folder.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->folder);
        }

        parent::tearDown();
    }

    public function test_it_sends_what_the_release_runs_and_says_what_changed(): void
    {
        $this->appWith(['composer/composer.lock', 'composer/composer.json', 'npm/package-lock.json']);
        Http::fake([self::LIVE => Http::response(['version' => 'r-7', 'environment' => 'production', 'notified' => 0, 'packages' => [
            'count' => 11, 'first' => true, 'before' => 'r-6', 'compared' => true, 'cut' => false, 'changed' => 3,
            'added' => 1, 'removed' => 0, 'up' => 2, 'down' => 0, 'major' => 1, 'minor' => 1, 'patch' => 0, 'other' => 0,
        ]])]);

        $this->artisan('mybeast:errors-release', ['--release' => 'r-7', '--environment' => 'production'])
            ->expectsOutputToContain('15 package(s) from composer.lock and package-lock.json.')
            ->expectsOutputToContain('Packages: 3 changed since r-6 (2 up, 1 added; 1 a major step).')
            ->assertSuccessful();

        Http::assertSent(function (Request $r): bool {
            $packages = $r['packages'] ?? null;

            return $r->url() === 'https://'.self::LIVE && is_array($packages)
                && count($packages['composer'] ?? []) === 4 && count($packages['npm'] ?? []) === 11 && ($packages['dev'] ?? null) === ['npm']
                && ($packages['composer'][1] ?? null) === ['name' => 'guzzlehttp/guzzle', 'version' => '7.9.2', 'direct' => true]
                && ! str_contains((string) json_encode($r->data()), 'acme.test');
        });
    }

    public function test_named_lock_files_development_packages_and_none(): void
    {
        $this->appWith([]);
        Http::fake([self::LIVE => Http::response(['version' => 'r-7', 'environment' => 'production', 'notified' => 0, 'packages' => ['first' => true, 'before' => null, 'compared' => false]])]);
        $front = dirname(__DIR__).'/tests/locks/pnpm9/pnpm-lock.yaml';

        $this->artisan('mybeast:errors-release', ['--release' => 'r-7', '--lock' => [$front], '--packages-dev' => true])
            ->expectsOutputToContain('11 package(s) from pnpm-lock.yaml.')
            ->expectsOutputToContain('Packages: the first list here, nothing to compare with yet.')
            ->assertSuccessful();

        Http::assertSent(fn (Request $r): bool => array_keys($r['packages'] ?? []) === ['npm', 'dev'] && $r['packages']['dev'] === ['npm']);

        $this->artisan('mybeast:errors-release', ['--release' => 'r-8', '--lock' => [$front], '--no-packages' => true])
            ->doesntExpectOutputToContain('package(s) from')
            ->assertSuccessful();

        Http::assertSent(fn (Request $r): bool => $r['version'] === 'r-8' && ! array_key_exists('packages', $r->data()));
    }

    public function test_a_lock_file_named_from_the_app_folder(): void
    {
        $this->appWith(['yarn1/yarn.lock', 'yarn1/package.json']);
        Http::fake([self::LIVE => Http::response(['version' => 'r-7', 'environment' => 'production', 'notified' => 0, 'packages' => ['first' => false]])]);

        $this->artisan('mybeast:errors-release', ['--release' => 'r-7', '--lock' => ['yarn.lock', 'missing/package-lock.json']])
            ->expectsOutputToContain($this->folder.'/missing/package-lock.json: cannot be read')
            ->expectsOutputToContain('11 package(s) from yarn.lock.')
            ->expectsOutputToContain('Packages: this release sent its list here before; that one stays.')
            ->assertSuccessful();
    }

    public function test_an_app_with_no_lock_file_is_said_live_all_the_same(): void
    {
        $this->appWith([]);
        file_put_contents($this->folder.'/package-lock.json', '<<<<<<< HEAD');
        Http::fake([self::LIVE => Http::response(['version' => 'r-7', 'environment' => 'production', 'notified' => 1])]);

        $this->artisan('mybeast:errors-release', ['--release' => 'r-7'])
            ->expectsOutputToContain($this->folder.'/package-lock.json: is not JSON')
            ->expectsOutputToContain('No lock file read: the release goes without its packages.')
            ->expectsOutputToContain('1 person(s)')
            ->assertSuccessful();

        Http::assertSent(fn (Request $r): bool => $r['version'] === 'r-7' && ! array_key_exists('packages', $r->data()));
    }

    public function test_a_list_the_service_refuses_goes_again_without_it(): void
    {
        $this->appWith(['composer/composer.lock', 'composer/composer.json']);
        Http::fakeSequence(self::LIVE)
            ->push(['message' => '`packages.composer[0]`: a name is 1-214 letters, digits and @ / . _ ~ * ! + -.', 'field' => 'packages'], 422)
            ->push(['version' => 'r-7', 'environment' => 'production', 'notified' => 0]);

        $this->artisan('mybeast:errors-release', ['--release' => 'r-7', '--environment' => 'production'])
            ->expectsOutputToContain('The service took no package list: `packages.composer[0]`: a name is 1-214 letters')
            ->expectsOutputToContain('Live in production')
            ->assertSuccessful();

        $sent = Http::recorded()->map(fn (array $pair): bool => array_key_exists('packages', $pair[0]->data()))->all();
        $this->assertSame([true, false], $sent, 'with the list, then without it');
    }

    public function test_a_body_too_large_for_what_is_in_front_of_the_service_goes_again_without_the_list(): void
    {
        $this->appWith(['composer/composer.lock']);
        Http::fakeSequence(self::LIVE)
            ->push('<html><body>413 Request Entity Too Large</body></html>', 413, ['Content-Type' => 'text/html'])
            ->push(['version' => 'r-7', 'environment' => 'production', 'notified' => 0]);

        $this->artisan('mybeast:errors-release', ['--release' => 'r-7'])
            ->expectsOutputToContain('The service took no package list: It answered 413. The release goes without it.')
            ->assertSuccessful();

        Http::assertSentCount(2);
    }

    public function test_a_refusal_of_something_else_still_fails_the_step(): void
    {
        $this->appWith(['composer/composer.lock']);
        Http::fakeSequence(self::LIVE)
            ->push(['message' => 'The environment is at most 32 letters.', 'field' => 'environment'], 422)
            ->push(['version' => 'r-7', 'environment' => 'production', 'notified' => 0]);

        $this->artisan('mybeast:errors-release', ['--release' => 'r-7'])->assertFailed();

        Http::assertSentCount(1);
    }

    /** @param  list<string>  $fixtures  files of tests/locks, put into the app's folder */
    private function appWith(array $fixtures): void
    {
        $this->folder = sys_get_temp_dir().'/errors-app-'.bin2hex(random_bytes(4));
        mkdir($this->folder);

        foreach ($fixtures as $fixture) {
            copy(__DIR__.'/locks/'.$fixture, $this->folder.'/'.basename($fixture));
        }

        $this->app->setBasePath($this->folder);
    }
}
