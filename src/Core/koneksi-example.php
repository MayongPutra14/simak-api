<?php
// src/Core/koneksi.php
//
// Database and external service credentials are read from config/config.php,
// which loads the project .env file. Copy .env.example to .env and fill it in.
// This is the tracked template; the real src/Core/koneksi.php is gitignored.

require_once __DIR__ . '/../../config/config.php';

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
  error_log('[db] connection failed: ' . $e->getMessage());
  http_response_code(500);
  $debug = in_array(simak_config('app.env'), ['local', 'testing'], true) && simak_config('app.debug');
  echo json_encode([
    "status" => "failed",
    "status_code" => "Internal Server Error",
    "message" => $debug ? 'Database Error: ' . $e->getMessage() : 'Koneksi database gagal.'
  ]);
  exit;
}
