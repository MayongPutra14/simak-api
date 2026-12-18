<?php
// src/Auth/SessionService.php

declare(strict_types=1);

namespace Simak\Auth;

use PDO;
use Throwable;

/**
 * Creates, validates, rotates, and revokes backend sessions.
 * All timestamps are stored and compared in UTC.
 */
final class SessionService
{
    private const GRACE_WINDOW_SECONDS = 5;

    private PDO $pdo;
    private TokenService $tokens;
    private int $refreshTtl;

    public function __construct(PDO $pdo, TokenService $tokens)
    {
        if (!function_exists('simak_config')) {
            require_once dirname(__DIR__, 2) . '/config/config.php';
        }

        $this->pdo = $pdo;
        $this->tokens = $tokens;
        $this->refreshTtl = (int) simak_config('jwt.refresh_ttl');
    }

    /**
     * Create a new session for a user and return its identifiers.
     */
    public function createSession(int $userId, ?string $userAgent = null): array
    {
        if ($userId <= 0) {
            throw new SessionException(SessionException::INVALID, 'A valid user id is required.');
        }

        $userAgent = $userAgent !== null ? substr(trim($userAgent), 0, 500) : null;
        if ($userAgent === '') {
            $userAgent = null;
        }

        $sessionId = bin2hex(random_bytes(16));
        $refreshToken = $this->tokens->generateRefreshToken();
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $this->refreshTtl);

