<?php
// src/Http/HttpSecurity.php

declare(strict_types=1);

namespace Simak\Http;

/**
 * Central CORS allowlist, preflight, security headers, and HTTPS enforcement.
 */
final class HttpSecurity
{
    private const PROFILES = [
        'api' => [
            'methods' => ['GET', 'POST', 'OPTIONS'],
            'headers' => ['Content-Type', 'Authorization', 'X-Requested-With'],
            'content_type' => 'application/json; charset=UTF-8',
        ],
        'login' => [
            'methods' => ['POST', 'GET', 'OPTIONS'],
            'headers' => ['Content-Type', 'Authorization', 'X-Requested-With'],
            'content_type' => 'application/json',
        ],
        'register' => [
            'methods' => ['POST', 'GET', 'OPTIONS'],
            'headers' => ['Content-Type', 'Authorization', 'X-Requested-With'],
            'content_type' => 'application/json',
        ],
        'refresh' => [
            'methods' => ['POST', 'OPTIONS'],
            'headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'X-CSRF-Token'],
            'content_type' => 'application/json',
        ],
        'logout' => [
            'methods' => ['POST', 'OPTIONS'],
            'headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'X-CSRF-Token'],
            'content_type' => 'application/json',
        ],
        'check-auth' => [
            'methods' => ['GET', 'OPTIONS'],
            'headers' => ['Content-Type', 'Authorization', 'X-Requested-With'],
            'content_type' => 'application/json',
        ],
    ];

    private const AUTH_PROFILES = ['login', 'register', 'refresh', 'logout', 'check-auth'];

    /**
     * Apply CORS, security headers, HTTPS guard, and handle preflight.
     */
    public static function apply(string $profile): void
    {
        if (!function_exists('simak_config')) {
            require_once dirname(__DIR__, 2) . '/config/config.php';
        }

        $settings = self::PROFILES[$profile] ?? null;
        if ($settings === null) {
            self::fail(500, 'Internal Server Error', 'Konfigurasi keamanan HTTP tidak valid.');
        }

        header('Content-Type: ' . $settings['content_type']);
        self::sendSecurityHeaders();
        header('Vary: Origin');

        $origin = self::requestOrigin();
        $originAllowed = $origin !== null
            && in_array($origin, (array) simak_config('cors.origins', []), true);

        if ($origin !== null && !$originAllowed) {
            self::fail(403, 'Forbidden', 'Origin tidak diizinkan.');
        }

        if ($originAllowed) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Credentials: true');
        }

        if (
            in_array($profile, self::AUTH_PROFILES, true)
            && simak_config('app.env') === 'production'
            && !self::isHttps()
        ) {
            self::fail(403, 'Forbidden', 'HTTPS diperlukan untuk endpoint ini.');
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
            if ($originAllowed) {
                header('Access-Control-Allow-Methods: ' . implode(', ', $settings['methods']));
                header('Access-Control-Allow-Headers: ' . implode(', ', $settings['headers']));
            }
            http_response_code(200);
            exit;
        }
    }

    private static function sendSecurityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        header('X-Frame-Options: DENY');

        if (simak_config('app.env') === 'production' && self::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    private static function requestOrigin(): ?string
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;

        return is_string($origin) && trim($origin) !== '' ? trim($origin) : null;
    }

    private static function isHttps(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';
        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }

        if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }

        $scheme = $_SERVER['REQUEST_SCHEME'] ?? '';
        if (is_string($scheme) && strtolower($scheme) === 'https') {
            return true;
        }

        $forwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
        if (is_string($forwardedProto) && $forwardedProto !== '') {
            $first = strtolower(trim(explode(',', $forwardedProto)[0]));
            if ($first === 'https') {
                return true;
            }
        }

        return false;
    }

    private static function fail(int $statusCode, string $statusText, string $message): void
    {
        http_response_code($statusCode);
        echo json_encode([
            'status' => 'failed',
            'status_code' => $statusText,
            'message' => $message,
        ]);
        exit;
    }
}
