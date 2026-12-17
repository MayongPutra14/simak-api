<?php
// src/Auth/AuthCookie.php

declare(strict_types=1);

namespace Simak\Auth;

/**
 * Sends and clears the HttpOnly refresh token cookie.
 * No Expires/Max-Age is set, so the browser treats it as a session cookie.
 */
final class AuthCookie
{
    public const COOKIE_NAME = 'simak_refresh';

    public static function setRefreshToken(string $token): void
    {
        self::send($token, null);
    }

    public static function clearRefreshToken(): void
    {
        self::send('', time() - 3600);
    }

    private static function send(string $value, ?int $expires): void
    {
        if (!function_exists('simak_config')) {
            require_once dirname(__DIR__, 2) . '/config/config.php';
        }

        $options = [
            'path' => (string) simak_config('cookie.path', '/'),
            'secure' => (bool) simak_config('cookie.secure', true),
            'httponly' => true,
            'samesite' => (string) simak_config('cookie.samesite', 'Lax'),
        ];

        if ($expires !== null) {
            $options['expires'] = $expires;
        }

        setcookie(self::COOKIE_NAME, $value, $options);
    }
}
