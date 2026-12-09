<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use JsonSchema\Constraints\Constraint;
use JsonSchema\Validator;

/** The shared payload contract (schemas/v1, a copy of the service's) for tests. */
final class Fixtures
{
    public static function schemaDir(): string
    {
        return dirname(__DIR__).'/schemas/v1';
    }

    /** @return array<string, mixed> */
    public static function clientToken(): array
    {
        return json_decode((string) file_get_contents(self::schemaDir().'/fixtures/client-token.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * The key shapes every scrubber of the family marks, and their examples (fixtures/secrets.json).
     *
     * @return array{patterns: array<string, string>, examples: list<array{kind: string, text: string, key: list<string|array{repeat: string, times: int}>}>, not_secrets: list<array{what: string, text: string, key: list<string|array{repeat: string, times: int}>}>, addresses: list<array{kind: string, url: string, path: string, key: list<string|array{repeat: string, times: int}>}>}
     */
    public static function secrets(): array
    {
        return json_decode((string) file_get_contents(self::schemaDir().'/fixtures/secrets.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * An example key of the secrets fixture, put together from its parts: no file holds it whole.
     *
     * @param  list<string|array{repeat: string, times: int}>  $parts
     */
    public static function keyOf(array $parts): string
    {
        return implode('', array_map(fn (string|array $part): string => is_string($part) ? $part : str_repeat($part['repeat'], $part['times']), $parts));
    }

    /** @return list<string> the schema's complaints; empty when $data fits */
    public static function violations(mixed $data, string $schema): array
    {
        $validator = new Validator;
        $object = json_decode(json_encode($data, JSON_THROW_ON_ERROR));
        // STRICT: the draft named by the schema's own $schema line (07, with if/then) instead of the library's draft-04.
        $validator->validate($object, json_decode((string) file_get_contents(self::schemaDir().'/'.$schema)), Constraint::CHECK_MODE_NORMAL | Constraint::CHECK_MODE_STRICT);

        return array_map(fn (array $error): string => "{$error['property']}: {$error['message']}", $validator->getErrors());
    }
}
