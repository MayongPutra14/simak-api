<?php
// src/Auth/TokenException.php

declare(strict_types=1);

namespace Simak\Auth;

use RuntimeException;

/**
 * Raised when a token is missing, malformed, expired, or otherwise invalid.
 */
final class TokenException extends RuntimeException
{
}
