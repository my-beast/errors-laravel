<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Packages;

use RuntimeException;

/** A lock file that is not what its name says: it is left out, said, and the release goes on without it. */
final class LockUnreadable extends RuntimeException
{
    /** @return array<array-key, mixed> */
    public static function json(string $file): array
    {
        $data = json_decode((string) @file_get_contents($file), true);

        if (! is_array($data)) {
            throw new self('is not JSON');
        }

        return $data;
    }
}
