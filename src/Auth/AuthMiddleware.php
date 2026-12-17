<?php
// src/Auth/AuthMiddleware.php

declare(strict_types=1);

namespace Simak\Auth;

use PDO;
use Throwable;

/**
 * Centralized request authentication and authorization guards.
 * Identity always comes from the access token session and the users table.
 */
final class AuthMiddleware
{
    private static ?array $current = null;

    private PDO $pdo;
    private TokenService $tokens;
    private SessionService $sessions;

    public function __construct(PDO $pdo, ?TokenService $tokens = null)
    {
        if (!function_exists('simak_config')) {
            require_once dirname(__DIR__, 2) . '/config/config.php';
        }

        $this->pdo = $pdo;
        $this->tokens = $tokens ?? new TokenService();
        $this->sessions = new SessionService($pdo, $this->tokens);
    }

    /**
     * Authenticated context resolved for the current request, if any.
     *
     * @return array{userId:int,fullName:string,portionNumber:?string,role:?string,zone:?string,sessionId:?string,photoUrl:?string,isCompleted:bool}|null
     */
    public static function current(): ?array
    {
        return self::$current;
    }

    /**
     * Validate the Bearer token and active session, then load fresh user data.
     * Returns null when authentication fails. Bearer tokens never fall back.
     *
     * @return array{userId:int,fullName:string,portionNumber:?string,role:?string,zone:?string,sessionId:?string,photoUrl:?string,isCompleted:bool}|null
     */
    public function authenticate(): ?array
    {
        if (self::$current !== null) {
            return self::$current;
        }

        $header = $this->readAuthorizationHeader();

        if ($header !== null) {
            // 1. any Authorization header is authoritative; never fall back to legacy session
            $token = $this->parseBearerToken($header);
            $context = $token !== null ? $this->resolveBearer($token) : null;
        } elseif ((bool) simak_config('auth.legacy_session_fallback', false)) {
            // 2. temporary PHPSESSID bridge while the frontend migrates
            $context = $this->resolveLegacySession();
        } else {
            $context = null;
        }

        if ($context === null) {
            return null;
        }

        self::$current = $context;

        return $context;
    }

    /**
     * Require authentication; emit 401 when missing, invalid, expired, or revoked.
     */
    public function requireAuth(): array
    {
        try {
            $context = $this->authenticate();
        } catch (Throwable $e) {
            error_log('[auth] verification failed: ' . $e->getMessage());
            $this->reject(500, 'Internal Server Error', 'Gagal memverifikasi sesi login.');
        }

        if ($context === null) {
            error_log('[security] authentication rejected');
            $this->reject(401, 'Unauthorized', 'Sesi login tidak valid, silakan login kembali.');
        }

        return $context;
    }

    /**
     * Require one of the allowed roles; emit 403 when authenticated but denied.
     *
     * @param string|string[] $roles
     */
    public function requireRole($roles, string $message = 'Anda tidak memiliki akses ke endpoint ini.'): array
    {
        $context = $this->requireAuth();
        $allowed = is_array($roles) ? $roles : [$roles];

        if (!in_array($context['role'], $allowed, true)) {
            error_log('[auth] rejected: role not allowed');
            error_log('[security] authorization denied: role');
            $this->reject(403, 'Forbidden', $message);
        }

        return $context;
    }

    /**
     * Require a leader context with an assigned zone; emit 403 when missing.
     */
    public function requireLeaderZone(string $message = 'Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.'): array
    {
        $context = $this->requireRole('leader', 'Endpoint ini hanya dapat diakses oleh leader.');
        $zone = trim((string) ($context['zone'] ?? ''));

        if ($zone === '') {
            error_log('[auth] rejected: leader zone missing');
            error_log('[security] authorization denied: zone');
            $this->reject(403, 'Forbidden', $message);
        }

        $context['zone'] = strtoupper($zone);

        return $context;
    }

    /**
     * Emit the standard JSON error response and stop the request.
     */
    public function reject(int $statusCode, string $statusText, string $message): void
    {
        http_response_code($statusCode);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
        }

        echo json_encode([
            'status' => 'failed',
            'status_code' => $statusText,
            'message' => $message,
        ]);
        exit();
    }

    private function resolveBearer(string $token): ?array
    {
        try {
            $claims = $this->tokens->validateAccessToken($token);
            $session = $this->sessions->validateSession($claims['sid']);
        } catch (TokenException | SessionException $e) {
            error_log('[auth] rejected: ' . $e->getMessage());
            return null;
        }

        if ($session['userId'] !== $claims['sub']) {
            error_log('[auth] rejected: session subject mismatch');
            return null;
        }

        $user = $this->loadUser($session['userId']);
        if ($user === null) {
            error_log('[auth] rejected: user not found');
            return null;
        }

        return $this->buildContext($user, $session['sessionId']);
    }

    /**
     * Temporary fallback for legacy PHPSESSID flows during Phases 4-7.
     */
    private function resolveLegacySession(): ?array
    {
        if (!function_exists('startApiSession')) {
            require_once dirname(__DIR__, 2) . '/api/auth.php';
        }

        try {
            startApiSession();
        } catch (Throwable $e) {
            error_log('[auth] legacy session failed: ' . $e->getMessage());
            return null;
        }

        $userId = $_SESSION['user_id'] ?? null;
        if (!is_numeric($userId) || (int) $userId <= 0) {
            return null;
        }

        $user = $this->loadUser((int) $userId);
        if ($user === null) {
            unset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['zona']);
            return null;
        }

        $_SESSION['role'] = $user['role'];
        $_SESSION['zona'] = $user['zona'];

        return $this->buildContext($user, null);
    }

    private function loadUser(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, nama_lengkap, nomor_porsi, role, zona, gambar, is_completed FROM users WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        return $user ?: null;
    }

    private function buildContext(array $user, ?string $sessionId): array
    {
        return [
            'userId' => (int) $user['id'],
            'fullName' => (string) $user['nama_lengkap'],
            'portionNumber' => $user['nomor_porsi'],
            'role' => $user['role'],
            'zone' => $user['zona'],
            'sessionId' => $sessionId,
            'photoUrl' => $user['gambar'],
            'isCompleted' => (bool) $user['is_completed'],
        ];
    }

    private function readAuthorizationHeader(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    $header = (string) $value;
                    break;
                }
            }
        }

        if (!is_string($header)) {
            return null;
        }

        $header = trim($header);

        return $header === '' ? null : $header;
    }

    private function parseBearerToken(string $header): ?string
    {
        if (!preg_match('/^Bearer\s+(\S+)$/i', trim($header), $matches)) {
            return null;
        }

        return $matches[1];
    }
}
