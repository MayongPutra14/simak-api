<?php
// SHARED HTTP SECURITY (CORS, headers, preflight)
$httpSecurityProfile = 'register';
require_once __DIR__ . '/../src/Core/http.php';

require_once __DIR__ . '/../src/Core/koneksi.php';

$decoded = json_decode(file_get_contents('php://input'), true);
$input = is_array($decoded) ? $decoded : [];

$nama = $input['nama'] ?? $_POST['nama'] ?? '';
$nomor_porsi = $input['nomor_porsi'] ?? $_POST['nomor_porsi'] ?? '';
$whatsapp = $input['whatsapp'] ?? $_POST['whatsapp'] ?? '';
$rawPassword = $input['password'] ?? $_POST['password'] ?? '';

// Only accept string values with sane lengths before hashing or querying.
$nama = is_string($nama) ? trim($nama) : '';
$nomor_porsi = is_string($nomor_porsi) ? trim($nomor_porsi) : '';
$whatsapp = is_string($whatsapp) ? trim($whatsapp) : '';
$rawPassword = is_string($rawPassword) ? $rawPassword : '';

if ($nama === '' || $nomor_porsi === '' || $whatsapp === '' || $rawPassword === ''
    || strlen($nomor_porsi) > 50 || strlen($rawPassword) > 1024) {
  http_response_code(400);
  echo json_encode([
    "status" => "failed",
    "status_code" => "Bad Request",
    "message" => "Data pendaftaran tidak lengkap atau tidak valid."
  ]);
  exit;
}

$password = password_hash($rawPassword, PASSWORD_BCRYPT);
$role = 'user';

try {
  $cek = $conn->prepare("SELECT id FROM users WHERE nomor_porsi = ? OR whatsapp = ?");
  $cek->execute([$nomor_porsi, $whatsapp]);

  if ($cek->rowCount() > 0) {
    http_response_code(409);
    echo json_encode([
      "status" => "error",
      "status_code" => "Conflict",
      "message" => "Portion number or WhatsApp already registered!"
    ]);
    exit;
  }

  $stmt = $conn->prepare("INSERT INTO users (nama_lengkap, nomor_porsi, whatsapp, password, role) VALUES (?, ?, ?, ?, ?)");
  if ($stmt->execute([$nama, $nomor_porsi, $whatsapp, $password, $role])) {
    echo json_encode([
      "status" => "success",
      "message" => "Registration successful",
    ]);
  } else {
    http_response_code(500);
    echo json_encode([
      "status" => "failed",
      "message" => "Failed to register. Please try again."
    ]);
  }
} catch (PDOException $e) {
  http_response_code(400);
  echo json_encode([
    "status" => "failed",
    "message" => "Portion number already registered"
  ]);
}
?>