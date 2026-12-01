<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tokens;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Date;
use MyBeast\Errors\Laravel\Capture\Identity;
use Throwable;

/**
 * Reads a client token a page sends back to this app's own receive route: the one this app signed (TokenSigner), so
 * the signing key it holds is all it takes. A token that does not hold - none, another project's, one that ran out,
 * a wrong signature - names nobody: the report is a guest's, as it is at the service.
 */
final readonly class TokenReader
{
    private const ID = '/^[A-Za-z0-9._:-]{1,64}$/';

    /** As the service allows a clock to be off (its tokens.leeway_seconds). */
    private const LEEWAY = 30;

    public function __construct(
        private SigningKey $key,
        private string $publicKey,
    ) {}

    public function read(?string $token): ?Identity
    {
        if ($token === null || $token === '' || strlen($token) > 4096) {
            return null;
        }

        // The library's leeway and clock are statics for the whole process: the host's own tokens keep theirs. The
        // clock is the app's (Date), as the signer's is - a token is read by the clock it was signed on.
        [$leeway, $timestamp] = [JWT::$leeway, JWT::$timestamp];

        try {
            JWT::$leeway = self::LEEWAY;
            JWT::$timestamp = Date::now()->getTimestamp();
            $claims = (array) JWT::decode($token, new Key($this->key->secret, 'HS256'));
        } catch (Throwable) {
            return null;
        } finally {
            [JWT::$leeway, JWT::$timestamp] = [$leeway, $timestamp];
        }

        $subject = $claims['sub'] ?? null;
        $account = $claims['acct'] ?? null;

        if (($claims['v'] ?? null) !== 1 || ($claims['iss'] ?? null) !== $this->publicKey || ! is_int($claims['exp'] ?? null)) {
            return null;
        }

        if (! is_string($subject) || preg_match(self::ID, $subject) !== 1) {
            return null;
        }

        return new Identity(
            subject: $subject,
            account: is_string($account) && preg_match(self::ID, $account) === 1 ? $account : null,
            internal: ($claims['internal'] ?? false) === true,
        );
    }
}
