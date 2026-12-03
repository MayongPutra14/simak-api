<?php

/**
 * Jamaah finance controller (read-only, role `user` only).
 *
 * Phase 3 scope (tasks.md §3.1–§3.7): the shared response envelope, the
 * session/role guard, the strict input validators, the WIB/numeric
 * serialization helpers, the obligation and transaction normalizers, and the
 * jamaah profile block.
 *
 * Phase 4 scope (tasks.md §4.1–§4.4): the dashboard summary, the
 * payment-obligations list, the payment-history list, and the standalone
 * exchange-rate action. `api/user.php` is not wired yet (Phase 5).
 *
 * Contract rules encoded here:
 * - `data` is present on `200` only; error responses never carry partial data.
 * - `400` failures name the first offending field in `errors`.
 * - `401` covers both a missing session and a non-jamaah role.
 * - `500` messages are generic; SQL, stack traces, and column names are only
 *   written to `error_log`.
 * - The body `user_id` is never read (decision D6); every future query must
 *   scope by the id returned from the session guard.
 *
 * Reference: docs/finance-simak/jamaah/api-contract.md §2–§3, §0.2
 */

require_once __DIR__ . '/../api/auth.php';
require_once __DIR__ . '/ExchangeRateService.php';

class JamaahFinanceController
{
  private $conn;

  // =========================================================================
  // CONFIGURATION
  // =========================================================================

  /** Only jamaah may read their own finance data. */
  private const JAMAHAH_ROLE = 'user';

  /** `search` is trimmed and measured in characters, not bytes. */
  private const SEARCH_MAX_LENGTH = 100;

  /** Dashboard preview/recent row limits (contract §5.1). */
  private const SUMMARY_LIMIT_DEFAULT = 5;
  private const SUMMARY_LIMIT_MIN = 1;
  private const SUMMARY_LIMIT_MAX = 20;

  /** List pagination limits (contract §5.2, §5.3). */
  private const PER_PAGE_DEFAULT = 10;
  private const PER_PAGE_MIN = 5;
  private const PER_PAGE_MAX = 50;

  /** Accepted history years (tasks.md §0.2). */
  private const YEAR_MIN = 1900;
  private const YEAR_MAX = 2100;

  /** Enums exactly as defined by contract §4.1; `all` means no filter. */
  private const FILTER_ALL = 'all';
  private const CATEGORIES = ['all', 'pilgrim_payment', 'holy_land_payment'];
  private const OBLIGATION_STATUSES = ['all', 'paid', 'partial', 'unpaid'];

  /** The only supported exchange-rate pair (decision D8). */
  private const SUPPORTED_BASE = 'SAR';
  private const SUPPORTED_QUOTE = 'IDR';

  /** Derived obligation statuses (contract §4.1, §7.3). */
  private const STATUS_PAID = 'paid';
  private const STATUS_PARTIAL = 'partial';
  private const STATUS_UNPAID = 'unpaid';

  /** Transaction statuses that affect paid values and the year filter options. */
  private const TRANSACTION_VERIFIED = 'verified';
  private const TRANSACTION_PENDING = 'pending';

  /** Every finance timestamp is rendered in WIB, never in the PHP default zone. */
  private const WIB_TIMEZONE = '+07:00';

  /** Upper bound for JSON numbers (contract §4). */
  private const MAX_SAFE_INTEGER = 9007199254740991;

  /** Guards the one-time `SET time_zone` per request. */
  private $financeSessionPrepared = false;

  public function __construct($dbConnection)
  {
    $this->conn = $dbConnection;
  }

  // =========================================================================
  // PUBLIC ACTIONS (tasks.md §4.1–§4.4)
  // =========================================================================

