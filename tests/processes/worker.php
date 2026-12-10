<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use MyBeast\Errors\Laravel\ErrorsServiceProvider;
use Orchestra\Testbench\Foundation\Application;

/*
 * A Laravel app with the SDK on and a database queue, run as a process of its own by DiedJobsTest, because the jobs
 * it runs kill the process they run in: pushes a job (unless "-"), then runs `queue:work --stop-when-empty` with the
 * options given - a worker that starts sweeps what dead workers left.
 *
 *     php worker.php <dir> <job class|-> <retry_after> [queue:work options...]
 */

[, $dir, $job, $retryAfter] = $argv;
$options = array_slice($argv, 4);

require __DIR__.'/../../vendor/autoload.php';

foreach ([
    'MYBEAST_ERRORS_URL' => 'http://127.0.0.1:9/',   // Nothing listens there: a send fails at once.
    'MYBEAST_ERRORS_SECRET' => 'sk_abcdefghijklmnop.0123456789abcdefghijABCDEFGHIJ0123456789abc',
    'MYBEAST_ERRORS_SPOOL_PATH' => $dir.'/spool',
    'MYBEAST_ERRORS_ENVIRONMENT' => 'production',
    'MYBEAST_ERRORS_RELEASE' => 'r-7',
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

$config = $app['config'];
$config->set('logging.channels.single.path', $dir.'/app.log');
$config->set('cache.default', 'array');
$config->set('database.default', 'lab');
$config->set('database.connections.lab', ['driver' => 'sqlite', 'database' => $dir.'/queue.sqlite', 'prefix' => '', 'foreign_key_constraints' => true]);
$config->set('queue.default', 'database');
$config->set('queue.connections.database', ['driver' => 'database', 'connection' => 'lab', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => (int) $retryAfter, 'after_commit' => false]);
$config->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'lab', 'table' => 'failed_jobs']);

if (! is_file($dir.'/queue.sqlite')) {
    touch($dir.'/queue.sqlite');
}

if (! Schema::hasTable('jobs')) {
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    Schema::create('failed_jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });
}

if ($job !== '-') {
    dispatch(new $job);
}

$arguments = ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0];

foreach ($options as $option) {
    [$name, $value] = array_pad(explode('=', $option, 2), 2, true);
    $arguments[$name] = $value;
}

exit($app->make(Kernel::class)->call('queue:work', $arguments));
