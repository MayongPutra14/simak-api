<?php

/**
 * Jamaah finance controller (read-only, role `user` only).
 *
 * Batch A scope (tasks.md §3.1–§3.3): the shared response envelope, the
 * session/role guard, and the strict input validators. The obligation and
 * transaction normalizers land in §3.4–§3.5 and the four public actions in
 * Phase 4, so this file intentionally exposes no action yet.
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

  public function __construct($dbConnection)
  {
    $this->conn = $dbConnection;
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
}
