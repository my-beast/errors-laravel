<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Sending;

/**
 * What goes on to the service (MYBEAST_ERRORS_SENDS): everything, everything but the person, or nothing - then a
 * report is kept at home only, in the record (Record). Unset reads as everything, as before this setting was there;
 * a word that is none of the three reads as none, and the SDK stays off: a typo must not send.
 */
final class Sends
{
    public const FULL = 'full';

    public const NO_PERSON = 'no_person';

    public const NOTHING = 'nothing';

    /** The setting, or null for a word that is none of the three. "no-person" and "No Person" read as no_person. */
    public static function read(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return self::FULL;
        }

        $word = is_string($value) ? str_replace(['-', ' '], '_', strtolower(trim($value))) : null;

        return in_array($word, [self::FULL, self::NO_PERSON, self::NOTHING], true) ? $word : null;
    }

    /** Whether the setting was written at all: receiving needs it said, not assumed. */
    public static function said(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && self::read($value) !== null;
    }
}
