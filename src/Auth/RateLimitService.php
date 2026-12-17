<?php
// src/Auth/RateLimitService.php

declare(strict_types=1);

namespace Simak\Auth;

use PDO;
use Throwable;

/**
 * Database-backed temporary throttling for failed logins (account + IP).
 * Never locks permanently; block duration doubles per consecutive block and is capped.
 */
final class RateLimitService
{
    private const WINDOW_SECONDS = 900;
    private const MAX_BLOCK_SECONDS = 900;
    private const BLOCK_COUNT_RESET_SECONDS = 86400;
    private const LIMITS = [
        'account' => ['limit' => 5, 'base_block' => 30],
        'ip' => ['limit' => 15, 'base_block' => 30],
    ];

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Seconds until the caller may retry, or null when not blocked.
     */
    public function retryAfterSeconds(string $account, string $ip): ?int
    {
        $remaining = 0;

        foreach ($this->keys($account, $ip) as $scope => $hash) {
            $stmt = $this->pdo->prepare(
                'SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), blocked_until) AS remaining
                 FROM login_rate_limits
                 WHERE scope = :scope AND identifier_hash = :hash AND blocked_until > UTC_TIMESTAMP()
                 LIMIT 1'
            );
            $stmt->execute(['scope' => $scope, 'hash' => $hash]);
            $value = $stmt->fetchColumn();

            if ($value !== false && $value !== null) {
                $remaining = max($remaining, (int) $value);
            }
        }

        return $remaining > 0 ? $remaining : null;
    }

    /**
     * Record one failed attempt for both the account and IP scopes.
     */
    public function recordFailure(string $account, string $ip): void
    {
        foreach ($this->keys($account, $ip) as $scope => $hash) {
            $this->recordScopeFailure($scope, $hash);
        }
    }

    /**
     * Clear throttling for an account after a successful login.
     */
    public function resetAccount(string $account): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM login_rate_limits WHERE scope = :scope AND identifier_hash = :hash'
        );
        $stmt->execute([
            'scope' => 'account',
            'hash' => $this->keys($account, '')['account'],
        ]);
    }

    private function recordScopeFailure(string $scope, string $hash): void
    {
        $now = time();
        $limit = self::LIMITS[$scope]['limit'];
        $baseBlock = self::LIMITS[$scope]['base_block'];

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT failed_count, block_count, window_started_at, blocked_until, updated_at
                 FROM login_rate_limits
                 WHERE scope = :scope AND identifier_hash = :hash
                 LIMIT 1
                 FOR UPDATE'
            );
            $stmt->execute(['scope' => $scope, 'hash' => $hash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $failed = 0;
            $blockCount = 0;
            $windowStarted = $now;
            $blockedUntil = 0;

            if ($row !== false) {
                $failed = (int) $row['failed_count'];
                $blockCount = (int) $row['block_count'];
                $windowStarted = (int) strtotime($row['window_started_at'] . ' UTC');
                $blockedUntil = $row['blocked_until'] !== null
                    ? (int) strtotime($row['blocked_until'] . ' UTC')
                    : 0;
                $updatedAt = (int) strtotime($row['updated_at'] . ' UTC');

                if ($blockedUntil <= $now) {
                    if ($updatedAt <= $now - self::BLOCK_COUNT_RESET_SECONDS) {
                        $blockCount = 0;
                    }
                    if ($windowStarted <= $now - self::WINDOW_SECONDS) {
                        $failed = 0;
                        $windowStarted = $now;
                    }
                    $blockedUntil = 0;
                }
            }

            $failed++;
            if ($failed >= $limit) {
                $blockCount++;
                $blockedUntil = $now + min($baseBlock * (2 ** ($blockCount - 1)), self::MAX_BLOCK_SECONDS);
                $failed = 0;
                $windowStarted = $now;
            }

            $save = $this->pdo->prepare(
                'INSERT INTO login_rate_limits
                    (scope, identifier_hash, failed_count, block_count, window_started_at, blocked_until, updated_at)
                 VALUES
                    (:scope, :hash, :failed, :blocks, :window, :blocked, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE
                    failed_count = VALUES(failed_count),
                    block_count = VALUES(block_count),
                    window_started_at = VALUES(window_started_at),
                    blocked_until = VALUES(blocked_until),
                    updated_at = UTC_TIMESTAMP()'
            );
            $save->execute([
                'scope' => $scope,
                'hash' => $hash,
                'failed' => $failed,
                'blocks' => $blockCount,
                'window' => gmdate('Y-m-d H:i:s', $windowStarted),
                'blocked' => $blockedUntil > 0 ? gmdate('Y-m-d H:i:s', $blockedUntil) : null,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Hashed identifiers; raw account or IP values are never stored.
     */
    private function keys(string $account, string $ip): array
    {
        return [
            'account' => hash('sha256', 'account:' . strtolower(trim($account))),
            'ip' => hash('sha256', 'ip:' . trim($ip)),
        ];
    }
}
