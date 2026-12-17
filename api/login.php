<?php
use Simak\Auth\AuthCookie;
use Simak\Auth\CsrfService;
use Simak\Auth\RateLimitService;
use Simak\Auth\SessionService;
use Simak\Auth\TokenService;

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

// Credentialed requests cannot use a wildcard origin, so reflect the
// request origin and let the auth cookies travel with the login call.
if ($origin !== '') {
  header("Access-Control-Allow-Origin: $origin");
  header('Vary: Origin');
}
header("Access-Control-Allow-Credentials: true");
header("Content-Type: application/json");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(200);
  exit();
}

require_once __DIR__ . '/koneksi.php'; // also loads config/config.php
require_once __DIR__ . '/auth.php';    // legacy PHP session (temporary)

// Same generic answer for every failure so account existence is never revealed.
function loginFailed(): void
{
  http_response_code(400);
  echo json_encode([
    "status" => "failed",
    "status_code" => "Bad Request",
    "message" => "Nomor Porsi atau Password salah"
  ]);
  exit();
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
  $input = [];
}

$nomor_porsi = $input['nomor_porsi'] ?? $_POST['nomor_porsi'] ?? '';
$password = $input['password'] ?? $_POST['password'] ?? '';
$nomor_porsi = is_string($nomor_porsi) ? trim($nomor_porsi) : '';
$password = is_string($password) ? $password : '';

// nomor_porsi is varchar(50); cap password length to reject junk payloads.
if ($nomor_porsi === '' || $password === '' || strlen($nomor_porsi) > 50 || strlen($password) > 1024) {
  loginFailed();
}

$clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$limiter = new RateLimitService($conn);

try {
  $retryAfter = $limiter->retryAfterSeconds($nomor_porsi, $clientIp);
} catch (Throwable $e) {
  error_log('[login] rate limit check failed: ' . $e->getMessage());
  $retryAfter = null;
}

if ($retryAfter !== null) {
  header('Retry-After: ' . $retryAfter);
  http_response_code(429);
  echo json_encode([
    "status" => "failed",
    "status_code" => "Too Many Requests",
    "message" => "Terlalu banyak percobaan login. Silakan coba lagi nanti."
  ]);
  exit();
}

function recordLoginFailure(RateLimitService $limiter, string $nomorPorsi, string $ip): void
{
  try {
    $limiter->recordFailure($nomorPorsi, $ip);
  } catch (Throwable $e) {
    error_log('[login] rate limit update failed: ' . $e->getMessage());
  }
  error_log('[login] failed authentication attempt');
}

$stmt = $conn->prepare("SELECT id, nama_lengkap, nomor_porsi, role, password, zona, gambar, is_completed FROM users WHERE nomor_porsi = ?");
$stmt->execute([$nomor_porsi]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
  // Verify against a fixed bcrypt hash so unknown accounts cost the same time.
  password_verify($password, '$2y$10$8KgX75rsLwpQOpAWnRTYPuk3Z2UW8eexz4UWdzBoi0jmIKkzq4aWO');
  recordLoginFailure($limiter, $nomor_porsi, $clientIp);
  loginFailed();
}

if (!password_verify($password, $user['password'])) {
  recordLoginFailure($limiter, $nomor_porsi, $clientIp);
  loginFailed();
}

// Upgrade the stored hash when PHP's default algorithm or cost changes.
if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
  try {
    $update = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
    $update->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
  } catch (Throwable $e) {
    error_log('[login] password rehash failed: ' . $e->getMessage());
  }
}

// The hash never leaves this file.
unset($user['password']);

try {
  $tokens = new TokenService();
  $sessions = new SessionService($conn, $tokens);

  // Independent session per login; other devices stay signed in.
  $session = $sessions->createSession((int) $user['id'], $_SERVER['HTTP_USER_AGENT'] ?? null);
  $accessToken = $tokens->issueAccessToken($user, $session['sessionId']);
} catch (Throwable $e) {
  error_log('[login] session creation failed: ' . $e->getMessage());
  http_response_code(500);
  echo json_encode([
    "status" => "failed",
    "status_code" => "Internal Server Error",
    "message" => "Login gagal diproses"
  ]);
  exit();
}

// The raw refresh token is only ever sent as an HttpOnly cookie.
AuthCookie::setRefreshToken($session['refreshToken']);

// Legacy PHP session kept until every endpoint is migrated (Phase 4).
startApiSession();
session_regenerate_id(true);
$_SESSION['user_id'] = (int) $user['id'];
$_SESSION['role'] = $user['role'];
$_SESSION['zona'] = $user['zona'];

try {
  $limiter->resetAccount($nomor_porsi);
} catch (Throwable $e) {
  error_log('[login] rate limit reset failed: ' . $e->getMessage());
}

// CSRF token for cookie-authenticated refresh/logout calls.
$csrf = new CsrfService();
$csrfToken = $csrf->issue();

$profile = [
  "id" => (int) $user['id'],
  "fullName" => $user['nama_lengkap'],
  "portionNumber" => $user['nomor_porsi'],
  "role" => $user['role'],
  "zone" => $user['zona'],
  "photoUrl" => $user['gambar'],
  "isCompleted" => (bool) $user['is_completed'],
];

echo json_encode([
  "status" => "success",
  "message" => "Login berhasil",
  "data" => array_merge([
    "accessToken" => $accessToken,
    "csrfToken" => $csrfToken,
    "user" => $profile,
  ], $profile), // Flat fields kept temporarily for the current frontend.
]);
