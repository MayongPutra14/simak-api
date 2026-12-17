<?php
use Simak\Auth\AuthCookie;
use Simak\Auth\CsrfService;
use Simak\Auth\SessionException;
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
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-CSRF-Token");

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

function refreshFailed(): void
{
  AuthCookie::clearRefreshToken();
  (new CsrfService())->clearCookie();
  http_response_code(401);
  echo json_encode([
    "status" => "failed",
    "status_code" => "Unauthorized",
    "message" => "Sesi tidak valid atau telah berakhir. Silakan login kembali."
  ]);
  exit();
}

require_once __DIR__ . '/koneksi.php'; // also loads config/config.php

// CSRF is checked before the token is touched, so a rejected request never rotates it.
$csrf = new CsrfService();
if (!$csrf->verify()) {
  error_log('[refresh] csrf rejected');
  refreshFailed();
}

// Token is accepted only from the HttpOnly cookie, never from body or query.
$refreshToken = AuthCookie::getRefreshToken();
if ($refreshToken === null) {
  refreshFailed();
}

try {
  $tokens = new TokenService();
  $sessions = new SessionService($conn, $tokens);

  // Rotation validates active/unexpired session, detects reuse, and swaps the token atomically.
  $rotated = $sessions->rotateRefreshToken($refreshToken);
  // Only the user id and session id go into the token; no role/zone claims.
  $accessToken = $tokens->issueAccessToken(['id' => $rotated['userId']], $rotated['sessionId']);
} catch (SessionException $e) {
  error_log('[refresh] rejected: ' . $e->getReason());
  refreshFailed();
} catch (Throwable $e) {
  error_log('[refresh] failed: ' . $e->getMessage());
  http_response_code(500);
  echo json_encode([
    "status" => "failed",
    "status_code" => "Internal Server Error",
    "message" => "Refresh gagal diproses"
  ]);
  exit();
}

AuthCookie::setRefreshToken($rotated['refreshToken']);
$csrfToken = $csrf->issue();

echo json_encode([
  "status" => "success",
  "message" => "Token refreshed successfully",
  "data" => [
    "accessToken" => $accessToken,
    "csrfToken" => $csrfToken,
  ],
]);
