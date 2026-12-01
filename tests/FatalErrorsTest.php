<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use MyBeast\Errors\Laravel\Capture\Headroom;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Symfony\Component\Process\Process;

/**
 * A request that dies of a fatal error: out of memory, out of time. Laravel reports it from PHP's shutdown and the
 * process ends without its terminating step, so the SDK has to find room to report it in and send it as the
 * process's last act. Each case runs as a process of its own (tests/processes/dies.php).
 */
final class FatalErrorsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/mybeast-errors-fatal-'.bin2hex(random_bytes(4));
        mkdir($this->directory.'/spool', 0750, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter([...(glob($this->directory.'/spool/*') ?: []), ...(glob($this->directory.'/spool/.[a-z]*') ?: []), ...(glob($this->directory.'/*.log') ?: [])], 'is_file'));
        @rmdir($this->directory.'/spool');
        @rmdir($this->directory);
        Headroom::forget();
        Headroom::arm(0);
    }

    public function test_a_request_out_of_memory_is_reported_logged_and_sent(): void
    {
        $this->die('memory');

        $events = $this->spooled();
        $this->assertCount(1, $events, 'with 32 KB to report in, nothing was captured at all');
        $this->assertSame('fatal', $events[0]['level']);
        $this->assertStringStartsWith('Allowed memory size of 67108864 bytes exhausted', $events[0]['message']);
        $this->assertSame([], Fixtures::violations($events[0], 'error-event.schema.json'));

        // Laravel's own line: without the room it was not written either.
        $this->assertStringContainsString('production.ERROR: Allowed memory size of 67108864 bytes exhausted', $this->logged());
        // No terminating step after a fatal error: the dying process tried to send (nothing listens in this test).
        $this->assertStringContainsString('My Beast errors: errors wait in the spool', $this->logged());
    }

    public function test_a_request_out_of_time_is_reported_and_sent(): void
    {
        $this->die('time');

        $events = $this->spooled();
        $this->assertCount(1, $events);
        $this->assertSame('fatal', $events[0]['level']);
        $this->assertSame('Maximum execution time of 1 second exceeded', $events[0]['message']);
        $this->assertStringContainsString('My Beast errors: errors wait in the spool', $this->logged());
    }

    public function test_the_limit_is_raised_once_and_only_for_that_error(): void
    {
        $before = (string) ini_get('memory_limit');
        $outOfMemory = new FatalError('Allowed memory size of 4294967296 bytes exhausted (tried to allocate 20480 bytes)', 0, ['type' => E_ERROR, 'message' => '', 'file' => __FILE__, 'line' => 1]);

        try {
            $this->assertFalse(Headroom::for($outOfMemory), 'the SDK is off: nothing is raised');

            Headroom::arm(16 * 1048576);
            $this->assertFalse(Headroom::for(new FatalError('Maximum execution time of 30 seconds exceeded', 0, ['type' => E_ERROR, 'message' => '', 'file' => __FILE__, 'line' => 1])));
            $this->assertSame($before, (string) ini_get('memory_limit'));

            $this->assertTrue(Headroom::for($outOfMemory));
            $this->assertSame((string) (4294967296 + 16 * 1048576), (string) ini_get('memory_limit'));
            $this->assertFalse(Headroom::for($outOfMemory), 'once: a second such error in the same process gets no more');
        } finally {
            ini_set('memory_limit', $before);
        }
    }

    private function die(string $how): void
    {
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=0', '-d', 'log_errors=0', __DIR__.'/processes/dies.php', $this->directory.'/spool', $this->directory.'/app.log', $how]);
        $process->setTimeout(60);
        $process->run();

        $this->assertNotSame(0, $process->getExitCode(), 'the process was to die of a fatal error');
    }

    /** @return list<array<string, mixed>> */
    private function spooled(): array
    {
        return array_map(fn (string $file): array => json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR), glob($this->directory.'/spool/*.json') ?: []);
    }

    private function logged(): string
    {
        return is_file($this->directory.'/app.log') ? (string) file_get_contents($this->directory.'/app.log') : '';
    }
}
