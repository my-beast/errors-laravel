<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Packages;

/**
 * yarn.lock, as Yarn 1 writes it and as Yarn 2 and later (Berry, `__metadata`) do: each entry a package's version for
 * the ranges asked of it. The lock does not say what the app asks for, so the package.json beside it does - its
 * `dependencies`, `optionalDependencies` and `peerDependencies` are the app's, its `devDependencies` only for
 * development -, followed through the lock: a package nothing the app needs leads to is only for development.
 * Without a package.json nothing is marked. A workspace or a link (Berry's `linkType: soft`) is no package.
 */
final class YarnLock
{
    /** @return list<array{name: string, version: string, direct: bool, dev: bool}> */
    public static function read(string $file, bool $dev): array
    {
        $text = (string) @file_get_contents($file);
        $berry = preg_match('/^__metadata:/m', $text) === 1;
        $entries = $berry ? self::berry($text) : self::classic($text);

        if ($entries === [] && ! $berry && ! str_contains($text, 'yarn lockfile')) {
            throw new LockUnreadable('names no package: not a yarn.lock');
        }

        // Each range asked of a package, to its entry.
        $by = [];
        $named = [];

        foreach ($entries as $i => $entry) {
            foreach ($entry['ranges'] as $range) {
                $by[$range] = $i;
            }

            $named[$entry['name']][] = $i;
        }

        $manifest = dirname($file).'/package.json';

        try {
            $json = is_file($manifest) ? LockUnreadable::json($manifest) : [];
        } catch (LockUnreadable) {
            $json = [];
        }

        $roots = ['app' => [], 'dev' => []];

        foreach (['dependencies' => 'app', 'optionalDependencies' => 'app', 'peerDependencies' => 'app', 'devDependencies' => 'dev'] as $section => $whose) {
            foreach (is_array($json[$section] ?? null) ? $json[$section] : [] as $name => $range) {
                foreach (self::found((string) $name, (string) $range, $by, $named, $berry) as $i) {
                    $roots[$whose][] = $i;
                }
            }
        }

        $asked = array_fill_keys([...$roots['app'], ...$roots['dev']], true);
        $needed = self::reached($roots['app'], $entries, $by, $named, $berry);
        $told = $roots['app'] !== [] || $roots['dev'] !== [];
        $list = [];

        foreach ($entries as $i => $entry) {
            if ($entry['soft'] || $entry['version'] === null) {
                continue;
            }

            $only = $told && ! isset($needed[$i]);

            if ($only && ! $dev) {
                continue;
            }

            $list[] = ['name' => $entry['name'], 'version' => $entry['version'], 'direct' => isset($asked[$i]), 'dev' => $only];
        }

        return $list;
    }

    /**
     * Yarn 1's entries: `"@babel/code-frame@^7.0.0", "@babel/code-frame@^7.10.4":`, then `version "7.12.13"` and its
     * `dependencies:` and `optionalDependencies:`, a name and a range a line.
     *
     * @return list<array{name: string, ranges: list<string>, version: ?string, deps: array<string, string>, soft: bool}>
     */
    private static function classic(string $text): array
    {
        $entries = [];
        $current = null;
        $section = null;

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if ($line[0] !== ' ') {
                if ($current !== null) {
                    $entries[] = $current;
                }

                $ranges = array_values(array_filter(array_map(fn (string $range): string => trim($range, " \t\""), explode(',', rtrim($line, ': ')))));
                $current = ['name' => self::nameOf($ranges[0] ?? ''), 'ranges' => $ranges, 'version' => null, 'deps' => [], 'soft' => false];
                $section = null;

                continue;
            }

            if ($current === null) {
                continue;
            }

            $trimmed = trim($line);
            $indent = strlen($line) - strlen(ltrim($line, ' '));

            if ($indent <= 2) {
                $section = in_array($trimmed, ['dependencies:', 'optionalDependencies:'], true) ? $trimmed : null;

                if (preg_match('/^version "?([^"\s]+)"?$/', $trimmed, $m) === 1) {
                    $current['version'] = $m[1];
                }

                continue;
            }

            if ($section !== null && preg_match('/^"?((?:@[^\/"\s]+\/)?[^"\s]+)"?\s+"?([^"]*)"?$/', $trimmed, $m) === 1) {
                $current['deps'][$m[1]] = $m[2];
            }
        }

        if ($current !== null) {
            $entries[] = $current;
        }

        return $entries;
    }

    /**
     * Berry's entries: YAML, its key the ranges asked (`"axios@npm:^1.7.2, axios@npm:^1.7.4"`), each with its version
     * and dependencies; a workspace's and a link's `linkType: soft`.
     *
     * @return list<array{name: string, ranges: list<string>, version: ?string, deps: array<string, string>, soft: bool}>
     */
    private static function berry(string $text): array
    {
        $entries = [];

        foreach (Yaml::parse($text) as $key => $entry) {
            if ($key === '__metadata' || ! is_array($entry)) {
                continue;
            }

            $ranges = array_values(array_filter(array_map('trim', explode(',', (string) $key))));
            $deps = [];

            foreach (['dependencies', 'optionalDependencies'] as $section) {
                foreach (is_array($entry[$section] ?? null) ? $entry[$section] : [] as $name => $range) {
                    $deps[(string) $name] = (string) $range;
                }
            }

            $entries[] = [
                'name' => self::nameOf($ranges[0] ?? ''),
                'ranges' => $ranges,
                'version' => is_string($entry['version'] ?? null) && ! str_ends_with($entry['version'], '-use.local') ? $entry['version'] : null,
                'deps' => $deps,
                'soft' => ($entry['linkType'] ?? null) === 'soft',
            ];
        }

        return $entries;
    }

    /**
     * The entries a name and a range lead to: the one whose ranges hold it (Berry adds `npm:` to a plain range), else
     * every entry of that name - more is the safe side of "the app needs it".
     *
     * @param  array<string, int>  $by
     * @param  array<string, list<int>>  $named
     * @return list<int>
     */
    private static function found(string $name, string $range, array $by, array $named, bool $berry): array
    {
        $tries = [$name.'@'.$range];

        if ($berry && preg_match('/^[a-z]+:/', $range) !== 1) {
            $tries[] = $name.'@npm:'.$range;
        }

        foreach ($tries as $asked) {
            if (isset($by[$asked])) {
                return [$by[$asked]];
            }
        }

        return $named[$name] ?? [];
    }

    /**
     * @param  list<int>  $from
     * @param  list<array{name: string, ranges: list<string>, version: ?string, deps: array<string, string>, soft: bool}>  $entries
     * @param  array<string, int>  $by
     * @param  array<string, list<int>>  $named
     * @return array<int, true>
     */
    private static function reached(array $from, array $entries, array $by, array $named, bool $berry): array
    {
        $seen = [];
        $queue = $from;

        while ($queue !== []) {
            $i = array_pop($queue);

            if (isset($seen[$i])) {
                continue;
            }

            $seen[$i] = true;

            foreach ($entries[$i]['deps'] as $name => $range) {
                foreach (self::found($name, $range, $by, $named, $berry) as $child) {
                    if (! isset($seen[$child])) {
                        $queue[] = $child;
                    }
                }
            }
        }

        return $seen;
    }

    /** A range's package: `@babel/code-frame@^7.0.0` is `@babel/code-frame`, `string-width-cjs@npm:string-width@^4` `string-width-cjs`. */
    private static function nameOf(string $range): string
    {
        $at = strpos($range, '@', 1);

        return $at === false ? $range : substr($range, 0, $at);
    }
}
