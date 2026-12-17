<?php

/**
 * SAR -> IDR exchange-rate service for the jamaah finance pages.
 *
 * The dashboard rate card must never receive a fabricated value (PRD FR-56).
 * This service therefore follows a strict policy: only a row read from
 * `exchange_rates` or a fully validated Frankfurter payload may be returned.
 * When neither is available it returns null and lets the caller decide how to
 * degrade.
 *
 * Cache matrix (tasks.md §2.3):
 * - fresh hit          : fetched_at <= 24h  -> return cached, isStale = false
 * - refresh success    : stale/missing      -> upsert, return fresh snapshot
 * - stale-with-cache   : upstream failure   -> return cached, isStale = true
 * - no-cache failure   : upstream failure   -> return null
 *
 * A failed refresh also writes `last_refresh_attempt_at` so the next call
 * inside the 10-minute backoff window is served from the cache instead of
 * hitting the upstream again.
 *
 * Reference: docs/finance-simak/jamaah/api-contract.md §5.4
 *            docs/finance-simak/jamaah/tasks.md Phase 2
 */

class ExchangeRateService
{
  private $conn;

  // =========================================================================
  // CONFIGURATION
  // =========================================================================

  /** Upstream label persisted in `exchange_rates.source`. */
  private const SOURCE = 'frankfurter';

  /** Frankfurter v2 base URL. The pair endpoint is appended by the request helper. */
  private const API_BASE = 'https://api.frankfurter.dev/v2';

  /** v2 pair endpoint, called as GET /rates?base=SAR&quotes=IDR. */
  private const API_PATH = '/rates';

  /** The only supported pair (contract FR-49; USD is excluded). */
  private const BASE_CURRENCY = 'SAR';
  private const QUOTE_CURRENCY = 'IDR';

  /** A cached rate is reused for 24 hours before a refresh is attempted. */
  private const CACHE_TTL_SECONDS = 86400;

  /** After a failed refresh, retries are suppressed for 10 minutes. */
  private const REFRESH_BACKOFF_SECONDS = 600;

  /** cURL budgets: 3s to connect, 5s for the whole request. */
  private const CONNECT_TIMEOUT_SECONDS = 3;
  private const TOTAL_TIMEOUT_SECONDS = 5;

  /** All finance timestamps are rendered as WIB (contract §4). */
  private const TIMEZONE = 'Asia/Jakarta';

  /**
   * HTTP base used by the private request helper.
   *
   * It mirrors API_BASE in production. The isolated failure checks in
   * tasks.md §2.4 point this property at an unreachable host through
   * reflection; no public setter exists, so callers cannot redirect traffic.
   */
  private $apiBase = self::API_BASE;

  public function __construct($dbConnection)
  {
    $this->conn = $dbConnection;
  }

  // =========================================================================
  // PUBLIC ACTIONS
  // =========================================================================

  /**
   * Report whether the pair is supported. The controller uses this to answer
   * 400 before touching the cache or the network (contract §5.4, decision D8).
   */
  public function isPairSupported($base, $quote): bool
  {
    return $this->normalizeCurrency($base) === self::BASE_CURRENCY
      && $this->normalizeCurrency($quote) === self::QUOTE_CURRENCY;
  }

