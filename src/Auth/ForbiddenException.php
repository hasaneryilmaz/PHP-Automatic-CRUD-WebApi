<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Auth;

use RuntimeException;

/**
 * Thrown when an authenticated token lacks permission for a requested resource.
 */
final class ForbiddenException extends RuntimeException
{
}
