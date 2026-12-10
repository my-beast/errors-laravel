<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use MyBeast\Errors\Laravel\Queue\JobMarks;

/** Keeps what its mark said while it ran, for the test to look at. */
final class LooksAtItsMark implements ShouldQueue
{
    use Dispatchable, Queueable;

    /** @var array<string, mixed>|null */
    public static ?array $seen = null;

    /** @var list<string> */
    public static array $files = [];

    public function handle(JobMarks $marks): void
    {
        DB::select('select 1');
        self::$files = array_map('basename', glob($marks->directory().'/*') ?: []);
        $file = $marks->directory().'/'.$marks->token().'.json';
        self::$seen = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    }
}