  /**
   * Return the current exchange-rate snapshot, or null when no verified value
   * exists. The snapshot shape matches contract §5.4:
   *
   * [
   *   'base'      => 'SAR',
   *   'quote'     => 'IDR',
   *   'rate'      => 4901.52,                  // float, max 4 decimals
   *   'rateDate'  => '2026-12-03',             // YYYY-MM-DD
   *   'source'    => 'frankfurter',
   *   'fetchedAt' => '2026-12-03T19:02:31+07:00',
   *   'isStale'   => false,                    // bool
   * ]
   */
  public function getSnapshot($base = self::BASE_CURRENCY, $quote = self::QUOTE_CURRENCY)
  {
    $base = $this->normalizeCurrency($base);
    $quote = $this->normalizeCurrency($quote);

    if (!$this->isPairSupported($base, $quote)) {
      return null;
    }

    $cached = null;

    try {
      $this->prepareSession();

      // 1. read the newest cached row for the pair
      $cached = $this->readCachedRate($base, $quote);

      // 2. fresh cache: serve it without any network call
      if ($cached !== null && (int) $cached['age_seconds'] <= self::CACHE_TTL_SECONDS) {
        return $this->formatSnapshot($cached, false);
      }

      // 3. stale cache inside the backoff window: keep it, skip the upstream
      if ($cached !== null && $this->isRefreshBackedOff($cached)) {
        return $this->formatSnapshot($cached, true);
      }

      // 4. one refresh attempt, shared by the stale and empty cache paths
      $fresh = $this->fetchUpstreamRate($base, $quote);

      if ($fresh !== null) {
        $stored = $this->storeRate($base, $quote, $fresh);

        if ($stored !== null) {
          return $this->formatSnapshot($stored, false);
        }

        return null;
      }

      // 5. upstream failed: keep the cache when present, otherwise fail closed
      if ($cached !== null) {
        $this->markRefreshAttempt((int) $cached['id']);

        return $this->formatSnapshot($cached, true);
      }

      return null;
    } catch (Throwable $e) {
      // never leak a stack trace or SQL text; serve the cache if we still can
      error_log('Exchange rate service failure: ' . $e->getMessage());

      if ($cached === null) {
        return null;
      }

      try {
        return $this->formatSnapshot($cached, true);
      } catch (Throwable $formatError) {
        error_log('Failed to format cached exchange rate: ' . $formatError->getMessage());

        return null;
      }
    }
  }

  // =========================================================================
  // CACHE HELPERS
  // =========================================================================

