<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Transport;

use RuntimeException;

/**
 * The service took no package list with a release (413, or 422 about `packages`): nothing was marked, and the
 * release is said live again without it (schemas/v1/release.schema.json).
 */
final class PackagesRefused extends RuntimeException {}
