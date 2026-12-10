<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Capture;

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * The outgoing call an exception carries, read off its own request and response: the host it went to and the status
 * it got - what lets Errors tell another service's failure (a timeout, a 5xx, a 429 from Stripe, OpenAI, AWS…) from
 * the app's own bug. Never the path, the query, a port, a header or a body, and never an IP address for a host.
 *
 * Read where the exception holds them: Laravel's HTTP client (RequestException's response, with the address it went
 * to; a ConnectionException's previous one is Guzzle's), Guzzle's (getRequest, getResponse), Symfony HttpClient's and
 * Mailer's HTTP transports (getResponse: its url and status), the Stainless SDKs (Anthropic's public request, response
 * and status), AWS's (getRequest, getResponse), Stripe's (getHttpStatus) and Resend's (getErrorCode). A status is
 * only taken where the exception is about a call it made: an app's own abort(500) says nothing here.
 */
final class OutgoingCall
{
    /** @return array{host?: string, status?: int}|null */
    public static function of(Throwable $e): ?array
    {
        try {
            $request = self::read($e, 'getRequest', 'request');
            $response = self::read($e, 'getResponse', 'response');
            // Only a client's own request or response: a ValidationException's response is the app's answer.
            $request = $request instanceof RequestInterface || $request instanceof Request ? $request : null;
            $response = $response instanceof Response || $response instanceof ResponseInterface
                || $response instanceof \Symfony\Contracts\HttpClient\ResponseInterface ? $response : null;
            $host = self::hostOf($request) ?? self::hostOfResponse($response);
            $status = self::statusOf($response) ?? self::ownStatus($e, $request !== null || $response !== null);
        } catch (Throwable) {
            return null;
        }

        $call = array_filter(['host' => $host, 'status' => $status], fn (string|int|null $value): bool => $value !== null);

        return $call === [] ? null : $call;
    }

    /** What a getter or a public property of that name holds, when it is an object. */
    private static function read(Throwable $e, string $method, string $property): ?object
    {
        if (method_exists($e, $method) && (new \ReflectionMethod($e, $method))->getNumberOfRequiredParameters() === 0 && (new \ReflectionMethod($e, $method))->isPublic()) {
            $value = $e->{$method}();

            if (is_object($value)) {
                return $value;
            }
        }

        if (property_exists($e, $property) && (new \ReflectionProperty($e, $property))->isPublic() && (new \ReflectionProperty($e, $property))->isInitialized($e)) {
            $value = $e->{$property};

            return is_object($value) ? $value : null;
        }

        return null;
    }

    private static function hostOf(?object $request): ?string
    {
        return match (true) {
            $request instanceof RequestInterface => self::host($request->getUri()->getHost()),
            $request instanceof Request => self::host((string) parse_url($request->url(), PHP_URL_HOST)),
            default => null,
        };
    }

    private static function hostOfResponse(?object $response): ?string
    {
        return match (true) {
            $response instanceof Response => self::host($response->effectiveUri()?->getHost()),
            $response instanceof \Symfony\Contracts\HttpClient\ResponseInterface => self::host((string) parse_url((string) $response->getInfo('url'), PHP_URL_HOST)),
            default => null,
        };
    }

    private static function statusOf(?object $response): ?int
    {
        return match (true) {
            $response instanceof Response => self::status($response->status()),
            $response instanceof ResponseInterface => self::status($response->getStatusCode()),
            // Read from what it knows already: a response that never answered has no status (0), and says so.
            $response instanceof \Symfony\Contracts\HttpClient\ResponseInterface => self::status((int) $response->getInfo('http_code')),
            default => null,
        };
    }

    /** A status the exception keeps itself: Stripe's, Resend's, a Stainless SDK's - only on one about its own call. */
    private static function ownStatus(Throwable $e, bool $called): ?int
    {
        if (method_exists($e, 'getHttpStatus') && (new \ReflectionMethod($e, 'getHttpStatus'))->getNumberOfRequiredParameters() === 0) {
            return self::status($e->getHttpStatus());
        }

        if (str_starts_with($e::class, 'Resend\\') && method_exists($e, 'getErrorCode')) {
            return self::status($e->getErrorCode());
        }

        if ($called && property_exists($e, 'status') && (new \ReflectionProperty($e, 'status'))->isPublic()) {
            return self::status($e->status ?? null);
        }

        return null;
    }

    /** A host name alone, lower case: no IP address, no port, nothing that is not a name. */
    private static function host(?string $host): ?string
    {
        $host = rtrim(strtolower(trim((string) $host)), '.');

        if ($host === '' || strlen($host) > 253 || preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $host) !== 1) {
            return null;
        }

        return filter_var($host, FILTER_VALIDATE_IP) === false ? $host : null;
    }

    private static function status(mixed $status): ?int
    {
        return is_int($status) && $status >= 100 && $status <= 599 ? $status : null;
    }
}
