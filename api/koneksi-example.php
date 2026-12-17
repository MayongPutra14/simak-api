<?php
// api/koneksi.php
//
// Database and external service credentials are read from config/config.php,
// which loads the project .env file. Copy .env.example to .env and fill it in.
// This is the tracked template; the real api/koneksi.php is gitignored.

require_once __DIR__ . '/../config/config.php';

define('AHMAD_SANUSI_API_KEY', simak_config('external.ahmad_sanusi_api_key'));
define('AHMAD_SANUSI_BASE_URL', simak_config('external.ahmad_sanusi_base_url'));

$host = simak_config('db.host');
$db = simak_config('db.name');
$user = simak_config('db.user');
$pass = simak_config('db.pass');
$port = simak_config('db.port');


try {
  $dsn = "mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4";
  $conn = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
} catch (\PDOException $e) {
  http_response_code(500);
  echo json_encode([
    "status" => "failed",
    "status_code" => "Internal Server Error",
    "message" => "Database Error: " . $e->getMessage()
  ]);
  exit;
}
