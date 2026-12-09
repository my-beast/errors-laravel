<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Packages;

/**
 * pnpm-lock.yaml, as pnpm 7 to 10 write it (lockfileVersion 5.4, 6.0 and 9.0): every package installed, by its name
 * and version (a peer's suffix, `(react@18.3.1)` or `_react@18.3.1`, is not part of it). What the app asks for is
 * each importer's (a workspace's) dependencies - in a lock of one project before 9.0, the top's -; a package is only
 * for development when nothing the app needs for itself leads to it (its `dependencies` and `optionalDependencies`,
 * followed through the lock). A link to a folder is no package; a package from git keeps the start of its commit.
 */
final class PnpmLock
{
    /** @return list<array{name: string, version: string, direct: bool, dev: bool}> */
    public static function read(string $file, bool $dev): array
    {
        $lock = Yaml::parse((string) @file_get_contents($file));
        $version = $lock['lockfileVersion'] ?? null;

        if (! is_string($version) || $version === '') {
            throw new LockUnreadable('has no lockfileVersion: not a pnpm-lock.yaml');
        }

        $major = (int) $version;
        // 9.0 keeps what each package needs apart, in `snapshots`; before, it is in `packages` with the rest.
        $graph = $major >= 9 ? self::mapping($lock['snapshots'] ?? null) : self::mapping($lock['packages'] ?? null);
        $importers = is_array($lock['importers'] ?? null) ? $lock['importers'] : ['.' => $lock];
        $roots = [];
        $asked = [];

        foreach ($importers as $importer) {
            foreach (['dependencies' => true, 'optionalDependencies' => true, 'devDependencies' => false] as $section => $forApp) {
                foreach (self::mapping(is_array($importer) ? ($importer[$section] ?? null) : null) as $name => $spec) {
                    $key = self::key((string) $name, is_array($spec) ? ($spec['version'] ?? null) : $spec, $major);

                    if ($key !== null) {
                        $roots[] = [$key, $forApp];
                        $asked[self::base($key, $major)] = true;
                    }
                }
            }
        }

        $needed = self::reached(array_values(array_map(fn (array $root): string => $root[0], array_filter($roots, fn (array $root): bool => $root[1]))), $graph, $major);
        $entries = [];

        foreach (array_keys($major >= 9 ? self::mapping($lock['packages'] ?? null) : $graph) as $key) {
            $key = (string) $key;
            $named = self::named(self::base($key, $major), $major);

            if ($named === null) {
                continue;
            }

            // Not led to from what the app needs: only for development. A lock that names nothing the app asks for
            // (no importer) cannot tell: everything is the app's.
            $only = $roots !== [] && ! isset($needed[self::base($key, $major)]);

            if ($only && ! $dev) {
                continue;
            }

            $entries[] = ['name' => $named[0], 'version' => $named[1], 'direct' => isset($asked[self::base($key, $major)]), 'dev' => $only];
        }

        return $entries;
    }

    /**
     * Every package what the app needs leads to, by its key without a peer's suffix.
     *
     * @param  list<string>  $from
     * @param  array<string, mixed>  $graph
     * @return array<string, true>
     */
    private static function reached(array $from, array $graph, int $major): array
    {
        $seen = [];
        $queue = $from;

        while ($queue !== []) {
            $key = array_pop($queue);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $node = $graph[$key] ?? null;

            foreach (['dependencies', 'optionalDependencies'] as $section) {
                foreach (self::mapping(is_array($node) ? ($node[$section] ?? null) : null) as $name => $version) {
                    $child = self::key((string) $name, $version, $major);

                    if ($child !== null && ! isset($seen[$child])) {
                        $queue[] = $child;
                    }
                }
            }
        }

        $bases = [];

        foreach (array_keys($seen) as $key) {
            $bases[self::base($key, $major)] = true;
        }

        return $bases;
    }

    /** A dependency's key in the lock (with its peers' suffix: the graph's own), or null for a link to a folder. */
    private static function key(string $name, mixed $version, int $major): ?string
    {
        if (! is_string($version) || $version === '' || str_starts_with($version, 'link:') || str_starts_with($version, 'file:')) {
            return null;
        }

        // Before 9.0 a dependency may name its package's key whole (`/string-width@4.2.3`).
        if ($version[0] === '/') {
            return $major >= 9 ? substr($version, 1) : $version;
        }

        $head = explode('(', $version, 2)[0];

        // An alias names its package: `string-width-cjs: string-width@4.2.3`.
        if (preg_match('/^(@[^\/@]+\/)?[^\/@]+@/', $head) === 1) {
            return ($major >= 9 ? '' : '/').$version;
        }

        // A package from git or a tarball's address: 9.0 keys it by its name, before by the address.
        if (str_contains($head, '/') || str_contains($head, ':')) {
            return $major >= 9 ? $name.'@'.$version : $version;
        }

        return match (true) {
            $major >= 9 => $name.'@'.$version,
            $major >= 6 => '/'.$name.'@'.$version,
            default => '/'.$name.'/'.$version,
        };
    }

    /** A key without its peers' suffix: `vite@5.4.0(@types/node@22.0.0)` is `vite@5.4.0`, 5.4's `/vite/5.4.0_…` too. */
    private static function base(string $key, int $major): string
    {
        $key = explode('(', ltrim($key, '/'), 2)[0];

        if ($major < 6) {
            $at = strrpos($key, '/');
            $last = $at === false ? $key : substr($key, $at + 1);
            $cut = strpos($last, '_');

            if ($cut !== false) {
                $key = substr($key, 0, ($at === false ? 0 : $at + 1) + $cut);
            }
        }

        return $key;
    }

    /**
     * A package's name and version from its key: `@scope/name@1.2.3`, 5.4's `@scope/name/1.2.3`; a package from git
     * (`github.com/acme/ui/0123abc…`, `ui@https://codeload.github.com/…/0123abc…`) by the start of its commit.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function named(string $base, int $major): ?array
    {
        if ($major >= 6 && preg_match('/^((?:@[^\/@]+\/)?[^\/@]+)@(.+)$/', $base, $m) === 1) {
            [$name, $version] = [$m[1], $m[2]];
        } elseif ($major < 6 && preg_match('/^((?:@[^\/]+\/)?[^\/]+)\/([^\/]+)$/', $base, $m) === 1) {
            [$name, $version] = [$m[1], $m[2]];
        } elseif (preg_match('/([0-9a-f]{40})$/', $base, $m) === 1) {
            $name = preg_match('/^((?:@[^\/@]+\/)?[^\/@]+)@/', $base, $n) === 1 ? $n[1] : basename(dirname($base));

            return [$name, 'git '.substr($m[1], 0, 7)];
        } else {
            return null;
        }

        if (str_contains($version, ':') || str_contains($version, '/')) {
            return preg_match('/([0-9a-f]{40})$/', $version, $m) === 1 ? [$name, 'git '.substr($m[1], 0, 7)] : null;
        }

        return [$name, $version];
    }

    /** @return array<array-key, mixed> */
    private static function mapping(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
