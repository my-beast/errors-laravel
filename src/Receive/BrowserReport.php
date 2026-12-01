<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Receive;

/**
 * A page's report as the receive route takes it (schemas/v1/browser-error.schema.json): checked here as the service
 * checks one, so a page gets the same answer from this app as it would from the service.
 */
final class BrowserReport
{
    private const UUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    private const KINDS = ['error', 'unhandledrejection', 'react', 'manual'];

    /** Texts and how long each may be; the first four must be there. */
    private const TEXTS = ['name' => 200, 'message' => 2000, 'url' => 2000, 'stack' => 20000, 'component' => 200, 'component_stack' => 5000, 'release' => 64];

    private const REQUIRED = ['name', 'message', 'kind', 'url'];

    /**
     * @param  array<string, mixed>  $report
     * @return list<string> the fields that do not fit; none when it is a browser error
     */
    public static function problems(array $report): array
    {
        $bad = [];

        foreach (self::REQUIRED as $field) {
            if (! is_string($report[$field] ?? null) || $report[$field] === '') {
                $bad[] = $field;
            }
        }

        foreach (self::TEXTS as $field => $max) {
            $value = $report[$field] ?? null;

            if ($value !== null && (! is_string($value) || mb_strlen($value) > $max)) {
                $bad[] = $field;
            }
        }

        if (is_string($report['kind'] ?? null) && ! in_array($report['kind'], self::KINDS, true)) {
            $bad[] = 'kind';
        }

        foreach (['event_id', 'recording_id'] as $field) {
            $value = $report[$field] ?? null;

            if ($value !== null && (! is_string($value) || preg_match(self::UUID, $value) !== 1)) {
                $bad[] = $field;
            }
        }

        $crumbs = $report['breadcrumbs'] ?? null;

        if ($crumbs !== null && (! is_array($crumbs) || ! array_is_list($crumbs) || count($crumbs) > 30)) {
            $bad[] = 'breadcrumbs';
        }

        $env = $report['env'] ?? null;

        if ($env !== null && (! is_string($env) || preg_match('/^[a-z0-9_-]{1,32}$/', $env) !== 1)) {
            $bad[] = 'env';
        }

        $at = $report['recording_at_ms'] ?? null;

        if ($at !== null && (! is_int($at) || $at < 0)) {
            $bad[] = 'recording_at_ms';
        }

        return array_values(array_unique($bad));
    }

    /**
     * Only what the contract names, so nothing a page made up is kept or passed on.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public static function known(array $report): array
    {
        return array_intersect_key($report, array_flip([
            'event_id', 'name', 'message', 'kind', 'url', 'stack', 'component', 'component_stack', 'breadcrumbs', 'release', 'recording_id', 'recording_at_ms',
        ]));
    }
}
