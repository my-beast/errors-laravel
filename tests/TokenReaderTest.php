<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use Firebase\JWT\JWT;
use Illuminate\Support\Carbon;
use MyBeast\Errors\Laravel\Tokens\ClientTokenClaims;
use MyBeast\Errors\Laravel\Tokens\SigningKey;
use MyBeast\Errors\Laravel\Tokens\TokenReader;
use MyBeast\Errors\Laravel\Tokens\TokenSigner;
use Orchestra\Testbench\TestCase;

/** The receive route's reading of the tokens this app signed: who a page's error happened to, or nobody. */
final class TokenReaderTest extends TestCase
{
    private const KEY = 'sig_abcdefghijklmnop.0123456789abcdef0123456789abcdef0123456';

    private const PUBLIC_KEY = 'pk_aaaaaaaaaaaaaaaaaaaaaaaa';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_reads_who_a_token_of_this_app_names(): void
    {
        $who = $this->reader()->read($this->token('u-7', 'ws-2', internal: true));

        $this->assertSame(['u-7', 'ws-2', true], [$who->subject, $who->account, $who->internal]);
        $this->assertNull($this->reader()->read($this->token('u-8'))->account);
    }

    public function test_the_fixture_token_every_sdk_shares_is_read(): void
    {
        $fixture = Fixtures::clientToken();
        Carbon::setTestNow(Carbon::createFromTimestamp($fixture['claims']['iat'] + 60));

        $who = (new TokenReader(SigningKey::parse($fixture['signing_key']), $fixture['claims']['iss']))->read($fixture['token']);

        $this->assertSame($fixture['claims']['sub'], $who?->subject);
    }

    public function test_a_token_that_does_not_hold_names_nobody(): void
    {
        $token = $this->token('u-7');

        $this->assertNull($this->reader()->read(null));
        $this->assertNull($this->reader()->read(''));
        $this->assertNull($this->reader()->read('not.a.token'));
        $this->assertNull($this->reader()->read($token.'x'), 'A changed signature.');
        $this->assertNull($this->reader()->read(str_repeat('a', 4097)), 'Longer than any token.');
        $this->assertNull((new TokenReader(SigningKey::parse('sig_abcdefghijklmnop.'.str_repeat('z', 40)), self::PUBLIC_KEY))->read($token), 'Another key.');
        $this->assertNull((new TokenReader(SigningKey::parse(self::KEY), 'pk_'.str_repeat('b', 24)))->read($token), 'Another project.');

        // It runs out by the app's own clock, 30 seconds late at the most.
        $this->travel(10)->minutes();
        $this->assertNotNull($this->reader()->read($token));
        $this->travel(20)->minutes();
        $this->travel(29)->seconds();
        $this->assertNotNull($this->reader()->read($token));
        $this->travel(2)->seconds();
        $this->assertNull($this->reader()->read($token));
    }

    public function test_the_host_s_own_tokens_keep_their_leeway_and_their_clock(): void
    {
        JWT::$leeway = 7;
        JWT::$timestamp = 1_700_000_000;

        try {
            $this->reader()->read($this->token('u-7'));
            $this->reader()->read('not.a.token');

            $this->assertSame([7, 1_700_000_000], [JWT::$leeway, JWT::$timestamp]);
        } finally {
            JWT::$leeway = 0;
            JWT::$timestamp = null;
        }
    }

    private function reader(): TokenReader
    {
        return new TokenReader(SigningKey::parse(self::KEY), self::PUBLIC_KEY);
    }

    private function token(string $subject, ?string $account = null, bool $internal = false): string
    {
        $now = Carbon::now()->getTimestamp();

        return (new TokenSigner(SigningKey::parse(self::KEY), self::PUBLIC_KEY))
            ->sign(new ClientTokenClaims($subject, $account, 'staging', false, true, null, $internal, false, $now, $now + 1800));
    }
}
