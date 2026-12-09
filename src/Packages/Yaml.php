<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Packages;

/**
 * The block mappings of a lock file pnpm or Yarn wrote: `key:` opens a mapping, `key: value` is a value (its quotes
 * taken off; a flow collection, `{…}` or `[…]`, kept as its text), each level indented by spaces. Comments, blank lines
 * and sequences are skipped. Enough for what those tools write; never a YAML parser.
 */
final class Yaml
{
    /** @return array<string, mixed> */
    public static function parse(string $text): array
    {
        $root = [];
        $stack = [['indent' => -1, 'node' => &$root]];

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $trimmed = ltrim($line, ' ');

            if ($trimmed === '' || $trimmed[0] === '#' || $trimmed[0] === '-') {
                continue;
            }

            $pair = self::pair(rtrim($trimmed));

            if ($pair === null) {
                continue;
            }

            $indent = strlen($line) - strlen($trimmed);

            while (count($stack) > 1 && $stack[count($stack) - 1]['indent'] >= $indent) {
                array_pop($stack);
            }

            $parent = &$stack[count($stack) - 1]['node'];

            if ($pair[1] === null) {
                $parent[$pair[0]] = [];
                $stack[] = ['indent' => $indent, 'node' => &$parent[$pair[0]]];
            } else {
                $parent[$pair[0]] = $pair[1];
            }

            unset($parent);
        }

        return $root;
    }

    /** @return array{0: string, 1: ?string}|null [key, value]; a null value opens a mapping */
    private static function pair(string $s): ?array
    {
        if ($s[0] === '"' || $s[0] === "'") {
            $end = self::closing($s);

            if ($end === null) {
                return null;
            }

            $key = self::unquote(substr($s, 0, $end + 1));
            $rest = ltrim(substr($s, $end + 1));

            if ($rest === '' || $rest[0] !== ':') {
                return null;
            }

            $rest = trim(substr($rest, 1));
        } else {
            $at = strpos($s, ': ');

            if ($at !== false) {
                $key = substr($s, 0, $at);
                $rest = trim(substr($s, $at + 2));
            } elseif (str_ends_with($s, ':')) {
                $key = substr($s, 0, -1);
                $rest = '';
            } else {
                return null;
            }
        }

        return [$key, $rest === '' ? null : self::unquote($rest)];
    }

    /** Where a quoted text that starts the string ends: '' is a quote inside single quotes, \" inside double. */
    private static function closing(string $s): ?int
    {
        $quote = $s[0];

        for ($i = 1, $n = strlen($s); $i < $n; $i++) {
            if ($quote === '"' && $s[$i] === '\\') {
                $i++;

                continue;
            }

            if ($s[$i] === $quote) {
                if ($quote === "'" && ($s[$i + 1] ?? '') === "'") {
                    $i++;

                    continue;
                }

                return $i;
            }
        }

        return null;
    }

    private static function unquote(string $s): string
    {
        if (strlen($s) >= 2 && $s[0] === "'" && str_ends_with($s, "'")) {
            return str_replace("''", "'", substr($s, 1, -1));
        }

        if (strlen($s) >= 2 && $s[0] === '"' && str_ends_with($s, '"')) {
            return stripcslashes(substr($s, 1, -1));
        }

        return $s;
    }
}
