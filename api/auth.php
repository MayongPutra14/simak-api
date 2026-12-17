<?php
// api/auth.php
// Compatibility bridge from legacy session helpers to the auth middleware.
// Legacy PHP session support is removed in Phase 8.

require_once __DIR__ . '/../config/config.php';

use Simak\Auth\AuthMiddleware;

/**
 * Start the legacy PHP session with deployment-aware cookie settings.
 */
function startApiSession(): void
{
  if (session_status() === PHP_SESSION_ACTIVE) {
    return;
  }

  $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? '') === '443')
    || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

  session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => $isHttps ? 'None' : 'Lax',
  ]);

  session_start();
}

/**
 * Resolve the authenticated user through the auth middleware.
 * Returns the legacy user shape used by existing controllers, or null.
 *
 * @return array{id:int,nama_lengkap:string,role:?string,zona:?string}|null
 */
function getAuthenticatedUser(PDO $conn): ?array
{
  $context = (new AuthMiddleware($conn))->authenticate();

  if ($context === null) {
    return null;
  }

  return [
    'id' => $context['userId'],
    'nama_lengkap' => $context['fullName'],
    'role' => $context['role'],
    'zona' => $context['zone'],
  ];
}
