<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use MyBeast\Errors\Laravel\Capture\StackTraceBuilder;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use Orchestra\Testbench\TestCase;
use RuntimeException;

/**
 * PHP 8.4 names a closure at a file's top - a route file's - with the file's absolute path. A frame says it from the
 * app's root, as it says its file, so the same closure reads the same in every release folder a deploy tool makes and
 * on every server, whatever folder it keeps the app in.
 */
final class ClosurePathsTest extends TestCase
{
    /** @var list<string> */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_VERSION_ID < 80400) {
            $this->markTestSkipped('Before PHP 8.4 a closure is named {closure}, with no path in it.');
        }
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->made) as $path) {
            is_dir($path) ? rmdir($path) : unlink($path);
        }

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    public function test_a_route_file_s_closure_is_named_from_the_app_s_root(): void
    {
        $code = "<?php\n\nreturn function () {\n    throw new \\RuntimeException('The lease is gone');\n};\n";
        $deploys = $this->root();
        [$old, $new] = [$this->app($deploys.'/releases/41', ['routes/web.php' => $code]), $this->app($deploys.'/releases/42', ['routes/web.php' => $code])];

        $frame = fn (string $root): array => $this->thrown($root, 'routes/web.php')[0]['frames'][0];

        $this->assertSame('routes/web.php', $frame($old)['file']);
        $this->assertStringEndsWith('{closure:routes/web.php:3}', $frame($old)['function']);
        $this->assertSame($frame($old)['function'], $frame($new)['function']);
        $this->assertStringNotContainsString($deploys, json_encode([$frame($old), $frame($new)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function test_a_closure_in_a_closure_and_one_in_a_method_read_the_same_wherever_the_app_lives(): void
    {
        $code = "<?php\n\nreturn function () {\n    return (function () {\n        throw new \\RuntimeException('Inside');\n    })();\n};\n";
        $method = "<?php\n\nnamespace ClosurePaths;\n\nfinal class Leases\n{\n    public function find(): \\Closure\n    {\n        return function () {\n            throw new \\RuntimeException('In a method');\n        };\n    }\n}\n\nreturn (new Leases())->find();\n";
        $root = $this->app($this->root().'/shop', ['routes/web.php' => $code, 'app/Leases.php' => $method]);

        $nested = $this->thrown($root, 'routes/web.php')[0]['frames'];
        $this->assertStringEndsWith('{closure:{closure:routes/web.php:3}:4}', $nested[0]['function']);
        $this->assertStringEndsWith('{closure:routes/web.php:3}', $nested[1]['function']);

        // A closure inside a method is named by the method: PHP puts no path in it, and nothing is taken out.
        $this->assertSame('Leases->{closure:ClosurePaths\\Leases::find():9}', $this->thrown($root, 'app/Leases.php')[0]['frames'][0]['function']);
    }

    public function test_a_closure_outside_the_app_keeps_its_path_as_a_file_outside_it_does(): void
    {
        $code = "<?php\n\nreturn function () {\n    throw new \\RuntimeException('Elsewhere');\n};\n";
        $root = $this->root();
        $app = $this->app($root.'/shop', ['routes/web.php' => '<?php']);
        $elsewhere = $this->app($root.'/shared', ['hooks.php' => $code]);

        $frames = (new StackTraceBuilder($app))->exceptions($this->throw($elsewhere.'/hooks.php'))[0]['frames'];

        $this->assertSame($elsewhere.'/hooks.php', $frames[0]['file']);
        $this->assertStringEndsWith('{closure:'.$elsewhere.'/hooks.php:3}', $frames[0]['function']);
    }

    public function test_a_message_s_frames_name_their_closure_from_the_app_s_root_too(): void
    {
        $root = $this->app($this->root().'/shop', ['routes/web.php' => '<?php']);
        $file = $root.'/routes/web.php';

        $frames = (new StackTraceBuilder($root))->backtrace([
            ['file' => $file, 'line' => 5, 'function' => 'message', 'class' => 'MyBeast\\Errors\\Laravel\\Errors', 'type' => '->'],
            ['file' => $root.'/vendor/laravel/framework/src/Illuminate/Routing/Route.php', 'line' => 212, 'function' => '{closure:'.$file.':4}', 'class' => 'Illuminate\\Routing\\RouteFileRegistrar', 'type' => '->'],
        ]);

        $this->assertSame('RouteFileRegistrar->{closure:routes/web.php:4}', $frames[0]['function']);
    }

    /** A folder of its own in the temporary one, by its real path: macOS's /var is a link, and PHP names files as it ran them. */
    private function root(): string
    {
        $root = realpath(sys_get_temp_dir()).'/closure-paths-'.bin2hex(random_bytes(4));
        $this->made($root);

        return $root;
    }

    /** @param  array<string, string>  $files  path from the app's root => code */
    private function app(string $root, array $files): string
    {
        $this->made($root);

        foreach ($files as $path => $code) {
            $this->made(dirname($root.'/'.$path));
            file_put_contents($root.'/'.$path, $code);
            $this->made[] = $root.'/'.$path;
        }

        return $root;
    }

    private function made(string $dir): void
    {
        $missing = [];

        for ($at = $dir; ! is_dir($at); $at = dirname($at)) {
            $missing[] = $at;
        }

        foreach (array_reverse($missing) as $path) {
            mkdir($path);
            $this->made[] = $path;
        }
    }

    /** @return list<array{class: string, message: string, frames: list<array<string, mixed>>}> */
    private function thrown(string $root, string $file): array
    {
        return (new StackTraceBuilder($root))->exceptions($this->throw($root.'/'.$file));
    }

    private function throw(string $file): RuntimeException
    {
        // Required from a static closure: the file's closures are bound to nothing, as a route file's are to its registrar.
        $closure = (static fn (string $path): mixed => require $path)($file);

        try {
            $closure();
        } catch (RuntimeException $e) {
            return $e;
        }

        $this->fail('It throws.');
    }
}
