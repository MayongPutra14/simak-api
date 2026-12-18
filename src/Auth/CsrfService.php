<?php
// src/Auth/CsrfService.php

declare(strict_types=1);

namespace Simak\Auth;

/**
 * Signed double-submit CSRF protection for cookie-authenticated endpoints.
 * The cookie is readable by the frontend; the request must echo the token in the CSRF header.
 */
final class CsrfService
{
    public const COOKIE_NAME = 'simak_csrf';
    public const HEADER_NAME = 'X-CSRF-Token';

    private string $secret;

    public function __construct()
    {
        if (!function_exists('simak_config')) {
            require_once dirname(__DIR__, 2) . '/config/config.php';
        }

        $this->secret = (string) simak_config('jwt.secret');
    }

    /**
     * Issue a new CSRF token, set the cookie, and return the token.
     */
    public function issue(): string
    {
        $nonce = bin2hex(random_bytes(16));
        $token = $nonce . '.' . $this->sign($nonce);

        setcookie(self::COOKIE_NAME, $token, [
            'path' => (string) simak_config('cookie.path', '/'),
            'secure' => (bool) simak_config('cookie.secure', true),
            'httponly' => false,
            'samesite' => (string) simak_config('cookie.samesite', 'Lax'),
        ]);

        return $token;
    }

    public function clearCookie(): void
    {
        setcookie(self::COOKIE_NAME, '', [
            'expires' => time() - 3600,
            'path' => (string) simak_config('cookie.path', '/'),
            'secure' => (bool) simak_config('cookie.secure', true),
            'httponly' => false,
            'samesite' => (string) simak_config('cookie.samesite', 'Lax'),
        ]);
    }

    /**
     * Check header/cookie match, token signature, and trusted request origin.
     */
    public function verify(): bool
    {
        $header = $this->headerValue();
        $cookie = $_COOKIE[self::COOKIE_NAME] ?? '';

        if (!is_string($header) || !is_string($cookie) || $header === '' || $cookie === '') {
            return false;
        }

        if (!hash_equals($cookie, $header)) {
            return false;
        }

        $parts = explode('.', $cookie);
        if (count($parts) !== 2 || $parts[0] === '') {
            return false;
        }

        if (!hash_equals($this->sign($parts[0]), $parts[1])) {
            return false;
        }

        return $this->isTrustedOrigin();
    }

    private function sign(string $nonce): string
    {
        return hash_hmac('sha256', 'csrf:' . $nonce, $this->secret);
    }

    private function headerValue(): string
    {
        $value = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

        if ($value === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $header) {
                if (strcasecmp($name, self::HEADER_NAME) === 0) {
                    return (string) $header;
                }
            }
        }

        return is_string($value) ? $value : '';
    }

    /**
     * Require Origin and/or Referer to match the configured frontend origins.
     */
    private function isTrustedOrigin(): bool
    {
        $allowed = (array) simak_config('cors.origins', []);
        $candidates = [];

        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if (is_string($origin) && $origin !== '') {
            $candidates[] = $origin;
        }

        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        if (is_string($referer) && $referer !== '') {
            $parts = parse_url($referer);
            if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
                $port = isset($parts['port']) ? ':' . $parts['port'] : '';
                $candidates[] = $parts['scheme'] . '://' . $parts['host'] . $port;
            }
        }

        if ($candidates === []) {
            return false;
        }

        foreach ($candidates as $candidate) {
            if (!in_array($candidate, $allowed, true)) {
                return false;
            }
        }

        return true;
    }
}
