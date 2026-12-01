<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Transport;

use MyBeast\Errors\Laravel\Capture\Spool;

/**
 * The quiet minute: after a send that got no answer, a request does not try again for a minute. With the line to
 * the service cut, every error would otherwise hold a PHP worker for its three seconds, just when the app has the
 * most of them. The minutely command tries whatever this says, and ends it with the first send that goes through.
 * Kept as a note in the errors spool (`away-until`), so every process of the server reads the same.
 */
final class Away
{
    public const SECONDS = 60;

    private const NOTE = 'away-until';

    public static function holds(Spool $notes): bool
    {
        $until = $notes->note(self::NOTE);

        return $until !== null && ctype_digit($until) && (int) $until > time();
    }

    public static function start(Spool $notes): void
    {
        $notes->setNote(self::NOTE, (string) (time() + self::SECONDS));
    }

    public static function end(Spool $notes): void
    {
        if ($notes->note(self::NOTE) !== null) {
            $notes->setNote(self::NOTE, null);
        }
    }
}
