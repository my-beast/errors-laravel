<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Sending;

use MyBeast\Errors\Laravel\Capture\ErrorReporter;
use MyBeast\Errors\Laravel\Capture\Scrubber;

/**
 * A report with the person taken out (MYBEAST_ERRORS_SENDS=no_person): who it was, and every id a text or a path
 * carries. What is left says what broke and where in the code - the class, the frames, the route's pattern, the
 * release - and nothing that leads to someone. The whole report is in the record at home.
 *
 * Stack frames stay as they are: a script's address with its line and column is the code's, not the person's.
 *
 * What the app's own code added to a report (Errors::tag, context, breadcrumb, fingerprint) goes by the same rule as
 * a text: its ids out, numbers of three digits or more among them. A name in plain words is found by no rule - the
 * app's code must not put one there.
 */
final class NoPerson
{
    public const WITHHELD = 'withheld';

    /** Wider than any text a report carries: the scrubber's own cut is not this class's to make. */
    private const WHOLE = 1_000_000;

    /**
     * A server event (schemas/v1/error-event.schema.json).
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    public static function event(array $event): array
    {
        // Someone was named: say that it is kept back, as a page's report does (report()), so the service does not
        // count the event as nobody's.
        $someone = ($event['subject'] ?? null) !== null || ($event['account'] ?? null) !== null;

        $event['subject'] = null;
        $event['account'] = null;
        // It leads to the request's log lines, which stay at home too.
        $event['request_id'] = null;

        // The route's own pattern ("/leases/{lease}") where a route matched; else the path with its ids out.
        $pattern = $event['context']['request']['uri'] ?? null;
        $event['request_url'] = is_string($pattern) && $pattern !== ''
            ? $pattern
            : (is_string($event['request_url'] ?? null) ? self::path($event['request_url']) : null);

        foreach (['message', 'transaction'] as $key) {
            if (is_string($event[$key] ?? null)) {
                $event[$key] = self::text($event[$key]);
            }
        }

        foreach ((array) ($event['exceptions'] ?? []) as $i => $exception) {
            if (is_array($exception) && is_string($exception['message'] ?? null)) {
                $event['exceptions'][$i]['message'] = self::text($exception['message']);
            }
        }

        // The host's own grouping keeps its shape: the same parts make the same issue, with no id in them.
        if (is_array($event['fingerprint'] ?? null)) {
            $event['fingerprint'] = array_values(array_map(static fn (mixed $part): mixed => self::facts($part), $event['fingerprint']));
        }

        if (is_array($event['context'] ?? null)) {
            unset($event['context']['recording']);

            foreach ((array) ($event['context']['breadcrumbs'] ?? []) as $i => $crumb) {
                if (is_array($crumb) && is_string($crumb['message'] ?? null)) {
                    $event['context']['breadcrumbs'][$i]['message'] = self::text($crumb['message']);
                }

                // A step of the app's own (Errors::breadcrumb) carries the app's own facts; the SDK's steps carry
                // a time, a status, a level, which stay.
                if (is_array($crumb) && ($crumb['category'] ?? null) === 'note' && is_array($crumb['data'] ?? null)) {
                    $event['context']['breadcrumbs'][$i]['data'] = self::facts($crumb['data']);
                }
            }

            if (is_string($event['context']['tags']['transaction'] ?? null)) {
                $event['context']['tags']['transaction'] = self::text($event['context']['tags']['transaction']);
            }

            // The SDK's own tags say what ran and where (a release, a route's name); every other is the host's.
            foreach ((array) ($event['context']['tags'] ?? []) as $name => $value) {
                if (! in_array($name, ErrorReporter::OWN_TAGS, true)) {
                    $event['context']['tags'][$name] = self::facts($value);
                }
            }

            if (is_array($event['context']['contexts'] ?? null)) {
                $event['context']['contexts'] = self::facts($event['context']['contexts']);
            }

            if ($someone) {
                $event['context']['tags'] = [...(array) ($event['context']['tags'] ?? []), 'person' => self::WITHHELD];
            }
        }

        return $event;
    }

    /**
     * What the app's own code said, with its ids out: a text as text() leaves it, a number of three digits or more
     * as "[n]", and the same for each value of a list or a map of them. Names of facts stay: they are the code's.
     */
    public static function facts(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => self::text($value),
            is_int($value) || is_float($value) => preg_match('/\d{3,}/', (string) $value) === 1 ? '[n]' : $value,
            is_array($value) => array_map(static fn (mixed $inner): mixed => self::facts($inner), $value),
            default => $value,
        };
    }

    /**
     * A page's report as this host passes it on (schemas/v1/relayed-browser-errors.schema.json, one of `reports`).
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function report(array $item): array
    {
        // Someone was named: say that it is kept back, so the service does not read it as a guest's.
        if (($item['subject'] ?? null) !== null || ($item['account'] ?? null) !== null) {
            $item['person'] = self::WITHHELD;
        }

        $item['subject'] = null;
        $item['account'] = null;
        $item['agent'] = self::agent($item['agent'] ?? null);

        $report = (array) ($item['report'] ?? []);

        if (is_string($report['url'] ?? null)) {
            $report['url'] = self::path($report['url']);
        }

        foreach (['message', 'component'] as $key) {
            if (is_string($report[$key] ?? null)) {
                $report[$key] = self::text($report[$key]);
            }
        }

        foreach (['stack', 'component_stack'] as $key) {
            if (is_string($report[$key] ?? null)) {
                $report[$key] = self::stack($report[$key]);
            }
        }

        // What it was thrown because of: each cause a message and a stack of its own.
        foreach ((array) ($report['causes'] ?? []) as $i => $cause) {
            if (! is_array($cause)) {
                continue;
            }

            if (is_string($cause['message'] ?? null)) {
                $report['causes'][$i]['message'] = self::text($cause['message']);
            }

            if (is_string($cause['stack'] ?? null)) {
                $report['causes'][$i]['stack'] = self::stack($cause['stack']);
            }
        }

        foreach ((array) ($report['breadcrumbs'] ?? []) as $i => $crumb) {
            if (is_array($crumb) && is_string($crumb['message'] ?? null)) {
                $report['breadcrumbs'][$i]['message'] = self::crumb($crumb['message']);
            }

            // A step of the page's own carries the page's own facts; the SDK's steps carry a method, a status, a time.
            if (is_array($crumb) && ($crumb['category'] ?? null) === 'note' && is_array($crumb['data'] ?? null)) {
                $report['breadcrumbs'][$i]['data'] = self::facts($crumb['data']);
            }
        }

        // What the page's own code added goes by the rule of a server's (event()): its ids out, its names kept.
        if (is_array($report['tags'] ?? null)) {
            $report['tags'] = array_map(static fn (mixed $value): mixed => self::facts($value), $report['tags']);
        }

        if (is_array($report['fingerprint'] ?? null)) {
            $report['fingerprint'] = array_values(array_map(static fn (mixed $part): mixed => self::facts($part), $report['fingerprint']));
        }

        // A recording is someone's: with nobody named there is none to open.
        unset($report['recording_id'], $report['recording_at_ms']);

        $item['report'] = $report;

        return $item;
    }

    /** A text with its ids out: a UUID, a ULID, a long hex run, and every number of three digits or more. */
    public static function text(string $text): string
    {
        $text = Scrubber::text($text, self::WHOLE);
        $text = (string) preg_replace('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '[id]', $text);
        $text = (string) preg_replace('/\b[0-9A-HJKMNP-TV-Z]{26}\b/', '[id]', $text);
        $text = (string) preg_replace('/\b[0-9a-f]{16,}\b/i', '[id]', $text);

        return (string) preg_replace('/\d{3,}/', '[n]', $text);
    }

    /**
     * A path with its ids out, and never a query: "/leases/4821/edit" → "/leases/{id}/edit", "/@anna" → "/@…". A
     * segment that names someone in plain words ("/people/anna-virtanen") is not found by any rule: a site with such
     * paths hands the SDK its route's pattern instead.
     */
    public static function path(string $path): string
    {
        $path = (string) (Scrubber::url($path) ?? '/');
        $path = (string) strtok($path, '?');

        return implode('/', array_map(static function (string $segment): string {
            $plain = rawurldecode($segment);

            return match (true) {
                $plain === '' => $segment,
                str_starts_with($plain, '@') => '@…',
                preg_match('/^\{[A-Za-z0-9_?]+\}$/', $plain) === 1 => $segment,
                preg_match('/\d{3,}/', $plain) === 1,
                preg_match('/^\d+$/', $plain) === 1,
                preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $plain) === 1,
                preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $plain) === 1,
                preg_match('/^[0-9a-f]{16,}$/i', $plain) === 1 => '{id}',
                default => $segment,
            };
        }, explode('/', $path)));
    }

    /**
     * A browser's stack (or React's component stack): its frames kept as they are - "at open (https://…/app.js:1:42)",
     * "open@https://…/app.js:1:42" -, every other line (the message the browser repeats first) with its ids out.
     */
    public static function stack(string $stack): string
    {
        return implode("\n", array_map(
            static fn (string $line): string => preg_match('/^\s*at\s|@\S*:\d+(?::\d+)?\s*$|^\s*\S+:\d+:\d+\s*$/', $line) === 1 ? $line : self::text($line),
            explode("\n", $stack),
        ));
    }

    /** A breadcrumb's words: "link → /leases/4821" keeps the shape and loses the id. */
    public static function crumb(string $message): string
    {
        $message = (string) preg_replace_callback('#(?<![\w.])/[^\s]*#', static fn (array $m): string => self::path($m[0]), $message);

        return self::text($message);
    }

    /**
     * A User-Agent cut to what the service keeps of one: the browser with its major version and the system's name.
     * "Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) … Chrome/126.0.6478.57 Safari/537.36" → "Mac OS X; Chrome/126".
     */
    public static function agent(mixed $agent): ?string
    {
        if (! is_string($agent) || $agent === '') {
            return null;
        }

        $browser = null;

        foreach (['Edg', 'OPR', 'SamsungBrowser', 'Firefox', 'Chrome', 'Version'] as $token) {
            if (preg_match('#'.$token.'/(\d+)#', $agent, $m) === 1) {
                $browser = $token.'/'.$m[1];
                break;
            }
        }

        $system = null;

        foreach (['iPhone', 'iPad', 'Android', 'Windows', 'Mac OS X', 'Linux'] as $word) {
            if (str_contains($agent, $word)) {
                $system = $word;
                break;
            }
        }

        $kept = implode('; ', array_filter([$system, $browser]));

        return $kept === '' ? null : $kept;
    }
}
