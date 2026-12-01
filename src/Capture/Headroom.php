<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Capture;

use Throwable;

/**
 * Room to report a request that ran out of memory. PHP ends it with a fatal error, and Laravel reports that from
 * PHP's shutdown with the 32 KB it kept back - too little to build a report in, and often too little for Laravel's
 * own handler: such a crash left no report and no log line. So the memory limit is raised a little, once, before
 * anything is reported. The process is ending and hands it all back.
 *
 * It has to happen before Laravel's shutdown step, and shutdown steps run in the order they were registered -
 * Laravel registers its own while it boots, before any package. So this one is registered by Composer's autoloader
 * (src/boot.php, an `autoload.files` entry), which the app loads first of all. It does nothing until the SDK is on
 * (`arm`), and nothing at all for any other kind of ending.
 */
final class Headroom
{
    private const OUT_OF_MEMORY = '/^Allowed memory size of (\d+) bytes exhausted/';

    private static bool $watching = false;

    private static bool $raised = false;

    /** How much the limit is raised by, in bytes; 0 while the SDK is off. */
    private static int $room = 0;

    /** Kept back for the look at the error itself, which runs before Laravel frees its own. */
    private static ?string $reserve = null;

    /** Called as Composer's autoloader loads: registers the first shutdown step of the process, once. */
    public static function watch(): void
    {
        if (self::$watching) {
            return;
        }

        self::$watching = true;

        register_shutdown_function(static function (): void {
            self::$reserve = null;

            if (self::$room < 1) {
                return;
            }

            $error = error_get_last();

            if (is_array($error) && $error['type'] === E_ERROR) {
                self::raise((string) $error['message'], self::$room);
            }
        });
    }

    /** The SDK is on: how much room a crash gets (0: none), and a little memory kept back to look at it with. */
    public static function arm(int $bytes): void
    {
        self::$room = max(0, $bytes);
        self::$reserve = self::$room > 0 ? str_repeat('x', 65536) : null;
    }

    /**
     * Again as the error is reported, for an app whose autoloader never ran src/boot.php (a classmap built by hand):
     * a second chance, with whatever Laravel freed.
     *
     * @return bool whether the limit was raised now
     */
    public static function for(Throwable $e): bool
    {
        return self::$room > 0 && self::raise($e->getMessage(), self::$room);
    }

    /** Tests: a process that reports more than one such error. */
    public static function forget(): void
    {
        self::$raised = false;
    }

    private static function raise(string $message, int $bytes): bool
    {
        if (self::$raised || preg_match(self::OUT_OF_MEMORY, $message, $found) !== 1) {
            return false;
        }

        self::$raised = true;

        return @ini_set('memory_limit', (string) ((int) $found[1] + $bytes)) !== false;
    }
}