  /**
   * Build the Financial Dashboard payload: identity, unfiltered totals, an
   * ordered obligation preview, the newest transactions, and the SAR rate.
   *
   * Contract §5.1. A missing exchange rate degrades to `null` and never fails
   * the summary (FR-56). Every list serializes as `[]` when empty.
   */
  public function getMyFinanceSummary($data)
  {
    // 1. identity comes from the session before any payload field is read
    $authUser = $this->requireJamaahSession();
    $this->prepareFinanceSession();

    try {
      // 2. validate the row limits before touching the database
      $errors = [];
      $limits = $this->validateSummaryLimits($data, $errors);

      if ($errors !== []) {
        $this->respond(400, 'failed', 'Parameter permintaan tidak valid.', null, $errors);
      }

      $userId = (int) $authUser['id'];

      // 3. reuse the shared phase 3 fetchers and the unfiltered totals
      $obligations = $this->fetchObligationsWithTotals($userId);
      $transactions = $this->fetchTransactions($userId);
      $jamaah = $this->fetchJamaahProfile($userId);

      // 4. dashboard order: unpaid -> partial -> paid, due date asc nulls last, id asc
      $previewObligations = $this->sortObligations($obligations['rows']);
      $previewObligations = array_slice($previewObligations, 0, $limits['previewLimit']);

      // 5. the transaction fetcher already returns paid_at desc, then id desc
      $recentTransactions = array_slice($transactions, 0, $limits['recentLimit']);

      // 6. the rate card is best-effort: null keeps the summary at 200 (FR-56)
      $exchangeRate = $this->fetchExchangeRateSnapshot();

      $this->respond(200, 'success', 'Ringkasan keuangan berhasil diambil.', [
        'jamaah' => $jamaah,
        'totals' => $obligations['totals'],
        'previewObligations' => array_values($previewObligations),
        'recentTransactions' => array_values($recentTransactions),
        'exchangeRate' => $exchangeRate,
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build jamaah finance summary', $e);
    }
  }

  /**
   * Build the Payment Obligations payload: unfiltered summary, filtered footer
   * totals, the current page of rows, and pagination.
   *
   * Contract §5.2. Filters narrow `items`, `filteredSummary`, and `pagination`
   * only; `summary` must stay identical across every filter combination.
   */
  public function getMyPaymentObligations($data)
  {
    // 1. identity comes from the session before any payload field is read
    $authUser = $this->requireJamaahSession();
    $this->prepareFinanceSession();

    try {
      // 2. validate every filter before touching the database
      $errors = [];
      $search = $this->validateSearch($data, $errors);
      $category = $this->validateEnum(
        $data,
        'category',
        self::CATEGORIES,
        self::FILTER_ALL,
        'category harus salah satu dari all, pilgrim_payment, holy_land_payment.',
        $errors
      );
      $status = $this->validateEnum(
        $data,
        'status',
        self::OBLIGATION_STATUSES,
        self::FILTER_ALL,
        'status harus salah satu dari all, paid, partial, unpaid.',
        $errors
      );
      $pagination = $this->validatePagination($data, $errors);

      if ($errors !== []) {
        $this->respond(400, 'failed', 'Parameter permintaan tidak valid.', null, $errors);
      }

      $userId = (int) $authUser['id'];
      $obligations = $this->fetchObligationsWithTotals($userId);

      // 3. the stat cards stay unfiltered and drop the dashboard-only fields
      $summary = $obligations['totals'];
      unset($summary['paidPercentage'], $summary['nextDueDate']);

      // 4. apply search/category/status, then reuse the shared contract ordering
      $filtered = $this->filterObligations($obligations['rows'], $search, $category, $status);
      $filteredSummary = $this->buildFilteredObligationSummary($filtered);
      $sorted = $this->sortObligations($filtered);

      // 5. paginate the sorted rows; an empty result reports zero pages
      $total = count($sorted);
      $totalPages = $total > 0 ? (int) ceil($total / $pagination['perPage']) : 0;
      $offset = ($pagination['page'] - 1) * $pagination['perPage'];

      // 6. a page past the last row (or an overflowing offset) yields []
      if (!is_int($offset) || $offset > $total) {
        $offset = $total;
      }

      $items = array_slice($sorted, $offset, $pagination['perPage']);

      $this->respond(200, 'success', 'Daftar kewajiban pembayaran berhasil diambil.', [
        'summary' => $summary,
        'filteredSummary' => $filteredSummary,
        'items' => array_values($items),
        'pagination' => [
          'page' => $pagination['page'],
          'perPage' => $pagination['perPage'],
          'total' => $total,
          'totalPages' => $totalPages,
        ],
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build jamaah payment obligations', $e);
    }
  }

  /**
   * Build the Payment History payload: unfiltered header summary, the current
   * page of transactions (any status), the dynamic year options, and
   * pagination.
   *
   * Contract §5.3. Only `verified` transactions feed the summary; filters
   * narrow `items` and `pagination` only.
   */
  public function getMyPaymentHistory($data)
  {
    // 1. identity comes from the session before any payload field is read
    $authUser = $this->requireJamaahSession();
    $this->prepareFinanceSession();

    try {
      // 2. validate every filter before touching the database
      $errors = [];
      $search = $this->validateSearch($data, $errors);
      $category = $this->validateEnum(
        $data,
        'category',
        self::CATEGORIES,
        self::FILTER_ALL,
        'category harus salah satu dari all, pilgrim_payment, holy_land_payment.',
        $errors
      );
      $year = $this->validateYear($data, $errors);
      $pagination = $this->validatePagination($data, $errors);

      if ($errors !== []) {
        $this->respond(400, 'failed', 'Parameter permintaan tidak valid.', null, $errors);
      }

      $userId = (int) $authUser['id'];

      // 3. one scoped fetch, already ordered paid_at desc then id desc
      $transactions = $this->fetchTransactions($userId);

      // 4. the header summary and the year select always ignore the filters
      $summary = $this->buildTransactionSummary($transactions);
      $years = $this->collectTransactionYears($transactions);

      // 5. narrow the rows, then paginate the filtered result
      $filtered = $this->filterTransactions($transactions, $search, $category, $year);
      $total = count($filtered);
      $totalPages = $total > 0 ? (int) ceil($total / $pagination['perPage']) : 0;
      $offset = ($pagination['page'] - 1) * $pagination['perPage'];

      // 6. a page past the last row (or an overflowing offset) yields []
      if (!is_int($offset) || $offset > $total) {
        $offset = $total;
      }

      $items = array_slice($filtered, $offset, $pagination['perPage']);

      $this->respond(200, 'success', 'Riwayat pembayaran berhasil diambil.', [
        'summary' => $summary,
        'items' => array_values($items),
        'filterOptions' => ['years' => $years],
        'pagination' => [
          'page' => $pagination['page'],
          'perPage' => $pagination['perPage'],
          'total' => $total,
          'totalPages' => $totalPages,
        ],
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build jamaah payment history', $e);
    }
  }

  /**
   * Return the cached SAR -> IDR snapshot for the dashboard rate card.
   *
   * Contract §5.4. A fresh or stale cached value answers `200`; a missing cache
   * with a failed upstream answers `500` and never a fabricated rate (FR-56).
   */
  public function getExchangeRate($data)
  {
    // 1. the rate card still requires a jamaah session, like every finance action
    $this->requireJamaahSession();
    $this->prepareFinanceSession();

    try {
      // 2. only SAR -> IDR is supported (decision D8)
      $errors = [];
      $pair = $this->validateCurrencyPair($data, $errors);

      if ($errors !== []) {
        $this->respond(400, 'failed', 'Parameter permintaan tidak valid.', null, $errors);
      }

      // 3. the service already masks upstream errors and honours the backoff window
      $service = new ExchangeRateService($this->conn);
      $snapshot = $service->getSnapshot($pair['base'], $pair['quote']);

      // 4. no cached row and no verified upstream value: fail closed, no rate
      if (!is_array($snapshot)) {
        $this->respond(500, 'error', 'Kurs referensi sedang tidak tersedia. Silakan coba lagi nanti.');
      }

      $this->respond(200, 'success', 'Kurs referensi berhasil diambil.', $snapshot);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to read the jamaah exchange rate', $e);
    }
  }

  // =========================================================================
  // RESPONSE ENVELOPE
  // =========================================================================

  /**
   * Emit the contract JSON envelope and stop the request.
   *
   * `data` is attached to `200` only (never null; `[]` when empty).
   * `errors` is attached to `400` only. `401` and `500` carry `status` and
   * `message` alone, so a failure can never leak partial or internal data.
   */
  private function respond($statusCode, $statusText, $message, $data = null, $errors = null)
  {
    http_response_code($statusCode);

    $payload = [
      'status' => $statusText,
      'message' => $message,
    ];

    if ((int) $statusCode === 200) {
      $payload['data'] = $data === null ? [] : $data;
    } elseif ((int) $statusCode === 400 && is_array($errors) && $errors !== []) {
      $payload['errors'] = $errors;
    }

    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit();
  }

  /**
   * Log the real cause and answer with the generic Indonesian 500 envelope.
   * Callers pass a short English context label, never raw SQL or user input.
   */
  private function respondServerError($context, Throwable $exception)
  {
    error_log($context . ': ' . $exception->getMessage());

    $this->respond(500, 'error', 'Terjadi kesalahan pada server. Silakan coba lagi.');
  }

  // =========================================================================
  // SESSION AND ROLE GUARD
  // =========================================================================

  /**
   * Resolve the caller from the PHP session and require the jamaah role.
   *
   * Must run before any payload field is read. The returned array is the only
   * identity source for finance queries; a `user_id` in the body is ignored
   * (decision D6) and never widens the scope.
   *
   * @return array{id:int,nama_lengkap:string,role:?string,zona:?string}
   */
  private function requireJamaahSession()
  {
    try {
      $authUser = getAuthenticatedUser($this->conn);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to resolve jamaah finance session', $e);
    }

    // 1. no session, expired session, or a user deleted after login
    if (!$authUser) {
      $this->respond(401, 'failed', 'Sesi login tidak valid, silakan login kembali.');
    }

    // 2. admin and leader accounts must not read jamaah finance data
    if (($authUser['role'] ?? '') !== self::JAMAHAH_ROLE) {
      $this->respond(401, 'failed', 'Endpoint ini hanya dapat diakses oleh jamaah.');
    }

    return $authUser;
  }

  // =========================================================================
  // VALIDATORS
  // =========================================================================

  /**
   * Record only the first offending field of a request. Every validator keeps
   * running with a safe default so the caller can answer `400` with a single
   * `errors` entry and no partial data.
   */
  private function collectError(&$errors, $field, $message)
  {
    if ($errors === []) {
      $errors[$field] = $message;
    }
  }

  /**
   * Integer in an inclusive range. Accepts true JSON integers and digit-only
   * strings; rejects floats with a fraction, booleans, arrays, and negatives.
   * Omitted, `null`, or `""` means the default.
   */
  private function validateBoundedInt($data, $field, $default, $min, $max, $message, &$errors)
  {
    if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
      return $default;
    }

    $raw = $data[$field];
    $value = null;

    if (is_int($raw)) {
      $value = $raw;
    } elseif (is_float($raw) && floor($raw) === $raw) {
      $value = (int) $raw;
    } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
      $value = (int) trim($raw);
    }

    if ($value === null || $value < $min || $value > $max) {
      $this->collectError($errors, $field, $message);

      return $default;
    }

    return $value;
  }

  /**
   * Trimmed free-text search. Omitted/`null` means no filter; more than 100
   * characters is a `400`.
   */
  private function validateSearch($data, &$errors)
  {
    if (!array_key_exists('search', $data) || $data['search'] === null) {
      return '';
    }

    $raw = $data['search'];

    if (!is_string($raw) && !is_numeric($raw)) {
      $this->collectError($errors, 'search', 'search harus berupa teks.');

      return '';
    }

    $search = trim((string) $raw);

    if (mb_strlen($search, 'UTF-8') > self::SEARCH_MAX_LENGTH) {
      $this->collectError($errors, 'search', 'search maksimal 100 karakter.');
    }

    return $search;
  }

  /**
   * Enum filter: omitted/`""` means the default, `all` means no filter, and
   * any value outside the contract list is a `400`.
   */
  private function validateEnum($data, $field, array $allowed, $default, $message, &$errors)
  {
    if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
      return $default;
    }

    $value = $data[$field];

    if (!is_string($value) || !in_array($value, $allowed, true)) {
      $this->collectError($errors, $field, $message);

      return $default;
    }

    return $value;
  }

  /**
   * History year filter: `all`, or a 4-digit integer between 1900 and 2100.
   * Returns `all` or the normalized integer year.
   */
  private function validateYear($data, &$errors)
  {
    if (!array_key_exists('year', $data) || $data['year'] === null || $data['year'] === '') {
      return self::FILTER_ALL;
    }

    $raw = $data['year'];

    if ($raw === self::FILTER_ALL) {
      return self::FILTER_ALL;
    }

    $year = null;

    if (is_int($raw)) {
      $year = $raw;
    } elseif (is_string($raw) && preg_match('/^\d{4}$/', $raw) === 1) {
      $year = (int) $raw;
    }

    if ($year === null || $year < self::YEAR_MIN || $year > self::YEAR_MAX) {
      $this->collectError($errors, 'year', "year harus 'all' atau tahun 4 digit antara 1900 dan 2100.");

      return self::FILTER_ALL;
    }

    return $year;
  }

  /**
   * `page` (>= 1) and `perPage` (5–50). Both errors are collected; only the
   * first one is reported because of `collectError()`.
   *
   * @return array{page:int,perPage:int}
   */
  private function validatePagination($data, &$errors)
  {
    $page = $this->validateBoundedInt(
      $data,
      'page',
      1,
      1,
      PHP_INT_MAX,
      'page harus bilangan bulat minimal 1.',
      $errors
    );

    $perPage = $this->validateBoundedInt(
      $data,
      'perPage',
      self::PER_PAGE_DEFAULT,
      self::PER_PAGE_MIN,
      self::PER_PAGE_MAX,
      'perPage harus bilangan bulat antara 5 dan 50.',
      $errors
    );

    return ['page' => $page, 'perPage' => $perPage];
  }

  /**
   * Dashboard row limits: `previewLimit` and `recentLimit`, both 1–20.
   *
   * @return array{previewLimit:int,recentLimit:int}
   */
  private function validateSummaryLimits($data, &$errors)
  {
    $previewLimit = $this->validateBoundedInt(
      $data,
      'previewLimit',
      self::SUMMARY_LIMIT_DEFAULT,
      self::SUMMARY_LIMIT_MIN,
      self::SUMMARY_LIMIT_MAX,
      'previewLimit harus bilangan bulat antara 1 dan 20.',
      $errors
    );

    $recentLimit = $this->validateBoundedInt(
      $data,
      'recentLimit',
      self::SUMMARY_LIMIT_DEFAULT,
      self::SUMMARY_LIMIT_MIN,
      self::SUMMARY_LIMIT_MAX,
      'recentLimit harus bilangan bulat antara 1 dan 20.',
      $errors
    );

    return ['previewLimit' => $previewLimit, 'recentLimit' => $recentLimit];
  }

  /**
   * Exchange-rate pair: only the exact `SAR`/`IDR` pair is supported (D8).
   * Returns the normalized pair; the caller answers `400` when `$errors` is
   * not empty.
   *
   * @return array{base:string,quote:string}
   */
  private function validateCurrencyPair($data, &$errors)
  {
    $base = self::SUPPORTED_BASE;
    $quote = self::SUPPORTED_QUOTE;

    if (array_key_exists('base', $data) && $data['base'] !== null && $data['base'] !== '') {
      if (!is_string($data['base']) || trim($data['base']) !== self::SUPPORTED_BASE) {
        $this->collectError($errors, 'base', 'base hanya mendukung SAR.');
      }
    }

    if (array_key_exists('quote', $data) && $data['quote'] !== null && $data['quote'] !== '') {
      if (!is_string($data['quote']) || trim($data['quote']) !== self::SUPPORTED_QUOTE) {
        $this->collectError($errors, 'quote', 'quote hanya mendukung IDR.');
      }
    }

    return ['base' => $base, 'quote' => $quote];
  }

  // =========================================================================
  // SERIALIZATION: TIME ZONE AND NUMERIC VALUES
  // =========================================================================

  /**
   * Force the MySQL session to WIB before any finance query, so `NOW()`,
   * timestamp columns, and year extraction agree with the `+07:00` output.
   * Runs at most once per request.
   */
  private function prepareFinanceSession()
  {
    if ($this->financeSessionPrepared) {
      return;
    }

    // 1. pin the database session to WIB for the whole request
    $this->conn->exec("SET time_zone = '" . self::WIB_TIMEZONE . "'");

    $this->financeSessionPrepared = true;
  }

  /**
   * Render a DATETIME/TIMESTAMP string as ISO-8601 with an explicit `+07:00`
   * offset. Blank values, zero dates, and unparsable input become `null`.
   */
  private function formatWibTimestamp($value)
  {
    $text = $this->nullIfBlank($value);

    if ($text === null || strpos($text, '0000-00-00') === 0) {
      return null;
    }

    // 1. parse in the fixed WIB zone, never in the PHP default time zone
    try {
      $timestamp = new DateTimeImmutable($text, new DateTimeZone(self::WIB_TIMEZONE));
    } catch (Exception $e) {
      return null;
    }

    // 2. the `P` token always emits the `+07:00` suffix
    return $timestamp->format('Y-m-d\TH:i:sP');
  }

  /**
   * Render a DATE string as `YYYY-MM-DD`, or `null` when absent/invalid.
   */
  private function formatDateOnly($value)
  {
    $text = $this->nullIfBlank($value);

    if ($text === null || strpos($text, '0000-00-00') === 0) {
      return null;
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2}/', $text) !== 1) {
      return null;
    }

    return substr($text, 0, 10);
  }

  /**
   * Collapse `null`, empty, and whitespace-only values to JSON `null`.
   */
  private function nullIfBlank($value)
  {
    if ($value === null) {
      return null;
    }

    $text = trim((string) $value);

    return $text === '' ? null : $text;
  }

  /**
   * Cast an IDR amount to `int` and assert it still fits a JSON safe integer,
   * so `json_encode` emits an unquoted number (contract §4).
   */
  private function toIdrInt($value, $context)
  {
    $amount = (int) $value;

    if ($amount > self::MAX_SAFE_INTEGER) {
      throw new RuntimeException($context . ' exceeds the JSON safe integer limit.');
    }

    return $amount;
  }

  /**
   * Cast a decimal string to `float` with a fixed precision, or `null`.
   */
  private function toDecimalFloat($value, $precision)
  {
    if ($value === null || $value === '' || !is_numeric($value)) {
      return null;
    }

    return round((float) $value, $precision);
  }

  // =========================================================================
  // OBLIGATION FETCHER AND NORMALIZER (tasks.md §3.4)
  // =========================================================================

  /**
   * Load every obligation of the session jamaah with its verified payment
   * aggregate, normalize each row to contract §6.1, and derive the shared
   * unfiltered totals reused by the dashboard and both list endpoints.
   *
   * @return array{rows:array<int,array<string,mixed>>,totals:array<string,mixed>}
   */
  private function fetchObligationsWithTotals($userId)
  {
    try {
      $this->prepareFinanceSession();

      // 1. keep inactive payment items in scope: existing obligations and history survive (BR-09)
      // 2. aggregate only verified transactions, scoped to the same jamaah as the obligation
      $sql = "
        SELECT
          o.id,
          o.payment_item_id,
          o.amount_idr,
          o.status AS stored_status,
          o.status_note,
          o.due_date,
          pi.name,
          pi.description,
          pi.category,
          COALESCE(tx.paid_amount, 0) AS paid_amount,
          tx.last_paid_at
        FROM user_payment_obligations o
        JOIN payment_items pi ON pi.id = o.payment_item_id
        LEFT JOIN (
          SELECT
            obligation_id,
            SUM(amount_idr) AS paid_amount,
            MAX(paid_at) AS last_paid_at
          FROM payment_transactions
          WHERE user_id = ? AND status = 'verified'
          GROUP BY obligation_id
        ) tx ON tx.obligation_id = o.id
        WHERE o.user_id = ?
        ORDER BY o.id ASC
      ";

      $stmt = $this->conn->prepare($sql);
      $stmt->execute([(int) $userId, (int) $userId]);
      $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

      // 3. normalize every row; amounts stay integers, dates stay ISO/YYYY-MM-DD
      $obligations = [];

      foreach ($rows as $row) {
        $amount = $this->toIdrInt($row['amount_idr'], 'obligation amount');
        $paidAmount = $this->toIdrInt($row['paid_amount'], 'obligation paid amount');
        $remainingAmount = max($amount - $paidAmount, 0);

        // 4. derive the status from the verified ratio, then apply the D2 override
        if ($paidAmount <= 0) {
          $status = self::STATUS_UNPAID;
        } elseif ($paidAmount < $amount) {
          $status = self::STATUS_PARTIAL;
        } else {
          $status = self::STATUS_PAID;
        }

        if ($row['stored_status'] === self::STATUS_PAID && $row['status_note'] !== null) {
          $status = self::STATUS_PAID;
        }

        $obligations[] = [
          'id' => (int) $row['id'],
          'paymentItemId' => (int) $row['payment_item_id'],
          'name' => (string) $row['name'],
          'description' => $this->nullIfBlank($row['description']),
          'category' => (string) $row['category'],
          'amount' => $amount,
          'paidAmount' => $paidAmount,
          'remainingAmount' => $remainingAmount,
          'status' => $status,
          'dueDate' => $this->formatDateOnly($row['due_date']),
          'lastPaymentAt' => $paidAmount > 0 ? $this->formatWibTimestamp($row['last_paid_at']) : null,
        ];
      }

      // 5. totalPaid is the caller's verified transaction sum, not a per-row sum (tasks.md §0.3.5)
      $stmt = $this->conn->prepare("
        SELECT COALESCE(SUM(amount_idr), 0)
        FROM payment_transactions
        WHERE user_id = ? AND status = 'verified'
      ");
      $stmt->execute([(int) $userId]);
      $totalPaid = $this->toIdrInt($stmt->fetchColumn(), 'total paid');

      return [
        'rows' => $obligations,
        'totals' => $this->buildObligationTotals($obligations, $totalPaid),
      ];
    } catch (Throwable $e) {
      $this->respondServerError('Failed to fetch jamaah payment obligations', $e);
    }
  }

  /**
   * Build the unfiltered aggregate shared by every finance action. Counts use
   * the final (post-override) status so they always sum to `totalItems`.
   *
   * @param array<int,array<string,mixed>> $obligations normalized rows
   * @return array<string,mixed>
   */
  private function buildObligationTotals(array $obligations, $totalPaid)
  {
    $totalObligation = 0;
    $paidItems = 0;
    $partialItems = 0;
    $unpaidItems = 0;
    $nextDueDate = null;

    foreach ($obligations as $obligation) {
      // 1. accumulate the obligation amount and the final status count
      $totalObligation += $obligation['amount'];

      if ($obligation['status'] === self::STATUS_PAID) {
        $paidItems++;
      } elseif ($obligation['status'] === self::STATUS_PARTIAL) {
        $partialItems++;
      } else {
        $unpaidItems++;
      }

      // 2. next due date is the earliest date among non-paid rows
      if ($obligation['status'] !== self::STATUS_PAID && $obligation['dueDate'] !== null) {
        if ($nextDueDate === null || $obligation['dueDate'] < $nextDueDate) {
          $nextDueDate = $obligation['dueDate'];
        }
      }
    }

    $totalObligation = $this->toIdrInt($totalObligation, 'total obligation');
    $totalPaid = $this->toIdrInt($totalPaid, 'total paid');
    $totalOutstanding = max($totalObligation - $totalPaid, 0);

    // 3. percentage is a float with one decimal, zero when nothing is owed
    $paidPercentage = $totalObligation > 0
      ? round($totalPaid / $totalObligation * 100, 1)
      : 0.0;

    return [
      'totalObligation' => $totalObligation,
      'totalPaid' => $totalPaid,
      'totalOutstanding' => $totalOutstanding,
      'paidPercentage' => (float) $paidPercentage,
      'totalItems' => count($obligations),
      'paidItems' => $paidItems,
      'partialItems' => $partialItems,
      'unpaidItems' => $unpaidItems,
      'nextDueDate' => $nextDueDate,
    ];
  }

  /**
   * Order obligations per contract §5.1/§5.2: `unpaid` before `partial` before
   * `paid`, then `dueDate` ascending with missing deadlines last, then `id`.
   *
   * @param array<int,array<string,mixed>> $obligations normalized rows
   * @return array<int,array<string,mixed>>
   */
  private function sortObligations(array $obligations)
  {
    usort($obligations, function ($left, $right) {
      // 1. status priority: unpaid -> partial -> paid
      $leftPriority = $this->statusSortPriority($left['status']);
      $rightPriority = $this->statusSortPriority($right['status']);

      if ($leftPriority !== $rightPriority) {
        return $leftPriority <=> $rightPriority;
      }

      // 2. earliest due date first; rows without a deadline go last
      if ($left['dueDate'] !== $right['dueDate']) {
        if ($left['dueDate'] === null) {
          return 1;
        }

        if ($right['dueDate'] === null) {
          return -1;
        }

        return strcmp($left['dueDate'], $right['dueDate']);
      }

      // 3. stable tie-breaker keeps pagination deterministic
      return $left['id'] <=> $right['id'];
    });

    return $obligations;
  }

  /**
   * Numeric rank backing the contract status ordering.
   */
  private function statusSortPriority($status)
  {
    if ($status === self::STATUS_UNPAID) {
      return 0;
    }

    if ($status === self::STATUS_PARTIAL) {
      return 1;
    }

    return 2;
  }

  /**
   * Narrow normalized obligations by the validated filters. Search is a
   * case-insensitive literal match on `name` and `description` (contract §5.2),
   * so user input can never widen the result set with SQL wildcards.
   *
   * @param array<int,array<string,mixed>> $obligations normalized rows
   * @return array<int,array<string,mixed>>
   */
  private function filterObligations(array $obligations, $search, $category, $status)
  {
    $filtered = [];

    foreach ($obligations as $obligation) {
      // 1. category and derived status are exact enum comparisons
      if ($category !== self::FILTER_ALL && $obligation['category'] !== $category) {
        continue;
      }

      if ($status !== self::FILTER_ALL && $obligation['status'] !== $status) {
        continue;
      }

      // 2. an empty search matches everything; otherwise match name or description
      if ($search !== '') {
        $name = (string) $obligation['name'];
        $description = (string) ($obligation['description'] ?? '');

        if (
          mb_stripos($name, $search, 0, 'UTF-8') === false
          && mb_stripos($description, $search, 0, 'UTF-8') === false
        ) {
          continue;
        }
      }

      $filtered[] = $obligation;
    }

    return $filtered;
  }

  /**
   * Aggregate the matching rows for the table footer. Unlike the dashboard
   * totals, `totalPaid` is the sum of the matching rows' `paidAmount` so the
   * footer always agrees with the visible table.
   *
   * @param array<int,array<string,mixed>> $obligations matching rows
   * @return array{totalObligation:int,totalPaid:int,totalOutstanding:int,itemCount:int}
   */
  private function buildFilteredObligationSummary(array $obligations)
  {
    $totalObligation = 0;
    $totalPaid = 0;

    foreach ($obligations as $obligation) {
      $totalObligation += $obligation['amount'];
      $totalPaid += $obligation['paidAmount'];
    }

    $totalObligation = $this->toIdrInt($totalObligation, 'filtered total obligation');
    $totalPaid = $this->toIdrInt($totalPaid, 'filtered total paid');

    return [
      'totalObligation' => $totalObligation,
      'totalPaid' => $totalPaid,
      'totalOutstanding' => max($totalObligation - $totalPaid, 0),
      'itemCount' => count($obligations),
    ];
  }

  // =========================================================================
  // TRANSACTION FETCHER AND NORMALIZER (tasks.md §3.5)
  // =========================================================================

  /**
   * Load every transaction of the session jamaah, joined to its obligation and
   * payment item for the denormalized name/category (BR-11), and normalize each
   * row to contract §6.2. Newest `paid_at` first, then newest id.
   *
   * @return array<int,array<string,mixed>>
   */
  private function fetchTransactions($userId)
  {
    try {
      $this->prepareFinanceSession();

      // 1. scope by the transaction's own user_id; LEFT JOIN keeps a deleted recorder as null
      $sql = "
        SELECT
          t.id,
          t.reference_no,
          t.obligation_id,
          t.amount_idr,
          t.original_currency,
          t.original_amount,
          t.exchange_rate,
          t.exchange_rate_date,
          t.method,
          t.paid_at,
          t.status,
          t.notes,
          recorder.nama_lengkap AS recorded_by_name,
          pi.name AS payment_item_name,
          pi.category
        FROM payment_transactions t
        JOIN user_payment_obligations o ON o.id = t.obligation_id
        JOIN payment_items pi ON pi.id = o.payment_item_id
        LEFT JOIN users recorder ON recorder.id = t.recorded_by
        WHERE t.user_id = ?
        ORDER BY t.paid_at DESC, t.id DESC
      ";

      $stmt = $this->conn->prepare($sql);
      $stmt->execute([(int) $userId]);
      $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

      // 2. normalize each row; only verified transactions ever affect paid totals
      $transactions = [];

      foreach ($rows as $row) {
        $originalCurrency = $this->nullIfBlank($row['original_currency']);
        $originalCurrency = $originalCurrency === null ? null : strtoupper($originalCurrency);

        // 3. FX fields exist only for foreign payments; never recompute the frozen rate
        $hasForeignAmount = $originalCurrency !== null;

        $transactions[] = [
          'id' => (int) $row['id'],
          'referenceNo' => (string) $row['reference_no'],
          'obligationId' => (int) $row['obligation_id'],
          'paymentItemName' => (string) $row['payment_item_name'],
          'category' => (string) $row['category'],
          'amount' => $this->toIdrInt($row['amount_idr'], 'transaction amount'),
          'currency' => 'IDR',
          'originalCurrency' => $originalCurrency,
          'originalAmount' => $hasForeignAmount
            ? $this->toDecimalFloat($row['original_amount'], 2)
            : null,
          'exchangeRate' => $hasForeignAmount
            ? $this->toDecimalFloat($row['exchange_rate'], 4)
            : null,
          'exchangeRateDate' => $hasForeignAmount
            ? $this->formatDateOnly($row['exchange_rate_date'])
            : null,
          'method' => $this->nullIfBlank($row['method']),
          'paidAt' => $this->formatWibTimestamp($row['paid_at']),
          'status' => (string) $row['status'],
          'notes' => $this->nullIfBlank($row['notes']),
          'recordedBy' => $this->nullIfBlank($row['recorded_by_name']),
        ];
      }

      return $transactions;
    } catch (Throwable $e) {
      $this->respondServerError('Failed to fetch jamaah payment transactions', $e);
    }
  }

  /**
   * Build the unfiltered history header summary from the normalized rows.
   * `totalPaid` and `transactionCount` count `verified` rows only, and the
   * first verified row is the latest payment because the fetcher already
   * orders `paid_at DESC, id DESC`.
   *
   * @param array<int,array<string,mixed>> $transactions normalized rows
   * @return array{totalPaid:int,transactionCount:int,lastPayment:?array<string,mixed>}
   */
  private function buildTransactionSummary(array $transactions)
  {
    $totalPaid = 0;
    $transactionCount = 0;
    $lastPayment = null;

    foreach ($transactions as $transaction) {
      // 1. pending and rejected transactions never count toward paid values
      if ($transaction['status'] !== self::TRANSACTION_VERIFIED) {
        continue;
      }

      $transactionCount++;
      $totalPaid += $transaction['amount'];

      // 2. the newest verified row drives the "pembayaran terakhir" card
      if ($lastPayment === null) {
        $lastPayment = [
          'amount' => $transaction['amount'],
          'paymentItemName' => $transaction['paymentItemName'],
          'paidAt' => $transaction['paidAt'],
        ];
      }
    }

    return [
      'totalPaid' => $this->toIdrInt($totalPaid, 'history total paid'),
      'transactionCount' => $transactionCount,
      'lastPayment' => $lastPayment,
    ];
  }

  /**
   * Distinct WIB years from the caller's `verified` + `pending` transactions,
   * newest first. Rejected rows never populate the year select (contract §5.3).
   *
   * @param array<int,array<string,mixed>> $transactions normalized rows
   * @return array<int,int>
   */
  private function collectTransactionYears(array $transactions)
  {
    $years = [];

    foreach ($transactions as $transaction) {
      // 1. skip rejected rows and any row without a usable timestamp
      if (!in_array($transaction['status'], [self::TRANSACTION_VERIFIED, self::TRANSACTION_PENDING], true)) {
        continue;
      }

      $paidAt = $transaction['paidAt'];

      if ($paidAt === null) {
        continue;
      }

      // 2. the ISO timestamp is already WIB, so its prefix is YEAR(paid_at) at +07:00
      $years[(int) substr($paidAt, 0, 4)] = true;
    }

    $years = array_keys($years);
    rsort($years);

    return $years;
  }

  /**
   * Narrow normalized transactions by the validated filters. Search is a
   * literal, case-insensitive match on `paymentItemName`, `referenceNo`, and
   * `notes`, so `%`, `_`, and `\` are never treated as wildcards.
   *
   * @param array<int,array<string,mixed>> $transactions normalized rows
   * @return array<int,array<string,mixed>>
   */
  private function filterTransactions(array $transactions, $search, $category, $year)
  {
    $filtered = [];

    foreach ($transactions as $transaction) {
      // 1. category is an exact enum comparison
      if ($category !== self::FILTER_ALL && $transaction['category'] !== $category) {
        continue;
      }

      // 2. the year filter is the WIB calendar year of paid_at
      if ($year !== self::FILTER_ALL) {
        $paidAt = $transaction['paidAt'];

        if ($paidAt === null || (int) substr($paidAt, 0, 4) !== (int) $year) {
          continue;
        }
      }

      // 3. an empty search matches everything; otherwise any field may match
      if ($search !== '') {
        $matched = false;

        foreach ([
          (string) $transaction['paymentItemName'],
          (string) $transaction['referenceNo'],
          (string) ($transaction['notes'] ?? ''),
        ] as $haystack) {
          if (mb_stripos($haystack, $search, 0, 'UTF-8') !== false) {
            $matched = true;
            break;
          }
        }

        if (!$matched) {
          continue;
        }
      }

      $filtered[] = $transaction;
    }

    return $filtered;
  }

  // =========================================================================
  // JAMAAH PROFILE BLOCK (tasks.md §3.7)
  // =========================================================================

  /**
   * Build the dashboard `jamaah` block from the session user and the departure
   * row. `batch` follows D3: the active kloter first, then the newest row.
   *
   * @return array{userId:int,fullName:string,batch:?string,zone:?string}
   */
  private function fetchJamaahProfile($userId)
  {
    try {
      $this->prepareFinanceSession();

      // 1. identity fields always come from the database, never from the body
      $stmt = $this->conn->prepare("
        SELECT id, nama_lengkap, zona
        FROM users
        WHERE id = ?
        LIMIT 1
      ");
      $stmt->execute([(int) $userId]);
      $user = $stmt->fetch(PDO::FETCH_ASSOC);

      if (!$user) {
        throw new RuntimeException('Jamaah profile not found for the session user.');
      }

      // 2. D3: prefer status_jamaah = 'aktif', then the newest departure row
      $stmt = $this->conn->prepare("
        SELECT kloter
        FROM keberangkatan
        WHERE user_id = ?
        ORDER BY (status_jamaah = 'aktif') DESC, id DESC
        LIMIT 1
      ");
      $stmt->execute([(int) $userId]);
      $batch = $this->nullIfBlank($stmt->fetchColumn());

      // 3. batch and zone are nullable strings; blank rows become JSON null
      return [
        'userId' => (int) $user['id'],
        'fullName' => (string) $user['nama_lengkap'],
        'batch' => $batch,
        'zone' => $this->nullIfBlank($user['zona']),
      ];
    } catch (Throwable $e) {
      $this->respondServerError('Failed to fetch jamaah profile block', $e);
    }
  }

  // =========================================================================
  // EXCHANGE RATE SNAPSHOT (tasks.md §4.1)
  // =========================================================================

  /**
   * Read the SAR -> IDR snapshot for the dashboard rate card. Any service
   * failure or missing cache collapses to `null` so the summary still answers
   * `200` with the rest of its payload (contract §5.1, FR-56). A rate is never
   * fabricated here.
   *
   * @return array<string,mixed>|null
   */
  private function fetchExchangeRateSnapshot()
  {
    try {
      $service = new ExchangeRateService($this->conn);
      $snapshot = $service->getSnapshot(self::SUPPORTED_BASE, self::SUPPORTED_QUOTE);

      return is_array($snapshot) ? $snapshot : null;
    } catch (Throwable $e) {
      // a rate outage must never break the dashboard
      error_log('Failed to load the exchange rate for the finance summary: ' . $e->getMessage());

      return null;
    }
  }
}
