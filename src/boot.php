<?php

declare(strict_types=1);

use MyBeast\Errors\Laravel\Capture\Headroom;

/*
 * Loaded by Composer's autoloader, before the app boots (composer.json, `autoload.files`). One line, and it must
 * stay that small: it runs in every process that loads the autoloader, whether the SDK is on or not. See
 * Capture\Headroom for why it cannot wait for the service provider.
 */
Headroom::watch();
