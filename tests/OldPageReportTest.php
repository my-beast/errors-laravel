<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests;

use MyBeast\Errors\Laravel\Receive\BrowserReport;
use PHPUnit\Framework\TestCase;

/** A page still on an old release says so (`old_page`): the receive route checks it as the service does, and passes it on. */
final class OldPageReportTest extends TestCase
{
    public function test_an_old_page_is_checked_and_passed_on_whole(): void
    {
        $page = ['by' => 'vite', 'file' => '/build/assets/About-3f2a91.js', 'reloaded' => true];
        $report = $this->report(['old_page' => $page]);

        $this->assertSame([], BrowserReport::problems($report));
        $this->assertSame($page, BrowserReport::known($report)['old_page']);

        foreach ([null, ['by' => 'import'], ['by' => 'turbopack', 'file' => null, 'reloaded' => null], ['by' => 'webpack', 'file' => str_repeat('f', 500)]] as $fits) {
            $this->assertSame([], BrowserReport::problems($this->report(['old_page' => $fits])), json_encode($fits) ?: '');
        }

        // A field it doesn't name is no refusal, as at the service, and isn't passed on.
        $report = $this->report(['old_page' => ['by' => 'vite', 'deployment' => 'd1']]);
        $this->assertSame([], BrowserReport::problems($report));
        $this->assertSame(['by' => 'vite'], BrowserReport::known($report)['old_page']);
    }

    public function test_one_the_service_would_refuse_is_refused_here(): void
    {
        $refused = [
            'not an object' => 'vite',
            'a list' => ['vite', '/a.js'],
            'no by' => ['file' => '/a.js'],
            'an unknown by' => ['by' => 'rollup'],
            'a file too long' => ['by' => 'css', 'file' => str_repeat('f', 501)],
            'reloaded in words' => ['by' => 'vite', 'reloaded' => 'yes'],
        ];

        foreach ($refused as $what => $page) {
            $this->assertSame(['old_page'], BrowserReport::problems($this->report(['old_page' => $page])), $what);
        }
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, mixed>
     */
    private function report(array $with): array
    {
        return [
            'name' => 'TypeError',
            'message' => 'Failed to fetch dynamically imported module: https://app.example.com/build/assets/About-3f2a91.js',
            'kind' => 'unhandledrejection',
            'url' => '/properties/77',
            'release' => 'a1',
            ...$with,
        ];
    }
}
