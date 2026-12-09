<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Capture;

/**
 * The shapes of keys an app should never let into an error: a provider's (Stripe's live keys, AWS access keys, GitHub,
 * Slack, Anthropic, OpenAI, Google, Telegram, Paddle), a private key block, a JWT, and My Beast's own. Scrubber runs
 * these before anything else and puts `[secret:<kind>]` where one stood, so the key never leaves the app and the
 * service can still say which one to rotate, and where it was. The service and the JS SDK hold the same patterns, word
 * for word: schemas/v1/fixtures/secrets.json has them and the examples, and a test fails when this copy differs.
 * `[token]` stays what it was - privacy, no evidence of a key: a commit id is 40 letters and digits too.
 *
 * Portable on purpose: no lookbehind (a browser before Safari 16.4 refuses one), no flags, case as written.
 */
final class KeyShapes
{
    /** @var array<string, string> the kind => its pattern, in the order they run: a private key block first, it holds anything */
    public const PATTERNS = [
        'private-key' => '-----BEGIN[ A-Z0-9]*PRIVATE KEY(?: BLOCK)?-----[\s\S]*?(?:-----END[ A-Z0-9]*PRIVATE KEY(?: BLOCK)?-----|$)',
        'stripe' => '\b[rs]k_live_[0-9A-Za-z]{20,}',
        'aws' => '\b(?:AKIA|ASIA)[0-9A-Z]{16}\b',
        'github' => '\b(?:gh[pousr]_[0-9A-Za-z]{36,}|github_pat_[0-9A-Za-z_]{40,})',
        'slack-webhook' => '\bhooks\.slack\.com/services/[0-9A-Za-z]+/[0-9A-Za-z]+/[0-9A-Za-z]+',
        'slack' => '\b(?:xox[abposr]|xapp)-[0-9A-Za-z-]{10,}',
        'anthropic' => '\bsk-ant-[a-z]+[0-9]{2}-[0-9A-Za-z_-]{20,}',
        'openai' => '\bsk-(?:proj|svcacct|admin)-[0-9A-Za-z_-]{20,}|\bsk-[0-9A-Za-z]{20}T3BlbkFJ[0-9A-Za-z]{20}\b',
        'google' => '\bAIza[0-9A-Za-z_-]{35}(?![0-9A-Za-z_-])',
        'jwt' => '\beyJ[0-9A-Za-z_-]{4,}\.eyJ[0-9A-Za-z_-]{4,}\.[0-9A-Za-z_-]*',
        'telegram' => '\b(?:bot)?[0-9]{8,10}:[0-9A-Za-z_-]{35}(?![0-9A-Za-z_-])',
        'paddle' => '\bpdl_(?:live_apikey|ntfset)_[0-9A-Za-z_]{20,}',
        'mybeast-server' => '\bsk_[a-z0-9]{16}\.[0-9A-Za-z_-]{43}(?![0-9A-Za-z_-])',
        'mybeast-agent' => '\bak_[a-z0-9]{16}\.[0-9A-Za-z_-]{43}(?![0-9A-Za-z_-])',
        'mybeast-token' => '\bst_[a-z0-9]{16}\.[0-9A-Za-z_-]{43}(?![0-9A-Za-z_-])',
        'mybeast-signing' => '\bsig_[a-z0-9]{16}\.[0-9A-Za-z_-]{43}(?![0-9A-Za-z_-])',
        'mybeast-webhook' => '\bwhsec_[a-z0-9]{16}\.[0-9A-Za-z_-]{43}(?![0-9A-Za-z_-])',
        'mybeast-job' => '\bjk_[a-z0-9]{16}\.[0-9A-Za-z_-]{43}(?![0-9A-Za-z_-])',
        'mybeast-mail' => '\bmb_live_[0-9A-Za-z]{40}(?![0-9A-Za-z])',
    ];

    /** What finds the markers again. */
    public const MARKER = '/\[secret:([a-z-]+)\]/';

    /** The text with every key in it replaced by its kind's marker. A pattern that breaks leaves nothing: fail closed. */
    public static function mark(string $text): string
    {
        foreach (self::PATTERNS as $kind => $pattern) {
            $text = preg_replace('~'.$pattern.'~', '[secret:'.$kind.']', $text) ?? '';
        }

        return $text;
    }

    /** @return list<string> the kinds marked in a text, each once, as they stand in it */
    public static function kindsIn(string $text): array
    {
        if (! str_contains($text, '[secret:') || preg_match_all(self::MARKER, $text, $found) === false) {
            return [];
        }

        return array_values(array_unique($found[1]));
    }
}
