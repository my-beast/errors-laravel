<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use JsonSchema\Constraints\Constraint;
use JsonSchema\Validator;
use MyBeast\Errors\Laravel\Packages\Lockfiles;
use PHPUnit\Framework\TestCase;

/**
 * What a release runs, read from its lock files (tests/locks: one front end in every format npm, pnpm and Yarn write,
 * and a Composer app): names and versions, what the app asks for itself, what is only for development - and nothing
 * of where a package came from.
 */
final class PackagesTest extends TestCase
{
    /** The front end's packages: axios and react for the app; vite, which needs js-tokens too, to build it. */
    private const FRONT = [
        ['name' => 'asynckit', 'version' => '0.4.0'],
        ['name' => 'axios', 'version' => '1.7.2', 'direct' => true],
        ['name' => 'follow-redirects', 'version' => '1.15.6'],
        ['name' => 'form-data', 'version' => '4.0.0'],
        ['name' => 'js-tokens', 'version' => '4.0.0'],
        ['name' => 'loose-envify', 'version' => '1.4.0'],
        ['name' => 'react', 'version' => '18.3.1', 'direct' => true],
    ];

    private const FRONT_DEV = [
        ['name' => 'asynckit', 'version' => '0.4.0'],
        ['name' => 'axios', 'version' => '1.7.2', 'direct' => true],
        ['name' => 'esbuild', 'version' => '0.21.5', 'dev' => true],
        ['name' => 'follow-redirects', 'version' => '1.15.6'],
        ['name' => 'form-data', 'version' => '4.0.0'],
        ['name' => 'js-tokens', 'version' => '4.0.0'],
        ['name' => 'loose-envify', 'version' => '1.4.0'],
        ['name' => 'picocolors', 'version' => '1.0.1', 'dev' => true],
        ['name' => 'react', 'version' => '18.3.1', 'direct' => true],
        ['name' => 'rollup', 'version' => '4.20.0', 'dev' => true],
        ['name' => 'vite', 'version' => '5.4.0', 'direct' => true, 'dev' => true],
    ];

    private string $work = '';

