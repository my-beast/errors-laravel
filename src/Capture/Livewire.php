<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Capture;

use Illuminate\Http\Request;
use Throwable;

/**
 * Which Livewire component a request was for. Every Livewire page - a whole Filament panel - talks to one route
 * (`livewire.update`; `default-livewire.update` in Livewire 4), so by the route alone every error and every measured
 * request of a back office is "the same place". The request says which component it is for and which method it
 * calls: names from the app's own code. Only those are read - never the component's state or what was typed, which
 * travel in the same body.
 */
final class Livewire
{
    private const COMPONENT = '/^[A-Za-z0-9][A-Za-z0-9._:\\\\\/-]{0,149}$/';

    private const METHOD = '/^[$A-Za-z_][A-Za-z0-9_$.-]{0,79}$/';

    /** How far into a snapshot the component's name is looked for (it stands at the start of `memo`). */
    private const MEMO_BYTES = 4096;

    private const KEPT = 'mybeast.errors.livewire';

    public static function isUpdate(Request $request): bool
    {
        try {
            $name = (string) $request->route()?->getName();

            return $request->isMethod('POST') && ($name === 'livewire.update' || str_ends_with($name, '-livewire.update') || str_ends_with($name, '.livewire.update'));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The first component the request is for and what it does there: a method it calls, else a property it sets.
     *
     * @return array{component: string, method: ?string, more: int}|null null when it is no Livewire update, or names
     *                                                                   none this can read
     */
    public static function called(Request $request): ?array
    {
        // Read once a request: an error's steps and the measuring both ask.
        if ($request->attributes->has(self::KEPT)) {
            return $request->attributes->get(self::KEPT) ?: null;
        }

        $called = self::read($request);
        $request->attributes->set(self::KEPT, $called ?? false);

        return $called;
    }

    /** @return array{component: string, method: ?string, more: int}|null */
    private static function read(Request $request): ?array
    {
        if (! self::isUpdate($request)) {
            return null;
        }

        try {
            $components = $request->input('components');

            if (! is_array($components) || $components === []) {
                return null;
            }

            $first = reset($components);
            $component = is_array($first) ? self::component($first['snapshot'] ?? null) : null;

            if ($component === null) {
                return null;
            }

            return ['component' => $component, 'method' => self::method($first), 'more' => count($components) - 1];
        } catch (Throwable) {
            return null;
        }
    }

    /** "livewire admin.waitlist-table::delete": what was running, for an error's transaction and its steps. */
    public static function name(Request $request): ?string
    {
        $called = self::called($request);

        return $called === null ? null : 'livewire '.$called['component'].($called['method'] !== null ? '::'.$called['method'] : '');
    }

    /** "LIVEWIRE admin.waitlist-table delete": a measured request's name, where a route's would be "POST /livewire/update". */
    public static function operation(Request $request): ?string
    {
        $called = self::called($request);

        return $called === null ? null : 'LIVEWIRE '.$called['component'].($called['method'] !== null ? ' '.$called['method'] : '');
    }

    /** The component's name from its snapshot (`{"data": …, "memo": {"id": …, "name": "…", …}, "checksum": …}`). */
    private static function component(mixed $snapshot): ?string
    {
        if (is_array($snapshot)) {
            $name = $snapshot['memo']['name'] ?? null;
        } elseif (is_string($snapshot) && ($at = strpos($snapshot, '"memo":')) !== false) {
            // The name alone, from where `memo` begins: the data before it is the page's, and may be megabytes.
            $name = preg_match('/"name":"((?:[^"\\\\]|\\\\.){1,300})"/', substr($snapshot, $at, self::MEMO_BYTES), $found) === 1
                ? json_decode('"'.$found[1].'"')
                : null;
        } else {
            $name = null;
        }

        return is_string($name) && preg_match(self::COMPONENT, $name) === 1 ? $name : null;
    }

    /** @param  array<string, mixed>  $component */
    private static function method(array $component): ?string
    {
        $calls = is_array($component['calls'] ?? null) ? $component['calls'] : [];
        $call = reset($calls);
        $method = is_array($call) ? ($call['method'] ?? null) : null;

        if (! is_string($method) || $method === '') {
            // No call: a property bound to a field changed. Its name is the code's, its value is never read.
            $updates = is_array($component['updates'] ?? null) ? array_keys($component['updates']) : [];
            $method = $updates === [] ? null : 'set '.$updates[0];

            return is_string($method) && preg_match('/^set [A-Za-z_][A-Za-z0-9_.-]{0,75}$/', $method) === 1 ? $method : null;
        }

        return preg_match(self::METHOD, $method) === 1 ? $method : null;
    }
}
