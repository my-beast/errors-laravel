<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Packages;

/**
 * package-lock.json (and npm-shrinkwrap.json), as npm 7 and later write it (lockfileVersion 2 and 3: `packages`, a
 * package's name the folder after its last `node_modules/`, a link or a workspace's own folder no package) or npm 6
 * did (1: `dependencies`, nested). A package only for development is marked `dev` there; `devOptional` is installed
 * for the app too. What the app asks for itself is the root's `dependencies`, `devDependencies`,
 * `optionalDependencies` and `peerDependencies` - for npm 6, the package.json beside the lock - at the top of
 * node_modules. npm 6 names a package from elsewhere by its address: an alias keeps its version, a git one the start
 * of its commit, a folder or a tarball's address is left out.
 */
final class NpmLock
{
    /** @return list<array{name: string, version: string, direct: bool, dev: bool}> */
    public static function read(string $file, bool $dev): array
    {
        $lock = LockUnreadable::json($file);

        if (is_array($lock['packages'] ?? null)) {
            return self::packages($lock['packages'], $dev);
        }

        if (is_array($lock['dependencies'] ?? null)) {
            $manifest = dirname($file).'/package.json';

            try {
                $asked = is_file($manifest) ? self::asked(LockUnreadable::json($manifest)) : [];
            } catch (LockUnreadable) {
                $asked = [];
            }

            return self::dependencies($lock['dependencies'], $asked, $dev, true);
        }

        if (isset($lock['lockfileVersion'])) {
            return [];
        }

        throw new LockUnreadable('has neither "packages" nor "dependencies": not a package-lock.json');
    }

    /**
     * @param  array<array-key, mixed>  $packages
     * @return list<array{name: string, version: string, direct: bool, dev: bool}>
     */
    private static function packages(array $packages, bool $dev): array
    {
        $asked = self::asked(is_array($packages[''] ?? null) ? $packages[''] : []);
        $entries = [];

        foreach ($packages as $path => $package) {
            $path = (string) $path;
            $at = strrpos($path, 'node_modules/');

            if ($at === false || ! is_array($package) || ($package['link'] ?? false) === true || ! is_string($package['version'] ?? null)) {
                continue;
            }

            $only = ($package['dev'] ?? false) === true;

            if ($only && ! $dev) {
                continue;
            }

            $name = substr($path, $at + strlen('node_modules/'));
            $entries[] = ['name' => $name, 'version' => $package['version'], 'direct' => $at === 0 && isset($asked[$name]), 'dev' => $only];
        }

        return $entries;
    }

    /**
     * @param  array<array-key, mixed>  $dependencies
     * @param  array<string, true>  $asked
     * @return list<array{name: string, version: string, direct: bool, dev: bool}>
     */
    private static function dependencies(array $dependencies, array $asked, bool $dev, bool $top): array
    {
        $entries = [];

        foreach ($dependencies as $name => $package) {
            if (! is_array($package)) {
                continue;
            }

            $only = ($package['dev'] ?? false) === true;
            $version = self::addressed((string) ($package['version'] ?? ''));

            if ($version !== null && (! $only || $dev)) {
                $entries[] = ['name' => (string) $name, 'version' => $version, 'direct' => $top && isset($asked[(string) $name]), 'dev' => $only];
            }

            if (is_array($package['dependencies'] ?? null)) {
                array_push($entries, ...self::dependencies($package['dependencies'], $asked, $dev, false));
            }
        }

        return $entries;
    }

    /** npm 6's version of a package: an alias's own, a git commit's start, nothing for a folder or an address. */
    private static function addressed(string $version): ?string
    {
        if (str_starts_with($version, 'npm:')) {
            $at = strrpos($version, '@');

            return $at !== false && $at > 4 ? substr($version, $at + 1) : null;
        }

        if (preg_match('/#([0-9a-f]{7,40})$/', $version, $match) === 1) {
            return 'git '.substr($match[1], 0, 7);
        }

        return $version === '' || str_contains($version, ':') || str_contains($version, '/') ? null : $version;
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     * @return array<string, true>
     */
    private static function asked(array $manifest): array
    {
        $asked = [];

        foreach (['dependencies', 'devDependencies', 'optionalDependencies', 'peerDependencies'] as $section) {
            foreach (is_array($manifest[$section] ?? null) ? $manifest[$section] : [] as $name => $range) {
                $asked[(string) $name] = true;
            }
        }

        return $asked;
    }
}
