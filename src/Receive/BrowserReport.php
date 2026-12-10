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

    private const KINDS = ['error', 'unhandledrejection', 'react', 'manual', 'message'];

    private const LEVELS = ['warning', 'error', 'fatal'];

    /** How a page knew it couldn't load a file of its own code (`old_page.by`). */
    private const OLD_PAGES = ['vite', 'webpack', 'import', 'css', 'turbopack'];

    /** What `old_page` holds: another field in it is no refusal, as at the service, and isn't passed on. */
    private const OLD_PAGE = ['by', 'file', 'reloaded'];

    /** What a page's report may hold several of, and how many (the service's own caps). */
    private const LISTS = ['breadcrumbs' => 30, 'causes' => 4, 'fingerprint' => 10];

    /**
     * What is kept and passed on: every field the contract names but `env`. Where a report was received is this
     * server's word (MYBEAST_ERRORS_ENVIRONMENT), never the page's.
     */
    public const PASSED_ON = [
        'event_id', 'name', 'message', 'kind', 'level', 'url', 'stack', 'component', 'component_stack', 'causes', 'breadcrumbs', 'tags',
        'fingerprint', 'release', 'recording_id', 'recording_at_ms', 'old_page',
    ];

    public const NOT_PASSED_ON = ['env'];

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

        if (($report['level'] ?? null) !== null && ! in_array($report['level'], self::LEVELS, true)) {
            $bad[] = 'level';
        }

        foreach (self::LISTS as $field => $most) {
            $list = $report[$field] ?? null;

            if ($list !== null && (! is_array($list) || ! array_is_list($list) || count($list) > $most)) {
                $bad[] = $field;
            }
        }

        // The page's own facts: names and their values, twenty at the most.
        $tags = $report['tags'] ?? null;

        if ($tags !== null && (! is_array($tags) || count($tags) > 20 || ($tags !== [] && array_is_list($tags)))) {
            $bad[] = 'tags';
        }

        $env = $report['env'] ?? null;

        if ($env !== null && (! is_string($env) || preg_match('/^[a-z0-9_-]{1,32}$/', $env) !== 1)) {
            $bad[] = 'env';
        }

        $at = $report['recording_at_ms'] ?? null;

        if ($at !== null && (! is_int($at) || $at < 0)) {
            $bad[] = 'recording_at_ms';
        }

        if (! self::oldPageFits($report['old_page'] ?? null)) {
            $bad[] = 'old_page';
        }

        return array_values(array_unique($bad));
    }

    /** A page still on an old release: how it knew (`by`), the file it couldn't load, whether it reloaded. */
    private static function oldPageFits(mixed $page): bool
    {
        if ($page === null) {
            return true;
        }

        if (! is_array($page) || ($page !== [] && array_is_list($page))) {
            return false;
        }

        $file = $page['file'] ?? null;
        $reloaded = $page['reloaded'] ?? null;

        return in_array($page['by'] ?? null, self::OLD_PAGES, true)
            && ($file === null || (is_string($file) && mb_strlen($file) <= 500))
            && ($reloaded === null || is_bool($reloaded));
    }

    /**
     * Only what the contract names, so nothing a page made up is kept or passed on.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public static function known(array $report): array
    {
        $known = array_intersect_key($report, array_flip(self::PASSED_ON));

        if (is_array($known['old_page'] ?? null)) {
            $known['old_page'] = array_intersect_key($known['old_page'], array_flip(self::OLD_PAGE));
        }

        return $known;
    }
}
