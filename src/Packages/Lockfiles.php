<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Packages;

/**
 * What a release runs, for POST /api/v1/releases (schemas/v1/release.schema.json, "A release's packages"): each
 * package's name and version as the app's lock files name them, whether the app asks for it itself and whether it is
 * only for development - never where a package came from (a registry, a repository, a token in an address). Read
 * from composer.lock and the front end's lock (package-lock.json, else pnpm-lock.yaml, else yarn.lock), or the files
 * named. Composer's development packages only when asked; the front end's lock whole, as its build bundles what its
 * devDependencies name - each development package marked, the lists holding them named in `dev`. A lock that cannot
 * be read is said and left out: a deploy never stops for it. Bounded as the service takes it - 5,000 packages, and
 * under its 1 MB -, the ones the app asks for itself first; a list cut so says `cut`.
 */
final class Lockfiles
{
    public const MAX_PACKAGES = 5000;

    /** The list's JSON: with the rest of the body under the service's 1 MB. */
    public const MAX_BYTES = 950_000;

    /** As the service takes them (services/schemas/errors/v1/release.schema.json). */
    public const NAME = '/^[A-Za-z0-9@\/._~*!+-]{1,214}$/';

    public const VERSION = '/^[!-~]+( [0-9a-f]{7,40})?$/';

    /** The front end's locks: the first found in the app's folder is read. */
    public const FRONT = ['package-lock.json', 'npm-shrinkwrap.json', 'pnpm-lock.yaml', 'yarn.lock'];

    /**
     * @param  list<string>  $named  the lock files to read; none: composer.lock and the first of FRONT in $base
     * @param  list<'composer'|'npm'>  $dev  the ecosystems whose development packages go too
     * @return array{packages: array<string, mixed>|null, read: list<string>, notes: list<string>, count: int, cut: bool}
     */
    public static function read(string $base, array $named = [], array $dev = ['npm']): array
    {
        $files = $named !== [] ? $named : self::found($base);
        $kept = [];
        $read = [];
        $notes = [];
        $dropped = 0;

        foreach ($files as $file) {
            $kind = self::kind($file);

            if ($kind === null) {
                $notes[] = "{$file}: not a lock file this reads (composer.lock, package-lock.json, pnpm-lock.yaml, yarn.lock)";

                continue;
            }

            if (! is_file($file) || ! is_readable($file)) {
                $notes[] = "{$file}: cannot be read";

                continue;
            }

            $ecosystem = $kind === 'composer' ? 'composer' : 'npm';
            $withDev = in_array($ecosystem, $dev, true);

            try {
                $entries = match ($kind) {
                    'composer' => ComposerLock::read($file, $withDev),
                    'npm' => NpmLock::read($file, $withDev),
                    'pnpm' => PnpmLock::read($file, $withDev),
                    'yarn' => YarnLock::read($file, $withDev),
                };
            } catch (LockUnreadable $e) {
                $notes[] = "{$file}: ".$e->getMessage();

                continue;
            }

            $kept[$ecosystem] ??= [];

            foreach ($entries as $entry) {
                if (preg_match(self::NAME, $entry['name']) !== 1 || strlen($entry['version']) > 64 || preg_match(self::VERSION, $entry['version']) !== 1) {
                    $dropped++;

                    continue;
                }

                // Two locks, or two copies of one package at one version: once, the app's if either says so.
                $key = $entry['name']."\0".$entry['version'];
                $was = $kept[$ecosystem][$key] ?? null;
                $kept[$ecosystem][$key] = $was === null ? $entry : ['direct' => $was['direct'] || $entry['direct'], 'dev' => $was['dev'] && $entry['dev']] + $entry;
            }

            $read[] = $file;
        }

        if ($dropped > 0) {
            $notes[] = "{$dropped} package(s) left out: a name or a version the service does not take";
        }

        if ($read === []) {
            return ['packages' => null, 'read' => [], 'notes' => $notes, 'count' => 0, 'cut' => false];
        }

        [$lists, $cut] = self::bounded($kept);
        $packages = [];

        foreach ($lists as $ecosystem => $list) {
            $packages[$ecosystem] = $list;
        }

        $holding = array_values(array_filter(array_keys($lists), fn (string $ecosystem): bool => in_array($ecosystem, $dev, true)));

        if ($holding !== []) {
            $packages['dev'] = $holding;
        }

        if ($cut) {
            $packages['cut'] = true;
        }

        return ['packages' => $packages, 'read' => $read, 'notes' => $notes, 'count' => array_sum(array_map(count(...), $lists)), 'cut' => $cut];
    }

    /** @return list<string> */
    private static function found(string $base): array
    {
        $files = [];
        $base = rtrim($base, '/');

        if (is_file($base.'/composer.lock')) {
            $files[] = $base.'/composer.lock';
        }

        foreach (self::FRONT as $name) {
            if (is_file($base.'/'.$name)) {
                $files[] = $base.'/'.$name;

                break;
            }
        }

        return $files;
    }

    private static function kind(string $file): ?string
    {
        return match (basename($file)) {
            'composer.lock' => 'composer',
            'package-lock.json', 'npm-shrinkwrap.json' => 'npm',
            'pnpm-lock.yaml' => 'pnpm',
            'yarn.lock' => 'yarn',
            default => null,
        };
    }

    /**
     * The first MAX_PACKAGES that fit in MAX_BYTES - the ones the app asks for itself first, then by ecosystem and
     * name -, each list by name.
     *
     * @param  array<string, array<string, array{name: string, version: string, direct: bool, dev: bool}>>  $kept
     * @return array{0: array<string, list<array<string, mixed>>>, 1: bool}
     */
    private static function bounded(array $kept): array
    {
        $all = [];

        foreach ($kept as $ecosystem => $entries) {
            foreach ($entries as $entry) {
                $all[] = [$ecosystem, $entry];
            }
        }

        usort($all, fn (array $a, array $b): int => [! $a[1]['direct'], $a[0], $a[1]['name'], $a[1]['version']] <=> [! $b[1]['direct'], $b[0], $b[1]['name'], $b[1]['version']]);

        $lists = array_fill_keys(array_keys($kept), []);
        $bytes = 64;
        $cut = false;
        $count = 0;

        foreach ($all as [$ecosystem, $entry]) {
            $sent = ['name' => $entry['name'], 'version' => $entry['version']] + ($entry['direct'] ? ['direct' => true] : []) + ($entry['dev'] ? ['dev' => true] : []);
            $size = strlen((string) json_encode($sent)) + 1;

            if ($count >= self::MAX_PACKAGES || $bytes + $size > self::MAX_BYTES) {
                $cut = true;

                break;
            }

            $lists[$ecosystem][] = $sent;
            $bytes += $size;
            $count++;
        }

        foreach ($lists as $ecosystem => $list) {
            usort($list, fn (array $a, array $b): int => [$a['name'], $a['version']] <=> [$b['name'], $b['version']]);
            $lists[$ecosystem] = $list;
        }

        return [$lists, $cut];
    }
}
