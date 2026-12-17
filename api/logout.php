<?php
use Simak\Auth\AuthCookie;
use Simak\Auth\SessionService;
use Simak\Auth\TokenService;

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

// Credentialed requests cannot use a wildcard origin.
if ($origin !== '') {
  header("Access-Control-Allow-Origin: $origin");
  header('Vary: Origin');
}
header("Access-Control-Allow-Credentials: true");
header("Content-Type: application/json");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(200);
  exit();
}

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

// Revoke the session tied to the refresh cookie, if one matches.
$refreshToken = AuthCookie::getRefreshToken();
if ($refreshToken !== null) {
  try {
    $sessions = new SessionService($conn, new TokenService());
    $sessions->revokeByRefreshToken($refreshToken);
  } catch (Throwable $e) {
    error_log('[logout] session revoke failed: ' . $e->getMessage());
  }
}

AuthCookie::clearRefreshToken();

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

echo json_encode([
  "status" => "success",
  "message" => "Logout berhasil",
]);
