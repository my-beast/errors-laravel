<?php

declare(strict_types=1);
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use Orchestra\Testbench\Foundation\Application;

/*
 * A Laravel app with the SDK on that dies of a fatal error, as a PHP-FPM request does - run as a process of its own
 * by FatalErrorsTest, because a fatal error ends the process it happens in.
 *
 *     php -d memory_limit=64M dies.php <spool dir> <log file> <memory|time>
 */

[, $spool, $log, $how] = $argv;

require __DIR__.'/../../vendor/autoload.php';

foreach ([
    'MYBEAST_ERRORS_URL' => 'http://127.0.0.1:9/',   // Nothing listens there: a send fails at once.
    'MYBEAST_ERRORS_SECRET' => 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc',
    'MYBEAST_ERRORS_SPOOL_PATH' => $spool,
    'MYBEAST_ERRORS_ENVIRONMENT' => 'production',
    'MYBEAST_ERRORS_PERFORMANCE' => 'false',
    'LOG_CHANNEL' => 'single',
    'APP_ENV' => 'production',
] as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

$app = Application::create(options: [
    'load_environment_variables' => false,
    'extra' => ['providers' => [ErrorsServiceProvider::class], 'dont-discover' => ['*']],
]);
$app['config']->set('logging.channels.single.path', $log);

if ($how === 'memory') {
    // Many small allocations, as a page listing too many rows makes them: at the end nothing is left but the
    // 32 KB Laravel kept back.
    $rows = [];

    for ($i = 0; ; $i++) {
        $rows[] = ['id' => $i, 'name' => str_repeat('x', 40).$i, 'tags' => [$i, $i + 1]];
    }
}

if ($how === 'time') {
    set_time_limit(1);

    for (; ;) {
        $spin = hash('sha256', (string) mt_rand());
    }
}
