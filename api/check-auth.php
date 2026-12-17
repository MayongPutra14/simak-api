<?php
use Simak\Auth\SessionException;
use Simak\Auth\SessionService;
use Simak\Auth\TokenException;
use Simak\Auth\TokenService;

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

// Credentialed requests cannot use a wildcard origin.
if ($origin !== '') {
  header("Access-Control-Allow-Origin: $origin");
  header('Vary: Origin');
}
header("Access-Control-Allow-Credentials: true");
header("Content-Type: application/json");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(200);
  exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  header('Allow: GET, OPTIONS');
  http_response_code(405);
  echo json_encode([
    "status" => "failed",
    "status_code" => "Method Not Allowed",
    "message" => "Metode tidak diizinkan"
  ]);
  exit();
}

function checkAuthFailed(): void
{
  http_response_code(401);
  echo json_encode([
    "status" => "failed",
    "authenticated" => false,
    "status_code" => "Unauthorized",
    "message" => "Sesi tidak valid atau telah berakhir. Silakan login kembali."
  ]);
  exit();
}

require_once __DIR__ . '/koneksi.php'; // also loads config/config.php

// Read the Bearer token from the Authorization header.
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if ($authHeader === '' && function_exists('getallheaders')) {
  foreach (getallheaders() as $name => $value) {
    if (strcasecmp($name, 'Authorization') === 0) {
      $authHeader = (string) $value;
      break;
    }
  }
}

if (!is_string($authHeader) || !preg_match('/^Bearer\s+(\S+)$/i', trim($authHeader), $matches)) {
  checkAuthFailed();
}

try {
  $tokens = new TokenService();
  $claims = $tokens->validateAccessToken($matches[1]);
  $sessions = new SessionService($conn, $tokens);
  $session = $sessions->validateSession($claims['sid']);
} catch (TokenException | SessionException $e) {
  error_log('[check-auth] rejected: ' . $e->getMessage());
  checkAuthFailed();
} catch (Throwable $e) {
  error_log('[check-auth] failed: ' . $e->getMessage());
  http_response_code(500);
  echo json_encode([
    "status" => "failed",
    "authenticated" => false,
    "status_code" => "Internal Server Error",
    "message" => "Gagal memeriksa sesi"
  ]);
  exit();
}

if ($session['userId'] !== $claims['sub']) {
  checkAuthFailed();
}

// Current profile, role, and zone always come from the database.
$stmt = $conn->prepare("SELECT id, nama_lengkap, nomor_porsi, role, zona, gambar, is_completed FROM users WHERE id = ? LIMIT 1");
$stmt->execute([$session['userId']]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
  checkAuthFailed();
}

echo json_encode([
  "status" => "success",
  "authenticated" => true,
  "data" => [
    "id" => (int) $user['id'],
    "fullName" => $user['nama_lengkap'],
    "portionNumber" => $user['nomor_porsi'],
    "role" => $user['role'],
    "zone" => $user['zona'],
    "photoUrl" => $user['gambar'],
    "isCompleted" => (bool) $user['is_completed'],
  ],
]);
