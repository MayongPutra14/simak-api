<?php
function logIncomingRequest()
{
  $logDir = dirname(__DIR__, 2) . '/logs';
  $logFile = $logDir . '/api_request_' . date('Y-m-d') . '.log';

  if (!is_dir($logDir)) {
    mkdir($logDir, 0755, true);
  }

  $time = date('Y-m-d H:i:s');
  $ip = $_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN';
  $method = $_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN';
  $uri = $_SERVER['REQUEST_URI'] ?? 'UNKNOWN';

  // 1. Ambil data input (JSON atau Form-Data)
  $rawInput = file_get_contents('php://input');
  $payload = json_decode($rawInput, true);

  if (!$payload) {
    $payload = $_POST; // Fallback ke $_POST jika bukan JSON
  }

  // Scalar JSON (string, number, bool) must not reach array_walk_recursive.
  if (!is_array($payload)) {
    $payload = $_POST;
  }

  // 2. Redact sensitive values before anything is written to disk.
  $sensitivePatterns = [
    'password', 'passwd', 'token', 'secret', 'pin', 'authorization',
    'cookie', 'csrf', 'api_key', 'apikey', 'credential', 'session',
  ];

  $redact = function ($value, $key = '') use (&$redact, $sensitivePatterns) {
    $lowerKey = strtolower((string) $key);
    foreach ($sensitivePatterns as $pattern) {
      if (strpos($lowerKey, $pattern) !== false) {
        return '********';
      }
    }

    if (is_array($value)) {
      $clean = [];
      foreach ($value as $childKey => $childValue) {
        $clean[$childKey] = $redact($childValue, $childKey);
      }
      return $clean;
    }

    return $value;
  };

  $payload = $redact($payload);

  // 3. Cap the payload so oversized bodies cannot flood the log.
  if (strlen((string) json_encode($payload)) > 8192) {
    $payload = '[payload truncated]';
  }

  // 4. Catat informasi file jika ada upload file
  $fileInfo = [];
  if (!empty($_FILES)) {
    foreach ($_FILES as $key => $file) {
      $fileInfo[$key] = [
        'name' => $file['name'] ?? '',
        'type' => $file['type'] ?? '',
        'size' => ($file['size'] ?? 0) . ' bytes'
      ];
    }
  }

  // 5. Susun struktur Log (Format JSON agar mudah dibaca/di-parsing nantinya)
  $logData = [
    'timestamp' => $time,
    'ip' => $ip,
    'method' => $method,
    'uri' => $uri,
    'payload' => $payload,
    'files' => $fileInfo
  ];

  // Tulis ke file log
  file_put_contents($logFile, json_encode($logData, JSON_PRETTY_PRINT) . PHP_EOL . "=========================================================" . PHP_EOL, FILE_APPEND);
}
