<?php
// src/Auth/TokenService.php

declare(strict_types=1);

namespace Simak\Auth;

use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

/**
 * Issues and validates access tokens, and handles opaque refresh tokens.
 */
final class TokenService
{
    private const ALGORITHM = 'HS256';

    private string $secret;
    private string $issuer;
    private string $audience;
    private int $accessTtl;

    public function __construct()
    {
        if (!function_exists('simak_config')) {
            require_once dirname(__DIR__, 2) . '/config/config.php';
        }

        $this->secret = (string) simak_config('jwt.secret');
        $this->issuer = (string) simak_config('jwt.issuer');
        $this->audience = (string) simak_config('jwt.audience');
        $this->accessTtl = (int) simak_config('jwt.access_ttl');
    }

    /**
     * Create a signed access token for a user session.
     * Role and zone are intentionally excluded; they must be read from the database.
     */
    public function issueAccessToken(array $user, string $sessionId): string
    {
        $userId = $user['id'] ?? null;
        if (!is_int($userId) && !(is_string($userId) && ctype_digit($userId))) {
            throw new TokenException('A valid user id is required.');
        }

        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            throw new TokenException('A session id is required.');
        }

        $now = time();
        $payload = [
            'iss' => $this->issuer,
            'aud' => $this->audience,
            'sub' => (int) $userId,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $this->accessTtl,
            'jti' => bin2hex(random_bytes(16)),
            'sid' => $sessionId,
        ];

        return JWT::encode($payload, $this->secret, self::ALGORITHM);
    }

    /**
     * Verify the signature, issuer, audience, expiry, and required claims.
     * Returns the validated claims, or throws TokenException.
     */
    public function validateAccessToken(string $jwt): array
    {
        $jwt = trim($jwt);
        if ($jwt === '') {
            throw new TokenException('Access token is missing.');
        }

        try {
            $payload = JWT::decode($jwt, new Key($this->secret, self::ALGORITHM));
        } catch (ExpiredException $e) {
            throw new TokenException('Access token has expired.', 0, $e);
        } catch (Throwable $e) {
            throw new TokenException('Access token is invalid.', 0, $e);
        }

        $claims = (array) $payload;

        if (!is_string($claims['iss'] ?? null) || !hash_equals($this->issuer, $claims['iss'])) {
            throw new TokenException('Access token issuer is invalid.');
        }

        if (!$this->hasAudience($claims['aud'] ?? null, $this->audience)) {
            throw new TokenException('Access token audience is invalid.');
        }

        if (!is_int($claims['sub'] ?? null) || $claims['sub'] <= 0) {
            throw new TokenException('Access token subject is invalid.');
        }

        foreach (['iat', 'nbf', 'exp'] as $claim) {
            if (!is_int($claims[$claim] ?? null)) {
                throw new TokenException('Access token ' . $claim . ' claim is invalid.');
            }
        }

        if (!is_string($claims['jti'] ?? null) || $claims['jti'] === '') {
            throw new TokenException('Access token jti claim is invalid.');
        }

        if (!is_string($claims['sid'] ?? null) || $claims['sid'] === '') {
            throw new TokenException('Access token sid claim is invalid.');
        }

        return [
            'iss' => $claims['iss'],
            'aud' => $claims['aud'],
            'sub' => $claims['sub'],
            'iat' => $claims['iat'],
            'nbf' => $claims['nbf'],
            'exp' => $claims['exp'],
            'jti' => $claims['jti'],
            'sid' => $claims['sid'],
        ];
    }

    /**
     * Generate a cryptographically secure opaque refresh token.
     */
    public function generateRefreshToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Hash a refresh token for database storage.
     */
    public function hashRefreshToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Accept a string audience or an array of audiences.
     */
    private function hasAudience(mixed $aud, string $expected): bool
    {
        if (is_string($aud)) {
            return hash_equals($expected, $aud);
        }

        if (is_array($aud)) {
            foreach ($aud as $value) {
                if (is_string($value) && hash_equals($expected, $value)) {
                    return true;
                }
            }
        }

        return false;
    }
}
