<?php

declare(strict_types=1);

namespace FastForward\Changelog\GitHub;

use RuntimeException;

/** @internal Distinguishes a measured response overflow from any other transport failure. */
final class GitPackResponseLimitException extends RuntimeException
{
    /** Reports the byte limit without retaining request or response data. */
    public function __construct()
    {
        parent::__construct('Git object acquisition exceeded its response limit.');
    }
}
