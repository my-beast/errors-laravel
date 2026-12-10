<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use MyBeast\Errors\Laravel\Capture\OutgoingCall;
use MyBeast\Errors\Laravel\Capture\Scrubber;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use MyBeast\Errors\Laravel\Facades\Errors;
use Orchestra\Testbench\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The call an exception carries - its host alone and its status -, which lets Errors tell another service's failure
 * from the app's own: read off Laravel's HTTP client, Guzzle, an SDK of Stainless's shape (Anthropic's), Stripe's,
 * and never off what is the app's own answer. No path, query, port or IP address leaves.
 */
final class OutgoingCallTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [ErrorsServiceProvider::class];
    }

    protected function tearDown(): void
    {
        Scrubber::forget();
        parent::tearDown();
    }

    public function test_laravel_s_client_gives_the_host_and_the_status_of_an_answer_that_failed(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['message' => 'Overloaded']], 503)]);

        $e = $this->caught(fn () => Http::get('https://api.stripe.com/v1/charges?customer=cus_123')->throw());

        $this->assertInstanceOf(RequestException::class, $e);
        $this->assertSame(['host' => 'api.stripe.com', 'status' => 503], OutgoingCall::of($e));
    }

    public function test_a_connection_that_failed_names_its_host_on_guzzle_s_exception_under_laravel_s(): void
    {
        $fake = Errors::fake();
        Http::fake(['*' => Http::failedConnection()]);

        $e = $this->caught(fn () => Http::post('https://api.openai.com/v1/chat/completions', ['messages' => 'secret words']));
        report($e);

        $this->assertInstanceOf(ConnectionException::class, $e);
        $this->assertNull(OutgoingCall::of($e), 'Laravel keeps no request on it');
        $event = $fake->last();
        $this->assertArrayNotHasKey('call', $event['exceptions'][0]);
        $this->assertSame(['host' => 'api.openai.com'], $event['exceptions'][1]['call']);
        $this->assertSame([], Fixtures::violations($event, 'error-event.schema.json'));
    }

    public function test_guzzle_s_own_exceptions_give_both(): void
    {
        $request = new Request('POST', 'https://API.Stripe.COM./v1/refunds?charge=ch_1&amount=100');

        $this->assertSame(['host' => 'api.stripe.com', 'status' => 502], OutgoingCall::of(new ServerException('Bad gateway', $request, new Response(502))));
        $this->assertSame(['host' => 'api.stripe.com'], OutgoingCall::of(new ConnectException('cURL error 28: timed out', $request)));
    }

    public function test_an_sdk_that_keeps_its_request_and_status_in_public_gives_them(): void
    {
        $overloaded = new class(new Request('POST', 'https://api.anthropic.com/v1/messages')) extends RuntimeException
        {
            public ?int $status = 529;

            public ?ResponseInterface $response = null;

            public function __construct(public RequestInterface $request)
            {
                parent::__construct('Overloaded');
            }
        };

        $this->assertSame(['host' => 'api.anthropic.com', 'status' => 529], OutgoingCall::of($overloaded));
    }

    public function test_stripe_s_status_is_its_own(): void
    {
        $limited = new class('Too many requests') extends RuntimeException
        {
            public function getHttpStatus(): ?int
            {
                return 429;
            }
        };

        $this->assertSame(['status' => 429], OutgoingCall::of($limited));
    }

    public function test_the_app_s_own_answers_and_addresses_are_no_call(): void
    {
        $this->assertNull(OutgoingCall::of(new HttpException(500, 'Server Error')), "an abort(500) is the app's own answer");
        $this->assertNull(OutgoingCall::of(ValidationException::withMessages(['email' => 'Taken'])));
        $this->assertNull(OutgoingCall::of(new RuntimeException('cURL error 28 for https://api.stripe.com')), 'words alone are the service\'s to read');

        foreach (['http://10.0.0.7:8080/internal', 'http://[2001:db8::1]/x', 'https://93.184.216.34/'] as $address) {
            $this->assertNull(OutgoingCall::of(new ConnectException('refused', new Request('GET', $address))), $address);
        }
    }

    public function test_nothing_but_the_host_and_the_status_leaves(): void
    {
        $fake = Errors::fake();
        Http::fake(['*' => Http::response('{"card": "4242 4242 4242 4242"}', 500)]);

        report($this->caught(fn () => Http::withToken('sk_live_x')->get('https://api.stripe.com:8443/v1/customers/cus_123?email=jane@example.com')->throw()));

        $call = $fake->last()['exceptions'][0]['call'];
        $this->assertSame(['host' => 'api.stripe.com', 'status' => 500], $call);
    }

    private function caught(callable $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            return $e;
        }

        $this->fail('Nothing was thrown.');
    }
}
