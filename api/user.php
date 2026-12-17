<?php
error_reporting(0);
ini_set('display_errors', 0);

// Setup Header CORS
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

// Credentialed requests cannot use a wildcard origin. Reflect the request
// origin so session cookies work for the allowed frontends.
if ($origin !== '') {
  header("Access-Control-Allow-Origin: $origin");
  header('Vary: Origin');
}

header("Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Access-Control-Allow-Credentials: true");
header("Content-Type: application/json; charset=UTF-8");

// Handle Preflight Request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(200);
  exit();
}

// SHARED BOOTSTRAP (config, logger, auth helpers)
require_once __DIR__ . '/middleware.php';
logIncomingRequest();

// Panggil file koneksi dan controller
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/../controllers/UserController.php';
require_once __DIR__ . '/../controllers/ExchangeRateService.php';
require_once __DIR__ . '/../controllers/JamaahFinanceController.php';

// Validasi koneksi database
if (!isset($conn)) {
  http_response_code(500);
  echo json_encode([
    "status" => "error",
    "message" => "Koneksi database (\$conn) tidak ditemukan di koneksi.php"
  ]);
  exit();
}

// Inisialisasi Controller
$userController = new UserController($conn);
$jamaahFinanceController = new JamaahFinanceController($conn);

// Pembacaan payload JSON & Form-Data
$json = file_get_contents('php://input');
$requestData = json_decode($json, true) ?? [];

if (empty($requestData)) {
  $requestData = $_POST;
}

// Ambil aksi dari parameter query URL (?action=...) atau dari body request
$action = $_GET['action'] ?? $requestData['action'] ?? '';

// Publik: hadith/doa proxy dan kurs referensi tidak memerlukan autentikasi
$publicActions = [
  'search_hadith',
  'get_hadith_books',
  'get_hadith_by_books',
  'search_doa_by_query',
  'get_doa_categories',
  'get_doa_by_category',
  'get_exchange_rate',
];

if (!in_array($action, $publicActions, true)) {
  $auth = new \Simak\Auth\AuthMiddleware($conn);
  $auth->requireRole('user', 'Endpoint ini hanya dapat diakses oleh jamaah.');
}

// Routing Endpoint User
switch ($action) {
  case 'update_password':
    $userController->updatePassword($requestData);
    break;

  case 'get_profile':
    $userController->getProfile($requestData);
    break;

  case 'get_my_attendance':
    $userController->getMyAttendance($requestData);
    break;

  case 'update_user_profile':
    $userController->updateUserProfile($requestData);
    break;

  case 'get_event_dashboard':
    $userController->getDashboardEvent($requestData);
    break;

  case "get_events":
    $userController->getEvents($requestData);
    break;

  case "submit_attendance":
    $userController->submitAttendance($requestData);
    break;

  case 'search_hadith':
    $userController->searchHadith($requestData);
    break;

  case 'get_hadith_books':
    $userController->getHadithBooks($requestData);
    break;

  case 'get_hadith_by_books':
    $userController->getHadithsByKitab($requestData);
    break;

  case 'search_doa_by_query':
    $userController->searchDoa($requestData);
    break;

  case 'get_doa_categories':
    $userController->getDoaCategories($requestData);
    break;

  case 'get_doa_by_category':
    $userController->getDoaByCategory($requestData);
    break;

  // Finance Jamaah (read-only, session role `user` only)
  case 'get_my_finance_summary':
    $jamaahFinanceController->getMyFinanceSummary($requestData);
    break;

  case 'get_my_payment_obligations':
    $jamaahFinanceController->getMyPaymentObligations($requestData);
    break;

  case 'get_my_payment_history':
    $jamaahFinanceController->getMyPaymentHistory($requestData);
    break;

  case 'get_exchange_rate':
    $jamaahFinanceController->getExchangeRate($requestData);
    break;

  default:
    http_response_code(404);
    echo json_encode([
      "status" => "failed",
      "message" => "Endpoint tidak ditemukan atau Action salah."
    ]);
    break;
}