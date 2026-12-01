<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Http;

use Illuminate\Http\Request;
use MyBeast\Errors\Laravel\Errors;
use MyBeast\Errors\Laravel\Receive\BrowserReport;
use MyBeast\Errors\Laravel\Receive\Inbox;
use MyBeast\Errors\Laravel\Receive\Origin;
use MyBeast\Errors\Laravel\Receive\Receiving;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST {receive path}/v1/browser-errors?key=pk_…&t=<token> - a page's error, received by this app instead of the
 * service (schemas/v1/browser-error.schema.json; the same request @mybeast/errors sends the service, so a page only
 * needs this app's address as its `url`). Answered as the service answers: 202 with no body, 403 for an origin or a
 * key this app does not list, 413, 400. A token that does not hold makes it a guest's report, never a lost one.
 *
 * Nothing of the request is kept but what the contract names: the visitor's address is read by the rate limit only.
 */
final class ReceiveController
{
    private const MAX_BYTES = 65536;

    public function __invoke(Request $request, Receiving $receiving, Inbox $inbox, Errors $errors): Response
    {
        $origin = Origin::normalize($request->headers->get('Origin'));
        $key = $request->query('key');

        // One answer for an origin, a key or a setting that does not fit, as the service gives: nothing to learn from.
        if (! $receiving->on() || ! $receiving->allows($origin) || ! is_string($key) || ! hash_equals($receiving->publicKey(), $key)) {
            return response()->json(['message' => 'refused'], 403);
        }

        $cors = [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Methods' => 'POST',
            'Access-Control-Allow-Headers' => 'Content-Type',
            'Access-Control-Max-Age' => '7200',
            'Vary' => 'Origin',
        ];

        if ($request->isMethod('OPTIONS')) {
            return response('', 204)->withHeaders($cors);
        }

        $body = $request->getContent();

        if (strlen($body) > self::MAX_BYTES) {
            return response('Too big.', 413)->withHeaders($cors);
        }

        $report = json_decode($body, true, 64);

        if (! is_array($report) || array_is_list($report)) {
            return response('Not JSON.', 400)->withHeaders($cors);
        }

        $problems = BrowserReport::problems($report);

        if ($problems !== []) {
            return response('Not a browser error: '.implode(', ', $problems), 400)->withHeaders($cors);
        }

        $token = $request->query('t');
        $who = $errors->tokens()?->read(is_string($token) ? $token : null);

        $inbox->take($receiving->item($report, $who, (string) $origin, $request->userAgent()));

        return response()->noContent(202)->withHeaders($cors);
    }
}
