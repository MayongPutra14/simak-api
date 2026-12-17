<?php
use Simak\Auth\AuthCookie;
use Simak\Auth\CsrfService;
use Simak\Auth\SessionService;
use Simak\Auth\TokenService;

// SHARED HTTP SECURITY (CORS, headers, preflight)
$httpSecurityProfile = 'logout';
require_once __DIR__ . '/http.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  header('Allow: POST, OPTIONS');
  http_response_code(405);
  echo json_encode([
    "status" => "failed",
    "status_code" => "Method Not Allowed",
    "message" => "Metode tidak diizinkan"
  ]);
  exit();
}

require_once __DIR__ . '/koneksi.php'; // also loads config/config.php
require_once __DIR__ . '/auth.php';    // legacy PHP session (temporary)

$csrf = new CsrfService();
if (!$csrf->verify()) {
  error_log('[logout] csrf rejected');
  http_response_code(401);
  echo json_encode([
    "status" => "failed",
    "status_code" => "Unauthorized",
    "message" => "Permintaan tidak valid"
  ]);
  exit();
}

// Revoke the session tied to the refresh cookie, if one matches.
$refreshToken = AuthCookie::getRefreshToken();
if ($refreshToken !== null) {
  try {
    $sessions = new SessionService($conn, new TokenService());
    if ($sessions->revokeByRefreshToken($refreshToken)) {
      error_log('[security] session revoked');
    }
  } catch (Throwable $e) {
    error_log('[logout] session revoke failed: ' . $e->getMessage());
  }
}

AuthCookie::clearRefreshToken();
$csrf->clearCookie();

// Drop the legacy PHP session when the request carries its cookie.
if (isset($_COOKIE[session_name()])) {
  startApiSession();
  $_SESSION = [];
  if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
      'expires' => time() - 3600,
      'path' => $params['path'],
      'secure' => $params['secure'],
      'httponly' => $params['httponly'],
      'samesite' => $params['samesite'],
    ]);
  }
  session_destroy();
}

error_log('[security] logout');

echo json_encode([
  "status" => "success",
  "message" => "Logout berhasil",
]);
