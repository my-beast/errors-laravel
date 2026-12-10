<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use MyBeast\Errors\Laravel\Tests\Jobs\ExitsMidway;
use MyBeast\Errors\Laravel\Tests\Jobs\KillsItself;
use MyBeast\Errors\Laravel\Tests\Jobs\RunsOutOfMemory;
use MyBeast\Errors\Laravel\Tests\Jobs\SleepsPastItsTimeout;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * Real workers (`queue:work` on a database queue, tests/processes/worker.php), each a process of its own, whose jobs
 * end the process they run in. The next worker to start reports each death once, from the mark the job left.
 */
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class DiedJobsProcessTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/mybeast-errors-died-'.bin2hex(random_bytes(4));
        mkdir($this->directory.'/spool', 0750, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->directory);
    }

    public function test_a_job_killed_with_its_process_is_reported_once_by_the_next_worker(): void
    {
        $killed = $this->work(KillsItself::class, retryAfter: 60);
        $this->assertTrue($killed->hasBeenSignaled(), 'the job was to kill its own process');
        $this->assertSame([], $this->spooled(), 'a killed process says nothing');
        $this->assertCount(1, glob($this->directory.'/spool/running/*.json') ?: [], 'its mark stays');

        $this->work();

        $events = $this->spooled();
        $this->assertCount(1, $events);
        $this->assertSame('JobDied', $events[0]['exception_class']);
        $this->assertSame('fatal', $events[0]['level']);
        $this->assertSame('Died while running '.KillsItself::class.' (try 1): the process was killed and raised no error', $events[0]['message']);
        $this->assertSame(['died', KillsItself::class], $events[0]['fingerprint']);
        $this->assertSame('job '.KillsItself::class, $events[0]['transaction']);
        $this->assertSame(['name' => KillsItself::class, 'queue' => 'default', 'connection' => 'database', 'attempt' => 1, 'max_tries' => 1], $events[0]['context']['job']);
        $this->assertSame('killed', $events[0]['context']['died']['how']);
        $this->assertSame('worker', $events[0]['context']['died']['found_by']);
        $this->assertSame(60, $events[0]['context']['died']['retry_after']);
        $this->assertSame('r-7', $events[0]['release']);
        $this->assertSame([], Fixtures::violations($events[0], 'error-event.schema.json'));
        $this->assertSame([], glob($this->directory.'/spool/running/*.{json,lock,claimed}', GLOB_BRACE) ?: [], 'nothing of the dead process is left');

        $this->work();
        $this->assertCount(1, $this->spooled(), 'reported once: the next worker finds nothing');
    }

    public function test_its_next_try_past_the_tries_says_its_earlier_try_died(): void
    {
        $this->work(KillsItself::class, retryAfter: 1);
        $this->work(retryAfter: 1); // Reports the death; the job is not back on the queue yet.
        usleep(2_100_000);

        $this->work(retryAfter: 1);

        $events = $this->spooled();
        $this->assertSame(['JobDied', 'Illuminate\Queue\MaxAttemptsExceededException'], array_column($events, 'exception_class'));
        $this->assertSame(1, $events[1]['context']['job']['died_before']);
        $this->assertSame(2, $events[1]['context']['job']['attempt']);
    }

    public function test_a_job_past_its_timeout_is_reported_as_timed_out(): void
    {
        $timedOut = $this->work(SleepsPastItsTimeout::class, options: ['--timeout=1']);
        $this->assertTrue($timedOut->hasBeenSignaled(), 'the worker kills its own process past the timeout');

        $this->work();

        $events = $this->spooled();
        $this->assertCount(1, $events, 'Laravel fails the job on its last try and reports nothing: this is the only word of it');
        $this->assertMatchesRegularExpression('/^Died while running '.preg_quote(SleepsPastItsTimeout::class, '/').' \\(try 1\\): it ran past its timeout of 1 s and the worker killed its process\\. It held \\d+ MB when it timed out$/', $events[0]['message']);
        $this->assertSame('timed_out', $events[0]['context']['died']['how']);
        $this->assertSame(1, $events[0]['context']['died']['timeout']);
        // Its process still ran when it timed out: its last steps were kept then, the second it was in included.
        $this->assertContains('Building the yearly report', array_column($events[0]['context']['breadcrumbs'] ?? [], 'message'));
    }

    public function test_a_job_that_exits_in_the_middle_is_reported(): void
    {
        $exited = $this->work(ExitsMidway::class);
        $this->assertSame(3, $exited->getExitCode());

        $this->work();

        $events = $this->spooled();
        $this->assertCount(1, $events);
        $this->assertSame('Died while running '.ExitsMidway::class.' (try 1): the process exited in the middle of it and raised no error', $events[0]['message']);
        $this->assertSame('exited', $events[0]['context']['died']['how']);
        // Its process still ran as it shut down: its last steps were kept then.
        $this->assertContains('Leaving in the middle of the import', array_column($events[0]['context']['breadcrumbs'] ?? [], 'message'));
    }

    public function test_a_job_out_of_php_s_memory_limit_is_its_fatal_error_alone(): void
    {
        $this->work(RunsOutOfMemory::class, php: ['-d', 'memory_limit=64M']);
        $this->work();

        $events = $this->spooled();
        $this->assertCount(1, $events, 'PHP\'s own limit is an error Laravel reports: not a silent death, not a second report');
        $this->assertStringStartsWith('Allowed memory size of 67108864 bytes exhausted', $events[0]['message']);
        $this->assertSame([], glob($this->directory.'/spool/running/*.json') ?: []);
    }

    /**
     * @param  list<string>  $options  queue:work's
     * @param  list<string>  $php
     */
    private function work(string $job = '-', int $retryAfter = 60, array $options = [], array $php = []): Process
    {
        $process = new Process([PHP_BINARY, ...$php, '-d', 'display_errors=0', '-d', 'log_errors=0', __DIR__.'/processes/worker.php', $this->directory, $job, (string) $retryAfter, ...$options]);
        $process->setTimeout(60);

        try {
            $process->run();
        } catch (ProcessSignaledException) {
            // Killed, as the job meant: the test asks the process how.
        }

        return $process;
    }

    /** @return list<array<string, mixed>> oldest first */
    private function spooled(): array
    {
        $files = glob($this->directory.'/spool/*.json') ?: [];
        sort($files);

        return array_map(fn (string $file): array => json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR), $files);
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            foreach (scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    $this->remove($path.'/'.$name);
                }
            }

            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }
}
