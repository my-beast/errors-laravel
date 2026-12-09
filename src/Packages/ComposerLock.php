<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Packages;

/**
 * composer.lock: its `packages`, and with development packages its `packages-dev`, each marked. The composer.json
 * beside it says which the app asks for itself (`require`, `require-dev`). A branch's version carries the start of
 * its commit (`dev-main a1b2c3d`): two deploys of one branch differ by it.
 */
final class ComposerLock
{
    /** @return list<array{name: string, version: string, direct: bool, dev: bool}> */
    public static function read(string $file, bool $dev): array
    {
        $lock = LockUnreadable::json($file);

        if (! is_array($lock['packages'] ?? null)) {
            throw new LockUnreadable('has no "packages": not a composer.lock');
        }

        $asked = [];
        $manifest = dirname($file).'/composer.json';

        if (is_file($manifest)) {
            try {
                $json = LockUnreadable::json($manifest);
            } catch (LockUnreadable) {
                $json = [];
            }

            foreach (['require', 'require-dev'] as $section) {
                foreach (is_array($json[$section] ?? null) ? $json[$section] : [] as $name => $constraint) {
                    $asked[strtolower((string) $name)] = true;
                }
            }
        }

        $entries = [];

        foreach (['packages' => false, 'packages-dev' => true] as $section => $only) {
            if ($only && ! $dev) {
                continue;
            }

            foreach (is_array($lock[$section] ?? null) ? $lock[$section] : [] as $package) {
                if (! is_array($package) || ! is_string($package['name'] ?? null) || ! is_string($package['version'] ?? null)) {
                    continue;
                }

                $name = strtolower($package['name']);
                $entries[] = ['name' => $name, 'version' => self::version($package), 'direct' => isset($asked[$name]), 'dev' => $only];
            }
        }

        return $entries;
    }

    /** @param  array<string, mixed>  $package */
    private static function version(array $package): string
    {
        $version = (string) $package['version'];

        if (str_starts_with($version, 'dev-') || str_ends_with($version, '-dev')) {
            $reference = $package['source']['reference'] ?? $package['dist']['reference'] ?? null;

            if (is_string($reference) && preg_match('/^[0-9a-f]{7,40}$/', $reference) === 1) {
                return $version.' '.substr($reference, 0, 7);
            }
        }

        return $version;
    }
}
