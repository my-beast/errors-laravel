<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Console;

use Illuminate\Console\Command;
use MyBeast\Errors\Laravel\Capture\Release;
use MyBeast\Errors\Laravel\Errors;
use MyBeast\Errors\Laravel\Packages\Lockfiles;
use MyBeast\Errors\Laravel\Sending\Sends;
use MyBeast\Errors\Laravel\Transport\PackagesRefused;
use MyBeast\Errors\Laravel\Transport\ServiceClient;
use MyBeast\Errors\Laravel\Transport\TransportFailed;
use Symfony\Component\Finder\Finder;

/**
 * A deploy's step: the build's source maps (and fonts) go up first, then "this release is live here" - which sends
 * the "it's fixed" notices waiting for a newer release - with the packages the release runs, as its lock files name
 * them (names and versions: Packages\Lockfiles), so an issue it brought names the ones that changed. Run it once the
 * new release serves requests.
 */
final class ReleaseCommand extends Command
{
    protected $signature = 'mybeast:errors-release
        {--release= : The release (default: config mybeast-errors.release, else the git commit)}
        {--environment= : Default: config mybeast-errors.environment}
        {--sourcemaps= : Folder of *.js.map files (default: config mybeast-errors.sourcemaps_path)}
        {--files-only : Upload the files, do not say the release is live}
        {--lock=* : A lock file to read (default: composer.lock and the front end\'s package-lock.json, pnpm-lock.yaml or yarn.lock)}
        {--packages-dev : Send Composer\'s development packages too (the front end\'s lock goes whole)}
        {--no-packages : Say the release is live without the packages it runs}';

    protected $description = 'Upload the build\'s source maps to My Beast Errors and mark the release as live';

    public function handle(Errors $errors): int
    {
        $config = (array) config('mybeast-errors');

        if (! $errors->sending()) {
            $this->error($errors->sends() === Sends::NOTHING
                ? 'My Beast errors sends nothing from here (MYBEAST_ERRORS_SENDS=nothing): no release is uploaded.'
                : 'My Beast errors is off: set MYBEAST_ERRORS_URL and MYBEAST_ERRORS_SECRET.');

            return self::FAILURE;
        }

        $release = (string) ($this->option('release') ?: Release::current($config['release'] ?? null, base_path()));
        $environment = (string) ($this->option('environment') ?: $errors->environment());

        if ($release === '') {
            $this->error('No release: pass --release or set MYBEAST_ERRORS_RELEASE.');

            return self::FAILURE;
        }

        $client = new ServiceClient(rtrim((string) $config['url'], '/'), (string) $config['secret']);

        try {
            $maps = $this->upload($client, $release, 'sourcemap', $this->files((string) ($this->option('sourcemaps') ?: $config['sourcemaps_path']), ['*.js.map']));
            $fonts = $this->upload($client, $release, 'font', $this->globbed((array) ($config['fonts'] ?? [])));
            $this->info("Release {$release}: {$maps} source map(s) and {$fonts} font(s) uploaded.");

            if (! $this->option('files-only')) {
                $live = $this->live($client, $release, $environment, $this->option('no-packages') ? null : $this->packages());
                $this->info("Live in {$environment}; ".(int) ($live['notified'] ?? 0).' person(s) to be told an issue is fixed.');
                $this->compared(is_array($live['packages'] ?? null) ? $live['packages'] : null);
            }
        } catch (TransportFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * What the release runs, from its lock files; null when none could be read (said, never a failure).
     *
     * @return array<string, mixed>|null
     */
    private function packages(): ?array
    {
        $named = array_values(array_filter(array_map('strval', (array) $this->option('lock'))));
        $read = Lockfiles::read(base_path(), array_map(fn (string $file): string => str_starts_with($file, '/') ? $file : base_path($file), $named), $this->option('packages-dev') ? ['composer', 'npm'] : ['npm']);

        foreach ($read['notes'] as $note) {
            $this->warn($note);
        }

        if ($read['packages'] === null) {
            $this->line('No lock file read: the release goes without its packages.');

            return null;
        }

        $this->line($read['count'].' package(s) from '.implode(' and ', array_map(fn (string $file): string => basename($file), $read['read']))
            .($read['cut'] ? ' - the first '.$read['count'].': the service takes no more' : '').'.');

        return $read['packages'];
    }

    /**
     * "This release is live", with its packages; a list the service does not take is said, and the release is said
     * live without it: a deploy never stops for its packages.
     *
     * @param  array<string, mixed>|null  $packages
     * @return array<string, mixed>
     */
    private function live(ServiceClient $client, string $release, string $environment, ?array $packages): array
    {
        try {
            return $client->deployed($release, $environment, $packages);
        } catch (PackagesRefused $e) {
            $this->warn('The service took no package list: '.$e->getMessage().' The release goes without it.');

            return $client->deployed($release, $environment);
        }
    }

    /** @param  array<string, mixed>|null  $said  the answer's `packages` */
    private function compared(?array $said): void
    {
        if ($said === null) {
            return;
        }

        $before = is_string($said['before'] ?? null) ? $said['before'] : null;
        $changed = (int) ($said['changed'] ?? 0);

        $this->line(match (true) {
            ($said['first'] ?? true) === false => 'Packages: this release sent its list here before; that one stays.',
            $before === null => 'Packages: the first list here, nothing to compare with yet.',
            ($said['compared'] ?? false) !== true => "Packages: {$before}, live before it, sent no list of the same kind: nothing compared.",
            $changed === 0 => "Packages: none changed since {$before}.",
            default => "Packages: {$changed} changed since {$before} (".implode(', ', array_filter([
                (int) ($said['up'] ?? 0) > 0 ? $said['up'].' up' : null,
                (int) ($said['down'] ?? 0) > 0 ? $said['down'].' down' : null,
                (int) ($said['added'] ?? 0) > 0 ? $said['added'].' added' : null,
                (int) ($said['removed'] ?? 0) > 0 ? $said['removed'].' removed' : null,
                (int) ($said['other'] ?? 0) > 0 ? $said['other'].' otherwise' : null,
            ])).((int) ($said['major'] ?? 0) > 0 ? '; '.$said['major'].' a major step' : '').').',
        });
    }

    /** @param  list<string>  $paths */
    private function upload(ServiceClient $client, string $release, string $kind, array $paths): int
    {
        foreach ($paths as $path) {
            $client->putReleaseFile($release, $kind, basename($path), (string) file_get_contents($path));
        }

        return count($paths);
    }

    /**
     * @param  list<string>  $patterns
     * @return list<string>
     */
    private function files(string $directory, array $patterns): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];

        foreach (Finder::create()->files()->in($directory)->name($patterns) as $file) {
            $files[] = $file->getPathname();
        }

        sort($files);

        return $files;
    }

    /**
     * @param  list<string>  $globs
     * @return list<string>
     */
    private function globbed(array $globs): array
    {
        $files = [];

        foreach ($globs as $glob) {
            foreach (glob($glob) ?: [] as $file) {
                if (is_file($file)) {
                    $files[] = $file;
                }
            }
        }

        return array_values(array_unique($files));
    }
}
