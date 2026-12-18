<?php
// src/Auth/SessionException.php

declare(strict_types=1);

namespace Simak\Auth;

use RuntimeException;
use Throwable;

/**
 * Raised when a session or refresh token fails validation.
 */
final class SessionException extends RuntimeException
{
    public const INVALID = 'invalid';
    public const EXPIRED = 'expired';
    public const REVOKED = 'revoked';
    public const REUSED = 'reused';

    private string $reason;

    public function __construct(string $reason, string $message = '', ?Throwable $previous = null)
    {
        $this->reason = $reason;
        parent::__construct($message !== '' ? $message : 'Session is ' . $reason . '.', 0, $previous);
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