    protected function tearDown(): void
    {
        if ($this->work !== '') {
            foreach (glob($this->work.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->work);
        }

        parent::tearDown();
    }

    public function test_every_front_end_lock_names_the_same_packages(): void
    {
        foreach (['npm/package-lock.json', 'npm1/package-lock.json', 'pnpm9/pnpm-lock.yaml', 'pnpm6/pnpm-lock.yaml', 'pnpm5/pnpm-lock.yaml', 'yarn1/yarn.lock', 'berry/yarn.lock'] as $lock) {
            $file = self::locks().'/'.$lock;
            $read = Lockfiles::read(dirname($file), [$file]);

            $this->assertSame([], $read['notes'], $lock);
            $this->assertSame(['npm' => self::FRONT_DEV, 'dev' => ['npm']], $read['packages'], $lock.': a front end whole - its build bundles devDependencies -, each development package marked');
            $this->assertSame(['npm' => self::FRONT], Lockfiles::read(dirname($file), [$file], dev: [])['packages'], $lock.': what runs in production alone, what the app asks for marked');
            $this->assertSame([], self::violations($read['packages']), $lock);
        }
    }

    public function test_a_composer_app_sends_its_packages_and_nothing_of_where_they_came_from(): void
    {
        $read = Lockfiles::read(self::locks().'/composer');

        $this->assertSame([self::locks().'/composer/composer.lock'], $read['read'], 'found in the app\'s folder');
        $this->assertSame(['composer' => [
            ['name' => 'acme/private-lib', 'version' => 'dev-main 0123456', 'direct' => true],
            ['name' => 'guzzlehttp/guzzle', 'version' => '7.9.2', 'direct' => true],
            ['name' => 'laravel/framework', 'version' => 'v12.1.0', 'direct' => true],
            ['name' => 'psr/log', 'version' => '3.0.2'],
        ]], $read['packages'], 'what runs in production');
        // The fixture's own token and host, not a word: what was read is named by its path, and a folder may be called anything.
        $this->assertStringNotContainsString('ci-token-1234', (string) json_encode($read), 'an address, a token in it: never sent');
        $this->assertStringNotContainsString('git.acme.test', (string) json_encode($read));

        $dev = Lockfiles::read(self::locks().'/composer', dev: ['composer', 'npm'])['packages'];
        $this->assertSame(['name' => 'phpunit/phpunit', 'version' => '11.5.0', 'direct' => true, 'dev' => true], $dev['composer'][3] ?? null);
        $this->assertSame(['composer'], $dev['dev'] ?? null, 'only the lists read');
        $this->assertSame([], self::violations($dev));
    }

    public function test_the_app_folder_gives_composer_lock_and_the_first_front_end_lock(): void
    {
        $this->work = sys_get_temp_dir().'/errors-locks-'.bin2hex(random_bytes(4));
        mkdir($this->work);
        copy(self::locks().'/composer/composer.lock', $this->work.'/composer.lock');
        copy(self::locks().'/npm/package-lock.json', $this->work.'/package-lock.json');
        copy(self::locks().'/yarn1/yarn.lock', $this->work.'/yarn.lock');

        $read = Lockfiles::read($this->work);
        $this->assertSame([$this->work.'/composer.lock', $this->work.'/package-lock.json'], $read['read']);
        $this->assertSame(['composer', 'npm', 'dev'], array_keys($read['packages'] ?? []));
        $this->assertSame(['npm'], $read['packages']['dev'] ?? null);
        $this->assertSame(15, $read['count']);

        // Nothing to read: no list, and no failure.
        $none = Lockfiles::read($this->work.'/nowhere');
        $this->assertNull($none['packages']);
        $this->assertSame([], $none['notes']);
    }

    public function test_a_lock_that_cannot_be_read_is_said_and_left_out(): void
    {
        $this->work = sys_get_temp_dir().'/errors-locks-'.bin2hex(random_bytes(4));
        mkdir($this->work);
        file_put_contents($this->work.'/package-lock.json', '<<<<<<< HEAD');
        file_put_contents($this->work.'/pnpm-lock.yaml', "settings:\n  autoInstallPeers: true\n");
        file_put_contents($this->work.'/Gemfile.lock', 'GEM');

        $read = Lockfiles::read($this->work, [$this->work.'/package-lock.json', $this->work.'/pnpm-lock.yaml', $this->work.'/Gemfile.lock', $this->work.'/composer.lock', self::locks().'/composer/composer.lock']);

        $this->assertSame([
            $this->work.'/package-lock.json: is not JSON',
            $this->work.'/pnpm-lock.yaml: has no lockfileVersion: not a pnpm-lock.yaml',
            $this->work.'/Gemfile.lock: not a lock file this reads (composer.lock, package-lock.json, pnpm-lock.yaml, yarn.lock)',
            $this->work.'/composer.lock: cannot be read',
        ], $read['notes']);
        $this->assertSame(['composer'], array_keys($read['packages'] ?? []), 'the one that could be read is sent');
    }

    public function test_the_list_is_bounded_as_the_service_takes_it_the_apps_own_first(): void
    {
        $this->work = sys_get_temp_dir().'/errors-locks-'.bin2hex(random_bytes(4));
        mkdir($this->work);
        $packages = ['' => ['name' => 'big', 'dependencies' => ['zz-asked-1' => '1', 'zz-asked-2' => '1']]];

        foreach (range(1, 5100) as $i) {
            $packages['node_modules/p'.$i] = ['version' => '1.0.'.$i];
        }

        $packages['node_modules/zz-asked-1'] = ['version' => '1.0.0'];
        $packages['node_modules/zz-asked-2'] = ['version' => '2.0.0'];
        $packages['node_modules/odd'] = ['version' => '1.0.0 beta'];
        file_put_contents($this->work.'/package-lock.json', (string) json_encode(['lockfileVersion' => 3, 'packages' => $packages]));

        $read = Lockfiles::read($this->work);
        $this->assertSame(5000, $read['count']);
        $this->assertTrue($read['cut']);
        $this->assertTrue($read['packages']['cut'] ?? null);
        $names = array_column($read['packages']['npm'] ?? [], 'name');
        $this->assertContains('zz-asked-1', $names, 'what the app asks for comes first');
        $this->assertContains('zz-asked-2', $names);
        $this->assertNotContains('odd', $names);
        $this->assertSame(['1 package(s) left out: a name or a version the service does not take'], $read['notes']);
        $this->assertLessThan(1_000_000, strlen((string) json_encode(['version' => 'r1', 'environment' => 'production', 'packages' => $read['packages']])));
        $this->assertSame([], self::violations($read['packages']));

        // Long names fill the bytes first.
        $long = ['' => ['name' => 'big']];

        foreach (range(1, 4900) as $i) {
            $long['node_modules/'.str_pad('p'.$i, 200, 'x')] = ['version' => '1.0.0'];
        }

        file_put_contents($this->work.'/package-lock.json', (string) json_encode(['lockfileVersion' => 3, 'packages' => $long]));
        $read = Lockfiles::read($this->work);
        $this->assertTrue($read['cut']);
        $this->assertLessThan(4900, $read['count']);
        $this->assertLessThanOrEqual(Lockfiles::MAX_BYTES, strlen((string) json_encode($read['packages'])));
    }

    public function test_npm_names_each_copy_by_its_folder_and_an_old_lock_keeps_no_address(): void
    {
        $this->work = sys_get_temp_dir().'/errors-locks-'.bin2hex(random_bytes(4));
        mkdir($this->work);
        file_put_contents($this->work.'/package-lock.json', (string) json_encode(['lockfileVersion' => 3, 'packages' => [
            '' => ['dependencies' => ['form-data' => '^3', 'string-width-cjs' => 'npm:string-width@^4.2.0']],
            'node_modules/form-data' => ['version' => '3.0.1'],
            'node_modules/axios/node_modules/form-data' => ['version' => '4.0.0'],
            'node_modules/string-width-cjs' => ['name' => 'string-width', 'version' => '4.2.3'],
            'node_modules/fsevents' => ['version' => '2.3.3', 'devOptional' => true, 'optional' => true],
        ]]));

        $this->assertSame([
            ['name' => 'form-data', 'version' => '3.0.1', 'direct' => true],
            ['name' => 'form-data', 'version' => '4.0.0'],
            ['name' => 'fsevents', 'version' => '2.3.3'],
            ['name' => 'string-width-cjs', 'version' => '4.2.3', 'direct' => true],
        ], Lockfiles::read($this->work)['packages']['npm'] ?? null, 'a copy nested in another package is a package of its own; an alias by its folder, as a stack names it');

        file_put_contents($this->work.'/package-lock.json', (string) json_encode(['lockfileVersion' => 1, 'dependencies' => [
            'ui' => ['version' => 'git+https://ci:secret-token@git.acme.test/acme/ui.git#0123456789abcdef0123456789abcdef01234567'],
            'local' => ['version' => 'file:../local'],
            'tarball' => ['version' => 'https://cdn.acme.test/tarball-1.0.0.tgz'],
            'cjs' => ['version' => 'npm:string-width@4.2.3', 'dependencies' => ['inner' => ['version' => '1.0.0']]],
        ]]));
        $read = Lockfiles::read($this->work);
        $this->assertSame([
            ['name' => 'cjs', 'version' => '4.2.3'],
            ['name' => 'inner', 'version' => '1.0.0'],
            ['name' => 'ui', 'version' => 'git 0123456'],
        ], $read['packages']['npm'] ?? null);
        $this->assertStringNotContainsString('secret-token', (string) json_encode($read));
    }

    private static function locks(): string
    {
        return __DIR__.'/locks';
    }

    /**
     * A release's body with these packages against schemas/v1/release.schema.json, read from its file: its `$id` is
     * no address the validator can open, and its lists are one definition.
     *
     * @param  array<string, mixed>|null  $packages
     * @return list<string>
     */
    private static function violations(?array $packages): array
    {
        $validator = new Validator;
        $body = json_decode((string) json_encode(['version' => 'r1', 'environment' => 'production', 'packages' => $packages]));
        $validator->validate($body, (object) ['$ref' => 'file://'.Fixtures::schemaDir().'/release.schema.json'], Constraint::CHECK_MODE_NORMAL);

        return array_map(fn (array $error): string => "{$error['property']}: {$error['message']}", $validator->getErrors());
    }
}