  /**
   * Read the newest row for the pair, plus the age columns used by the
   * freshness and backoff checks. Age is computed by MySQL so PHP and the
   * database can never disagree about time zones.
   */
  private function readCachedRate($base, $quote)
  {
    $stmt = $this->conn->prepare(
      "SELECT
         id,
         base_currency,
         quote_currency,
         rate,
         rate_date,
         source,
         fetched_at,
         last_refresh_attempt_at,
         TIMESTAMPDIFF(SECOND, fetched_at, NOW()) AS age_seconds,
         TIMESTAMPDIFF(SECOND, last_refresh_attempt_at, NOW()) AS last_attempt_age_seconds
       FROM exchange_rates
       WHERE base_currency = ? AND quote_currency = ?
       ORDER BY rate_date DESC, id DESC
       LIMIT 1"
    );
    $stmt->execute([$base, $quote]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
  }

  /**
   * A failed refresh only suppresses retries inside the 10-minute window.
   * A null attempt timestamp (never refreshed) or an expired one allows the
   * next call to try again.
   */
  private function isRefreshBackedOff($row)
  {
    if ($row['last_attempt_age_seconds'] === null) {
      return false;
    }

    return (int) $row['last_attempt_age_seconds'] < self::REFRESH_BACKOFF_SECONDS;
  }

  /**
   * Upsert the verified upstream rate on the (pair, rate_date) unique key and
   * read it back so the returned snapshot always mirrors the stored row.
   */
  private function storeRate($base, $quote, $fresh)
  {
    $stmt = $this->conn->prepare(
      "INSERT INTO exchange_rates
         (base_currency, quote_currency, rate, rate_date, source, fetched_at, last_refresh_attempt_at)
       VALUES (?, ?, ?, ?, ?, NOW(), NOW())
       ON DUPLICATE KEY UPDATE
         rate = VALUES(rate),
         source = VALUES(source),
         fetched_at = NOW(),
         last_refresh_attempt_at = NOW()"
    );
    $stmt->execute([
      $base,
      $quote,
      $fresh['rate'],
      $fresh['rate_date'],
      self::SOURCE,
    ]);

    return $this->readCachedRate($base, $quote);
  }

  /**
   * Record a failed refresh attempt on the cached row that was served.
   */
  private function markRefreshAttempt($id)
  {
    $stmt = $this->conn->prepare(
      "UPDATE exchange_rates
       SET last_refresh_attempt_at = NOW()
       WHERE id = ?"
    );
    $stmt->execute([$id]);
  }

  // =========================================================================
  // UPSTREAM HELPERS
  // =========================================================================

  /**
   * Perform one Frankfurter request. Any transport or HTTP problem is an
   * upstream failure: log it and return null (never invent a rate).
   */
  private function fetchUpstreamRate($base, $quote)
  {
    $url = rtrim($this->apiBase, '/')
      . self::API_PATH
      . '?base=' . rawurlencode($base)
      . '&quotes=' . rawurlencode($quote);

    $handle = curl_init($url);

    if ($handle === false) {
      error_log('Failed to initialise the exchange rate request.');

      return null;
    }

    curl_setopt_array($handle, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
      CURLOPT_TIMEOUT => self::TOTAL_TIMEOUT_SECONDS,
      CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_ENCODING => '',
      CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);

    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $transportError = curl_error($handle);
    curl_close($handle);

    if ($body === false || $transportError !== '') {
      error_log('Exchange rate request failed: ' . $transportError);

      return null;
    }

    if ($status < 200 || $status >= 300) {
      error_log('Exchange rate upstream returned HTTP ' . $status);

      return null;
    }

    return $this->parseUpstreamPayload($body, $base, $quote);
  }

  /**
   * Accept only a fully validated payload: decodable JSON, non-empty array,
   * matching pair, finite positive rate, and a real YYYY-MM-DD date.
   * The v2 endpoint answers an array with one object; a bare object is
   * accepted as well so a future shape change fails closed, not open.
   */
  private function parseUpstreamPayload($body, $base, $quote)
  {
    $decoded = json_decode((string) $body, true);

    if (!is_array($decoded) || $decoded === []) {
      error_log('Exchange rate upstream returned an empty or invalid JSON payload.');

      return null;
    }

    $entry = null;

    if (isset($decoded['rate'])) {
      $entry = $decoded;
    } else {
      foreach ($decoded as $row) {
        if (is_array($row) && isset($row['rate'])) {
          $entry = $row;
          break;
        }
      }
    }

    if ($entry === null) {
      error_log('Exchange rate upstream payload has no rate entry.');

      return null;
    }

    $entryBase = $this->normalizeCurrency($entry['base'] ?? '');
    $entryQuote = $this->normalizeCurrency($entry['quote'] ?? '');

    if ($entryBase !== $base || $entryQuote !== $quote) {
      error_log('Exchange rate upstream pair mismatch: ' . $entryBase . '/' . $entryQuote);

      return null;
    }

    $rate = $entry['rate'] ?? null;

    if (!is_numeric($rate) || !is_finite((float) $rate) || (float) $rate <= 0) {
      error_log('Exchange rate upstream returned an invalid rate.');

      return null;
    }

    $rateDate = (string) ($entry['date'] ?? '');

    if (!$this->isValidDate($rateDate)) {
      error_log('Exchange rate upstream returned an invalid date: ' . $rateDate);

      return null;
    }

    return [
      'rate' => round((float) $rate, 4),
      'rate_date' => $rateDate,
    ];
  }

  // =========================================================================
  // FORMATTING HELPERS
  // =========================================================================

  /**
   * Force WIB on the PDO session so NOW() and cached timestamps are
   * consistent with the rest of the finance endpoints.
   */
  private function prepareSession()
  {
    $this->conn->exec("SET time_zone = '+07:00'");
  }

  /**
   * Normalise a row into the contract §5.4 object with numeric/boolean types.
   */
  private function formatSnapshot($row, $isStale)
  {
    return [
      'base' => (string) $row['base_currency'],
      'quote' => (string) $row['quote_currency'],
      'rate' => round((float) $row['rate'], 4),
      'rateDate' => substr((string) $row['rate_date'], 0, 10),
      'source' => (string) $row['source'],
      'fetchedAt' => $this->formatTimestamp($row['fetched_at']),
      'isStale' => (bool) $isStale,
    ];
  }

  /**
   * Render a database DATETIME as ISO-8601 with the +07:00 offset.
   */
  private function formatTimestamp($value)
  {
    if ($value === null || $value === '') {
      return null;
    }

    try {
      $date = new DateTimeImmutable((string) $value, new DateTimeZone(self::TIMEZONE));

      return $date->format('Y-m-d\TH:i:sP');
    } catch (Throwable $e) {
      error_log('Failed to format exchange rate timestamp: ' . $e->getMessage());

      return null;
    }
  }

  /**
   * Validate a strict YYYY-MM-DD calendar date.
   */
  private function isValidDate($value)
  {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
      return false;
    }

    [$year, $month, $day] = array_map('intval', explode('-', $value));

    return checkdate($month, $day, $year);
  }

  /**
   * Uppercase and trim a currency code before comparing it.
   */
  private function normalizeCurrency($value)
  {
    return strtoupper(trim((string) $value));
  }
}
