<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Capture;

/**
 * Which server, pod or container this process runs on, by the name its errors, check-ins and task reports carry
 * (the contract's `server`): what MYBEAST_ERRORS_SERVER says, else the host's name. So an issue's page can say "only on
 * worker-3".
 *
 * Nothing on a person's own computer unless the setting names one: the `local` or `development` environment, or
 * macOS or Windows. A laptop is named after its owner more often than not ("Annas-MacBook-Pro"), a person's name is
 * personal data, and Errors collects none - and on one machine a split by server says nothing anyway. A server's host
 * name is a name its operator chose for a machine.
 *
 * In a container the host name is the container's id, new with every deploy: the orchestrator's name for it, set in
 * MYBEAST_ERRORS_SERVER, follows a server across deploys (README, "Which server").
 */
final class Server
{
    /** The environments of a developer's own machine. */
    public const PERSONAL_ENVIRONMENTS = ['local', 'development'];

    /** PHP_OS_FAMILY of a desktop's systems: a Mac or a PC is someone's own far more often than a server. */
    public const PERSONAL_SYSTEMS = ['Darwin', 'Windows'];

    private const NAME = '/^[A-Za-z0-9._:-]{1,64}$/';

    /** This process's host name, read once. */
    private static string|false|null $host = null;

    /**
     * The name to send, or null for none.
     *
     * @param  array<string, mixed>  $config  config('mybeast-errors'): its `server`
     * @param  string  $environment  the environment the SDK reports (Contract::environment)
     */
    public static function name(array $config, string $environment): ?string
    {
        self::$host ??= gethostname();

        return self::resolve($config['server'] ?? null, $environment, PHP_OS_FAMILY, self::$host);
    }

    /**
     * @param  mixed  $setting  MYBEAST_ERRORS_SERVER as Laravel's env() reads it: a name, false for none, or unset
     *                          (null, '' - and true, which names nothing)
     */
    public static function resolve(mixed $setting, string $environment, string $system, string|false $host): ?string
    {
        if ($setting === false) {
            return null;
        }

        if (is_string($setting) && trim($setting) !== '') {
            return self::clean($setting);
        }

        if (in_array($environment, self::PERSONAL_ENVIRONMENTS, true) || in_array($system, self::PERSONAL_SYSTEMS, true)) {
            return null;
        }

        return is_string($host) ? self::clean($host) : null;
    }

    /** A name as the service takes it: other characters become a dash, at most 64; null when nothing is left. */
    public static function clean(string $name): ?string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9._:-]+/', '-', trim($name)), '-.');
        $name = rtrim(substr($name, 0, 64), '-.');

        return preg_match(self::NAME, $name) === 1 ? $name : null;
    }

    /** Tests: read the host's name again. */
    public static function forget(): void
    {
        self::$host = null;
    }
}
