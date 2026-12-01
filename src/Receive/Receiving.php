<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Receive;

use Illuminate\Support\Str;
use MyBeast\Errors\Laravel\Capture\Contract;
use MyBeast\Errors\Laravel\Capture\Identity;
use MyBeast\Errors\Laravel\Errors;
use MyBeast\Errors\Laravel\Sending\Sends;

/**
 * Receiving at this app's own address (MYBEAST_ERRORS_RECEIVE=true): the pages send their errors here, not to the
 * service, so a visitor's address never reaches it, and what is passed on is this server's to decide
 * (MYBEAST_ERRORS_SENDS). On only when everything it needs is said - a setting left out keeps it off, with the
 * reason in why(): a server that forgot a line must not send everything.
 */
final readonly class Receiving
{
    /** @param  array<string, mixed>  $config  config('mybeast-errors') */
    public function __construct(
        private array $config,
    ) {}

    /** The host asked for it (MYBEAST_ERRORS_RECEIVE=true), whether or not it can be on. */
    public function wanted(): bool
    {
        return ($this->config['receive']['enabled'] ?? false) === true;
    }

    public function on(): bool
    {
        return $this->wanted() && $this->why() === null;
    }

    /** What keeps it off, in words for the log and for mybeast:errors-test; null when nothing does. */
    public function why(): ?string
    {
        if (($this->config['enabled'] ?? true) !== true) {
            return 'MYBEAST_ERRORS_ENABLED is false.';
        }

        if (! Sends::said($this->config['sends'] ?? null)) {
            return 'MYBEAST_ERRORS_SENDS must say full, no_person or nothing: with receiving on, nothing is assumed.';
        }

        if (preg_match(Errors::PUBLIC_KEY, $this->publicKey()) !== 1) {
            return 'MYBEAST_ERRORS_PUBLIC_KEY is missing: the pages name it with each report.';
        }

        if ($this->origins() === []) {
            return 'MYBEAST_ERRORS_RECEIVE_ORIGINS names no origin: list the sites whose pages send here (https://app.example.com).';
        }

        $sends = $this->sends();
        $record = $this->config['record_channel'] ?? null;

        if ($sends === Sends::NOTHING && (! is_string($record) || $record === '')) {
            return 'MYBEAST_ERRORS_RECORD_CHANNEL is not set: with MYBEAST_ERRORS_SENDS=nothing a report would be kept nowhere.';
        }

        if ($sends !== Sends::NOTHING && ! $this->canSend()) {
            return 'MYBEAST_ERRORS_URL and MYBEAST_ERRORS_SECRET are needed to pass the reports on.';
        }

        return null;
    }

    /** The route's prefix: the pages post to {path}/v1/browser-errors. */
    public function path(): string
    {
        $path = trim((string) ($this->config['receive']['path'] ?? 'mybeast/errors'), '/');

        return $path === '' ? 'mybeast/errors' : $path;
    }

    public function publicKey(): string
    {
        return (string) ($this->config['public_key'] ?? '');
    }

    public function sends(): string
    {
        return Sends::read($this->config['sends'] ?? null) ?? Sends::NOTHING;
    }

    /** @return list<string> the listed origins, each as the service would read it; what is no origin is left out */
    public function origins(): array
    {
        $listed = $this->config['receive']['origins'] ?? [];
        $listed = is_string($listed) ? explode(',', $listed) : (array) $listed;

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $origin): ?string => is_string($origin) ? Origin::normalize($origin) : null,
            $listed,
        ))));
    }

    public function allows(?string $origin): bool
    {
        return $origin !== null && in_array($origin, $this->origins(), true);
    }

    /** How many reports a minute: from one address, and in all. */
    public function perMinute(string $what): int
    {
        return max(1, (int) ($this->config['receive']['per_minute'][$what] ?? ($what === 'address' ? 120 : 6000)));
    }

    /**
     * A page's report as it is kept and passed on (schemas/v1/relayed-browser-errors.schema.json, one of `reports`).
     *
     * @param  array<string, mixed>  $report  checked already (BrowserReport::problems)
     * @return array<string, mixed>
     */
    public function item(array $report, ?Identity $who, string $origin, ?string $agent): array
    {
        $report = BrowserReport::known($report);
        // An id of its own, so a report sent on twice is counted once.
        $report['event_id'] = is_string($report['event_id'] ?? null) ? strtolower($report['event_id']) : (string) Str::uuid7();

        return [
            'report' => $report,
            'received_at' => now()->format('Y-m-d\TH:i:s.vP'),
            'environment' => Contract::environment($this->config['environment'] ?? 'production'),
            'agent' => $agent === null || $agent === '' ? null : mb_substr($agent, 0, 500),
            'origin' => $origin,
            'subject' => $who?->subject,
            'account' => $who?->account,
            'internal' => $who?->internal ?? false,
        ];
    }

    private function canSend(): bool
    {
        return filter_var((string) ($this->config['url'] ?? ''), FILTER_VALIDATE_URL) !== false
            && preg_match(Errors::SERVER_SECRET, (string) ($this->config['secret'] ?? '')) === 1;
    }
}