        $stmt = $this->pdo->prepare(
            'INSERT INTO user_sessions
                (user_id, session_id, refresh_token_hash, expires_at, created_at, user_agent)
             VALUES
                (:user_id, :session_id, :refresh_token_hash, :expires_at, UTC_TIMESTAMP(), :user_agent)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'session_id' => $sessionId,
            'refresh_token_hash' => $this->tokens->hashRefreshToken($refreshToken),
            'expires_at' => $expiresAt,
            'user_agent' => $userAgent,
        ]);

        return [
            'sessionId' => $sessionId,
            'refreshToken' => $refreshToken,
            'expiresAt' => $expiresAt,
        ];
    }

    /**
     * Validate an active session and return its metadata plus user role/zone.
     */
    public function validateSession(string $sessionId): array
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            throw new SessionException(SessionException::INVALID, 'Session id is missing.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT s.session_id, s.user_id, s.expires_at, s.revoked_at, s.created_at, s.last_used_at, s.user_agent,
                    u.id AS user_exists_id, u.role, u.zona,
                    (s.expires_at <= UTC_TIMESTAMP()) AS is_expired
             FROM user_sessions s
             LEFT JOIN users u ON u.id = s.user_id
             WHERE s.session_id = :session_id
             LIMIT 1'
        );
        $stmt->execute(['session_id' => $sessionId]);
        $row = $stmt->fetch();

        if (!$row) {
            throw new SessionException(SessionException::INVALID, 'Session not found.');
        }

        if ($row['revoked_at'] !== null) {
            throw new SessionException(SessionException::REVOKED, 'Session has been revoked.');
        }

        if ((int) $row['is_expired'] === 1) {
            throw new SessionException(SessionException::EXPIRED, 'Session has expired.');
        }

        if ($row['user_exists_id'] === null) {
            throw new SessionException(SessionException::INVALID, 'Session user no longer exists.');
        }

        return [
            'sessionId' => $row['session_id'],
            'userId' => (int) $row['user_id'],
            'role' => $row['role'],
            'zona' => $row['zona'],
            'expiresAt' => $row['expires_at'],
            'lastUsedAt' => $row['last_used_at'],
            'userAgent' => $row['user_agent'],
        ];
    }

    /**
     * Rotate a refresh token inside a transaction and return the new token.
     * Reused tokens from outside the grace window revoke the session.
     */
    public function rotateRefreshToken(string $rawToken): array
    {
        $rawToken = trim($rawToken);
        if ($rawToken === '') {
            throw new SessionException(SessionException::INVALID, 'Refresh token is missing.');
        }

        $tokenHash = $this->tokens->hashRefreshToken($rawToken);

        $this->pdo->beginTransaction();
        try {
            $session = $this->lockSessionByHash($tokenHash);

            if ($session !== null) {
                $result = $this->performRotation($session, $tokenHash);
                $this->pdo->commit();
                return $result;
            }

            $history = $this->findHistoryByHash($tokenHash);
            if ($history === null) {
                throw new SessionException(SessionException::INVALID, 'Refresh token is invalid.');
            }

            if ((int) $history['is_recent'] === 1) {
                // Duplicate refresh inside the grace window: reject without revoking.
                $this->pdo->rollBack();
                throw new SessionException(SessionException::REUSED, 'Refresh token was already used.');
            }

            $this->revokeBySessionId($history['session_id']);
            $this->pdo->commit();
            throw new SessionException(SessionException::REUSED, 'Refresh token reuse detected.');
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Revoke a session by its session id. Returns true when newly revoked.
     */
    public function revokeSession(string $sessionId): bool
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE user_sessions
             SET revoked_at = UTC_TIMESTAMP()
             WHERE session_id = :session_id AND revoked_at IS NULL'
        );
        $stmt->execute(['session_id' => $sessionId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Revoke the session that currently owns a raw refresh token.
     */
    public function revokeByRefreshToken(string $rawToken): bool
    {
        $rawToken = trim($rawToken);
        if ($rawToken === '') {
            return false;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE user_sessions
             SET revoked_at = UTC_TIMESTAMP()
             WHERE refresh_token_hash = :refresh_token_hash AND revoked_at IS NULL'
        );
        $stmt->execute(['refresh_token_hash' => $this->tokens->hashRefreshToken($rawToken)]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Lock an active session by current token hash.
     */
    private function lockSessionByHash(string $tokenHash): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, session_id, expires_at, revoked_at, user_agent,
                    (expires_at <= UTC_TIMESTAMP()) AS is_expired
             FROM user_sessions
             WHERE refresh_token_hash = :token_hash
             LIMIT 1
             FOR UPDATE'
        );
        $stmt->execute(['token_hash' => $tokenHash]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /**
     * Rotate the session row and record the previous token hash.
     */
    private function performRotation(array $session, string $oldTokenHash): array
    {
        if ($session['revoked_at'] !== null) {
            throw new SessionException(SessionException::REVOKED, 'Session has been revoked.');
        }

        if ((int) $session['is_expired'] === 1) {
            throw new SessionException(SessionException::EXPIRED, 'Session has expired.');
        }

        $userStmt = $this->pdo->prepare('SELECT id, role, zona FROM users WHERE id = :id LIMIT 1');
        $userStmt->execute(['id' => $session['user_id']]);
        $user = $userStmt->fetch();

        if (!$user) {
            throw new SessionException(SessionException::INVALID, 'Session user no longer exists.');
        }

        $newToken = $this->tokens->generateRefreshToken();
        $newHash = $this->tokens->hashRefreshToken($newToken);

        $historyStmt = $this->pdo->prepare(
            'INSERT INTO refresh_token_history (session_id, token_hash, used_at)
             VALUES (:session_id, :token_hash, UTC_TIMESTAMP())'
        );
        $historyStmt->execute([
            'session_id' => $session['session_id'],
            'token_hash' => $oldTokenHash,
        ]);

        $updateStmt = $this->pdo->prepare(
            'UPDATE user_sessions
             SET refresh_token_hash = :refresh_token_hash, last_used_at = UTC_TIMESTAMP()
             WHERE id = :id AND revoked_at IS NULL'
        );
        $updateStmt->execute([
            'refresh_token_hash' => $newHash,
            'id' => $session['id'],
        ]);

        return [
            'sessionId' => $session['session_id'],
            'userId' => (int) $session['user_id'],
            'role' => $user['role'],
            'zona' => $user['zona'],
            'refreshToken' => $newToken,
            'expiresAt' => $session['expires_at'],
            'userAgent' => $session['user_agent'],
        ];
    }

    /**
     * Find a previously rotated token hash and whether it is still in the grace window.
     */
    private function findHistoryByHash(string $tokenHash): ?array
    {
        $grace = self::GRACE_WINDOW_SECONDS;

        $stmt = $this->pdo->prepare(
            'SELECT session_id,
                    (used_at >= UTC_TIMESTAMP() - INTERVAL ' . $grace . ' SECOND) AS is_recent
             FROM refresh_token_history
             WHERE token_hash = :token_hash
             ORDER BY id DESC
             LIMIT 1'
        );
        $stmt->execute(['token_hash' => $tokenHash]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /**
     * Revoke the session tied to a reused token.
     */
    private function revokeBySessionId(string $sessionId): void
    {
        $lockStmt = $this->pdo->prepare(
            'SELECT id FROM user_sessions WHERE session_id = :session_id LIMIT 1 FOR UPDATE'
        );
        $lockStmt->execute(['session_id' => $sessionId]);
        $row = $lockStmt->fetch();

        if (!$row) {
            return;
        }

        $revokeStmt = $this->pdo->prepare(
            'UPDATE user_sessions
             SET revoked_at = UTC_TIMESTAMP()
             WHERE id = :id AND revoked_at IS NULL'
        );
        $revokeStmt->execute(['id' => $row['id']]);
    }
}
