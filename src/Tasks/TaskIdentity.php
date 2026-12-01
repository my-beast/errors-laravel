<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tasks;

use Closure;
use DateTimeZone;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use MyBeast\Errors\Laravel\Capture\Scrubber;
use ReflectionFunction;
use ReflectionProperty;
use Throwable;

/**
 * What a scheduled task is called and what tells it from the others (schemas/v1/task-report.schema.json): its name as
 * the schedule line gives it - "ops:heartbeat", not "'/usr/bin/php8.4' 'artisan' ops:heartbeat" -, its cron line and
 * the zone that is read in, and a key made of the three. A closure with no description is named by where it is
 * written, so two of them are two tasks.
 */
final class TaskIdentity
{
    /**
     * @return array{key: string, name: string, cron: string, timezone: ?string, background: bool, overlapping: bool}
     */
    public static function of(Event $task, string $basePath, ?string $defaultTimezone): array
    {
        $name = self::name($task, $basePath);
        $cron = trim((string) $task->getExpression());
        $timezone = self::timezone($task->timezone ?? $defaultTimezone);

        return [
            'key' => substr(hash('sha256', $name.'|'.$cron.'|'.($timezone ?? 'UTC')), 0, 16),
            'name' => $name,
            'cron' => $cron,
            'timezone' => $timezone,
            'background' => (bool) $task->runInBackground,
            'overlapping' => ! $task->withoutOverlapping,
        ];
    }

    /** The SDK's own flush is the scheduler's tool, not one of the host's tasks. */
    public static function ours(Event $task): bool
    {
        return str_contains((string) $task->command, 'mybeast:errors-flush');
    }

    private static function name(Event $task, string $basePath): string
    {
        if (is_string($task->description) && $task->description !== '') {
            $name = $task->description;
        } elseif ($task instanceof CallbackEvent) {
            $name = self::closure($task, $basePath);
        } else {
            // "'/usr/bin/php8.4' 'artisan' genres:sync --all > '/dev/null' 2>&1" → "genres:sync --all".
            $name = (string) preg_replace(['/^.*?[\'"]?artisan[\'"]?\s+/', '/\s+(>>?|2>&1|&>).*$/s'], '', (string) $task->command);
        }

        $name = trim(Scrubber::text($name, 255));

        return $name === '' ? 'A scheduled task' : $name;
    }

    /** "Closure routes/console.php:42", or what the callback names itself (an invokable's class, a function). */
    private static function closure(CallbackEvent $task, string $basePath): string
    {
        try {
            $callback = (new ReflectionProperty(CallbackEvent::class, 'callback'))->getValue($task);

            if (is_string($callback)) {
                return $callback;
            }

            if ($callback instanceof Closure) {
                $function = new ReflectionFunction($callback);
                $file = (string) $function->getFileName();
                $base = rtrim($basePath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

                return 'Closure '.(str_starts_with($file, $base) ? substr($file, strlen($base)) : basename($file)).':'.$function->getStartLine();
            }

            if (is_object($callback)) {
                return $callback::class;
            }

            if (is_array($callback) && isset($callback[0], $callback[1])) {
                return (is_object($callback[0]) ? $callback[0]::class : (string) $callback[0]).'@'.(string) $callback[1];
            }
        } catch (Throwable) {
            // Named plainly, below.
        }

        return 'Closure';
    }

    private static function timezone(mixed $timezone): ?string
    {
        $name = $timezone instanceof DateTimeZone ? $timezone->getName() : (is_string($timezone) ? $timezone : null);

        return $name === null || $name === '' || strlen($name) > 64 ? null : $name;
    }
}
