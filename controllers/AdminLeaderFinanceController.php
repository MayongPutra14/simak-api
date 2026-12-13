<?php

/**
 * Shared Admin & Leader finance controller (read-only, role-scoped).
 *
 * Phase 2.1 (tasks.md §2.1): the JSON response envelope and the generic
 * server-error branch.
 *
 * Phase 2.2 (tasks.md §2.2): the session guard, the entrypoint role, the
 * zone/batch scope resolver, and the `capabilities` / `scope` builders.
 * Every future action must call `getFinanceContext()` before reading a payload
 * field or running a query.
 *
 * Phase 2.3 (tasks.md §2.3): the strict input validators. They replace the
 * lenient admin scope normalization, keep the leader body `zone` / `batch`
 * ignored, and answer `400` with exactly one `errors` key and the contract §8
 * Indonesian message.
 *
 * Phase 2.4 (tasks.md §2.4): the WIB session pin and the serialization helpers
 * (timestamp, date, blank, IDR integer, decimal, percentage).
 *
 * Phase 2.5 (tasks.md §2.5): the single status/enum authority —
 * `normalizeTransactionStatus()` (decision D6), `normalizeObligationStatus()`
 * (D2 override), the jamaah aggregate status, and the effective-row predicates.
 *
 * Phase 3.1–3.5 (tasks.md §3.1, §3.3–§3.5): the first shared read-model batch.
 * `buildPilgrimSummary()` pre-aggregates `verified` pilgrim money per obligation
 * so a multi-join can never inflate `totalPaid`; `fetchOrganizationSummary()`,
 * `fetchOrganizationPage()`, `normalizeOrganizationRow()`, and
 * `buildMonthlyActivity()` own the organization reads; `buildRecentTransactions()`
 * maps both sources to the ledger row shape. This batch mounts
 * `get_finance_overview` (contract §7.1) and `get_organization_finance`
 * (contract §7.4); the remaining actions and the entrypoint wiring stay pending.
 *
 * Phase 3.1 / 3.2 / 3.5 and 4.2 / 4.3 (tasks.md §3.1, §3.2, §3.5, §4.2, §4.3):
 * the jamaah read model. `buildJamaahAggregateRowsSql()` is the one scoped
 * aggregate query behind the list, its counters, and `filterOptions.batches`;
 * `fetchJamaahObligations()` / `fetchJamaahTransactions()` normalize the detail
 * payload to the contract §6.7 / §6.8 shapes. This mounts
 * `get_jamaah_payment_summary` (contract §7.2) and `get_jamaah_payment_detail`
 * (contract §7.3).
 *
 * Phase 3.4 and 5.2 / 5.3 (tasks.md §3.4, §5.2, §5.3): the unified ledger and
 * the last two read actions. `buildLedgerSummaryBlock()`, the per-source ledger
 * WHERE builders, and `fetchLedgerSlice()` finish the merged history: scope and
 * every filter run in SQL before the merge, the merged page is sorted
 * `occurredAt DESC, id DESC` and paginated in PHP, and money totals stay
 * separated per domain. This mounts `get_zone_finance_summary` (contract §7.5)
 * and `get_finance_transaction_history` (contract §7.6).
 *
 * Contract rules encoded here:
 * - `data` is present on `200` only; error responses never carry partial data.
 * - `400` failures name the first offending field in `errors`.
 * - `401` covers a missing session, a wrong entrypoint role, and a leader
 *   without an assigned zone, each with its exact Indonesian message.
 * - `500` messages are generic; the cause is written to `error_log` only.
 * - Leader scope is read from the PHP session and can never be widened by the
 *   body `zone` / `batch` (contract §3).
 * - Money is a raw JSON integer; timestamps are WIB; nullable values are null.
 *
 * Phase 0.2 / 2.1 / 2.2 of the Phase 2 plan (tasks.md):
 * `buildCapabilities()` now returns the full contract §3 block for both roles;
 * `requireAdminAction()` is the single `401` guard behind the five admin-only
 * actions; and the `beginMutation()` / `commitMutation()` /
 * `rollbackMutation()` skeleton owns the one transaction that every mutation
 * shares with its audit row. `respond()` refuses to emit a payload while a
 * mutation transaction is still open, so `data.auditId` can only ever come from
 * a committed audit insert.
 *
 * Phase 2.3 / 2.4 of the Phase 2 plan (tasks.md §2.3, §2.4): the audit
 * authority — `buildPaymentItemSnapshot()`, `buildJamaahPaymentSnapshot()`,
 * `buildJamaahObligationSnapshot()`, `buildOrganizationSnapshot()`,
 * `resolveCanonicalStatus()` (D5), `resolveAuditReferenceNo()` (§14.4),
 * `resolveAuditZone()` (D13), the atomic `insertFinanceAuditLog()` and the D4
 * `findExistingAuditId()` lookup — plus the four `SELECT ... FOR UPDATE` target
 * locks, `fetchObligationContext()`, and the organization write-zone resolver.
 *
 * Phase 2.5 / 2.6 of the Phase 2 plan (tasks.md §2.5, §2.6): the FX gateway
 * (`resolveSarRate()` over the read-only `ExchangeRateService`, the fail-closed
 * `errors.exchangeRate` mapping, `computeIdrFromSar()`, and the IDR/SAR amount
 * assertions), the transactional `TRX-` / `ORG-` reference generators with the
 * unique-key retry, and the full §0.C validator set. D15 precedence is enforced
 * by staged `collectError()` calls, so the first offending field in contract
 * order wins no matter which validator runs first.
 *
 * Phase 3.1 / 3.2 (tasks.md §3.1, §3.2, contract §8.1, §8.2): the admin-only
 * payment item list and create flow. `getPaymentItems()` reads an unfiltered
 * summary with a filtered, literal-search page; `createPaymentItem()` inserts
 * the item, bulk-assigns every `role = 'user'` obligation, and writes the
 * `ITM-%04d` create audit row in one transaction.
 *
 * Phase 4.1 / 4.2 (tasks.md §4.1, §4.2, contract §9.1): the admin-only Holy Land
 * payment report. `getHolyLandPaymentReport()` serves unfiltered cards and the
 * obligation status breakdown, then a filtered transaction page and a filtered
 * obligation page with independent pagination.
 *
 * Phase 5.1 / 5.2 (tasks.md §5.1, §5.2, contract §10.1):
 * `recordJamaahPayment()` — the shared pilgrim payment mutation. The owning
 * obligation is locked before the remaining-balance check, the new row is
 * stored as `pending`, and exactly one `create` audit row commits with it. An
 * IDR credit stores no FX snapshot; a SAR credit freezes the verified
 * `SAR`→`IDR` snapshot on the transaction and fails closed to
 * `errors.exchangeRate` when no rate exists.
 *
 * Phase 5.3 (tasks.md §5.3, contract §10.2): `updateJamaahPayment()` — the shared
 * correction. A rejected row is immutable, a verified row stays money-effective
 * and reads emit `corrected`, `SAR → SAR` keeps the frozen rate, `IDR → SAR`
 * needs a fresh snapshot, `SAR → IDR` clears the FX columns, and one `correct`
 * audit row carries the full before/after snapshots.
 *
 * Phase 5.4 (tasks.md §5.4, contract §10.3, §10.4): `verifyJamaahPayment()` and
 * `rejectJamaahPayment()` — the money gate. Verify moves `pending → verified`,
 * reject moves `pending`/`verified → rejected` without ever deleting a row, and
 * both re-derive the owning obligation through `syncObligationStatus()` while
 * preserving an active manual override. Repeating either action is a D4 no-op
 * that reuses the existing audit id instead of writing a second row.
 *
 * Phase 5.5 (tasks.md §5.5, contract §10.5): `overrideObligationStatus()` writes
 * only `user_payment_obligations.status` / `status_note`, so a manual `paid`
 * may coexist with `remainingAmount > 0`, and one `manual_override` /
 * `jamaah_obligation` audit row carries `{ status, statusNote }` snapshots.
 *
 * Phase 6.1 (tasks.md §6.1, contract §10.6): `recordOrganizationTransaction()` —
 * organizational cash never mixes with pilgrim money. The write zone follows D9
 * (admin body zone, leader session zone), an optional `relatedUserId` must be a
 * jamaah inside that zone, and one `create` audit row commits with the `posted`
 * `ORG-YYYYMMDD-NNNN` row.
 *
 * Reference: docs/finance-simak/admin-leader/api-contract.md §2–§8
 *            docs/finance-simak/admin_only/api-contract.md §3, §5, §10, §13, §14.3
 */

require_once __DIR__ . '/../api/auth.php';
require_once __DIR__ . '/ExchangeRateService.php';

class AdminLeaderFinanceController
{
  private $conn;

  // =========================================================================
  // CONFIGURATION
  // =========================================================================

  /** Roles that may read the shared finance surface. */
  private const ROLE_ADMIN = 'admin';
  private const ROLE_LEADER = 'leader';

  /** Entrypoint file names mapped to the role they are allowed to serve. */
  private const ENTRYPOINT_ADMIN = 'admin.php';
  private const ENTRYPOINT_LEADER = 'leader.php';

  /** `all` means "no filter" for every scope filter (contract §7). */
  private const FILTER_ALL = 'all';

  /** The audit log `zone` filter value for Global payment-item rows (§11.1). */
  private const FILTER_GLOBAL = 'global';

  /** Scope zone modes: every standard filter rejects `global`, the audit read accepts it. */
  private const SCOPE_ZONE_STANDARD = 'standard';
  private const SCOPE_ZONE_AUDIT = 'audit';

  /** The fixed zone alphabet; no other value is a valid zone. */
  private const ZONES = ['A', 'B', 'C', 'D', 'E', 'F'];

  // =========================================================================
  // FILTER ENUMS (contract §5, §7)
  // =========================================================================

  /** Jamaah aggregate statuses (contract §5, §7.2). */
  private const OBLIGATION_STATUSES = ['all', 'paid', 'partial', 'unpaid'];

  /** Organization transaction types (contract §5, §7.4). */
  private const ORGANIZATION_TYPES = ['all', 'income', 'expense'];

  /** Unified history row types (contract §5, §7.6). */
  private const HISTORY_TYPES = [
    'all',
    'jamaah_payment',
    'organization_income',
    'organization_expense',
  ];

  /** Unified history display statuses (contract §5.1, §7.6). */
  private const HISTORY_STATUSES = ['all', 'posted', 'pending', 'corrected', 'cancelled'];

  // =========================================================================
  // LIMITS (tasks.md §0.2)
  // =========================================================================

  /** `search` is trimmed and measured in characters, not bytes. */
  private const SEARCH_MAX_LENGTH = 100;

  /** `batch` is the kloter text; the contract caps it at 20 characters. */
  private const BATCH_MAX_LENGTH = 20;

  /** Accepted `period` years (tasks.md §0.2). */
  private const YEAR_MIN = 1900;
  private const YEAR_MAX = 2100;

  /** Overview preview limits (contract §7.1). */
  private const RECENT_LIMIT_DEFAULT = 5;
  private const RECENT_LIMIT_MIN = 1;
  private const RECENT_LIMIT_MAX = 20;

  /** Detail transaction limit (contract §7.3). */
  private const TRANSACTION_LIMIT_DEFAULT = 20;
  private const TRANSACTION_LIMIT_MIN = 1;
  private const TRANSACTION_LIMIT_MAX = 50;

  /** List pagination limits (contract §7.2, §7.4, §7.6). */
  private const PER_PAGE_DEFAULT = 10;
  private const PER_PAGE_MIN = 5;
  private const PER_PAGE_MAX = 50;

  /** Payment item list pagination (contract §8.1). */
  private const ITEM_PER_PAGE_DEFAULT = 8;

  // =========================================================================
  // STATUS AUTHORITY (tasks.md §2.5, contract §5.1)
  // =========================================================================

  /** Raw `payment_transactions.status` values. */
  private const PAYMENT_STATUS_VERIFIED = 'verified';
  private const PAYMENT_STATUS_PENDING = 'pending';
  private const PAYMENT_STATUS_REJECTED = 'rejected';

  /** Raw `organization_transactions.status` values (no `corrected` enum value). */
  private const ORGANIZATION_STATUS_POSTED = 'posted';
  private const ORGANIZATION_STATUS_PENDING = 'pending';
  private const ORGANIZATION_STATUS_VOID = 'void';

  /** Display statuses emitted by the API (contract §5.1). */
  private const DISPLAY_POSTED = 'posted';
  private const DISPLAY_PENDING = 'pending';
  private const DISPLAY_CORRECTED = 'corrected';
  private const DISPLAY_CANCELLED = 'cancelled';

  /** Derived obligation/jamaah statuses (contract §9). */
  private const DERIVED_PAID = 'paid';
  private const DERIVED_PARTIAL = 'partial';
  private const DERIVED_UNPAID = 'unpaid';

  /** Normalization sources for `normalizeTransactionStatus()`. */
  private const STATUS_SOURCE_JAMAAH = 'jamaah';
  private const STATUS_SOURCE_ORGANIZATION = 'organization';

  /**
   * Decision D6 maps. `corrected` is never a stored value: it is derived from a
   * correction record at read time.
   */
  private const JAMAAH_STATUS_MAP = [
    self::PAYMENT_STATUS_VERIFIED => self::DISPLAY_POSTED,
    self::PAYMENT_STATUS_PENDING => self::DISPLAY_PENDING,
    self::PAYMENT_STATUS_REJECTED => self::DISPLAY_CANCELLED,
  ];

  private const ORGANIZATION_STATUS_MAP = [
    self::ORGANIZATION_STATUS_POSTED => self::DISPLAY_POSTED,
    self::ORGANIZATION_STATUS_PENDING => self::DISPLAY_PENDING,
    self::ORGANIZATION_STATUS_VOID => self::DISPLAY_CANCELLED,
  ];

  /**
   * Inverse D6 maps: the raw database value that produces one display status.
   * `corrected` is intentionally absent because it is derived, never stored, so
   * a `corrected` filter matches no row in Phase 1.
   */
  private const JAMAAH_RAW_STATUS_BY_DISPLAY = [
    self::DISPLAY_POSTED => self::PAYMENT_STATUS_VERIFIED,
    self::DISPLAY_PENDING => self::PAYMENT_STATUS_PENDING,
    self::DISPLAY_CANCELLED => self::PAYMENT_STATUS_REJECTED,
  ];

  private const ORGANIZATION_RAW_STATUS_BY_DISPLAY = [
    self::DISPLAY_POSTED => self::ORGANIZATION_STATUS_POSTED,
    self::DISPLAY_PENDING => self::ORGANIZATION_STATUS_PENDING,
    self::DISPLAY_CANCELLED => self::ORGANIZATION_STATUS_VOID,
  ];

  /**
   * Raw-status aliases also accepted by the history `status` filter, mapped onto
   * their display status. The canonical contract values stay the documented
   * ones (contract §7.6); the aliases only spare a client that sends the source
   * enum from a validation failure.
   */
  private const HISTORY_STATUS_ALIASES = [
    'verified' => self::DISPLAY_POSTED,
    'rejected' => self::DISPLAY_CANCELLED,
  ];

  // =========================================================================
  // AUDIT TRAIL CONSTANTS (tasks.md §2.3, contract §6.1, §6.2, §14.2)
  // =========================================================================

  /** `finance_audit_logs.entity_type` values (contract §6.2). */
  private const AUDIT_ENTITY_PAYMENT_ITEM = 'payment_item';
  private const AUDIT_ENTITY_JAMAAH_PAYMENT = 'jamaah_payment';
  private const AUDIT_ENTITY_JAMAAH_OBLIGATION = 'jamaah_obligation';
  private const AUDIT_ENTITY_ORGANIZATION = 'organization_transaction';

  /** Every accepted `finance_audit_logs.entity_type`, in contract order. */
  private const AUDIT_ENTITY_TYPES = [
    self::AUDIT_ENTITY_PAYMENT_ITEM,
    self::AUDIT_ENTITY_JAMAAH_PAYMENT,
    self::AUDIT_ENTITY_JAMAAH_OBLIGATION,
    self::AUDIT_ENTITY_ORGANIZATION,
  ];

  /** `finance_audit_logs.action_type` values (contract §6.1). */
  private const AUDIT_ACTION_CREATE = 'create';
  private const AUDIT_ACTION_UPDATE = 'update';
  private const AUDIT_ACTION_CORRECT = 'correct';
  private const AUDIT_ACTION_MANUAL_OVERRIDE = 'manual_override';
  private const AUDIT_ACTION_DEACTIVATE = 'deactivate';
  private const AUDIT_ACTION_REACTIVATE = 'reactivate';
  private const AUDIT_ACTION_VERIFY = 'verify';
  private const AUDIT_ACTION_REJECT = 'reject';
  private const AUDIT_ACTION_VOID = 'void';

  /** Every accepted `finance_audit_logs.action_type`, in contract order. */
  private const AUDIT_ACTION_TYPES = [
    self::AUDIT_ACTION_CREATE,
    self::AUDIT_ACTION_UPDATE,
    self::AUDIT_ACTION_CORRECT,
    self::AUDIT_ACTION_MANUAL_OVERRIDE,
    self::AUDIT_ACTION_DEACTIVATE,
    self::AUDIT_ACTION_REACTIVATE,
    self::AUDIT_ACTION_VERIFY,
    self::AUDIT_ACTION_REJECT,
    self::AUDIT_ACTION_VOID,
  ];

  /** Column limits from `finance_audit_logs` (§14.2), enforced before SQL. */
  private const AUDIT_REFERENCE_MAX_LENGTH = 40;
  private const AUDIT_NOTE_MAX_LENGTH = 255;

  // =========================================================================
  // WRITE ENUMS AND FIELD LIMITS (tasks.md §0.C, contract §8–§10)
  // =========================================================================

  /** `payment_items.category` values written by the item actions (contract §6). */
  private const ITEM_CATEGORIES = ['pilgrim_payment', 'holy_land_payment'];

  /** `status` filter values of `get_payment_items` (contract §8.1). */
  private const ITEM_FILTER_STATUSES = ['all', 'active', 'inactive'];

  /** `filterOptions.statuses` of `get_payment_items`, without the `all` sentinel. */
  private const ITEM_STATUS_OPTIONS = ['active', 'inactive'];

  /** `status` filter values of the Holy Land report (contract §9.1). */
  private const HOLY_LAND_STATUSES = ['all', 'paid', 'partial', 'unpaid'];

  /** Manual obligation override statuses (contract §10.5). */
  private const OBLIGATION_OVERRIDE_STATUSES = ['paid', 'partial', 'unpaid'];

  /** Organization cash types accepted on a write (contract §10.6). */
  private const ORGANIZATION_WRITE_TYPES = ['income', 'expense'];

  /** Payment currencies (contract §10.1). */
  private const PAYMENT_CURRENCIES = ['IDR', 'SAR'];

  /** The currency sub-phase 5.1 credits; SAR is shipped in sub-phase 5.2. */
  private const CURRENCY_IDR = 'IDR';
  private const CURRENCY_SAR = 'SAR';

  /** Audit read `entityType` values, `all` plus contract §6.2 (contract §11.1). */
  private const AUDIT_ENTITY_FILTERS = [
    'all',
    'payment_item',
    'jamaah_payment',
    'jamaah_obligation',
    'organization_transaction',
  ];

  /** Audit read `actionType` values, `all` plus contract §6.1 (contract §11.1). */
  private const AUDIT_ACTION_FILTERS = [
    'all',
    'create',
    'update',
    'correct',
    'manual_override',
    'deactivate',
    'reactivate',
    'verify',
    'reject',
    'void',
  ];

  /** Audit `actionLabel` map, verbatim contract §6.1 (contract §7.5). */
  private const AUDIT_ACTION_LABELS = [
    'create' => 'Pembuatan',
    'update' => 'Pembaruan',
    'correct' => 'Koreksi',
    'manual_override' => 'Manual Override',
    'deactivate' => 'Penonaktifan',
    'reactivate' => 'Pengaktifan',
    'verify' => 'Verifikasi',
    'reject' => 'Penolakan',
    'void' => 'Pembatalan Transaksi',
  ];

  /** Audit `entityLabel` map, verbatim contract §6.2 (contract §7.5). */
  private const AUDIT_ENTITY_LABELS = [
    'payment_item' => 'Pos Tagihan',
    'jamaah_payment' => 'Pembayaran Jamaah',
    'jamaah_obligation' => 'Kewajiban Jamaah',
    'organization_transaction' => 'Kas Organisasi',
  ];

  /** D14: canonical §14.3 snapshot keys per entity, compared in this order. */
  private const AUDIT_SNAPSHOT_KEYS = [
    'payment_item' => ['name', 'description', 'category', 'amount', 'isActive'],
    'jamaah_payment' => [
      'obligationId', 'userId', 'amount', 'currency', 'originalCurrency', 'originalAmount',
      'exchangeRate', 'exchangeRateDate', 'method', 'paidAt', 'status', 'notes',
    ],
    'jamaah_obligation' => ['status', 'statusNote'],
    'organization_transaction' => [
      'zone', 'type', 'amount', 'description', 'party', 'relatedUserId', 'occurredAt', 'status', 'notes',
    ],
  ];

  /** Actions counted as a status/definition change (contract §11.1). */
  private const AUDIT_CHANGE_ACTIONS = ['update', 'correct', 'verify', 'reject', 'manual_override'];

  /** `zoneLabel` for the nullable Global payment-item zone (contract §7.5). */
  private const AUDIT_ZONE_LABEL_GLOBAL = 'Global';
  private const AUDIT_ZONE_LABEL_PREFIX = 'Zona ';

  /** Column limits for the write payloads, enforced before SQL. */
  private const ITEM_NAME_MAX_LENGTH = 150;
  private const DESCRIPTION_MAX_LENGTH = 255;
  private const PARTY_MAX_LENGTH = 150;
  private const METHOD_MAX_LENGTH = 60;
  private const NOTES_MAX_LENGTH = 255;
  private const NOTE_MAX_LENGTH = 255;
  private const STATUS_NOTE_MAX_LENGTH = 255;

  /** Holy Land obligation pagination (contract §9.1). */
  private const OBLIGATION_PER_PAGE_DEFAULT = 10;

  // =========================================================================
  // VALIDATION PRECEDENCE (tasks.md §0.C, decisions D15)
  // =========================================================================

  /**
   * D15 order: session/role → scope → target id existence → enums → numeric
   * amounts → exchange rate → text lengths → dates. `collectError()` keeps the
   * retained error with the lowest stage, so the documented order holds even
   * when a validator runs early. A call without a stage keeps the Phase 1
   * first-wins rule byte-for-byte.
   */
  private const VALIDATION_STAGE_SCOPE = 20;
  private const VALIDATION_STAGE_TARGET = 30;
  private const VALIDATION_STAGE_ENUM = 40;
  private const VALIDATION_STAGE_AMOUNT = 50;
  private const VALIDATION_STAGE_RATE = 55;
  private const VALIDATION_STAGE_TEXT = 60;
  private const VALIDATION_STAGE_DATE = 70;

  // =========================================================================
  // REFERENCE NUMBER CONSTANTS (tasks.md §2.5, decision D8)
  // =========================================================================

  /** Server-generated reference prefixes (contract §10.1, §10.6). */
  private const REFERENCE_PREFIX_JAMAAH = 'TRX';
  private const REFERENCE_PREFIX_ORGANIZATION = 'ORG';

  /** Delimiter and sequence width of `PREFIX-YYYYMMDD-NNNN`. */
  private const REFERENCE_SEPARATOR = '-';
  private const REFERENCE_DATE_DIGITS = 8;
  private const REFERENCE_SEQUENCE_DIGITS = 4;

  /** A collision on the unique reference key is retried at most three times. */
  private const REFERENCE_ATTEMPTS = 3;

  /** The two source tables that own a unique `reference_no`. */
  private const REFERENCE_TABLE_JAMAAH = 'payment_transactions';
  private const REFERENCE_TABLE_ORGANIZATION = 'organization_transactions';

  // =========================================================================
  // SERIALIZATION CONSTANTS (tasks.md §2.4)
  // =========================================================================

  /** Every finance timestamp is rendered in WIB, never in the PHP default zone. */
  private const WIB_TIMEZONE = '+07:00';

  /** Upper bound for JSON numbers (contract §4.4). */
  private const MAX_SAFE_INTEGER = 9007199254740991;

  // =========================================================================
  // MESSAGES (contract §8 — verbatim, never paraphrased)
  // =========================================================================

  private const MSG_VALIDATION = 'Parameter permintaan tidak valid.';
  private const MSG_SERVER_ERROR = 'Terjadi kesalahan pada server. Silakan coba lagi.';
  private const MSG_SESSION_INVALID = 'Sesi login tidak valid, silakan login kembali.';
  private const MSG_ADMIN_ONLY = 'Endpoint ini hanya dapat diakses oleh admin.';
  private const MSG_LEADER_ONLY = 'Endpoint ini hanya dapat diakses oleh leader.';
  private const MSG_LEADER_NO_ZONE = 'Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.';
  private const MSG_CROSS_ZONE = 'Anda tidak memiliki akses ke data di luar zona Anda.';
  private const MSG_ADMIN_ACTION_ONLY = 'Aksi ini hanya dapat diakses oleh admin.';

  private const MSG_SEARCH_TEXT = 'search harus berupa teks.';
  private const MSG_SEARCH_LENGTH = 'search maksimal 100 karakter.';
  private const MSG_ZONE = "zone harus 'all' atau salah satu dari A, B, C, D, E, F.";
  private const MSG_BATCH = "batch harus 'all' atau berupa teks maksimal 20 karakter.";
  private const MSG_TYPE_ORGANIZATION = 'type harus salah satu dari all, income, expense.';
  private const MSG_TYPE_HISTORY = 'type harus salah satu dari all, jamaah_payment, organization_income, organization_expense.';
  private const MSG_STATUS_JAMAAH = 'status harus salah satu dari all, paid, partial, unpaid.';
  private const MSG_STATUS_HISTORY = 'status harus salah satu dari all, posted, pending, corrected, cancelled.';
  private const MSG_PERIOD = "period harus 'all', format YYYY-MM, atau YYYY-Q1 sampai YYYY-Q4.";
  private const MSG_START_DATE = "startDate harus 'all' atau tanggal berformat YYYY-MM-DD.";
  private const MSG_END_DATE = "endDate harus 'all' atau tanggal berformat YYYY-MM-DD.";
  private const MSG_DATE_RANGE = 'startDate tidak boleh melebihi endDate.';
  private const MSG_PAGE = 'page harus bilangan bulat minimal 1.';
  private const MSG_PER_PAGE = 'perPage harus bilangan bulat antara 5 dan 50.';
  private const MSG_RECENT_LIMIT = 'recentLimit harus bilangan bulat antara 1 dan 20.';
  private const MSG_TRANSACTION_LIMIT = 'transactionLimit harus bilangan bulat antara 1 dan 50.';
  private const MSG_USER_ID = 'userId harus bilangan bulat positif.';

  /**
   * Detail lookup of an id that is not an existing jamaah account. The contract
   * catalogue has no entry for this case, so it is answered as a `400` with the
   * `userId` field and the same envelope as every other validation failure.
   */
  private const MSG_JAMAAH_NOT_FOUND = 'Jamaah tidak ditemukan.';

  // =========================================================================
  // PHASE 2 MESSAGES (contract §13, §0.D — verbatim, never paraphrased)
  // =========================================================================

  private const MSG_SEARCH_JAMAAH_TEXT = 'searchJamaah harus berupa teks.';
  private const MSG_SEARCH_JAMAAH_LENGTH = 'searchJamaah maksimal 100 karakter.';
  private const MSG_SEARCH_ITEM_TEXT = 'searchItem harus berupa teks.';
  private const MSG_SEARCH_ITEM_LENGTH = 'searchItem maksimal 100 karakter.';
  private const MSG_CATEGORY = 'category harus salah satu dari all, pilgrim_payment, holy_land_payment.';
  private const MSG_STATUS_ITEMS = 'status harus salah satu dari all, active, inactive.';
  private const MSG_STATUS_HOLY_LAND = 'status harus salah satu dari all, paid, partial, unpaid.';
  private const MSG_STATUS_OVERRIDE = 'status harus salah satu dari paid, partial, unpaid.';
  private const MSG_ENTITY_TYPE = 'entityType harus salah satu dari all, payment_item, jamaah_payment, jamaah_obligation, organization_transaction.';
  private const MSG_ACTION_TYPE = 'actionType tidak valid.';
  private const MSG_ZONE_AUDIT = "zone harus 'all', 'global', atau salah satu dari A, B, C, D, E, F.";
  private const MSG_ZONE_AUDIT_LEADER = "zone harus 'all' atau zona Anda sendiri.";
  private const MSG_OBLIGATION_PAGE = 'obligationPage harus bilangan bulat minimal 1.';
  private const MSG_OBLIGATION_PER_PAGE = 'obligationPerPage harus bilangan bulat antara 5 dan 50.';
  private const MSG_ITEM_ID = 'itemId harus bilangan bulat positif.';
  private const MSG_ITEM_NOT_FOUND = 'Item pembayaran tidak ditemukan.';
  private const MSG_ITEM_NAME_REQUIRED = 'Nama item pembayaran wajib diisi.';
  private const MSG_ITEM_NAME_LENGTH = 'name maksimal 150 karakter.';
  private const MSG_DESCRIPTION_LENGTH = 'description maksimal 255 karakter.';
  private const MSG_AMOUNT_POSITIVE = 'amount harus bilangan bulat positif.';
  private const MSG_AMOUNT_OVERPAYMENT = 'Nominal pembayaran melebihi sisa kewajiban.';
  private const MSG_AMOUNT_SAR_MUST_BE_EMPTY = 'amount harus dikosongkan untuk pembayaran SAR.';
  private const MSG_IS_ACTIVE = 'isActive harus berupa boolean.';
  private const MSG_NOTE_REQUIRED = 'note wajib diisi untuk aksi ini.';
  private const MSG_NOTE_LENGTH = 'note maksimal 255 karakter.';
  private const MSG_OBLIGATION_ID = 'obligationId harus bilangan bulat positif.';
  private const MSG_OBLIGATION_NOT_FOUND = 'Kewajiban pembayaran tidak ditemukan.';
  private const MSG_TRANSACTION_ID = 'transactionId harus bilangan bulat positif.';
  private const MSG_TRANSACTION_NOT_FOUND = 'Transaksi tidak ditemukan.';
  private const MSG_TRANSACTION_REJECTED_EDIT = 'Transaksi yang ditolak tidak dapat diubah.';
  private const MSG_TRANSACTION_REJECTED_VERIFY = 'Transaksi yang ditolak tidak dapat diverifikasi.';
  private const MSG_TRANSACTION_VOID_EDIT = 'Transaksi yang dibatalkan tidak dapat diubah.';
  private const MSG_CURRENCY = 'currency harus salah satu dari IDR, SAR.';
  private const MSG_ORIGINAL_AMOUNT = 'originalAmount harus berupa angka lebih dari 0.';
  private const MSG_EXCHANGE_RATE = 'Kurs SAR–IDR tidak tersedia. Transaksi belum dapat dicatat.';
  private const MSG_PAID_AT = 'paidAt harus berupa tanggal berformat YYYY-MM-DD atau timestamp ISO-8601.';
  private const MSG_METHOD = 'method maksimal 60 karakter.';
  private const MSG_NOTES = 'notes maksimal 255 karakter.';
  private const MSG_STATUS_NOTE_REQUIRED = 'statusNote wajib diisi untuk perubahan status manual.';
  private const MSG_STATUS_NOTE_LENGTH = 'statusNote maksimal 255 karakter.';
  private const MSG_TYPE_WRITE = 'type harus salah satu dari income, expense.';
  private const MSG_DESCRIPTION_REQUIRED = 'description wajib diisi.';
  private const MSG_PARTY = 'party maksimal 150 karakter.';
  private const MSG_RELATED_USER_ID = 'relatedUserId harus bilangan bulat positif.';
  private const MSG_OCCURRED_AT = 'occurredAt harus berupa tanggal berformat YYYY-MM-DD atau timestamp ISO-8601.';

  /** Guards the one-time `SET time_zone` per request. */
  private $financeSessionPrepared = false;

  /** Lazily built read-only SAR→IDR service (decision D6, D7). */
  private $exchangeRateService = null;

  /** Stage of the retained validation error, or `null` for first-wins (D15). */
  private $validationStage = null;

  public function __construct($dbConnection)
  {
    $this->conn = $dbConnection;
  }

  // =========================================================================
  // PUBLIC ACTIONS (tasks.md §4–§5; added in later phases)
  // =========================================================================

  /**
   * Resolve the caller and the effective scope for one finance request.
   *
   * Must be the first call of every action, before any payload field is used
   * for a query. The returned `scope` is the effective scope; a body `zone` /
   * `batch` is validated and honored for an admin only, and always ignored for
   * a leader (contract §3).
   *
   * `$errors` is shared with the caller so one `400` can report the first
   * offending field of the whole request. Admin `zone` / `batch` are validated
   * here because the scope has to exist before any query runs; every other
   * field is validated by the action itself.
   *
   * @param array<string,mixed> $data   raw decoded request body
   * @param array<string,string>|null $errors first-error collector
   * @param string $zoneMode `SCOPE_ZONE_STANDARD` (default) or `SCOPE_ZONE_AUDIT`
   * @return array{user:array<string,mixed>,role:string,capabilities:array<string,mixed>,scope:array<string,mixed>}
   */
  public function getFinanceContext($data, &$errors = null, $zoneMode = self::SCOPE_ZONE_STANDARD)
  {
    $errors = is_array($errors) ? $errors : [];

    // 0. every request starts with an empty precedence tracker (D15)
    $this->validationStage = null;

    // 1. the entrypoint decides which role this request may serve
    $expectedRole = $this->resolveEntrypointRole();

    // 2. the session (refreshed from `users`) is the only identity authority
    $authUser = $this->requireSessionRole($expectedRole);

    // 3. build the metadata pair shared by every 200 response
    return [
      'user' => $authUser,
      'role' => $expectedRole,
      'capabilities' => $this->buildCapabilities($expectedRole),
      'scope' => $this->buildScope(
        $expectedRole,
        $authUser,
        is_array($data) ? $data : [],
        $errors,
        $zoneMode
      ),
    ];
  }

  /**
   * Build the design 01 financial overview (contract §7.1).
   *
   * `pilgrimSummary` counts `verified` pilgrim money and is the only block
   * narrowed by `batch`; `organizationSummary`, `monthlyActivity`, and
   * `recentTransactions` stay zone-scoped, because pilgrim payments never
   * become organization income (BR-01/BR-13/BR-14).
   */
  public function getFinanceOverview($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller and the effective scope before any payload field is read
    $errors = [];
    $context = $this->getFinanceContext($data, $errors);
    $scope = $context['scope'];

    // 2. recentLimit is the only field left; admin zone/batch were validated with the scope
    $recentLimit = $this->validateRecentLimit($data, $errors);
    $this->assertValidInput($errors);

    try {
      // 3. pin the connection to WIB before the first date-sensitive query
      $this->prepareFinanceSession();

      // 4. organization totals are read from organization_transactions only
      $organizationTotals = $this->fetchOrganizationSummary($scope, []);

      $this->respond(200, 'success', 'Ringkasan keuangan berhasil diambil.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'pilgrimSummary' => $this->buildPilgrimSummary($scope),
        'organizationSummary' => [
          'totalIncome' => $organizationTotals['totalIncome'],
          'totalExpense' => $organizationTotals['totalExpense'],
          'balance' => $organizationTotals['balance'],
        ],
        'monthlyActivity' => $this->buildMonthlyActivity($scope),
        'recentTransactions' => $this->buildRecentTransactions($scope, $recentLimit),
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build the admin/leader finance overview', $e);
    }
  }

  /**
   * Build the design 02 organization finance list (contract §7.4).
   *
   * `summary` stays unfiltered inside the caller's role scope: all zones A–F for
   * Admin, the locked session zone for Leader (contract §9 rule 7). Every filter,
   * including the Admin `zone`, narrows `filteredSummary`, `items`, and
   * `pagination` only. Organization rows carry no kloter, so `batch` is stripped
   * before the shared scope resolver and can never narrow or break this action.
   */
  public function getOrganizationFinance($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller and the effective scope before any payload field is read
    $errors = [];
    $context = $this->getFinanceContext($this->withoutBatchFilter($data), $errors);
    $scope = $context['scope'];

    // 2. validate the list filters; this action deliberately has no batch filter
    $search = $this->validateSearch($data, $errors);
    $type = $this->validateEnum(
      $data,
      'type',
      self::ORGANIZATION_TYPES,
      self::FILTER_ALL,
      self::MSG_TYPE_ORGANIZATION,
      $errors
    );
    $period = $this->validatePeriod($data, $errors);
    $pagination = $this->validatePagination($data, $errors);
    $this->assertValidInput($errors);

    try {
      // 3. pin the connection to WIB before the period and date queries
      $this->prepareFinanceSession();

      $filters = ['search' => $search, 'type' => $type, 'period' => $period];

      // 4. the header cards ignore the filters and keep the role scope: an admin
      //    zone filter narrows only the footer, items, and pagination
      $roleScope = $scope;

      if (($context['capabilities']['role'] ?? null) === self::ROLE_ADMIN) {
        $roleScope['zone'] = self::FILTER_ALL;
      }

      $summary = $this->fetchOrganizationSummary($roleScope, []);
      $filteredSummary = $this->fetchOrganizationSummary($scope, $filters);

      // 5. pagination counts the matching rows, not the page size
      $total = $filteredSummary['transactionCount'];
      $totalPages = $total > 0 ? (int) ceil($total / $pagination['perPage']) : 0;

      // 6. a page past the last row (or an empty result) yields items: []
      $items = [];

      if ($total > 0 && $pagination['page'] <= $totalPages) {
        $offset = ($pagination['page'] - 1) * $pagination['perPage'];
        $items = $this->fetchOrganizationPage($scope, $filters, $pagination['perPage'], $offset);
      }

      $this->respond(200, 'success', 'Daftar keuangan organisasi berhasil diambil.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'summary' => $summary,
        'filteredSummary' => $filteredSummary,
        'items' => array_values($items),
        'filterOptions' => [
          'zones' => $this->buildZoneFilterOptions($scope),
          'periods' => $this->fetchOrganizationPeriods($scope),
        ],
        'pagination' => [
          'page' => $pagination['page'],
          'perPage' => $pagination['perPage'],
          'total' => $total,
          'totalPages' => $totalPages,
        ],
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build the organization finance list', $e);
    }
  }

  /**
   * Build the design 03 jamaah payment list (contract §7.2).
   *
   * `summary` covers the whole role scope, so an admin `zone` / `batch` filter
   * never narrows it; `filteredSummary`, `items`, and `pagination` follow every
   * filter. Aggregate statuses are derived in SQL so the counters, the page, and
   * the ordering share one predicate.
   */
  public function getJamaahPaymentSummary($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller and the effective scope before any payload field is read
    $errors = [];
    $context = $this->getFinanceContext($data, $errors);
    $scope = $context['scope'];

    // 2. admin zone/batch were validated with the scope; validate the rest here
    $search = $this->validateSearch($data, $errors);
    $status = $this->validateEnum(
      $data,
      'status',
      self::OBLIGATION_STATUSES,
      self::FILTER_ALL,
      self::MSG_STATUS_JAMAAH,
      $errors
    );
    $pagination = $this->validatePagination($data, $errors);
    $this->assertValidInput($errors);

    try {
      // 3. pin the connection to WIB before any timestamp is formatted
      $this->prepareFinanceSession();

      // 4. the header cards ignore admin filters but stay inside the role scope
      $summaryRow = $this->fetchJamaahAggregateSummary(
        $this->buildRoleScope($scope),
        '',
        self::FILTER_ALL
      );

      // 5. the footer and the page follow the effective scope plus search/status
      $filteredRow = $this->fetchJamaahAggregateSummary($scope, $search, $status);
      $total = (int) ($filteredRow['total_jamaah'] ?? 0);
      $totalPages = $total > 0 ? (int) ceil($total / $pagination['perPage']) : 0;

      // 6. a page past the last row (or an empty result) yields items: []
      $items = [];

      if ($total > 0 && $pagination['page'] <= $totalPages) {
        $offset = ($pagination['page'] - 1) * $pagination['perPage'];
        $items = $this->fetchJamaahAggregatePage(
          $scope,
          $search,
          $status,
          $pagination['perPage'],
          $offset
        );
      }

      $this->respond(200, 'success', 'Ringkasan pembayaran jamaah berhasil diambil.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'summary' => $this->buildJamaahSummaryBlock($summaryRow, true),
        'filteredSummary' => $this->buildJamaahSummaryBlock($filteredRow, false),
        'items' => array_values($items),
        'filterOptions' => [
          'zones' => $this->buildZoneFilterOptions($scope),
          'batches' => $this->fetchJamaahBatchOptions($scope),
        ],
        'pagination' => [
          'page' => $pagination['page'],
          'perPage' => $pagination['perPage'],
          'total' => $total,
          'totalPages' => $totalPages,
        ],
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build the jamaah payment summary', $e);
    }
  }

  /**
   * Build the design 03 detail modal (contract §7.3).
   *
   * The identity, obligations, and transactions always come from the database;
   * the body only supplies `userId` and `transactionLimit`. A leader may only
   * read a jamaah inside the session zone, checked before any row is returned.
   */
  public function getJamaahPaymentDetail($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller and the effective scope before any payload field is read
    $errors = [];
    $context = $this->getFinanceContext($data, $errors);
    $scope = $context['scope'];

    // 2. userId is required; transactionLimit defaults to 20 and stays within 1–50
    $userId = $this->validateUserId($data, $errors);
    $transactionLimit = $this->validateTransactionLimit($data, $errors);
    $this->assertValidInput($errors);

    try {
      // 3. pin the connection to WIB before any timestamp is formatted
      $this->prepareFinanceSession();

      // 4. identity and D2 batch are read from the database, never from the body
      $jamaah = $this->fetchJamaahIdentity($userId);

      if ($jamaah === null) {
        $this->respond(400, 'failed', self::MSG_VALIDATION, null, [
          'userId' => self::MSG_JAMAAH_NOT_FOUND,
        ]);
      }

      // 5. the leader cross-zone guard runs before any obligation or row is read
      $this->requireLeaderZoneMatch($scope, $jamaah['zone']);

      // 6. obligations keep inactive payment items and count verified money only
      $obligations = $this->fetchJamaahObligations($userId);

      $this->respond(200, 'success', 'Detail pembayaran jamaah berhasil diambil.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'jamaah' => $jamaah,
        'summary' => $this->buildJamaahDetailSummary($obligations),
        'obligations' => $obligations,
        'transactions' => $this->fetchJamaahTransactions($userId, $transactionLimit),
        'transactionsTotal' => $this->countJamaahTransactions($userId),
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build the jamaah payment detail', $e);
    }
  }

  /**
   * Build the design 04 per-zone finance summary (contract §7.5).
   *
   * An admin sees all six zones (zero-filled when a zone has no rows) or exactly
   * one zone; a leader always sees the locked session zone, even when the body
   * sends `zone: "all"`. Every zone row keeps the two money domains apart:
   * `pilgrim` is batch-narrowed, `organization` is zone/period-scoped only.
   */
  public function getZoneFinanceSummary($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller and the effective scope before any payload field is read
    $errors = [];
    $context = $this->getFinanceContext($data, $errors);
    $scope = $context['scope'];

    // 2. admin zone/batch were validated with the scope; period is the only other filter
    $period = $this->validatePeriod($data, $errors);
    $this->assertValidInput($errors);

    try {
      // 3. pin the connection to WIB before the period bounds are computed
      $this->prepareFinanceSession();

      // 4. the returned rows are the caller's scope: A–F for an admin, one zone for a leader
      $zones = $this->resolveZoneSummaryZones($scope);

      $organizationByZone = $this->fetchZoneOrganizationTotals($zones, $period);
      $pilgrimByZone = $this->fetchZonePilgrimTotals($scope, $zones);

      // 5. zero-fill every requested zone so the chart series is always complete
      $rows = [];

      foreach ($zones as $zone) {
        $rows[] = $this->buildZoneSummaryRow(
          $zone,
          $organizationByZone[$zone] ?? [],
          $pilgrimByZone[$zone] ?? []
        );
      }

      $totals = $this->buildZoneSummaryTotals($rows);

      $this->respond(200, 'success', 'Ringkasan keuangan zona berhasil diambil.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'summary' => [
          'totalIncome' => $totals['organization']['totalIncome'],
          'totalExpense' => $totals['organization']['totalExpense'],
          'balance' => $totals['organization']['balance'],
          'zoneCount' => count($rows),
        ],
        'totals' => $totals,
        'zones' => $rows,
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build the zone finance summary', $e);
    }
  }

  /**
   * Build the design 05 unified transaction history (contract §7.6).
   *
   * Both sources are filtered in SQL before the merge, then sorted
   * `occurredAt DESC, id DESC` and paginated in PHP. `totalTransactions` counts
   * any status while `totalIncome`, `totalExpense`, and `totalJamaahPayment`
   * count effective rows only, so pilgrim money never lands in an organization
   * total (BR-01/BR-13/BR-14). Organization rows carry no kloter, so `batch` is
   * stripped before the shared scope resolver.
   */
  public function getFinanceTransactionHistory($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller and the effective scope before any payload field is read
    $errors = [];
    $context = $this->getFinanceContext($this->withoutBatchFilter($data), $errors);
    $scope = $context['scope'];

    // 2. validate the merged-ledger filters; batch is never accepted here
    $search = $this->validateSearch($data, $errors);
    $type = $this->validateEnum(
      $data,
      'type',
      self::HISTORY_TYPES,
      self::FILTER_ALL,
      self::MSG_TYPE_HISTORY,
      $errors
    );
    $status = $this->validateHistoryStatus($data, $errors);
    $startDate = $this->validateIsoDate($data, 'startDate', self::MSG_START_DATE, $errors);
    $endDate = $this->validateIsoDate($data, 'endDate', self::MSG_END_DATE, $errors);
    $this->validateDateRange($startDate, $endDate, $errors);
    $pagination = $this->validatePagination($data, $errors);
    $this->assertValidInput($errors);

    try {
      // 3. pin the connection to WIB before the inclusive date range is computed
      $this->prepareFinanceSession();

      $filters = [
        'search' => $search,
        'type' => $type,
        'status' => $status,
        'startDate' => $startDate,
        'endDate' => $endDate,
      ];

      // 4. the header cards ignore filters but stay inside the caller's role scope
      $summary = $this->buildLedgerSummaryBlock(
        $this->buildRoleScope($scope),
        $this->emptyLedgerFilters()
      );

      // 5. the footer follows every filter, and pagination.total equals its row count
      $filteredSummary = $this->buildLedgerSummaryBlock($scope, $filters);
      $total = $filteredSummary['totalTransactions'];
      $totalPages = $total > 0 ? (int) ceil($total / $pagination['perPage']) : 0;

      // 6. a page past the last row (or an empty result) yields items: []
      $items = [];

      if ($total > 0 && $pagination['page'] <= $totalPages) {
        $offset = ($pagination['page'] - 1) * $pagination['perPage'];
        $items = $this->fetchLedgerSlice($scope, $filters, $pagination['perPage'], $offset);
      }

      $this->respond(200, 'success', 'Riwayat transaksi berhasil diambil.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'summary' => $summary,
        'filteredSummary' => $filteredSummary,
        'items' => array_values($items),
        'filterOptions' => [
          'zones' => $this->buildZoneFilterOptions($scope),
          'types' => $this->buildLedgerEnumOptions(self::HISTORY_TYPES),
          'statuses' => $this->buildLedgerEnumOptions(self::HISTORY_STATUSES),
        ],
        'pagination' => [
          'page' => $pagination['page'],
          'perPage' => $pagination['perPage'],
          'total' => $total,
          'totalPages' => $totalPages,
        ],
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build the finance transaction history', $e);
    }
  }

  // =========================================================================
  // AUDIT LOG READ (tasks.md §7.1–7.2, contract §11.1)
  // =========================================================================

  /**
   * Build the design 03 audit trail (contract §11.1).
   *
   * The zone scope is role-aware and applied in SQL before `LIMIT`: an admin may
   * read every zone plus the Global (`zone IS NULL`) payment items, while a
   * leader is pinned to the session zone and never sees a Global row. `summary`
   * follows every filter; the endpoint is read-only (contract §14.5).
   */
  public function getFinanceAuditLogs($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller with the audit zone mode; `batch` is not an audit filter
    $errors = [];
    $context = $this->getFinanceContext(
      $this->withoutBatchFilter($data),
      $errors,
      self::SCOPE_ZONE_AUDIT
    );
    $scope = $context['scope'];

    // 2. validate the remaining filters; the zone already came from the audit scope
    $search = $this->validateSearch($data, $errors);
    $entityType = $this->validateEnum(
      $data,
      'entityType',
      self::AUDIT_ENTITY_FILTERS,
      self::FILTER_ALL,
      self::MSG_ENTITY_TYPE,
      $errors,
      self::VALIDATION_STAGE_ENUM
    );
    $actionType = $this->validateEnum(
      $data,
      'actionType',
      self::AUDIT_ACTION_FILTERS,
      self::FILTER_ALL,
      self::MSG_ACTION_TYPE,
      $errors,
      self::VALIDATION_STAGE_ENUM
    );
    $startDate = $this->validateIsoDate($data, 'startDate', self::MSG_START_DATE, $errors);
    $endDate = $this->validateIsoDate($data, 'endDate', self::MSG_END_DATE, $errors);
    $this->validateDateRange($startDate, $endDate, $errors);
    $pagination = $this->validatePagination($data, $errors);
    $this->assertValidInput($errors);

    try {
      // 3. pin the connection to WIB before the inclusive date range is computed
      $this->prepareFinanceSession();

      $filters = [
        'search' => $search,
        'entityType' => $entityType,
        'actionType' => $actionType,
        'startDate' => $startDate,
        'endDate' => $endDate,
      ];

      // 4. the cards and the rows share one filtered WHERE, so the counts match the page
      $summary = $this->fetchAuditLogSummary($scope, $filters);
      $total = $summary['totalActivities'];
      $totalPages = $total > 0 ? (int) ceil($total / $pagination['perPage']) : 0;

      // 5. a page past the last row (or an empty result) yields items: []
      $items = [];

      if ($total > 0 && $pagination['page'] <= $totalPages) {
        $offset = ($pagination['page'] - 1) * $pagination['perPage'];
        $items = $this->fetchAuditLogPage($scope, $filters, $pagination['perPage'], $offset);
      }

      $this->respond(200, 'success', 'Log audit keuangan berhasil diambil.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'summary' => $summary,
        'items' => array_values($items),
        'filterOptions' => [
          'zones' => $this->buildAuditZoneOptions($scope),
          'entityTypes' => $this->buildAuditEnumOptions(self::AUDIT_ENTITY_FILTERS),
          'actionTypes' => $this->buildAuditEnumOptions(self::AUDIT_ACTION_FILTERS),
        ],
        'pagination' => [
          'page' => $pagination['page'],
          'perPage' => $pagination['perPage'],
          'total' => $total,
          'totalPages' => $totalPages,
        ],
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build the finance audit log', $e);
    }
  }

  // =========================================================================
  // PAYMENT ITEM ACTIONS (tasks.md §3.1–§3.4, contract §8.1–§8.4)
  // =========================================================================

  /**
   * Build the design 01 payment item list (contract §8.1).
   *
   * Payment items are Global, so this page has no zone or batch filter: the
   * caller context is resolved without body scope filters and the emitted
   * `scope` is always `all` / `all` with both locks `false`. `summary` counts
   * every item, while `items` and `pagination` follow `search`, `category`, and
   * `status`. Inactive items stay visible under `status: "all"` so an admin can
   * reactivate them (contract §8.1).
   */
  public function getPaymentItems($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller, then reject a leader before any payload field is read
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $this->requireAdminAction($context);

    // 2. payment items are Global: no body zone or batch may narrow this page
    $scope = [
      'zone' => self::FILTER_ALL,
      'batch' => self::FILTER_ALL,
      'zoneLocked' => false,
      'batchLocked' => false,
    ];

    // 3. validate the list filters; the D15 stages keep enum errors ahead of text
    $search = $this->validateSearchField(
      $data,
      'search',
      self::MSG_SEARCH_TEXT,
      self::MSG_SEARCH_LENGTH,
      $errors
    );
    $category = $this->validatePaymentItemFilterCategory($data, $errors);
    $status = $this->validatePaymentItemFilterStatus($data, $errors);
    $pagination = $this->validatePaymentItemPagination($data, $errors);
    $this->assertValidInput($errors);

    try {
      // 4. pin the connection to WIB before any timestamp is formatted
      $this->prepareFinanceSession();

      // 5. the cards count every item; the list and pagination follow the filters
      $summary = $this->fetchPaymentItemSummary();
      $filters = ['search' => $search, 'category' => $category, 'status' => $status];
      $total = $this->countPaymentItems($filters);
      $totalPages = $total > 0 ? (int) ceil($total / $pagination['perPage']) : 0;

      // 6. a page past the last row (or an empty result) yields items: []
      $items = [];

      if ($total > 0 && $pagination['page'] <= $totalPages) {
        $offset = ($pagination['page'] - 1) * $pagination['perPage'];
        $items = $this->fetchPaymentItemPage($filters, $pagination['perPage'], $offset);
      }

      $this->respond(200, 'success', 'Daftar item pembayaran berhasil diambil.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'summary' => $summary,
        'items' => array_values($items),
        'filterOptions' => [
          'categories' => self::ITEM_CATEGORIES,
          'statuses' => self::ITEM_STATUS_OPTIONS,
        ],
        'pagination' => [
          'page' => $pagination['page'],
          'perPage' => $pagination['perPage'],
          'total' => $total,
          'totalPages' => $totalPages,
        ],
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build the payment item list', $e);
    }
  }

  /**
   * Create one payment item and assign it to every active Jamaah (contract §8.2).
   *
   * The item, its obligations, and exactly one audit row share one transaction
   * (FR-03 / BR-03, contract §14.3). The item is always created active because
   * the design create form has no status toggle. The target set is every
   * `users` row with `role = 'user'`; the legacy table has no financial active
   * flag and none is invented (decision D10).
   */
  public function createPaymentItem($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller, then reject a leader before any payload field is read
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $this->requireAdminAction($context);

    // 2. payment items are Global: the response scope never follows the body
    $scope = [
      'zone' => self::FILTER_ALL,
      'batch' => self::FILTER_ALL,
      'zoneLocked' => false,
      'batchLocked' => false,
    ];

    // 3. validate in D15 order: enum, amount, then text lengths
    $category = $this->validateItemCategory($data, $errors);
    $amount = $this->assertIdrAmount($data, 'amount', true, $errors);
    $name = $this->validateItemName($data, $errors);
    $description = $this->validateItemDescription($data, $errors);
    $this->assertValidInput($errors);

    try {
      // 4. one transaction owns the item, the bulk assignment, and the audit row
      $this->beginMutation();

      // 5. create the item active with the session actor as its creator
      $insert = $this->conn->prepare(
        'INSERT INTO payment_items (name, description, category, amount_idr, is_active, created_by)
        VALUES (:name, :description, :category, :amount_idr, 1, :created_by)'
      );
      $insert->bindValue(':name', $name, PDO::PARAM_STR);
      $insert->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $insert->bindValue(':category', $category, PDO::PARAM_STR);
      $insert->bindValue(':amount_idr', (int) $amount, PDO::PARAM_INT);
      $insert->bindValue(':created_by', (int) ($context['user']['id'] ?? 0), PDO::PARAM_INT);
      $insert->execute();

      $itemId = (int) $this->conn->lastInsertId();

      if ($itemId <= 0) {
        throw new RuntimeException('createPaymentItem(): item insert returned no row id');
      }

      // 6. assign the item to every `role = 'user'` account in one statement
      $assignment = $this->assignPaymentItemToJamaah($itemId, (int) $amount);

      // 7. read the stored row so the payload and the audit snapshot agree
      $itemRow = $this->fetchOneRow(
        'SELECT id, name, description, category, amount_idr, is_active, created_at, updated_at
          FROM payment_items
          WHERE id = :item_id
          LIMIT 1',
        ['item_id' => $itemId]
      );

      if ($itemRow === null) {
        throw new RuntimeException('createPaymentItem(): inserted item could not be read back');
      }

      // 8. one create audit row: Global zone, ITM reference, no before snapshot
      $auditId = $this->insertFinanceAuditLog(
        $context,
        self::AUDIT_ACTION_CREATE,
        self::AUDIT_ENTITY_PAYMENT_ITEM,
        $itemId,
        $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_PAYMENT_ITEM, $itemRow),
        null,
        null,
        $this->buildPaymentItemSnapshot($itemRow),
        null
      );

      // 9. the item and its obligations only exist once the audit row commits too
      $this->commitMutation();

      $this->respond(
        200,
        'success',
        'Item pembayaran berhasil dibuat dan diterapkan kepada seluruh jamaah.',
        [
          'capabilities' => $context['capabilities'],
          'scope' => $scope,
          'item' => $this->normalizePaymentItemRow($itemRow),
          'assignment' => $assignment,
          'auditId' => $auditId,
        ]
      );
    } catch (Throwable $e) {
      $this->rollbackMutation();
      $this->respondServerError('Failed to create the payment item', $e);
    }
  }

  /**
   * Update one payment item definition (contract §8.3).
   *
   * Only `payment_items` is written: the amount captured in
   * `user_payment_obligations.amount_idr` and every `payment_transactions` row
   * stay frozen (FR-06, decision D11). Category changes are allowed because the
   * Holy Land report reads the item's current category, and the audit row keeps
   * both the before and after category. `obligationImpact.updatedCount` is
   * always `0`; `preservedCount` is the number of existing obligations for the
   * item. The update and its single `update` audit row share one transaction.
   */
  public function updatePaymentItem($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller, then reject a leader before any payload field is read
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $this->requireAdminAction($context);

    // 2. payment items are Global: the response scope never follows the body
    $scope = [
      'zone' => self::FILTER_ALL,
      'batch' => self::FILTER_ALL,
      'zoneLocked' => false,
      'batchLocked' => false,
    ];

    // 3. validate in D15 order: target id + existence, enum, amount, then text
    $itemId = $this->validateItemId($data, $errors);
    $this->assertPaymentItemExists($itemId, $errors);
    $category = $this->validateItemCategory($data, $errors);
    $amount = $this->assertIdrAmount($data, 'amount', true, $errors);
    $name = $this->validateItemName($data, $errors);
    $description = $this->validateItemDescription($data, $errors);
    $this->assertValidInput($errors);

    try {
      // 4. one transaction owns the item update and its audit row
      $this->beginMutation();

      // 5. lock the item before reading its before snapshot
      $lockedItem = $this->lockPaymentItem($itemId);

      if ($lockedItem === null) {
        // the row disappeared between the existence check and the lock
        $this->rollbackMutation();
        $this->collectError($errors, 'itemId', self::MSG_ITEM_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
        $this->assertValidInput($errors);
      }

      $before = $this->buildPaymentItemSnapshot($lockedItem);

      // 6. rewrite the definition only; obligations and transactions stay frozen
      $update = $this->conn->prepare(
        'UPDATE payment_items
          SET name = :name,
            description = :description,
            category = :category,
            amount_idr = :amount_idr
          WHERE id = :item_id'
      );
      $update->bindValue(':name', $name, PDO::PARAM_STR);
      $update->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $update->bindValue(':category', $category, PDO::PARAM_STR);
      $update->bindValue(':amount_idr', (int) $amount, PDO::PARAM_INT);
      $update->bindValue(':item_id', (int) $itemId, PDO::PARAM_INT);
      $update->execute();

      // 7. count the obligations whose amount snapshot is preserved (D11)
      $obligationRow = $this->fetchOneRow(
        'SELECT COUNT(*) AS preserved_count
          FROM user_payment_obligations
          WHERE payment_item_id = :item_id',
        ['item_id' => (int) $itemId]
      );
      $preservedCount = (int) ($obligationRow['preserved_count'] ?? 0);

      // 8. read the stored row back so the payload and the audit snapshot agree
      $itemRow = $this->fetchOneRow(
        'SELECT id, name, description, category, amount_idr, is_active, created_at, updated_at
          FROM payment_items
          WHERE id = :item_id
          LIMIT 1',
        ['item_id' => (int) $itemId]
      );

      if ($itemRow === null) {
        throw new RuntimeException('updatePaymentItem(): updated item could not be read back');
      }

      // 9. one update audit row: Global zone, ITM reference, full snapshots
      $auditId = $this->insertFinanceAuditLog(
        $context,
        self::AUDIT_ACTION_UPDATE,
        self::AUDIT_ENTITY_PAYMENT_ITEM,
        (int) $itemId,
        $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_PAYMENT_ITEM, $itemRow),
        null,
        $before,
        $this->buildPaymentItemSnapshot($itemRow),
        null
      );

      // 10. the definition only exists once the audit row commits too
      $this->commitMutation();

      $this->respond(200, 'success', 'Item pembayaran berhasil diperbarui.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'item' => $this->normalizePaymentItemRow($itemRow),
        'obligationImpact' => [
          'updatedCount' => 0,
          'preservedCount' => $preservedCount,
        ],
        'auditId' => $auditId,
      ]);
    } catch (Throwable $e) {
      $this->rollbackMutation();
      $this->respondServerError('Failed to update the payment item', $e);
    }
  }

  /**
   * Deactivate or reactivate one payment item (contract §8.4).
   *
   * Only `payment_items.is_active` changes. Obligations, transactions, and audit
   * rows are never deleted, and reactivation never backfills obligations for
   * Jamaah who joined while the item was inactive (FR-08 / BR-09). A request
   * that already matches the stored state is idempotent per decision D4: no new
   * audit row is written and the latest existing id is returned, or one seed
   * row is written on legacy data so `auditId` is never fabricated.
   */
  public function setPaymentItemActive($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller, then reject a leader before any payload field is read
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $this->requireAdminAction($context);

    // 2. payment items are Global: the response scope never follows the body
    $scope = [
      'zone' => self::FILTER_ALL,
      'batch' => self::FILTER_ALL,
      'zoneLocked' => false,
      'batchLocked' => false,
    ];

    // 3. validate in D15 order: target id + existence, enum, then optional text
    $itemId = $this->validateItemId($data, $errors);
    $this->assertPaymentItemExists($itemId, $errors);
    $isActive = $this->validateIsActive($data, $errors);
    $note = $this->validateNote($data, false, $errors);
    $this->assertValidInput($errors);

    try {
      // 4. one transaction owns the state change and its audit row
      $this->beginMutation();

      // 5. lock the item before comparing the requested and stored state
      $lockedItem = $this->lockPaymentItem($itemId);

      if ($lockedItem === null) {
        // the row disappeared between the existence check and the lock
        $this->rollbackMutation();
        $this->collectError($errors, 'itemId', self::MSG_ITEM_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
        $this->assertValidInput($errors);
      }

      $before = $this->buildPaymentItemSnapshot($lockedItem);
      $targetActive = $isActive === true;
      $currentlyActive = (int) ($lockedItem['is_active'] ?? 0) === 1;
      $actionType = $targetActive ? self::AUDIT_ACTION_REACTIVATE : self::AUDIT_ACTION_DEACTIVATE;

      // 6. D4 idempotency: the requested state already holds, so write nothing
      if ($targetActive === $currentlyActive) {
        $auditId = $this->findExistingAuditId(
          self::AUDIT_ENTITY_PAYMENT_ITEM,
          (int) $itemId,
          $actionType
        );

        // 6a. a first-ever no-op on legacy data seeds one audit row (D4)
        if ($auditId === null) {
          $auditId = $this->insertFinanceAuditLog(
            $context,
            $actionType,
            self::AUDIT_ENTITY_PAYMENT_ITEM,
            (int) $itemId,
            $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_PAYMENT_ITEM, $lockedItem),
            null,
            $before,
            $before,
            $note
          );
        }

        $this->commitMutation();

        $this->respond(
          200,
          'success',
          $targetActive ? 'Item pembayaran berhasil diaktifkan.' : 'Item pembayaran berhasil dinonaktifkan.',
          [
            'capabilities' => $context['capabilities'],
            'scope' => $scope,
            'item' => $this->normalizePaymentItemRow($lockedItem),
            'auditId' => $auditId,
          ]
        );
      }

      // 7. flip only the active flag; nothing is deleted and nothing backfilled
      $update = $this->conn->prepare(
        'UPDATE payment_items
          SET is_active = :is_active
          WHERE id = :item_id'
      );
      $update->bindValue(':is_active', $targetActive ? 1 : 0, PDO::PARAM_INT);
      $update->bindValue(':item_id', (int) $itemId, PDO::PARAM_INT);
      $update->execute();

      // 8. read the stored row back so the payload and the audit snapshot agree
      $itemRow = $this->fetchOneRow(
        'SELECT id, name, description, category, amount_idr, is_active, created_at, updated_at
          FROM payment_items
          WHERE id = :item_id
          LIMIT 1',
        ['item_id' => (int) $itemId]
      );

      if ($itemRow === null) {
        throw new RuntimeException('setPaymentItemActive(): updated item could not be read back');
      }

      // 9. one deactivate/reactivate audit row: Global zone, ITM reference
      $auditId = $this->insertFinanceAuditLog(
        $context,
        $actionType,
        self::AUDIT_ENTITY_PAYMENT_ITEM,
        (int) $itemId,
        $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_PAYMENT_ITEM, $itemRow),
        null,
        $before,
        $this->buildPaymentItemSnapshot($itemRow),
        $note
      );

      // 10. the state only exists once the audit row commits too
      $this->commitMutation();

      $this->respond(
        200,
        'success',
        $targetActive ? 'Item pembayaran berhasil diaktifkan.' : 'Item pembayaran berhasil dinonaktifkan.',
        [
          'capabilities' => $context['capabilities'],
          'scope' => $scope,
          'item' => $this->normalizePaymentItemRow($itemRow),
          'auditId' => $auditId,
        ]
      );
    } catch (Throwable $e) {
      $this->rollbackMutation();
      $this->respondServerError('Failed to change the payment item state', $e);
    }
  }

  // =========================================================================
  // HOLY LAND PAYMENT REPORT ACTION (tasks.md §4.1–§4.2, contract §9.1)
  // =========================================================================

  /**
   * Build the design 02 Holy Land Payment report (contract §9.1).
   *
   * It is a filtered read of the existing `payment_transactions` /
   * `user_payment_obligations` rows, never a report table and never a second
   * copy (FR-44–FR-46, BR-12). The page is Global and admin-only, so body
   * `zone` is a data filter and the emitted `scope` always stays unlocked.
   *
   * `summary` and `statusBreakdown` ignore every filter (D12). `transactions`
   * follow all filters including `startDate` / `endDate`; `obligations` follow
   * the same filters except the date range (tasks §0.E rule 10). Each table has
   * its own pagination and both stay stable on an empty result.
   */
  public function getHolyLandPaymentReport($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller, then reject a leader before any payload field is read
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $this->requireAdminAction($context);

    // 2. the report has no locked scope: zone narrows the tables, not the caller
    $scope = [
      'zone' => self::FILTER_ALL,
      'batch' => self::FILTER_ALL,
      'zoneLocked' => false,
      'batchLocked' => false,
    ];

    // 3. validate the filters in D15 order: scope, enums, pagination, text, dates
    $zone = $this->validateZone($data, $errors);
    $status = $this->validateHolyLandStatus($data, $errors);
    $pagination = $this->validatePaymentItemPagination($data, $errors);
    $obligationPagination = $this->validateObligationPagination($data, $errors);
    $searchJamaah = $this->validateSearchJamaah($data, $errors);
    $searchItem = $this->validateSearchItem($data, $errors);
    $startDate = $this->validateIsoDate($data, 'startDate', self::MSG_START_DATE, $errors);
    $endDate = $this->validateIsoDate($data, 'endDate', self::MSG_END_DATE, $errors);
    $this->validateDateRange($startDate, $endDate, $errors);
    $this->assertValidInput($errors);

    try {
      // 4. pin the connection to WIB before any timestamp is formatted
      $this->prepareFinanceSession();

      // 5. the cards and the breakdown never move with the filters (D12)
      $aggregates = $this->fetchHolyLandAggregates();

      $filters = [
        'searchJamaah' => $searchJamaah,
        'searchItem' => $searchItem,
        'zone' => $zone,
        'status' => $status,
      ];
      $dateBounds = $this->resolveDateRangeBounds($startDate, $endDate);

      // 6. transactions follow every filter, the date range included
      $transactionTotal = $this->countHolyLandTransactions($filters, $dateBounds);
      $transactionPages = $transactionTotal > 0
        ? (int) ceil($transactionTotal / $pagination['perPage'])
        : 0;
      $transactions = [];

      if ($transactionTotal > 0 && $pagination['page'] <= $transactionPages) {
        $offset = ($pagination['page'] - 1) * $pagination['perPage'];
        $transactions = $this->fetchHolyLandTransactions(
          $filters,
          $dateBounds,
          $pagination['perPage'],
          $offset
        );
      }

      // 7. obligations follow the same filters except the date range (D12)
      $obligationTotal = $this->countHolyLandObligations($filters);
      $obligationPages = $obligationTotal > 0
        ? (int) ceil($obligationTotal / $obligationPagination['obligationPerPage'])
        : 0;
      $obligations = [];

      if ($obligationTotal > 0 && $obligationPagination['obligationPage'] <= $obligationPages) {
        $offset = ($obligationPagination['obligationPage'] - 1)
          * $obligationPagination['obligationPerPage'];
        $obligations = $this->fetchHolyLandObligations(
          $filters,
          $obligationPagination['obligationPerPage'],
          $offset
        );
      }

      $this->respond(200, 'success', 'Laporan Holy Land Payment berhasil diambil.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'summary' => $aggregates['summary'],
        'statusBreakdown' => $aggregates['statusBreakdown'],
        'transactions' => array_values($transactions),
        'obligations' => array_values($obligations),
        'pagination' => [
          'page' => $pagination['page'],
          'perPage' => $pagination['perPage'],
          'total' => $transactionTotal,
          'totalPages' => $transactionPages,
        ],
        'obligationPagination' => [
          'page' => $obligationPagination['obligationPage'],
          'perPage' => $obligationPagination['obligationPerPage'],
          'total' => $obligationTotal,
          'totalPages' => $obligationPages,
        ],
      ]);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to build the Holy Land payment report', $e);
    }
  }

  /**
   * Drop `batch` from the payload before the shared scope resolver runs, so an
   * action without a kloter filter neither validates nor echoes one.
   *
   * @param mixed $data raw request body
   * @return array<string,mixed>
   */
  private function withoutBatchFilter($data)
  {
    if (!is_array($data)) {
      return [];
    }

    unset($data['batch']);

    return $data;
  }

  // =========================================================================
  // RESPONSE ENVELOPE (tasks.md §2.1)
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
    // 0. a payload emitted mid-transaction would describe writes that never commit
    $this->rejectResponseInsideMutation();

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
   * Fail closed when a response is attempted while a mutation transaction is
   * still open. `respond()` exits, so a forgotten `commitMutation()` would
   * otherwise emit data PDO discards on destruct.
   */
  private function rejectResponseInsideMutation()
  {
    if (!$this->conn->inTransaction()) {
      return;
    }

    // 1. discard the uncommitted source write and audit row, then answer 500
    $this->conn->rollBack();
    error_log('Admin/leader finance response emitted with an open mutation transaction; rolled back.');

    http_response_code(500);
    echo json_encode([
      'status' => 'error',
      'message' => self::MSG_SERVER_ERROR,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit();
  }

  /**
   * Log the real cause and answer with the generic Indonesian 500 envelope.
   * Callers pass a short English context label, never raw SQL or user input.
   */
  private function respondServerError($context, Throwable $exception)
  {
    error_log($context . ': ' . $exception->getMessage());

    $this->respond(500, 'error', self::MSG_SERVER_ERROR);
  }

  // =========================================================================
  // MUTATION TRANSACTION SKELETON (tasks.md §2.2)
  // =========================================================================

  /**
   * Open the single transaction that owns one mutation.
   *
   * The source write and exactly one audit row commit together or not at all
   * (contract §14.3). `SET time_zone` runs first so every `NOW()` and the
   * audit `created_at` are persisted in WIB (D16).
   */
  private function beginMutation()
  {
    // 1. pin the session before any timestamp is persisted
    $this->prepareFinanceSession();

    // 2. a nested transaction would let an outer commit publish half a mutation
    if ($this->conn->inTransaction()) {
      throw new RuntimeException('beginMutation() called while a transaction is already open');
    }

    $this->conn->beginTransaction();
  }

  /**
   * Commit the mutation after the source write and the audit insert succeeded.
   * `respond()` must only run after this returns; `respond()` also refuses to
   * emit anything while a transaction is still open.
   */
  private function commitMutation()
  {
    if (!$this->conn->inTransaction()) {
      throw new RuntimeException('commitMutation() called without an open transaction');
    }

    // 1. the audit row and the source write leave the transaction together
    $this->conn->commit();
  }

  /**
   * Roll back the mutation. Safe to call when no transaction is open, so every
   * `catch (Throwable $e)` block can unconditionally run it before answering.
   */
  private function rollbackMutation()
  {
    if ($this->conn->inTransaction()) {
      $this->conn->rollBack();
    }
  }

  /**
   * Read the id of the audit row that was just inserted (contract §8.4, §10).
   *
   * `data.auditId` is always this value, captured after the audit `INSERT` and
   * before `commitMutation()`. A non-positive id means the insert did not
   * happen, so the caller fails and rolls back instead of fabricating one.
   *
   * @param string $context short English label for the error log
   * @return int committed audit row id
   */
  private function resolveMutationAuditId($context)
  {
    $auditId = (int) $this->conn->lastInsertId();

    if ($auditId <= 0) {
      throw new RuntimeException($context . ': audit insert returned no row id');
    }

    return $auditId;
  }

  /**
   * Fail closed when a helper needs the mutation transaction that `beginMutation()`
   * opened. A lock or an audit insert outside that transaction could commit on
   * its own, which is exactly what contract §14.3 forbids.
   */
  private function requireMutationTransaction($context)
  {
    if (!$this->conn->inTransaction()) {
      throw new RuntimeException($context . ' requires an open mutation transaction');
    }
  }

  // =========================================================================
  // AUDIT SNAPSHOTS AND AUDIT WRITER (tasks.md §2.3, contract §14.3)
  // =========================================================================

  /**
   * Build the canonical `payment_item` snapshot (contract §14.3).
   *
   * Keys are exactly `name`, `description`, `category`, `amount`, `isActive`
   * and every value stays raw: `amount` is an IDR integer and `isActive` is a
   * real JSON boolean, never `0` / `1`.
   *
   * @param array<string,mixed> $row `payment_items` row
   * @return array{name:string,description:?string,category:string,amount:int,isActive:bool}
   */
  private function buildPaymentItemSnapshot(array $row)
  {
    return [
      'name' => (string) ($row['name'] ?? ''),
      'description' => $this->nullIfBlank($row['description'] ?? null),
      'category' => (string) ($row['category'] ?? ''),
      'amount' => $this->toIdrInt($row['amount_idr'] ?? 0, 'Audit snapshot item amount'),
      // 1. `tinyint(1)` may arrive as `0`/`1` or `"0"`/`"1"`; emit a boolean
      'isActive' => (int) ($row['is_active'] ?? 0) === 1,
    ];
  }

  /**
   * Build the canonical `jamaah_payment` snapshot (contract §14.3).
   *
   * Keys are exactly `obligationId`, `userId`, `amount`, `currency`,
   * `originalCurrency`, `originalAmount`, `exchangeRate`, `exchangeRateDate`,
   * `method`, `paidAt`, `status`, `notes`. The foreign amount keeps max 2
   * decimals and the frozen rate max 4 (contract §5); `paidAt` is emitted as
   * an ISO-8601 `+07:00` timestamp and `status` is the canonical badge (D5).
   *
   * `$hasCorrection` is `null` to auto-detect a `correct` audit row, `true` for
   * the after-snapshot of the correction being written right now, and `false`
   * when the caller already knows the entity has no correction.
   *
   * @param array<string,mixed> $row           `payment_transactions` row
   * @param bool|null           $hasCorrection correction badge override
   * @return array<string,mixed>
   */
  private function buildJamaahPaymentSnapshot(array $row, $hasCorrection = null)
  {
    $currency = $this->nullIfBlank($row['currency'] ?? null);
    $originalCurrency = $this->nullIfBlank($row['original_currency'] ?? null);

    return [
      'obligationId' => (int) ($row['obligation_id'] ?? 0),
      'userId' => (int) ($row['user_id'] ?? 0),
      'amount' => $this->toIdrInt($row['amount_idr'] ?? 0, 'Audit snapshot payment amount'),
      'currency' => $currency === null ? null : strtoupper($currency),
      'originalCurrency' => $originalCurrency === null ? null : strtoupper($originalCurrency),
      'originalAmount' => $this->toDecimalFloat($row['original_amount'] ?? null, 2),
      'exchangeRate' => $this->toDecimalFloat($row['exchange_rate'] ?? null, 4),
      'exchangeRateDate' => $this->formatDateOnly($row['exchange_rate_date'] ?? null),
      'method' => $this->nullIfBlank($row['method'] ?? null),
      'paidAt' => $this->formatWibTimestamp($row['paid_at'] ?? null),
      'status' => $this->resolveCanonicalStatus(
        self::AUDIT_ENTITY_JAMAAH_PAYMENT,
        $row,
        $hasCorrection
      ),
      'notes' => $this->nullIfBlank($row['notes'] ?? null),
    ];
  }

  /**
   * Build the canonical `jamaah_obligation` snapshot (contract §14.3).
   *
   * Keys are exactly `status` and `statusNote`. The caller passes the derived
   * status (contract §9.3) so a manual override is snapshotted as the value the
   * API emits; without it the stored enum is used unchanged.
   *
   * @param array<string,mixed> $row             `user_payment_obligations` row
   * @param string|null         $canonicalStatus derived obligation status
   * @return array{status:string,statusNote:?string}
   */
  private function buildJamaahObligationSnapshot(array $row, $canonicalStatus = null)
  {
    // 1. a supplied status wins; otherwise trust the stored canonical enum
    $status = $canonicalStatus === null
      ? $this->resolveCanonicalStatus(self::AUDIT_ENTITY_JAMAAH_OBLIGATION, $row)
      : $this->normalizeCanonicalObligationStatus($canonicalStatus);

    return [
      'status' => $status,
      'statusNote' => $this->nullIfBlank($row['status_note'] ?? null),
    ];
  }

  /**
   * Build the canonical `organization_transaction` snapshot (contract §14.3).
   *
   * Keys are exactly `zone`, `type`, `amount`, `description`, `party`,
   * `relatedUserId`, `occurredAt`, `status`, `notes`. `party` reads
   * `party_name`, `relatedUserId` stays an integer or `null`, and `status` is
   * the canonical badge (D5) — `corrected` on a correction, `cancelled` after
   * a void.
   *
   * @param array<string,mixed> $row           `organization_transactions` row
   * @param bool|null           $hasCorrection correction badge override
   * @return array<string,mixed>
   */
  private function buildOrganizationSnapshot(array $row, $hasCorrection = null)
  {
    $relatedUserId = $row['related_user_id'] ?? null;

    return [
      'zone' => $this->nullIfBlank($row['zone'] ?? null),
      'type' => (string) ($row['type'] ?? ''),
      'amount' => $this->toIdrInt($row['amount_idr'] ?? 0, 'Audit snapshot organization amount'),
      'description' => (string) ($row['description'] ?? ''),
      'party' => $this->nullIfBlank($row['party_name'] ?? null),
      'relatedUserId' => $relatedUserId === null ? null : (int) $relatedUserId,
      'occurredAt' => $this->formatWibTimestamp($row['occurred_at'] ?? null),
      'status' => $this->resolveCanonicalStatus(
        self::AUDIT_ENTITY_ORGANIZATION,
        $row,
        $hasCorrection
      ),
      'notes' => $this->nullIfBlank($row['notes'] ?? null),
    ];
  }

  /**
   * Resolve the canonical status of one audited entity (decision D5).
   *
   * Transactions reuse `normalizeTransactionStatus()`, so a rejection or a void
   * becomes `cancelled`, a raw `pending` stays `pending`, and `corrected`
   * overlays `posted` when a `correct` audit row exists. An obligation stores
   * its canonical enum (`paid` / `partial` / `unpaid`) directly, and a payment
   * item has no lifecycle status at all.
   *
   * @param string              $entityType    one of the `AUDIT_ENTITY_*` values
   * @param array<string,mixed> $row           source row
   * @param bool|null           $hasCorrection correction badge override
   * @return string|null canonical status, or `null` when the entity has none
   */
  private function resolveCanonicalStatus($entityType, array $row, $hasCorrection = null)
  {
    // 1. a jamaah payment maps `verified`/`pending`/`rejected`
    if ($entityType === self::AUDIT_ENTITY_JAMAAH_PAYMENT) {
      return $this->normalizeTransactionStatus(
        self::STATUS_SOURCE_JAMAAH,
        $row['status'] ?? null,
        $this->shouldTreatAsCorrected($entityType, $row, $hasCorrection)
      );
    }

    // 2. an organization row maps `posted`/`pending`/`void`
    if ($entityType === self::AUDIT_ENTITY_ORGANIZATION) {
      return $this->normalizeTransactionStatus(
        self::STATUS_SOURCE_ORGANIZATION,
        $row['status'] ?? null,
        $this->shouldTreatAsCorrected($entityType, $row, $hasCorrection)
      );
    }

    // 3. an obligation has no `corrected` badge, only its derived enum
    if ($entityType === self::AUDIT_ENTITY_JAMAAH_OBLIGATION) {
      return $this->normalizeCanonicalObligationStatus($row['status'] ?? null);
    }

    // 4. a payment item carries no status in its snapshot
    return null;
  }

  /**
   * Decide whether the entity has a correction badge.
   *
   * An explicit override wins; otherwise the audit trail is asked, so a later
   * read of a corrected row still emits `corrected` without rewriting the
   * source enum (contract §6.3).
   *
   * @param string              $entityType    audited entity type
   * @param array<string,mixed> $row           source row
   * @param bool|null           $hasCorrection explicit override
   * @return bool
   */
  private function shouldTreatAsCorrected($entityType, array $row, $hasCorrection)
  {
    if ($hasCorrection !== null) {
      return $hasCorrection === true;
    }

    $entityId = (int) ($row['id'] ?? 0);

    if ($entityId <= 0) {
      return false;
    }

    return $this->hasCorrectionAuditRow($entityType, $entityId);
  }

  /**
   * Whether a `correct` audit row already exists for one entity.
   *
   * @param string $entityType audited entity type
   * @param int    $entityId   source row id
   * @return bool
   */
  private function hasCorrectionAuditRow($entityType, $entityId)
  {
    $row = $this->fetchOneRow(
      'SELECT id
        FROM finance_audit_logs
        WHERE entity_type = :entity_type
          AND entity_id = :entity_id
          AND action_type = :action_type
        ORDER BY id DESC
        LIMIT 1',
      [
        'entity_type' => $entityType,
        'entity_id' => (int) $entityId,
        'action_type' => self::AUDIT_ACTION_CORRECT,
      ]
    );

    return $row !== null;
  }

  /**
   * Normalize a stored obligation status to the canonical enum.
   *
   * An unknown value fails closed to `unpaid`, the only status that can never
   * inflate a money total.
   *
   * @param mixed $storedStatus raw `user_payment_obligations.status`
   * @return string `paid`, `partial`, or `unpaid`
   */
  private function normalizeCanonicalObligationStatus($storedStatus)
  {
    $status = strtolower(trim((string) $storedStatus));

    if (!in_array($status, [self::DERIVED_PAID, self::DERIVED_PARTIAL, self::DERIVED_UNPAID], true)) {
      return self::DERIVED_UNPAID;
    }

    return $status;
  }

  /**
   * Resolve the audit `reference_no` snapshot (contract §14.4).
   *
   * Payments and organization rows keep their own reference; a payment item is
   * `ITM-%04d`; an obligation is `OPB-<created year>-%04d` with the year read
   * from the WIB creation date.
   *
   * @param string              $entityType audited entity type
   * @param array<string,mixed> $row        source row
   * @return string|null
   */
  private function resolveAuditReferenceNo($entityType, array $row)
  {
    // 1. a transaction already owns its displayed reference
    if (
      $entityType === self::AUDIT_ENTITY_JAMAAH_PAYMENT
      || $entityType === self::AUDIT_ENTITY_ORGANIZATION
    ) {
      return $this->nullIfBlank($row['reference_no'] ?? null);
    }

    $entityId = (int) ($row['id'] ?? 0);

    if ($entityId <= 0) {
      return null;
    }

    // 2. a payment item reference is derived from its id
    if ($entityType === self::AUDIT_ENTITY_PAYMENT_ITEM) {
      return sprintf('ITM-%04d', $entityId);
    }

    // 3. an obligation reference carries its creation year in WIB
    if ($entityType === self::AUDIT_ENTITY_JAMAAH_OBLIGATION) {
      $createdDate = $this->formatDateOnly($row['created_at'] ?? null);
      $year = $createdDate === null
        ? (new DateTimeImmutable('now', new DateTimeZone(self::WIB_TIMEZONE)))->format('Y')
        : substr($createdDate, 0, 4);

      return sprintf('OPB-%s-%04d', $year, $entityId);
    }

    return null;
  }

  /**
   * Resolve the audit `zone` snapshot (decision D13).
   *
   * A jamaah entity uses the jamaah's current zone, an organization row uses
   * its own zone, and a payment item is Global (`null`) — the only entity that
   * may store a `NULL` zone (contract §14.2).
   *
   * @param string              $entityType audited entity type
   * @param array<string,mixed> $row        source row, optionally joined with `jamaah_zone`
   * @return string|null
   */
  private function resolveAuditZone($entityType, array $row)
  {
    // 1. only a payment item may be Global
    if ($entityType === self::AUDIT_ENTITY_PAYMENT_ITEM) {
      return null;
    }

    // 2. organization cash keeps the transaction zone
    if ($entityType === self::AUDIT_ENTITY_ORGANIZATION) {
      return $this->normalizeAuditZone($row['zone'] ?? null);
    }

    // 3. jamaah entities use the jamaah's current zone
    $jamaahZone = $row['jamaah_zone'] ?? ($row['zona'] ?? ($row['zone'] ?? null));

    return $this->normalizeAuditZone($jamaahZone);
  }

  /**
   * Keep a zone snapshot inside A–F; anything else becomes `null`.
   *
   * @param mixed $zone raw zone value
   * @return string|null
   */
  private function normalizeAuditZone($zone)
  {
    if (!is_scalar($zone)) {
      return null;
    }

    $text = $this->trimOrNull($zone);

    if ($text === null) {
      return null;
    }

    $text = strtoupper($text);

    return in_array($text, self::ZONES, true) ? $text : null;
  }

  /**
   * Insert exactly one `finance_audit_logs` row (contract §14.2, §14.3).
   *
   * Must run inside the mutation transaction opened by `beginMutation()`; the
   * call throws otherwise, so an audit row can never commit without its source
   * write. `before_values` is `NULL` only on `create`, `after_values` is always
   * present, both are JSON-encoded with `JSON_UNESCAPED_UNICODE`, and
   * `created_at` is SQL `NOW()` under the WIB session (decision D16).
   *
   * @param array<string,mixed>  $actor      resolved session user (or full context)
   * @param string               $actionType contract §6.1 value
   * @param string               $entityType contract §6.2 value
   * @param int                  $entityId   source row id
   * @param string|null          $referenceNo contract §14.4 value
   * @param string|null          $zone       A–F, or `null` for a payment item
   * @param array<string,mixed>|null $before full before snapshot, `null` on create
   * @param array<string,mixed>  $after      full after snapshot
   * @param string|null          $note       request note / status note
   * @return int inserted audit row id
   */
  private function insertFinanceAuditLog(
    $actor,
    $actionType,
    $entityType,
    $entityId,
    $referenceNo,
    $zone,
    $before,
    $after,
    $note
  ) {
    // 1. one mutation = one transaction = one audit row
    $this->requireMutationTransaction('insertFinanceAuditLog()');

    // 2. the write only happens after the column limits are known to hold
    $identity = $this->resolveAuditActor($actor);
    $entityId = (int) $entityId;

    if (!in_array($actionType, self::AUDIT_ACTION_TYPES, true)) {
      throw new RuntimeException('insertFinanceAuditLog(): unknown action type');
    }

    if (!in_array($entityType, self::AUDIT_ENTITY_TYPES, true)) {
      throw new RuntimeException('insertFinanceAuditLog(): unknown entity type');
    }

    if ($entityId <= 0) {
      throw new RuntimeException('insertFinanceAuditLog(): entity id must be positive');
    }

    // 3. `before_values` is NULL only on create; `after_values` is never NULL
    if (!is_array($after)) {
      throw new RuntimeException('insertFinanceAuditLog(): after_values is required');
    }

    if ($before === null && $actionType !== self::AUDIT_ACTION_CREATE) {
      throw new RuntimeException('insertFinanceAuditLog(): before_values may be NULL only on create');
    }

    if ($before !== null && !is_array($before)) {
      throw new RuntimeException('insertFinanceAuditLog(): before_values must be a snapshot');
    }

    $referenceNoText = $this->nullIfBlank($referenceNo);
    $noteText = $this->nullIfBlank($note);

    if ($referenceNoText !== null && mb_strlen($referenceNoText, 'UTF-8') > self::AUDIT_REFERENCE_MAX_LENGTH) {
      throw new RuntimeException('insertFinanceAuditLog(): reference number exceeds the column limit');
    }

    if ($noteText !== null && mb_strlen($noteText, 'UTF-8') > self::AUDIT_NOTE_MAX_LENGTH) {
      throw new RuntimeException('insertFinanceAuditLog(): note exceeds the column limit');
    }

    // 4. store raw JSON values, never formatted strings
    $beforeJson = $before === null
      ? null
      : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $afterJson = json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if ($beforeJson === false || $afterJson === false) {
      throw new RuntimeException('insertFinanceAuditLog(): snapshot could not be encoded as JSON');
    }

    $statement = $this->conn->prepare(
      'INSERT INTO finance_audit_logs
        (actor_id, actor_role, action_type, entity_type, entity_id, reference_no, zone, before_values, after_values, note, created_at)
      VALUES
        (:actor_id, :actor_role, :action_type, :entity_type, :entity_id, :reference_no, :zone, :before_values, :after_values, :note, NOW())'
    );

    $params = [
      'actor_id' => $identity['id'],
      'actor_role' => $identity['role'],
      'action_type' => $actionType,
      'entity_type' => $entityType,
      'entity_id' => $entityId,
      'reference_no' => $referenceNoText,
      'zone' => $this->normalizeAuditZone($zone),
      'before_values' => $beforeJson,
      'after_values' => $afterJson,
      'note' => $noteText,
    ];

    foreach ($params as $name => $value) {
      if ($value === null) {
        $statement->bindValue(':' . $name, null, PDO::PARAM_NULL);
      } elseif (is_int($value)) {
        $statement->bindValue(':' . $name, $value, PDO::PARAM_INT);
      } else {
        $statement->bindValue(':' . $name, $value, PDO::PARAM_STR);
      }
    }

    $statement->execute();

    // 5. a mutation that cannot name its audit row must not commit
    $auditId = (int) $this->conn->lastInsertId();

    if ($auditId <= 0) {
      throw new RuntimeException('insertFinanceAuditLog(): audit insert returned no row id');
    }

    return $auditId;
  }

  /**
   * Resolve the audit actor pair from the verified session user (decision D2).
   *
   * Accepts either the `user` block of `getFinanceContext()` or the whole
   * context. Only `admin` and `leader` may write, and `actor_id` is snapshotted
   * with `actor_role` because the table has no FK on purpose.
   *
   * @param array<string,mixed> $actor resolved session user or finance context
   * @return array{id:int,role:string}
   */
  private function resolveAuditActor($actor)
  {
    $identity = is_array($actor) && isset($actor['user']) && is_array($actor['user'])
      ? $actor['user']
      : $actor;

    if (!is_array($identity)) {
      throw new RuntimeException('insertFinanceAuditLog(): actor must be the resolved session user');
    }

    $actorId = (int) ($identity['id'] ?? 0);

    if ($actorId <= 0) {
      throw new RuntimeException('insertFinanceAuditLog(): actor id is missing');
    }

    $role = strtolower(trim((string) ($actor['role'] ?? ($identity['role'] ?? ''))));

    if ($role !== self::ROLE_ADMIN && $role !== self::ROLE_LEADER) {
      throw new RuntimeException('insertFinanceAuditLog(): actor role must be admin or leader');
    }

    return ['id' => $actorId, 'role' => $role];
  }

  /**
   * Find the audit row a D4 idempotent no-op must report (contract §10.3).
   *
   * The latest matching row for `entity_type` + `entity_id` + `action_type` is
   * returned without writing anything, so a repeated request answers `200`
   * with a stable, real `data.auditId` instead of a fabricated one.
   *
   * @return int|null existing audit id, or `null` when the entity has none
   */
  private function findExistingAuditId($entityType, $entityId, $actionType)
  {
    $entityId = (int) $entityId;

    if ($entityId <= 0) {
      return null;
    }

    $row = $this->fetchOneRow(
      'SELECT id
        FROM finance_audit_logs
        WHERE entity_type = :entity_type
          AND entity_id = :entity_id
          AND action_type = :action_type
        ORDER BY id DESC
        LIMIT 1',
      [
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'action_type' => $actionType,
      ]
    );

    return $row === null ? null : (int) $row['id'];
  }

  // =========================================================================
  // AUDIT LOG READ MODEL (tasks.md §7.1–7.2, contract §11.1)
  // =========================================================================

  /**
   * Build the WHERE predicate shared by the audit counts and the audit page.
   *
   * A leader scope arrives locked to the session zone, so the Global
   * (`zone IS NULL`) rows are unreachable even without a body filter. Filters
   * are appended in a fixed order and bound by name, never interpolated.
   *
   * @param array<string,mixed> $scope   resolved audit scope
   * @param array<string,mixed> $filters validated filters
   * @param array<string,mixed> $params  collected bindings
   */
  private function buildAuditLogWhere(array $scope, array $filters, array &$params)
  {
    $clauses = [];

    // 1. the zone scope: a leader can only ever match the locked session zone
    $zone = $this->trimOrNull($scope['zone'] ?? null);

    if (($scope['zoneLocked'] ?? false) === true) {
      if ($zone === null) {
        $clauses[] = '1 = 0';
      } else {
        $clauses[] = 'fal.zone = :auditZone';
        $params['auditZone'] = $zone;
      }
    } elseif ($zone === self::FILTER_GLOBAL) {
      $clauses[] = 'fal.zone IS NULL';
    } elseif ($zone !== null && $zone !== self::FILTER_ALL) {
      $clauses[] = 'fal.zone = :auditZone';
      $params['auditZone'] = $zone;
    }

    // 2. enum filters run in SQL so pagination totals are already narrowed
    if (($filters['entityType'] ?? self::FILTER_ALL) !== self::FILTER_ALL) {
      $clauses[] = 'fal.entity_type = :auditEntityType';
      $params['auditEntityType'] = $filters['entityType'];
    }

    if (($filters['actionType'] ?? self::FILTER_ALL) !== self::FILTER_ALL) {
      $clauses[] = 'fal.action_type = :auditActionType';
      $params['auditActionType'] = $filters['actionType'];
    }

    // 3. the date range is inclusive on the WIB date and stays index-friendly
    $bounds = $this->resolveAuditDateBounds(
      $filters['startDate'] ?? self::FILTER_ALL,
      $filters['endDate'] ?? self::FILTER_ALL
    );

    if ($bounds['start'] !== null) {
      $clauses[] = 'fal.created_at >= :auditStart';
      $params['auditStart'] = $bounds['start'];
    }

    if ($bounds['end'] !== null) {
      $clauses[] = 'fal.created_at < :auditEnd';
      $params['auditEnd'] = $bounds['end'];
    }

    // 4. the search is literal and case-insensitive across the documented columns
    $search = (string) ($filters['search'] ?? '');

    if ($search !== '') {
      $needle = mb_strtolower($search, 'UTF-8');
      $searchClauses = [
        "LOWER(actor.nama_lengkap) LIKE :auditSearch ESCAPE '\\\\'",
        "LOWER(fal.reference_no) LIKE :auditSearch ESCAPE '\\\\'",
        "CAST(fal.entity_id AS CHAR) LIKE :auditSearch ESCAPE '\\\\'",
      ];
      $params['auditSearch'] = $this->buildLikePattern($needle);

      // 4a. an Indonesian entity label is a PHP map, so matching types are bound
      $entityMatches = $this->resolveAuditEntityTypeMatches($needle);

      if ($entityMatches !== []) {
        $placeholders = [];

        foreach ($entityMatches as $index => $entityType) {
          $name = 'auditSearchEntity' . $index;
          $placeholders[] = ':' . $name;
          $params[$name] = $entityType;
        }

        $searchClauses[] = 'fal.entity_type IN (' . implode(', ', $placeholders) . ')';
      }

      $clauses[] = '(' . implode(' OR ', $searchClauses) . ')';
    }

    return $clauses === [] ? '1 = 1' : implode(' AND ', $clauses);
  }

  /**
   * Entity types whose §6.2 label (or raw value) contains the search needle.
   *
   * @param string $needle already lowercased search text
   * @return array<int,string>
   */
  private function resolveAuditEntityTypeMatches($needle)
  {
    $matches = [];

    foreach (self::AUDIT_ENTITY_LABELS as $entityType => $label) {
      $haystack = mb_strtolower($label . ' ' . $entityType, 'UTF-8');

      if (mb_strpos($haystack, $needle) !== false) {
        $matches[] = $entityType;
      }
    }

    return $matches;
  }

  /**
   * Turn the inclusive WIB date filters into a half-open datetime range.
   *
   * @param string $startDate `all` or `YYYY-MM-DD`
   * @param string $endDate   `all` or `YYYY-MM-DD`
   * @return array{start:string|null,end:string|null}
   */
  private function resolveAuditDateBounds($startDate, $endDate)
  {
    $wib = new DateTimeZone(self::WIB_TIMEZONE);
    $start = $startDate === self::FILTER_ALL ? null : $startDate . ' 00:00:00';
    $end = null;

    if ($endDate !== self::FILTER_ALL) {
      $end = (new DateTimeImmutable($endDate . ' 00:00:00', $wib))
        ->modify('+1 day')
        ->format('Y-m-d H:i:s');
    }

    return ['start' => $start, 'end' => $end];
  }

  /**
   * Count the filtered audit set (contract §11.1, §0.E rule 11).
   *
   * @param array<string,mixed> $scope   resolved audit scope
   * @param array<string,mixed> $filters validated filters
   * @return array{totalActivities:int,todayActivities:int,changeActivities:int,entityTypeCount:int}
   */
  private function fetchAuditLogSummary(array $scope, array $filters)
  {
    $params = [];
    $where = $this->buildAuditLogWhere($scope, $filters, $params);
    $changePlaceholders = [];

    foreach (self::AUDIT_CHANGE_ACTIONS as $index => $actionType) {
      $name = 'auditChange' . $index;
      $changePlaceholders[] = ':' . $name;
      $params[$name] = $actionType;
    }

    $changeList = implode(', ', $changePlaceholders);

    $sql = "
      SELECT
        COUNT(*) AS total_activities,
        COALESCE(SUM(CASE WHEN DATE(fal.created_at) = CURDATE() THEN 1 ELSE 0 END), 0) AS today_activities,
        COALESCE(SUM(CASE WHEN fal.action_type IN ({$changeList}) THEN 1 ELSE 0 END), 0) AS change_activities,
        COUNT(DISTINCT fal.entity_type) AS entity_type_count
      FROM finance_audit_logs fal
      LEFT JOIN users actor ON actor.id = fal.actor_id
      WHERE {$where}
    ";

    $row = $this->fetchOneRow($sql, $params);
    $row = $row === null ? [] : $row;

    return [
      'totalActivities' => (int) ($row['total_activities'] ?? 0),
      'todayActivities' => (int) ($row['today_activities'] ?? 0),
      'changeActivities' => (int) ($row['change_activities'] ?? 0),
      'entityTypeCount' => (int) ($row['entity_type_count'] ?? 0),
    ];
  }

  /**
   * Fetch one audit page, newest first, already scoped before `LIMIT`.
   *
   * @param array<string,mixed> $scope   resolved audit scope
   * @param array<string,mixed> $filters validated filters
   * @param int                 $limit   page size
   * @param int                 $offset  zero-based row offset
   * @return array<int,array<string,mixed>>
   */
  private function fetchAuditLogPage(array $scope, array $filters, $limit, $offset)
  {
    $params = [];
    $where = $this->buildAuditLogWhere($scope, $filters, $params);
    $params['rowLimit'] = (int) $limit;
    $params['rowOffset'] = (int) $offset;

    $sql = "
      SELECT
        fal.id,
        fal.actor_id,
        fal.actor_role,
        fal.action_type,
        fal.entity_type,
        fal.entity_id,
        fal.reference_no,
        fal.zone,
        fal.before_values,
        fal.after_values,
        fal.note,
        fal.created_at,
        actor.nama_lengkap AS actor_name
      FROM finance_audit_logs fal
      LEFT JOIN users actor ON actor.id = fal.actor_id
      WHERE {$where}
      ORDER BY fal.created_at DESC, fal.id DESC
      LIMIT :rowLimit OFFSET :rowOffset
    ";

    $items = [];

    // 1. normalize before responding so raw JSON strings never leak
    foreach ($this->fetchAllRows($sql, $params) as $row) {
      $items[] = $this->normalizeAuditLogRow($row);
    }

    return $items;
  }

  /**
   * Map one `finance_audit_logs` row to the contract §7.5 shape.
   *
   * @param array<string,mixed> $row joined audit row
   * @return array<string,mixed>
   */
  private function normalizeAuditLogRow(array $row)
  {
    $actionType = (string) $row['action_type'];
    $entityType = (string) $row['entity_type'];
    $before = $this->decodeAuditSnapshot($row['before_values'] ?? null);
    $after = $this->decodeAuditSnapshot($row['after_values'] ?? null);
    $zone = $this->normalizeAuditZone($row['zone'] ?? null);
    $occurredAt = $this->formatWibTimestamp($row['created_at'] ?? null);

    return [
      'id' => (int) $row['id'],
      'occurredAt' => $occurredAt,
      'date' => $occurredAt === null ? null : substr($occurredAt, 0, 10),
      'actor' => [
        'userId' => (int) $row['actor_id'],
        'fullName' => $this->nullIfBlank($row['actor_name'] ?? null),
        'role' => (string) $row['actor_role'],
      ],
      'actionType' => $actionType,
      'actionLabel' => self::AUDIT_ACTION_LABELS[$actionType] ?? $actionType,
      'entityType' => $entityType,
      'entityLabel' => self::AUDIT_ENTITY_LABELS[$entityType] ?? $entityType,
      'entityId' => (int) $row['entity_id'],
      'referenceNo' => $this->nullIfBlank($row['reference_no'] ?? null),
      'zone' => $zone,
      'zoneLabel' => $zone === null
        ? self::AUDIT_ZONE_LABEL_GLOBAL
        : self::AUDIT_ZONE_LABEL_PREFIX . $zone,
      'beforeValues' => $before,
      'afterValues' => $after,
      'changedKeys' => $this->deriveChangedKeys($entityType, $before, $after),
      'note' => $this->nullIfBlank($row['note'] ?? null),
    ];
  }

  /**
   * Decode one stored snapshot into an object-like array, `null` when absent.
   *
   * @param mixed $raw `before_values` / `after_values` column value
   * @return array<string,mixed>|null
   */
  private function decodeAuditSnapshot($raw)
  {
    if ($raw === null || $raw === '') {
      return null;
    }

    $decoded = json_decode((string) $raw, true);

    return is_array($decoded) ? $decoded : null;
  }

  /**
   * Derive `changedKeys` from the two snapshots (decision D14).
   *
   * Keys are compared in the §14.3 canonical order for the entity with a loose
   * comparison, so `150000` and `"150000"` are the same money value. A create
   * row has no before snapshot, so nothing is reported as changed.
   *
   * @param string                   $entityType contract §6.2 value
   * @param array<string,mixed>|null $before     decoded before snapshot
   * @param array<string,mixed>|null $after      decoded after snapshot
   * @return array<int,string>
   */
  private function deriveChangedKeys($entityType, $before, $after)
  {
    if (!is_array($before) || !is_array($after)) {
      return [];
    }

    $keys = self::AUDIT_SNAPSHOT_KEYS[$entityType] ?? array_keys($after);
    $changed = [];

    foreach ($keys as $key) {
      if (!array_key_exists($key, $after)) {
        continue;
      }

      if (!array_key_exists($key, $before) || $before[$key] != $after[$key]) {
        $changed[] = $key;
      }
    }

    return $changed;
  }

  /**
   * Audit `filterOptions.zones`: `global` + A–F for an admin, one zone for a leader.
   *
   * @param array<string,mixed> $scope resolved audit scope
   * @return array<int,string>
   */
  private function buildAuditZoneOptions(array $scope)
  {
    $zone = $this->trimOrNull($scope['zone'] ?? null);

    // 1. a locked scope can only offer its own zone
    if (($scope['zoneLocked'] ?? false) === true && $zone !== null) {
      return [$zone];
    }

    return array_merge([self::FILTER_GLOBAL], self::ZONES);
  }

  /**
   * Strip the `all` sentinel from one contract enum list for `filterOptions`.
   *
   * @param array<int,string> $values enum list with `all` first
   * @return array<int,string>
   */
  private function buildAuditEnumOptions(array $values)
  {
    return array_values(array_filter($values, static function ($value) {
      return $value !== self::FILTER_ALL;
    }));
  }

  // =========================================================================
  // MUTATION TARGET LOCKS (tasks.md §2.4, contract §10)
  // =========================================================================

  /**
   * Lock one obligation (`SELECT ... FOR UPDATE`) before any balance math.
   *
   * Needed so two concurrent payments against the same obligation cannot both
   * pass the remaining-balance check. Must run inside the mutation transaction.
   *
   * @param int $obligationId `user_payment_obligations.id`
   * @return array<string,mixed>|null locked row
   */
  private function lockObligation($obligationId)
  {
    return $this->lockMutationRow(
      'SELECT id, user_id, payment_item_id, amount_idr, status, status_note, due_date, created_at, updated_at
        FROM user_payment_obligations
        WHERE id = :row_id
        FOR UPDATE',
      (int) $obligationId,
      'lockObligation()'
    );
  }

  /**
   * Lock one pilgrim payment (`SELECT ... FOR UPDATE`).
   *
   * @param int $transactionId `payment_transactions.id`
   * @return array<string,mixed>|null locked row
   */
  private function lockJamaahPayment($transactionId)
  {
    return $this->lockMutationRow(
      'SELECT id, obligation_id, user_id, reference_no, amount_idr, currency,
          original_currency, original_amount, exchange_rate, exchange_rate_date,
          method, paid_at, status, notes, recorded_by, created_at, updated_at
        FROM payment_transactions
        WHERE id = :row_id
        FOR UPDATE',
      (int) $transactionId,
      'lockJamaahPayment()'
    );
  }

  /**
   * Lock one organization cash row (`SELECT ... FOR UPDATE`).
   *
   * @param int $transactionId `organization_transactions.id`
   * @return array<string,mixed>|null locked row
   */
  private function lockOrganizationTransaction($transactionId)
  {
    return $this->lockMutationRow(
      'SELECT id, reference_no, zone, type, amount_idr, description, party_name,
          related_user_id, occurred_at, status, notes, recorded_by, created_at, updated_at
        FROM organization_transactions
        WHERE id = :row_id
        FOR UPDATE',
      (int) $transactionId,
      'lockOrganizationTransaction()'
    );
  }

  /**
   * Lock one payment item (`SELECT ... FOR UPDATE`).
   *
   * @param int $itemId `payment_items.id`
   * @return array<string,mixed>|null locked row
   */
  private function lockPaymentItem($itemId)
  {
    return $this->lockMutationRow(
      'SELECT id, name, description, category, amount_idr, is_active, created_by, created_at, updated_at
        FROM payment_items
        WHERE id = :row_id
        FOR UPDATE',
      (int) $itemId,
      'lockPaymentItem()'
    );
  }

  /**
   * Shared `SELECT ... FOR UPDATE` runner for the four lock helpers.
   *
   * A lock outside the mutation transaction would be released immediately, so
   * the helper refuses to run instead of pretending the row is protected.
   *
   * @param string $sql     prepared statement with a `:row_id` placeholder
   * @param int    $rowId   primary key of the target row
   * @param string $context short English label for the fail-closed exception
   * @return array<string,mixed>|null locked row
   */
  private function lockMutationRow($sql, $rowId, $context)
  {
    $this->requireMutationTransaction($context);

    if ($rowId <= 0) {
      return null;
    }

    return $this->fetchOneRow($sql, ['row_id' => $rowId]);
  }

  /**
   * Fetch the obligation context a payment mutation needs, in one query.
   *
   * Returns the obligation amount, the sum of its `verified` payments, the last
   * verified payment timestamp, the stored status plus `status_note`, the owning
   * jamaah id and zone, and the payment item id / name / category. `paidAmount`
   * counts `verified` rows only (decision D5) and `status` is the derived
   * contract §9.3 value, so a manual override survives the calculation.
   *
   * Callers must run `lockObligation()` first inside the mutation transaction;
   * this helper only reads the projection.
   *
   * @param int $obligationId `user_payment_obligations.id`
   * @return array<string,mixed>|null
   */
  private function fetchObligationContext($obligationId)
  {
    $row = $this->fetchOneRow(
      'SELECT
          upo.id AS obligation_id,
          upo.user_id AS user_id,
          upo.payment_item_id AS payment_item_id,
          upo.amount_idr AS amount_idr,
          upo.status AS status,
          upo.status_note AS status_note,
          upo.due_date AS due_date,
          u.nama_lengkap AS jamaah_name,
          u.zona AS jamaah_zone,
          pi.name AS payment_item_name,
          pi.category AS payment_item_category,
          COALESCE(paid.verified_amount, 0) AS paid_amount,
          paid.last_paid_at AS last_paid_at
        FROM user_payment_obligations upo
        INNER JOIN users u ON u.id = upo.user_id
        INNER JOIN payment_items pi ON pi.id = upo.payment_item_id
        LEFT JOIN (
          SELECT obligation_id, SUM(amount_idr) AS verified_amount, MAX(paid_at) AS last_paid_at
          FROM payment_transactions
          WHERE status = :verified_status
          GROUP BY obligation_id
        ) paid ON paid.obligation_id = upo.id
        WHERE upo.id = :obligation_id
        LIMIT 1',
      [
        'verified_status' => self::PAYMENT_STATUS_VERIFIED,
        'obligation_id' => (int) $obligationId,
      ]
    );

    if ($row === null) {
      return null;
    }

    $amount = $this->toIdrInt($row['amount_idr'], 'Obligation context amount');
    $paidAmount = $this->toIdrInt($row['paid_amount'], 'Obligation context paid amount');
    $storedStatus = $this->normalizeCanonicalObligationStatus($row['status'] ?? null);
    $statusNote = $this->nullIfBlank($row['status_note'] ?? null);

    return [
      'obligationId' => (int) $row['obligation_id'],
      'userId' => (int) $row['user_id'],
      'jamaahName' => (string) ($row['jamaah_name'] ?? ''),
      'jamaahZone' => $this->trimOrNull($row['jamaah_zone'] ?? null),
      'paymentItemId' => (int) $row['payment_item_id'],
      'paymentItemName' => (string) ($row['payment_item_name'] ?? ''),
      'paymentItemCategory' => (string) ($row['payment_item_category'] ?? ''),
      'amount' => $amount,
      'paidAmount' => $paidAmount,
      // 1. remaining balance never goes below zero (contract §9.2)
      'remainingAmount' => max($amount - $paidAmount, 0),
      // 2. a stored `paid` plus a note is the D2 override and wins here
      'status' => $this->normalizeObligationStatus($amount, $paidAmount, $storedStatus, $statusNote),
      'storedStatus' => $storedStatus,
      'statusNote' => $statusNote,
      'dueDate' => $this->formatDateOnly($row['due_date'] ?? null),
      // 3. the last verified payment date ignores every pending/rejected row
      'lastPaidAt' => $this->formatWibTimestamp($row['last_paid_at'] ?? null),
    ];
  }

  /**
   * Resolve the zone an organization write must land in (decision D9).
   *
   * A leader always writes the session zone and the body `zone` is never read.
   * An admin targets the validated body zone; when the field is omitted the
   * supplied fallback (the stored zone of an update) is kept. The result is a
   * single `A`–`F` value or `null` with the contract §13 `zone` message.
   *
   * @param array<string,mixed>  $context      resolved finance context
   * @param array<string,mixed>  $data         raw request body
   * @param array<string,string> $errors       first-error collector
   * @param string|null          $fallbackZone stored zone for an update
   * @return string|null
   */
  private function resolveOrganizationWriteZone(array $context, array $data, &$errors, $fallbackZone = null)
  {
    // 1. a leader cannot widen or move the scope through the payload
    if (($context['role'] ?? null) === self::ROLE_LEADER) {
      return $context['scope']['zone'];
    }

    $fallback = $this->normalizeAuditZone($fallbackZone);
    $rawZone = array_key_exists('zone', $data) ? $data['zone'] : null;

    // 2. a non-scalar value can never name a target zone
    if ($rawZone !== null && !is_scalar($rawZone)) {
      $this->collectError($errors, 'zone', self::MSG_ZONE);

      return $fallback;
    }

    // 3. an admin update without `zone` keeps the stored zone
    if ($this->trimOrNull($rawZone) === null) {
      if ($fallback !== null) {
        return $fallback;
      }

      $this->collectError($errors, 'zone', self::MSG_ZONE);

      return null;
    }

    // 4. an admin record needs one concrete zone; `all` is a filter, not a target
    $zone = $this->normalizeAuditZone($rawZone);

    if ($zone === null) {
      $this->collectError($errors, 'zone', self::MSG_ZONE);

      return $fallback;
    }

    return $zone;
  }

  // =========================================================================
  // FX GATEWAY AND AMOUNT CONVERSION (tasks.md §2.5, contract §5, §10.1)
  // =========================================================================

  /**
   * Resolve the newest verified SAR→IDR snapshot through the read-only
   * `ExchangeRateService` (decision D6).
   *
   * Returns `rate` (float, max 4 decimals) plus `rateDate` (`YYYY-MM-DD`), or
   * `null` when the service holds no verified value. No rate is ever hardcoded
   * and this controller never writes `exchange_rates` (decision D7).
   *
   * @return array{rate:float,rateDate:string}|null
   */
  private function resolveSarRate()
  {
    // 1. one service instance per request keeps the cache matrix stable
    if ($this->exchangeRateService === null) {
      $this->exchangeRateService = new ExchangeRateService($this->conn);
    }

    $snapshot = $this->exchangeRateService->getSnapshot('SAR', 'IDR');

    if (!is_array($snapshot)) {
      return null;
    }

    $rate = $snapshot['rate'] ?? null;
    $rateDate = $snapshot['rateDate'] ?? null;

    // 2. a malformed snapshot is treated exactly like a missing one
    if (!is_numeric($rate) || !is_finite((float) $rate) || (float) $rate <= 0) {
      return null;
    }

    if (!is_string($rateDate) || !$this->isRealIsoDate(substr($rateDate, 0, 10))) {
      return null;
    }

    return [
      'rate' => round((float) $rate, 4),
      'rateDate' => substr($rateDate, 0, 10),
    ];
  }

  /**
   * Resolve the SAR rate for a credit, or collect the contract §13
   * `errors.exchangeRate` and return `null` (decision D7).
   *
   * The caller runs `assertValidInput()` afterwards, which turns the collected
   * error into the `400` envelope with zero source writes and zero audit rows.
   *
   * @param array<string,string> $errors first-error collector
   * @return array{rate:float,rateDate:string}|null
   */
  private function requireSarRate(&$errors)
  {
    $snapshot = $this->resolveSarRate();

    if ($snapshot === null) {
      $this->collectError($errors, 'exchangeRate', self::MSG_EXCHANGE_RATE, self::VALIDATION_STAGE_RATE);

      return null;
    }

    return $snapshot;
  }

  /**
   * Convert an original SAR amount to the IDR credit stored on the transaction
   * (contract §10.1): `amount = (int) round(originalAmount * exchangeRate)`.
   *
   * @param int|float $originalAmount validated SAR amount
   * @param int|float $rate           resolved SAR→IDR rate
   */
  private function computeIdrFromSar($originalAmount, $rate)
  {
    return (int) round((float) $originalAmount * (float) $rate);
  }

  /**
   * Validate a raw IDR amount and return it as an `int` (contract §5).
   *
   * Only a JSON integer (or an integral float) `>= 1` passes. Booleans,
   * numeric strings, fractions, `0`, and negatives are refused with the
   * `amount` message. When `$overLimit` is supplied, a larger value is refused
   * with `$overLimitMessage`, which is the §10.1 remaining-balance guard.
   *
   * @param int|null    $overLimit        upper bound, or `null` for none
   * @param string      $overLimitMessage error copy for the upper bound
   * @return int|null `null` when the field is absent (and optional) or invalid
   */
  private function assertIdrAmount(array $data, $field, $required, &$errors, $overLimit = null, $overLimitMessage = self::MSG_AMOUNT_OVERPAYMENT)
  {
    $present = array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '';

    // 1. a missing amount only fails when the action requires one
    if (!$present) {
      if ($required) {
        $this->collectError($errors, $field, self::MSG_AMOUNT_POSITIVE, self::VALIDATION_STAGE_AMOUNT);
      }

      return null;
    }

    $raw = $data[$field];
    $value = null;

    // 2. money is a JSON integer: strings, booleans, and fractions are refused
    if (is_int($raw)) {
      $value = $raw;
    } elseif (is_float($raw) && is_finite($raw) && floor($raw) === $raw) {
      $value = (int) $raw;
    }

    if ($value === null || $value < 1 || $value > self::MAX_SAFE_INTEGER) {
      $this->collectError($errors, $field, self::MSG_AMOUNT_POSITIVE, self::VALIDATION_STAGE_AMOUNT);

      return null;
    }

    // 3. the remaining-balance guard of §10.1
    if ($overLimit !== null && $value > (int) $overLimit) {
      $this->collectError($errors, $field, $overLimitMessage, self::VALIDATION_STAGE_AMOUNT);

      return null;
    }

    return $value;
  }

  /**
   * Validate a raw SAR amount and return it as a `float` (contract §5, §10.1).
   *
   * Requires a JSON number greater than zero with at most two decimals;
   * strings, booleans, `0`, negatives, and a third decimal are refused.
   *
   * @return float|null `null` when the field is absent (and optional) or invalid
   */
  private function assertSarAmount(array $data, $field, $required, &$errors)
  {
    $present = array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '';

    // 1. a missing foreign amount only fails when the action requires one
    if (!$present) {
      if ($required) {
        $this->collectError($errors, $field, self::MSG_ORIGINAL_AMOUNT, self::VALIDATION_STAGE_AMOUNT);
      }

      return null;
    }

    $raw = $data[$field];

    // 2. SAR is a JSON number, never a string or a boolean
    if (!is_int($raw) && !is_float($raw)) {
      $this->collectError($errors, $field, self::MSG_ORIGINAL_AMOUNT, self::VALIDATION_STAGE_AMOUNT);

      return null;
    }

    $value = (float) $raw;

    // 3. finite, positive, and at most two decimals (contract §5)
    if (!is_finite($value) || $value <= 0 || abs($value - round($value, 2)) > 0.0000001) {
      $this->collectError($errors, $field, self::MSG_ORIGINAL_AMOUNT, self::VALIDATION_STAGE_AMOUNT);

      return null;
    }

    return round($value, 2);
  }

  /**
   * Refuse an IDR `amount` on a SAR credit: the two shapes are mutually
   * exclusive and the contract answers `errors.amount` (contract §10.1).
   */
  private function assertAmountOmitted(array $data, $field, &$errors)
  {
    if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
      return;
    }

    $this->collectError($errors, $field, self::MSG_AMOUNT_SAR_MUST_BE_EMPTY, self::VALIDATION_STAGE_AMOUNT);
  }

  // =========================================================================
  // REFERENCE NUMBER GENERATORS (tasks.md §2.5, decision D8)
  // =========================================================================

  /**
   * Generate `TRX-YYYYMMDD-NNNN` for a pilgrim payment (decision D8).
   *
   * Runs inside the caller's mutation transaction; the per-day sequence is the
   * highest number already issued for that WIB day plus one, re-checked against
   * the unique `uq_reference` key up to three times.
   *
   * @param string|null $referenceDate `paidAt` (`Y-m-d` / `Y-m-d H:i:s`); WIB today when null
   */
  private function nextJamaahReferenceNo($referenceDate = null)
  {
    return $this->nextReferenceNo(
      self::REFERENCE_TABLE_JAMAAH,
      self::REFERENCE_PREFIX_JAMAAH,
      $referenceDate
    );
  }

  /**
   * Generate `ORG-YYYYMMDD-NNNN` for an organization cash row (decision D8).
   *
   * @param string|null $referenceDate `occurredAt`; WIB today when null
   */
  private function nextOrganizationReferenceNo($referenceDate = null)
  {
    return $this->nextReferenceNo(
      self::REFERENCE_TABLE_ORGANIZATION,
      self::REFERENCE_PREFIX_ORGANIZATION,
      $referenceDate
    );
  }

  /**
   * Shared reference generator for the two source tables.
   *
   * A reference outside the mutation transaction would race a committed write,
   * so the helper refuses to run. The unique key stays the final authority: a
   * candidate that is already stored is skipped, up to `REFERENCE_ATTEMPTS`.
   *
   * @param string      $table         one of the two `REFERENCE_TABLE_*` constants
   * @param string      $prefix        `TRX` or `ORG`
   * @param string|null $referenceDate occurrence date of the row
   */
  private function nextReferenceNo($table, $prefix, $referenceDate = null)
  {
    // 1. a reference is only meaningful inside the mutation transaction
    $this->requireMutationTransaction('nextReferenceNo()');

    // 2. only the two source tables own a `reference_no`
    if ($table !== self::REFERENCE_TABLE_JAMAAH && $table !== self::REFERENCE_TABLE_ORGANIZATION) {
      throw new RuntimeException('nextReferenceNo() received an unknown reference table');
    }

    $day = $this->resolveReferenceDay($referenceDate);
    $dayDigits = str_replace(self::REFERENCE_SEPARATOR, '', $day);
    $pattern = $prefix . self::REFERENCE_SEPARATOR . $dayDigits . self::REFERENCE_SEPARATOR . '%';

    // 3. read the highest sequence for the day as a locking read, so a second
    //    generator waits for this transaction instead of reading a stale row
    $latestSql = $table === self::REFERENCE_TABLE_JAMAAH
      ? 'SELECT reference_no
         FROM payment_transactions
         WHERE reference_no LIKE :reference_pattern
         ORDER BY LENGTH(reference_no) DESC, reference_no DESC
         LIMIT 1
         FOR UPDATE'
      : 'SELECT reference_no
         FROM organization_transactions
         WHERE reference_no LIKE :reference_pattern
         ORDER BY LENGTH(reference_no) DESC, reference_no DESC
         LIMIT 1
         FOR UPDATE';

    $latest = $this->fetchOneRow($latestSql, ['reference_pattern' => $pattern]);
    $sequence = $latest === null ? 0 : $this->extractReferenceSequence($latest['reference_no'] ?? '');

    // 4. the unique reference key is the authority: retry a taken candidate
    for ($attempt = 1; $attempt <= self::REFERENCE_ATTEMPTS; $attempt++) {
      $candidate = $this->buildReferenceNo($prefix, $dayDigits, $sequence + $attempt);

      if (!$this->referenceNoExists($table, $candidate)) {
        return $candidate;
      }
    }

    throw new RuntimeException(
      'nextReferenceNo() could not find a free ' . $prefix . ' reference after '
        . self::REFERENCE_ATTEMPTS . ' attempts'
    );
  }

  /**
   * Read the numeric suffix of a stored reference (`TRX-20250518-0003` → `3`).
   */
  private function extractReferenceSequence($referenceNo)
  {
    $text = (string) $referenceNo;
    $separator = strrpos($text, self::REFERENCE_SEPARATOR);

    if ($separator === false) {
      return 0;
    }

    return (int) substr($text, $separator + 1);
  }

  /**
   * Compose `PREFIX-YYYYMMDD-NNNN` from the resolved day and sequence.
   */
  private function buildReferenceNo($prefix, $dayDigits, $sequence)
  {
    return $prefix
      . self::REFERENCE_SEPARATOR
      . $dayDigits
      . self::REFERENCE_SEPARATOR
      . str_pad((string) $sequence, self::REFERENCE_SEQUENCE_DIGITS, '0', STR_PAD_LEFT);
  }

  /**
   * Report whether the unique reference key already owns one candidate.
   */
  private function referenceNoExists($table, $referenceNo)
  {
    $sql = $table === self::REFERENCE_TABLE_JAMAAH
      ? 'SELECT reference_no FROM payment_transactions WHERE reference_no = :reference_no LIMIT 1'
      : 'SELECT reference_no FROM organization_transactions WHERE reference_no = :reference_no LIMIT 1';

    return $this->fetchOneRow($sql, ['reference_no' => $referenceNo]) !== null;
  }

  /**
   * Normalize the occurrence date used in a reference number.
   *
   * Defaults to the current WIB day (never PHP's default zone) and refuses an
   * invalid value instead of silently producing a reference for today.
   */
  private function resolveReferenceDay($referenceDate = null)
  {
    // 1. only a scalar occurrence date can name a day
    if ($referenceDate !== null && !is_string($referenceDate) && !is_int($referenceDate) && !is_float($referenceDate)) {
      throw new RuntimeException('nextReferenceNo() received a non-scalar reference date');
    }

    $text = $this->trimOrNull($referenceDate);

    // 2. no date supplied: the reference uses the current WIB day (D16)
    if ($text === null) {
      return (new DateTimeImmutable('now', new DateTimeZone(self::WIB_TIMEZONE)))->format('Y-m-d');
    }

    // 3. a caller that passes an already validated timestamp keeps its date part
    $day = substr($text, 0, 10);

    if (!$this->isRealIsoDate($day)) {
      throw new RuntimeException('nextReferenceNo() received an invalid reference date');
    }

    return $day;
  }

  /**
   * Detect the MySQL duplicate-key failure raised by `uq_reference` /
   * `uq_org_reference`, so a caller can retry with the next sequence instead of
   * failing the whole mutation.
   */
  private function isDuplicateReferenceError(Throwable $exception)
  {
    if (!$exception instanceof PDOException) {
      return false;
    }

    return (int) ($exception->errorInfo[1] ?? 0) === 1062;
  }

  /**
   * Run one reference-bearing insert, retrying with the next generated
   * reference when the unique key reports a race (max three attempts).
   *
   * The callback receives the reference and performs the `INSERT`; the loop
   * never writes a row on its own.
   *
   * @param string   $table         one of the two `REFERENCE_TABLE_*` constants
   * @param string   $prefix        `TRX` or `ORG`
   * @param string|null $referenceDate occurrence date of the row
   * @param callable $insert        receives the reference, returns the insert result
   * @return string accepted reference
   */
  private function withReferenceRetry($table, $prefix, $referenceDate, callable $insert)
  {
    for ($attempt = 1; $attempt <= self::REFERENCE_ATTEMPTS; $attempt++) {
      $referenceNo = $this->nextReferenceNo($table, $prefix, $referenceDate);

      try {
        $insert($referenceNo);

        return $referenceNo;
      } catch (Throwable $e) {
        if ($attempt >= self::REFERENCE_ATTEMPTS || !$this->isDuplicateReferenceError($e)) {
          throw $e;
        }
      }
    }

    throw new RuntimeException('withReferenceRetry() exhausted every reference attempt');
  }

  // =========================================================================
  // ENTRYPOINT ROLE AND SESSION GUARD (tasks.md §2.2)
  // =========================================================================

  /**
   * Map the running script to the role it is allowed to serve.
   *
   * `admin.php` serves admins, `leader.php` serves leaders. Any other mount
   * point is a deployment bug and fails closed with the generic 500 envelope.
   *
   * @return string `admin` or `leader`
   */
  private function resolveEntrypointRole()
  {
    $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['SCRIPT_NAME'] ?? '');
    $entrypoint = strtolower(basename($script));

    if ($entrypoint === self::ENTRYPOINT_ADMIN) {
      return self::ROLE_ADMIN;
    }

    if ($entrypoint === self::ENTRYPOINT_LEADER) {
      return self::ROLE_LEADER;
    }

    // 1. an unknown entrypoint cannot prove a role, so never fall through to data
    $this->respondServerError(
      'Admin/leader finance controller mounted on an unrecognized entrypoint',
      new RuntimeException('Unexpected entrypoint: ' . $entrypoint)
    );
  }

  /**
   * Resolve the caller from the PHP session and require the entrypoint role.
   *
   * Must run before any payload field is read. The returned array is the only
   * identity source; a `user_id`, `leader_id`, `zone`, or `batch` in the body
   * is never used to identify the caller (contract §3).
   *
   * @return array{id:int,nama_lengkap:string,role:?string,zona:?string}
   */
  private function requireSessionRole($expectedRole)
  {
    try {
      $authUser = getAuthenticatedUser($this->conn);
    } catch (Throwable $e) {
      $this->respondServerError('Failed to resolve admin/leader finance session', $e);
    }

    // 1. no session, expired session, or a user deleted after login
    if (!$authUser) {
      $this->respond(401, 'failed', self::MSG_SESSION_INVALID);
    }

    // 2. the account role must match the entrypoint that received the request
    $actualRole = $authUser['role'] ?? null;

    if ($actualRole !== $expectedRole) {
      $message = $expectedRole === self::ROLE_ADMIN
        ? self::MSG_ADMIN_ONLY
        : self::MSG_LEADER_ONLY;

      $this->respond(401, 'failed', $message);
    }

    return $authUser;
  }

  /**
   * Reject a jamaah the leader may not read (contract §2.1, §7.3).
   *
   * Phase 3.2 calls this before any row is returned. Kept here so the
   * cross-zone message never drifts.
   */
  private function requireLeaderZoneMatch(array $scope, $jamaahZone)
  {
    if (($scope['zoneLocked'] ?? false) !== true) {
      return;
    }

    if ($this->trimOrNull($jamaahZone) !== $this->trimOrNull($scope['zone'] ?? null)) {
      $this->respond(401, 'failed', self::MSG_CROSS_ZONE);
    }
  }

  // =========================================================================
  // CAPABILITIES AND SCOPE BUILDERS (tasks.md §2.2, contract §6)
  // =========================================================================

  /**
   * Build the Phase 2 contract §3 `capabilities` block.
   *
   * Values come from the entrypoint-resolved role, which is derived from the
   * session account, so a body `role: "admin"` can never raise a leader's flags
   * (contract §3.1). `writeActionsEnabled` is `true` for both roles because the
   * eight shared mutations ship in Phase 2; `canManagePaymentItems` stays an
   * admin-only entitlement and is re-checked by `requireAdminAction()` before
   * any payment-item write.
   *
   * @return array{role:string,canManage:bool,canManagePaymentItems:bool,canViewAllZones:bool,canViewAuditLog:bool,canRecordPayments:bool,canManageOrganizationFinance:bool,canOverrideObligationStatus:bool,writeActionsEnabled:bool}
   */
  private function buildCapabilities($role)
  {
    $isAdmin = $role === self::ROLE_ADMIN;

    return [
      'role' => $role,
      'canManage' => $isAdmin,
      'canManagePaymentItems' => $isAdmin,
      'canViewAllZones' => $isAdmin,
      // 1. both roles may read the audit trail; a leader is narrowed to the session zone
      'canViewAuditLog' => true,
      // 2. both roles own the shared mutations, each still guarded per target
      'canRecordPayments' => true,
      'canManageOrganizationFinance' => true,
      'canOverrideObligationStatus' => true,
      'writeActionsEnabled' => true,
    ];
  }

  /**
   * Reject a leader for the five admin-only actions (contract §1.3, §2).
   *
   * Must run after `getFinanceContext()` and before any payload field is read
   * or any query runs. Answering here is what makes the five actions return the
   * contract §13 `401` on `leader.php` instead of the legacy `404`.
   *
   * @param array<string,mixed> $context resolved finance context
   */
  private function requireAdminAction(array $context)
  {
    // 1. only an admin session may write payment items or read the Holy Land report
    if (($context['role'] ?? null) === self::ROLE_ADMIN) {
      return;
    }

    $this->respond(401, 'failed', self::MSG_ADMIN_ACTION_ONLY);
  }

  /**
   * Build the effective contract §6.2 `scope` block.
   *
   * Admin: `zone` / `batch` come from the strict validators (`all` default)
   * and stay unlocked. Leader: `zona` comes from the session and is locked;
   * body filters are never read. `api/auth.php` never stores a batch, so a
   * leader reports `batch: "all"` with `batchLocked: false` (decision D3).
   *
   * @param array<string,mixed>  $authUser session user
   * @param array<string,mixed>  $data     raw request body
   * @param array<string,string> $errors   first-error collector
   * @param string               $zoneMode `SCOPE_ZONE_STANDARD` or `SCOPE_ZONE_AUDIT`
   * @return array{zone:string,batch:string,zoneLocked:bool,batchLocked:bool}
   */
  private function buildScope($role, array $authUser, array $data, &$errors, $zoneMode = self::SCOPE_ZONE_STANDARD)
  {
    if ($role === self::ROLE_ADMIN) {
      // 1. admin filters are validated before the scope can be used in SQL
      return [
        'zone' => $zoneMode === self::SCOPE_ZONE_AUDIT
          ? $this->validateAuditZoneForRole(self::ROLE_ADMIN, null, $data, $errors)
          : $this->validateZone($data, $errors),
        'batch' => $this->validateBatch($data, $errors),
        'zoneLocked' => false,
        'batchLocked' => false,
      ];
    }

    // 2. the session zone is mandatory for a leader; blank means unassigned
    $zone = $this->trimOrNull($_SESSION['zona'] ?? ($authUser['zona'] ?? null));

    if ($zone === null) {
      $this->respond(401, 'failed', self::MSG_LEADER_NO_ZONE);
    }

    // 3. a leader batch would come from the session only, never from the body
    $batch = $this->trimOrNull($_SESSION['batch'] ?? ($authUser['batch'] ?? null));
    $batch = $batch === null ? self::FILTER_ALL : $batch;

    // 4. the audit filter still validates the body `zone`, but the scope stays locked
    if ($zoneMode === self::SCOPE_ZONE_AUDIT) {
      $this->validateAuditZoneForRole(self::ROLE_LEADER, $zone, $data, $errors);
    }

    return [
      'zone' => $zone,
      'batch' => $batch,
      'zoneLocked' => true,
      'batchLocked' => $batch !== self::FILTER_ALL,
    ];
  }

  // =========================================================================
  // VALIDATORS (tasks.md §2.3)
  // =========================================================================

  /**
   * Record only the first offending field of a request, unless a later call
   * carries a lower D15 stage. Every validator keeps running with a safe
   * default so the caller can answer `400` with a single `errors` entry and no
   * partial data.
   *
   * A call without `$stage` keeps the Phase 1 first-wins rule exactly as it
   * was, so no read action changes behaviour.
   *
   * @param array<string,string> $errors first-error collector
   * @param int|null             $stage  D15 precedence stage, `null` for first-wins
   */
  private function collectError(&$errors, $field, $message, $stage = null)
  {
    if (!is_array($errors)) {
      $errors = [];
    }

    if ($errors !== []) {
      // 1. an unprioritized error always pins itself and is never replaced
      if ($stage === null || $this->validationStage === null) {
        return;
      }

      // 2. only a strictly earlier D15 stage may replace the retained error
      if ($stage >= $this->validationStage) {
        return;
      }
    }

    $errors = [$field => $message];
    $this->validationStage = $stage;
  }

  /**
   * Answer the contract §4.2 validation envelope when any field failed.
   * Actions call this once, after every validator has run.
   *
   * @param array<string,string> $errors first-error collector
   */
  private function assertValidInput($errors)
  {
    if (is_array($errors) && $errors !== []) {
      $this->respond(400, 'failed', self::MSG_VALIDATION, null, $errors);
    }
  }

  /**
   * Integer in an inclusive range. Accepts true JSON integers, integral floats,
   * and digit-only strings; rejects booleans, arrays, fractions, and
   * out-of-range values. Omitted, `null`, or `""` means the default; an invalid
   * value also falls back to the default so the caller never queries with it.
   *
   * @param int|null $stage D15 precedence stage, `null` for first-wins
   */
  private function validateBoundedInt($data, $field, $default, $min, $max, $message, &$errors, $stage = null)
  {
    if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
      return $default;
    }

    $raw = $data[$field];
    $value = null;

    if (is_int($raw)) {
      $value = $raw;
    } elseif (is_float($raw) && is_finite($raw) && floor($raw) === $raw) {
      $value = (int) $raw;
    } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
      $value = (int) trim($raw);
    }

    if ($value === null || $value < $min || $value > $max) {
      $this->collectError($errors, $field, $message, $stage);

      return $default;
    }

    return $value;
  }

  /**
   * Trimmed free-text search. Omitted/`null`/`""` means no filter; a non-scalar
   * body value is `400`, and more than 100 characters is `400`.
   */
  private function validateSearch($data, &$errors)
  {
    if (!array_key_exists('search', $data) || $data['search'] === null) {
      return '';
    }

    $raw = $data['search'];

    if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
      $this->collectError($errors, 'search', self::MSG_SEARCH_TEXT);

      return '';
    }

    $search = trim((string) $raw);

    if (mb_strlen($search, 'UTF-8') > self::SEARCH_MAX_LENGTH) {
      $this->collectError($errors, 'search', self::MSG_SEARCH_LENGTH);
    }

    return $search;
  }

  /**
   * Enum filter: omitted/`null`/`""` means the default, `all` means no filter,
   * and any value outside the contract list is a `400`.
   *
   * @param int|null $stage D15 precedence stage, `null` for first-wins
   */
  private function validateEnum($data, $field, array $allowed, $default, $message, &$errors, $stage = null)
  {
    if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
      return $default;
    }

    $value = $data[$field];

    if (!is_string($value) || !in_array($value, $allowed, true)) {
      $this->collectError($errors, $field, $message, $stage);

      return $default;
    }

    return $value;
  }

  /**
   * `zone` is `all` or one letter A–F. Case-sensitive per contract §7.
   */
  private function validateZone($data, &$errors)
  {
    if (!array_key_exists('zone', $data) || $data['zone'] === null || $data['zone'] === '') {
      return self::FILTER_ALL;
    }

    $raw = $data['zone'];

    if (!is_string($raw)) {
      $this->collectError($errors, 'zone', self::MSG_ZONE);

      return self::FILTER_ALL;
    }

    $zone = trim($raw);

    if ($zone === '') {
      return self::FILTER_ALL;
    }

    if (!in_array($zone, array_merge([self::FILTER_ALL], self::ZONES), true)) {
      $this->collectError($errors, 'zone', self::MSG_ZONE);

      return self::FILTER_ALL;
    }

    return $zone;
  }

  /**
   * `batch` (kloter) is `all` or trimmed text of at most 20 characters.
   * Numeric scalars are accepted because JSON clients may send a numeric kloter.
   */
  private function validateBatch($data, &$errors)
  {
    if (!array_key_exists('batch', $data) || $data['batch'] === null || $data['batch'] === '') {
      return self::FILTER_ALL;
    }

    $raw = $data['batch'];

    if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
      $this->collectError($errors, 'batch', self::MSG_BATCH);

      return self::FILTER_ALL;
    }

    $batch = trim((string) $raw);

    if ($batch === '') {
      return self::FILTER_ALL;
    }

    if ($batch !== self::FILTER_ALL && mb_strlen($batch, 'UTF-8') > self::BATCH_MAX_LENGTH) {
      $this->collectError($errors, 'batch', self::MSG_BATCH);

      return self::FILTER_ALL;
    }

    return $batch;
  }

  /**
   * `period` is `all`, `YYYY-MM`, or `YYYY-Q1`–`YYYY-Q4` with a year between
   * 1900 and 2100 inclusive (contract §7.4, §7.5).
   */
  private function validatePeriod($data, &$errors)
  {
    if (!array_key_exists('period', $data) || $data['period'] === null || $data['period'] === '') {
      return self::FILTER_ALL;
    }

    $raw = $data['period'];

    if (!is_string($raw)) {
      $this->collectError($errors, 'period', self::MSG_PERIOD);

      return self::FILTER_ALL;
    }

    $period = trim($raw);

    if ($period === '' || $period === self::FILTER_ALL) {
      return self::FILTER_ALL;
    }

    // 1. a month or a quarter, both anchored and both with a 4-digit year
    $year = null;

    if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $matches) === 1) {
      $year = (int) $matches[1];
    } elseif (preg_match('/^(\d{4})-Q([1-4])$/', $period, $matches) === 1) {
      $year = (int) $matches[1];
    }

    if ($year === null || $year < self::YEAR_MIN || $year > self::YEAR_MAX) {
      $this->collectError($errors, 'period', self::MSG_PERIOD);

      return self::FILTER_ALL;
    }

    return $period;
  }

  /**
   * `startDate` / `endDate`: `all` or a real `YYYY-MM-DD` calendar date.
   *
   * @return string the accepted date or `all`
   */
  private function validateIsoDate($data, $field, $message, &$errors)
  {
    if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
      return self::FILTER_ALL;
    }

    $raw = $data[$field];

    if (!is_string($raw)) {
      $this->collectError($errors, $field, $message);

      return self::FILTER_ALL;
    }

    $date = trim($raw);

    if ($date === '' || $date === self::FILTER_ALL) {
      return self::FILTER_ALL;
    }

    if (!$this->isRealIsoDate($date)) {
      $this->collectError($errors, $field, $message);

      return self::FILTER_ALL;
    }

    return $date;
  }

  /**
   * Cross-field range check: `startDate` must not be after `endDate`.
   * The error is reported on `startDate`, matching contract §8.
   */
  private function validateDateRange($startDate, $endDate, &$errors)
  {
    if ($startDate === self::FILTER_ALL || $endDate === self::FILTER_ALL) {
      return;
    }

    // 1. YYYY-MM-DD strings compare correctly as plain text
    if (strcmp($startDate, $endDate) > 0) {
      $this->collectError($errors, 'startDate', self::MSG_DATE_RANGE);
    }
  }

  /**
   * Real calendar date check (rejects 2025-02-30 and 2025-13-01).
   * `all` is handled by the caller.
   */
  private function isRealIsoDate($value)
  {
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) !== 1) {
      return false;
    }

    return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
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
      self::MAX_SAFE_INTEGER,
      self::MSG_PAGE,
      $errors
    );

    $perPage = $this->validateBoundedInt(
      $data,
      'perPage',
      self::PER_PAGE_DEFAULT,
      self::PER_PAGE_MIN,
      self::PER_PAGE_MAX,
      self::MSG_PER_PAGE,
      $errors
    );

    return ['page' => $page, 'perPage' => $perPage];
  }

  /**
   * Pagination of `get_payment_items`: `page` defaults to 1, `perPage` to 8
   * (contract §8.1). Reuses the Phase 1 bounds and messages.
   *
   * @return array{page:int,perPage:int}
   */
  private function validatePaymentItemPagination($data, &$errors)
  {
    $page = $this->validateBoundedInt(
      $data,
      'page',
      1,
      1,
      self::MAX_SAFE_INTEGER,
      self::MSG_PAGE,
      $errors
    );

    $perPage = $this->validateBoundedInt(
      $data,
      'perPage',
      self::ITEM_PER_PAGE_DEFAULT,
      self::PER_PAGE_MIN,
      self::PER_PAGE_MAX,
      self::MSG_PER_PAGE,
      $errors
    );

    return ['page' => $page, 'perPage' => $perPage];
  }

  /**
   * `recentLimit` for `get_finance_overview` (default 5, 1–20).
   */
  private function validateRecentLimit($data, &$errors)
  {
    return $this->validateBoundedInt(
      $data,
      'recentLimit',
      self::RECENT_LIMIT_DEFAULT,
      self::RECENT_LIMIT_MIN,
      self::RECENT_LIMIT_MAX,
      self::MSG_RECENT_LIMIT,
      $errors
    );
  }

  /**
   * `transactionLimit` for `get_jamaah_payment_detail` (default 20, 1–50).
   */
  private function validateTransactionLimit($data, &$errors)
  {
    return $this->validateBoundedInt(
      $data,
      'transactionLimit',
      self::TRANSACTION_LIMIT_DEFAULT,
      self::TRANSACTION_LIMIT_MIN,
      self::TRANSACTION_LIMIT_MAX,
      self::MSG_TRANSACTION_LIMIT,
      $errors
    );
  }

  /**
   * Required `userId` for `get_jamaah_payment_detail`: integer >= 1.
   * Returns 0 when missing or invalid so the caller never queries id 0.
   */
  private function validateUserId($data, &$errors)
  {
    if (!array_key_exists('userId', $data) || $data['userId'] === null || $data['userId'] === '') {
      $this->collectError($errors, 'userId', self::MSG_USER_ID);

      return 0;
    }

    return $this->validateBoundedInt(
      $data,
      'userId',
      0,
      1,
      self::MAX_SAFE_INTEGER,
      self::MSG_USER_ID,
      $errors
    );
  }

  /**
   * History `status`: `all`, one display status, or a raw source alias
   * (`verified` → `posted`, `rejected` → `cancelled`). The canonical contract
   * values remain `all`, `posted`, `pending`, `corrected`, `cancelled`.
   */
  private function validateHistoryStatus($data, &$errors)
  {
    if (!array_key_exists('status', $data) || $data['status'] === null || $data['status'] === '') {
      return self::FILTER_ALL;
    }

    $raw = $data['status'];

    if (!is_string($raw)) {
      $this->collectError($errors, 'status', self::MSG_STATUS_HISTORY);

      return self::FILTER_ALL;
    }

    $status = trim($raw);

    if ($status === '') {
      return self::FILTER_ALL;
    }

    // 1. a raw source enum is accepted and normalized to its display status
    if (isset(self::HISTORY_STATUS_ALIASES[$status])) {
      return self::HISTORY_STATUS_ALIASES[$status];
    }

    // 2. otherwise only the documented contract values pass
    if (!in_array($status, self::HISTORY_STATUSES, true)) {
      $this->collectError($errors, 'status', self::MSG_STATUS_HISTORY);

      return self::FILTER_ALL;
    }

    return $status;
  }

  // =========================================================================
  // PHASE 2 READ FILTER VALIDATORS (tasks.md §2.6, contract §0.C)
  // =========================================================================

  /**
   * Search text for one named field (`searchJamaah`, `searchItem`). Omitted or
   * `null` means no filter; a non-text value and more than 100 characters are
   * both refused with the field-specific copy.
   *
   * @return string trimmed search text, `""` when absent
   */
  private function validateSearchField(array $data, $field, $textMessage, $lengthMessage, &$errors)
  {
    if (!array_key_exists($field, $data) || $data[$field] === null) {
      return '';
    }

    $raw = $data[$field];

    // 1. a search field is text: numbers and structures are refused as non-text
    if (!is_string($raw)) {
      $this->collectError($errors, $field, $textMessage, self::VALIDATION_STAGE_TEXT);

      return '';
    }

    $search = trim($raw);

    if (mb_strlen($search, 'UTF-8') > self::SEARCH_MAX_LENGTH) {
      $this->collectError($errors, $field, $lengthMessage, self::VALIDATION_STAGE_TEXT);
    }

    return $search;
  }

  /**
   * `searchJamaah` (Holy Land report, contract §9.1).
   */
  private function validateSearchJamaah(array $data, &$errors)
  {
    return $this->validateSearchField(
      $data,
      'searchJamaah',
      self::MSG_SEARCH_JAMAAH_TEXT,
      self::MSG_SEARCH_JAMAAH_LENGTH,
      $errors
    );
  }

  /**
   * `searchItem` (Holy Land report, contract §9.1).
   */
  private function validateSearchItem(array $data, &$errors)
  {
    return $this->validateSearchField(
      $data,
      'searchItem',
      self::MSG_SEARCH_ITEM_TEXT,
      self::MSG_SEARCH_ITEM_LENGTH,
      $errors
    );
  }

  /**
   * `category` filter of `get_payment_items`: `all`, `pilgrim_payment`, or
   * `holy_land_payment` (contract §8.1).
   */
  private function validatePaymentItemFilterCategory(array $data, &$errors)
  {
    return $this->validateEnum(
      $data,
      'category',
      array_merge([self::FILTER_ALL], self::ITEM_CATEGORIES),
      self::FILTER_ALL,
      self::MSG_CATEGORY,
      $errors,
      self::VALIDATION_STAGE_ENUM
    );
  }

  /**
   * `status` filter of `get_payment_items`: `all`, `active`, or `inactive`.
   */
  private function validatePaymentItemFilterStatus(array $data, &$errors)
  {
    return $this->validateEnum(
      $data,
      'status',
      self::ITEM_FILTER_STATUSES,
      self::FILTER_ALL,
      self::MSG_STATUS_ITEMS,
      $errors,
      self::VALIDATION_STAGE_ENUM
    );
  }

  /**
   * `status` filter of the Holy Land report: `all`, `paid`, `partial`, `unpaid`.
   */
  private function validateHolyLandStatus(array $data, &$errors)
  {
    return $this->validateEnum(
      $data,
      'status',
      self::HOLY_LAND_STATUSES,
      self::FILTER_ALL,
      self::MSG_STATUS_HOLY_LAND,
      $errors,
      self::VALIDATION_STAGE_ENUM
    );
  }

  /**
   * `status` of `override_obligation_status`: `paid`, `partial`, `unpaid`.
   */
  private function validateObligationOverrideStatus(array $data, &$errors)
  {
    return $this->validateEnum(
      $data,
      'status',
      self::OBLIGATION_OVERRIDE_STATUSES,
      null,
      self::MSG_STATUS_OVERRIDE,
      $errors,
      self::VALIDATION_STAGE_ENUM
    );
  }

  /**
   * Audit `entityType` filter: `all` plus the four contract §6.2 values.
   */
  private function validateAuditEntityType(array $data, &$errors)
  {
    return $this->validateEnum(
      $data,
      'entityType',
      self::AUDIT_ENTITY_FILTERS,
      self::FILTER_ALL,
      self::MSG_ENTITY_TYPE,
      $errors,
      self::VALIDATION_STAGE_ENUM
    );
  }

  /**
   * Audit `actionType` filter: `all` plus the nine contract §6.1 values.
   */
  private function validateAuditActionType(array $data, &$errors)
  {
    return $this->validateEnum(
      $data,
      'actionType',
      self::AUDIT_ACTION_FILTERS,
      self::FILTER_ALL,
      self::MSG_ACTION_TYPE,
      $errors,
      self::VALIDATION_STAGE_ENUM
    );
  }

  /**
   * Audit `zone` filter (contract §11.1).
   *
   * An admin may keep `all`, `global` (nullable-zone payment items), or one
   * zone A–F. A leader may keep only `all` or the session zone; `global` and
   * every other zone answer the leader-specific copy, so no zone can be probed.
   *
   * @return string `all`, `global`, or one zone letter
   */
  private function validateAuditZone(array $context, array $data, &$errors)
  {
    return $this->validateAuditZoneForRole(
      $context['role'] ?? null,
      $context['scope']['zone'] ?? null,
      $data,
      $errors
    );
  }

  /**
   * Role-aware audit `zone` validation shared by the read action and the
   * `SCOPE_ZONE_AUDIT` scope builder, so the filter is validated exactly once.
   *
   * @param string|null $role        `admin` or `leader`
   * @param string|null $sessionZone leader session zone
   * @return string `all`, `global`, or one zone letter
   */
  private function validateAuditZoneForRole($role, $sessionZone, array $data, &$errors)
  {
    $raw = array_key_exists('zone', $data) ? $data['zone'] : null;

    // 1. omitted or blank keeps every visible row
    if ($raw === null || (is_string($raw) && trim($raw) === '')) {
      return self::FILTER_ALL;
    }

    $zone = is_string($raw) ? trim($raw) : null;

    // 2. a leader can only narrow to the locked session zone; Global is invisible
    if ($role === self::ROLE_LEADER) {
      $lockedZone = $this->trimOrNull($sessionZone);

      if ($zone === self::FILTER_ALL || ($zone !== null && $zone === $lockedZone)) {
        return $zone;
      }

      $this->collectError($errors, 'zone', self::MSG_ZONE_AUDIT_LEADER, self::VALIDATION_STAGE_SCOPE);

      return self::FILTER_ALL;
    }

    // 3. an admin may keep every zone plus the Global payment-item rows
    if ($zone === self::FILTER_ALL || $zone === self::FILTER_GLOBAL || in_array($zone, self::ZONES, true)) {
      return $zone;
    }

    $this->collectError($errors, 'zone', self::MSG_ZONE_AUDIT, self::VALIDATION_STAGE_SCOPE);

    return self::FILTER_ALL;
  }

  /**
   * Holy Land obligation pagination: `obligationPage` (>= 1) and
   * `obligationPerPage` (5–50, default 10).
   *
   * @return array{obligationPage:int,obligationPerPage:int}
   */
  private function validateObligationPagination(array $data, &$errors)
  {
    $page = $this->validateBoundedInt(
      $data,
      'obligationPage',
      1,
      1,
      self::MAX_SAFE_INTEGER,
      self::MSG_OBLIGATION_PAGE,
      $errors,
      self::VALIDATION_STAGE_TARGET
    );

    $perPage = $this->validateBoundedInt(
      $data,
      'obligationPerPage',
      self::OBLIGATION_PER_PAGE_DEFAULT,
      self::PER_PAGE_MIN,
      self::PER_PAGE_MAX,
      self::MSG_OBLIGATION_PER_PAGE,
      $errors,
      self::VALIDATION_STAGE_TARGET
    );

    return ['obligationPage' => $page, 'obligationPerPage' => $perPage];
  }

  // =========================================================================
  // PHASE 2 WRITE VALIDATORS (tasks.md §2.6, contract §0.C)
  // =========================================================================

  /**
   * Required positive integer id field. Returns 0 when missing or invalid so a
   * caller never queries or writes id 0.
   *
   * @param bool $required `false` for an optional id such as `relatedUserId`
   */
  private function validatePositiveId(array $data, $field, $message, &$errors, $required = true)
  {
    if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
      if ($required) {
        $this->collectError($errors, $field, $message, self::VALIDATION_STAGE_TARGET);
      }

      return 0;
    }

    return $this->validateBoundedInt(
      $data,
      $field,
      0,
      1,
      self::MAX_SAFE_INTEGER,
      $message,
      $errors,
      self::VALIDATION_STAGE_TARGET
    );
  }

  /**
   * `itemId` of update / set-active (contract §8.3, §8.4).
   */
  private function validateItemId(array $data, &$errors)
  {
    return $this->validatePositiveId($data, 'itemId', self::MSG_ITEM_ID, $errors);
  }

  /**
   * `transactionId` of the payment and organization mutations.
   */
  private function validateTransactionId(array $data, &$errors)
  {
    return $this->validatePositiveId($data, 'transactionId', self::MSG_TRANSACTION_ID, $errors);
  }

  /**
   * `obligationId` of record / override (contract §10.1, §10.5).
   */
  private function validateObligationId(array $data, &$errors)
  {
    return $this->validatePositiveId($data, 'obligationId', self::MSG_OBLIGATION_ID, $errors);
  }

  /**
   * Required payment-item `name`: trimmed, 1–150 characters (contract §8.2).
   */
  private function validateItemName(array $data, &$errors)
  {
    $raw = array_key_exists('name', $data) ? $data['name'] : null;

    // 1. a blank or non-text name is the same required failure
    if (!is_string($raw) || trim($raw) === '') {
      $this->collectError($errors, 'name', self::MSG_ITEM_NAME_REQUIRED, self::VALIDATION_STAGE_TEXT);

      return '';
    }

    $name = trim($raw);

    if (mb_strlen($name, 'UTF-8') > self::ITEM_NAME_MAX_LENGTH) {
      $this->collectError($errors, 'name', self::MSG_ITEM_NAME_LENGTH, self::VALIDATION_STAGE_TEXT);
    }

    return $name;
  }

  /**
   * Optional free text: absent, `null`, or blank becomes `null`; more than the
   * column limit answers the supplied message; every other string is trimmed.
   */
  private function validateOptionalText(array $data, $field, $maxLength, $message, &$errors)
  {
    if (!array_key_exists($field, $data) || $data[$field] === null) {
      return null;
    }

    $raw = $data[$field];

    // 1. a non-text value can never be stored in a varchar column
    if (!is_string($raw)) {
      $this->collectError($errors, $field, $message, self::VALIDATION_STAGE_TEXT);

      return null;
    }

    $text = trim($raw);

    if ($text === '') {
      return null;
    }

    if (mb_strlen($text, 'UTF-8') > $maxLength) {
      $this->collectError($errors, $field, $message, self::VALIDATION_STAGE_TEXT);

      return null;
    }

    return $text;
  }

  /**
   * Optional item `description`: at most 255 characters, `null` when blank
   * (contract §8.2).
   */
  private function validateItemDescription(array $data, &$errors)
  {
    return $this->validateOptionalText(
      $data,
      'description',
      self::DESCRIPTION_MAX_LENGTH,
      self::MSG_DESCRIPTION_LENGTH,
      $errors
    );
  }

  /**
   * Required item `category`: `pilgrim_payment` or `holy_land_payment`.
   */
  private function validateItemCategory(array $data, &$errors)
  {
    if (!array_key_exists('category', $data) || $data['category'] === null || $data['category'] === '') {
      $this->collectError($errors, 'category', self::MSG_CATEGORY, self::VALIDATION_STAGE_ENUM);

      return null;
    }

    return $this->validateEnum(
      $data,
      'category',
      self::ITEM_CATEGORIES,
      null,
      self::MSG_CATEGORY,
      $errors,
      self::VALIDATION_STAGE_ENUM
    );
  }

  /**
   * Required `isActive`: a real JSON boolean, never `0` / `1` / `"true"`
   * (contract §5, §8.4).
   *
   * @return bool|null
   */
  private function validateIsActive(array $data, &$errors)
  {
    if (!array_key_exists('isActive', $data) || !is_bool($data['isActive'])) {
      $this->collectError($errors, 'isActive', self::MSG_IS_ACTIVE, self::VALIDATION_STAGE_ENUM);

      return null;
    }

    return $data['isActive'];
  }

  /**
   * `note`: required where contract §10 says so, trimmed 1–255 characters.
   *
   * @param bool $required `true` for update / reject / void reasons
   * @return string|null
   */
  private function validateNote(array $data, $required, &$errors)
  {
    $present = array_key_exists('note', $data) && $data['note'] !== null;

    // 1. a non-text note can never be stored in the audit column
    if ($present && !is_string($data['note'])) {
      $this->collectError($errors, 'note', self::MSG_NOTE_LENGTH, self::VALIDATION_STAGE_TEXT);

      return null;
    }

    $text = $present ? trim($data['note']) : '';

    // 2. a missing or blank note is only allowed when the action says so
    if ($text === '') {
      if ($required) {
        $this->collectError($errors, 'note', self::MSG_NOTE_REQUIRED, self::VALIDATION_STAGE_TEXT);
      }

      return null;
    }

    // 3. the `finance_audit_logs.note` limit (§14.2)
    if (mb_strlen($text, 'UTF-8') > self::NOTE_MAX_LENGTH) {
      $this->collectError($errors, 'note', self::MSG_NOTE_LENGTH, self::VALIDATION_STAGE_TEXT);

      return null;
    }

    return $text;
  }

  /**
   * Optional `notes` of a payment or organization write: at most 255 chars.
   */
  private function validateNotes(array $data, &$errors)
  {
    return $this->validateOptionalText($data, 'notes', self::NOTES_MAX_LENGTH, self::MSG_NOTES, $errors);
  }

  /**
   * Optional `method` of a payment write: at most 60 chars.
   */
  private function validateMethod(array $data, &$errors)
  {
    return $this->validateOptionalText($data, 'method', self::METHOD_MAX_LENGTH, self::MSG_METHOD, $errors);
  }

  /**
   * `currency` of record / update: `IDR` or `SAR` (contract §10.1, §10.2).
   *
   * @param bool $required `true` for record, `false` when the stored value is kept
   * @return string|null
   */
  private function validatePaymentCurrency(array $data, &$errors, $required = true)
  {
    if ($required && (!array_key_exists('currency', $data) || $data['currency'] === null || $data['currency'] === '')) {
      $this->collectError($errors, 'currency', self::MSG_CURRENCY, self::VALIDATION_STAGE_ENUM);

      return null;
    }

    return $this->validateEnum(
      $data,
      'currency',
      self::PAYMENT_CURRENCIES,
      null,
      self::MSG_CURRENCY,
      $errors,
      self::VALIDATION_STAGE_ENUM
    );
  }

  /**
   * Required `statusNote` of a manual override: trimmed 1–255 characters
   * (contract §10.5).
   */
  private function validateStatusNote(array $data, &$errors)
  {
    $raw = array_key_exists('statusNote', $data) ? $data['statusNote'] : null;
    $text = is_string($raw) ? trim($raw) : null;

    // 1. a manual status change always needs a reason
    if ($text === null || $text === '') {
      $this->collectError($errors, 'statusNote', self::MSG_STATUS_NOTE_REQUIRED, self::VALIDATION_STAGE_TEXT);

      return null;
    }

    if (mb_strlen($text, 'UTF-8') > self::STATUS_NOTE_MAX_LENGTH) {
      $this->collectError($errors, 'statusNote', self::MSG_STATUS_NOTE_LENGTH, self::VALIDATION_STAGE_TEXT);

      return null;
    }

    return $text;
  }

  /**
   * Required organization `type`: `income` or `expense` (contract §10.6).
   *
   * @param bool $required `false` when an update keeps the stored type
   * @return string|null
   */
  private function validateOrganizationType(array $data, &$errors, $required = true)
  {
    if ($required && (!array_key_exists('type', $data) || $data['type'] === null || $data['type'] === '')) {
      $this->collectError($errors, 'type', self::MSG_TYPE_WRITE, self::VALIDATION_STAGE_ENUM);

      return null;
    }

    return $this->validateEnum(
      $data,
      'type',
      self::ORGANIZATION_WRITE_TYPES,
      null,
      self::MSG_TYPE_WRITE,
      $errors,
      self::VALIDATION_STAGE_ENUM
    );
  }

  /**
   * Organization `description`: trimmed 1–255 characters, free text with no
   * category list (contract §10.6, §10.7).
   *
   * @param bool $required `true` on record, `false` when the stored value is kept
   */
  private function validateOrganizationDescription(array $data, &$errors, $required = true)
  {
    $raw = array_key_exists('description', $data) ? $data['description'] : null;

    // 1. an absent description keeps the stored value on update
    if ($required === false && $raw === null) {
      return null;
    }

    // 2. a blank or non-text description is the same required failure
    if (!is_string($raw) || trim($raw) === '') {
      $this->collectError($errors, 'description', self::MSG_DESCRIPTION_REQUIRED, self::VALIDATION_STAGE_TEXT);

      return '';
    }

    $description = trim($raw);

    if (mb_strlen($description, 'UTF-8') > self::DESCRIPTION_MAX_LENGTH) {
      $this->collectError($errors, 'description', self::MSG_DESCRIPTION_LENGTH, self::VALIDATION_STAGE_TEXT);
    }

    return $description;
  }

  /**
   * Optional organization `party`: at most 150 characters.
   */
  private function validateParty(array $data, &$errors)
  {
    return $this->validateOptionalText($data, 'party', self::PARTY_MAX_LENGTH, self::MSG_PARTY, $errors);
  }

  /**
   * Optional `relatedUserId`: `null` clears the link, otherwise an integer >= 1
   * (contract §10.6). Existence and zone are checked separately.
   *
   * @return int|null
   */
  private function validateRelatedUserId(array $data, &$errors)
  {
    if (!array_key_exists('relatedUserId', $data) || $data['relatedUserId'] === null || $data['relatedUserId'] === '') {
      return null;
    }

    $value = $this->validateBoundedInt(
      $data,
      'relatedUserId',
      0,
      1,
      self::MAX_SAFE_INTEGER,
      self::MSG_RELATED_USER_ID,
      $errors,
      self::VALIDATION_STAGE_TARGET
    );

    return $value > 0 ? $value : null;
  }

  /**
   * `paidAt` / `occurredAt`: `YYYY-MM-DD` or an ISO-8601 timestamp.
   *
   * A date-only value gets `00:00:00` WIB; a timestamp with an offset is
   * converted to WIB and one without is read as WIB. Returns the normalized
   * `Y-m-d H:i:s` string, or `null` when absent/invalid.
   */
  private function validateDateTimeField(array $data, $field, $required, $message, &$errors)
  {
    if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
      if ($required) {
        $this->collectError($errors, $field, $message, self::VALIDATION_STAGE_DATE);
      }

      return null;
    }

    $raw = $data[$field];

    if (!is_string($raw)) {
      $this->collectError($errors, $field, $message, self::VALIDATION_STAGE_DATE);

      return null;
    }

    $value = $this->parseFinanceDateTime(trim($raw));

    if ($value === null) {
      $this->collectError($errors, $field, $message, self::VALIDATION_STAGE_DATE);
    }

    return $value;
  }

  /**
   * Strict parser for the two documented date shapes. Natural-language input
   * is refused, so only a real `YYYY-MM-DD` or ISO-8601 timestamp reaches SQL.
   */
  private function parseFinanceDateTime($text)
  {
    // 1. date only: the contract default time is 00:00:00 WIB (§10.1)
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $matches) === 1) {
      if (!checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
        return null;
      }

      return $text . ' 00:00:00';
    }

    // 2. ISO-8601 timestamp: optional seconds, fraction, and offset
    $pattern = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?(?:\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/';

    if (preg_match($pattern, $text, $matches) !== 1) {
      return null;
    }

    $year = (int) $matches[1];
    $month = (int) $matches[2];
    $day = (int) $matches[3];
    $hour = (int) $matches[4];
    $minute = (int) $matches[5];
    $second = isset($matches[6]) && $matches[6] !== '' ? (int) $matches[6] : 0;

    if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
      return null;
    }

    // 3. normalize to the fixed WIB zone, never to PHP's default zone
    try {
      $timestamp = new DateTimeImmutable(str_replace(' ', 'T', $text), new DateTimeZone(self::WIB_TIMEZONE));
    } catch (Exception $e) {
      return null;
    }

    return $timestamp->setTimezone(new DateTimeZone(self::WIB_TIMEZONE))->format('Y-m-d H:i:s');
  }

  /**
   * Required `paidAt` of `record_jamaah_payment` / optional in an update.
   */
  private function validatePaidAt(array $data, &$errors, $required = true)
  {
    return $this->validateDateTimeField($data, 'paidAt', $required, self::MSG_PAID_AT, $errors);
  }

  /**
   * Required `occurredAt` of an organization record / optional in an update.
   */
  private function validateOccurredAt(array $data, &$errors, $required = true)
  {
    return $this->validateDateTimeField($data, 'occurredAt', $required, self::MSG_OCCURRED_AT, $errors);
  }

  // =========================================================================
  // PHASE 2 TARGET EXISTENCE AND STATE CHECKS (D15 stage 3)
  // =========================================================================

  /**
   * Confirm a payment item exists. Existence is read-only; the mutation actions
   * lock the row through §2.4 before writing.
   *
   * @return array<string,mixed>|null
   */
  private function assertPaymentItemExists($itemId, &$errors)
  {
    if ((int) $itemId <= 0) {
      return null;
    }

    $row = $this->fetchOneRow(
      'SELECT id FROM payment_items WHERE id = :item_id LIMIT 1',
      ['item_id' => (int) $itemId]
    );

    if ($row === null) {
      $this->collectError($errors, 'itemId', self::MSG_ITEM_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
    }

    return $row;
  }

  /**
   * Confirm an obligation exists and return its id, owner, and stored status.
   *
   * @return array<string,mixed>|null
   */
  private function assertObligationExists($obligationId, &$errors)
  {
    if ((int) $obligationId <= 0) {
      return null;
    }

    $row = $this->fetchOneRow(
      'SELECT id, user_id, status FROM user_payment_obligations WHERE id = :obligation_id LIMIT 1',
      ['obligation_id' => (int) $obligationId]
    );

    if ($row === null) {
      $this->collectError($errors, 'obligationId', self::MSG_OBLIGATION_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
    }

    return $row;
  }

  /**
   * Confirm a pilgrim payment exists and return the columns a correction needs.
   *
   * Returns the ids, the stored status, and the mutable fields (credit, stored
   * currency, the frozen FX snapshot, `method`, `paid_at`, `notes`, reference).
   * The existence read is not authoritative for the mutation; the action locks
   * the row through §2.4 before writing.
   *
   * @return array<string,mixed>|null
   */
  private function assertJamaahPaymentExists($transactionId, &$errors)
  {
    if ((int) $transactionId <= 0) {
      return null;
    }

    $row = $this->fetchOneRow(
      'SELECT id, obligation_id, user_id, reference_no, amount_idr, currency,
          original_currency, original_amount, exchange_rate, exchange_rate_date,
          method, paid_at, status, notes
        FROM payment_transactions
        WHERE id = :transaction_id
        LIMIT 1',
      ['transaction_id' => (int) $transactionId]
    );

    if ($row === null) {
      $this->collectError($errors, 'transactionId', self::MSG_TRANSACTION_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
    }

    return $row;
  }

  /**
   * Confirm an organization transaction exists and return its id, zone, and
   * stored status.
   *
   * @return array<string,mixed>|null
   */
  private function assertOrganizationTransactionExists($transactionId, &$errors)
  {
    if ((int) $transactionId <= 0) {
      return null;
    }

    $row = $this->fetchOneRow(
      'SELECT id, zone, status FROM organization_transactions WHERE id = :transaction_id LIMIT 1',
      ['transaction_id' => (int) $transactionId]
    );

    if ($row === null) {
      $this->collectError($errors, 'transactionId', self::MSG_TRANSACTION_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
    }

    return $row;
  }

  /**
   * A rejected payment cannot be edited (contract §10.2).
   */
  private function assertJamaahPaymentEditable(array $row, &$errors)
  {
    if (($row['status'] ?? null) === self::PAYMENT_STATUS_REJECTED) {
      $this->collectError($errors, 'transactionId', self::MSG_TRANSACTION_REJECTED_EDIT, self::VALIDATION_STAGE_TARGET);

      return false;
    }

    return true;
  }

  /**
   * A rejected payment cannot be verified (contract §10.3).
   */
  private function assertJamaahPaymentVerifiable(array $row, &$errors)
  {
    if (($row['status'] ?? null) === self::PAYMENT_STATUS_REJECTED) {
      $this->collectError($errors, 'transactionId', self::MSG_TRANSACTION_REJECTED_VERIFY, self::VALIDATION_STAGE_TARGET);

      return false;
    }

    return true;
  }

  /**
   * A voided organization row cannot be edited (contract §10.7).
   */
  private function assertOrganizationTransactionEditable(array $row, &$errors)
  {
    if (($row['status'] ?? null) === self::ORGANIZATION_STATUS_VOID) {
      $this->collectError($errors, 'transactionId', self::MSG_TRANSACTION_VOID_EDIT, self::VALIDATION_STAGE_TARGET);

      return false;
    }

    return true;
  }

  /**
   * Validate `relatedUserId` against `users` (role `user`) and, when a concrete
   * zone is supplied, against that zone.
   *
   * A cross-zone jamaah answers exactly like an unknown one, so a leader can
   * never probe another zone (contract §10.6).
   *
   * @param string|null $allowedZone concrete zone or `all`
   * @return array<string,mixed>|null
   */
  private function assertRelatedJamaahExists($relatedUserId, $allowedZone, &$errors)
  {
    if ($relatedUserId === null || (int) $relatedUserId <= 0) {
      return null;
    }

    $row = $this->fetchOneRow(
      'SELECT id, nama_lengkap, zona FROM users WHERE id = :user_id AND role = :role LIMIT 1',
      [
        'user_id' => (int) $relatedUserId,
        'role' => 'user',
      ]
    );

    if ($row === null) {
      $this->collectError($errors, 'relatedUserId', self::MSG_JAMAAH_NOT_FOUND, self::VALIDATION_STAGE_TARGET);

      return null;
    }

    $zone = $this->trimOrNull($allowedZone);

    // 1. a concrete zone that does not match is reported as not found
    if ($zone !== null && $zone !== self::FILTER_ALL && $this->trimOrNull($row['zona'] ?? null) !== $zone) {
      $this->collectError($errors, 'relatedUserId', self::MSG_JAMAAH_NOT_FOUND, self::VALIDATION_STAGE_TARGET);

      return null;
    }

    return $row;
  }

  // =========================================================================
  // SERIALIZATION: TIME ZONE AND NUMERIC VALUES (tasks.md §2.4)
  // =========================================================================

  /**
   * Force the MySQL session to WIB before any finance query, so `NOW()`, date
   * extraction, and timestamp columns agree with the `+07:00` output.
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
   * A date without a time renders as `T00:00:00+07:00` (contract §4.4).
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
   * Collapse `null`, empty, and whitespace-only values to JSON `null`, so a
   * nullable field never emits `""`, `"NULL"`, `"-"`, or `"00:00"`.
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
   * so `json_encode` emits an unquoted number (contract §4.4). A negative
   * result is allowed because an organization `balance` may be negative.
   */
  private function toIdrInt($value, $context)
  {
    $amount = (int) $value;

    if (abs($amount) > self::MAX_SAFE_INTEGER) {
      throw new RuntimeException($context . ' exceeds the JSON safe integer limit.');
    }

    return $amount;
  }

  /**
   * Cast a decimal string to `float` with a fixed precision (foreign amount
   * max 2 decimals, exchange rate max 4), or `null` when not numeric.
   */
  private function toDecimalFloat($value, $precision)
  {
    if ($value === null || $value === '' || !is_numeric($value)) {
      return null;
    }

    return round((float) $value, $precision);
  }

  /**
   * `paidPercentage`-style ratio: 0–100 with one decimal, `0.0` when the whole
   * is zero (contract §9.5).
   */
  private function toPercentage($part, $whole)
  {
    $part = (int) $part;
    $whole = (int) $whole;

    if ($whole <= 0) {
      return 0.0;
    }

    return round($part / $whole * 100, 1);
  }

  // =========================================================================
  // STATUS NORMALIZATION AND EFFECTIVE ROWS (tasks.md §2.5)
  // =========================================================================

  /**
   * Map a raw source status to the contract §5.1 display status (decision D6).
   *
   * `corrected` is never stored and never emitted in Phase 1: it is derived
   * here only when the caller passes `$hasCorrection = true` for a live row
   * that still normalizes to `posted` (reserved for Phase 2 corrections).
   * An unknown raw value fails closed to `cancelled` so it can never inflate a
   * money total.
   */
  private function normalizeTransactionStatus($source, $raw, $hasCorrection = false)
  {
    $raw = strtolower(trim((string) $raw));

    $map = $source === self::STATUS_SOURCE_JAMAAH
      ? self::JAMAAH_STATUS_MAP
      : self::ORGANIZATION_STATUS_MAP;

    $status = $map[$raw] ?? self::DISPLAY_CANCELLED;

    if ($hasCorrection === true && $status === self::DISPLAY_POSTED) {
      return self::DISPLAY_CORRECTED;
    }

    return $status;
  }

  /**
   * Derive one obligation status from verified payments (contract §9.3, §10.5).
   *
   * A non-blank `status_note` is the D2 manual override and wins without
   * rewriting any amount, so `override_obligation_status` is never silently
   * cleared by a later recalculation. Otherwise: nothing paid → `unpaid`;
   * paid below the amount → `partial`; paid at or above it → `paid`.
   */
  private function normalizeObligationStatus($amount, $paidAmount, $storedStatus = null, $statusNote = null)
  {
    $note = $this->nullIfBlank($statusNote);

    // 1. decision D2: an active manual override wins over the derived status
    if ($note !== null) {
      return $this->normalizeCanonicalObligationStatus($storedStatus);
    }

    $amount = (int) $amount;
    $paidAmount = (int) $paidAmount;

    // 2. verified money decides the rest
    if ($paidAmount <= 0) {
      return self::DERIVED_UNPAID;
    }

    if ($paidAmount < $amount) {
      return self::DERIVED_PARTIAL;
    }

    return self::DERIVED_PAID;
  }

  /**
   * Derive the jamaah aggregate status from normalized obligations
   * (contract §9.4): every obligation paid → `paid`; otherwise any `partial`
   * or any `paidAmount > 0` → `partial`; otherwise `unpaid`.
   *
   * @param array<int,array<string,mixed>> $obligations normalized rows
   */
  private function normalizeJamaahAggregateStatus(array $obligations)
  {
    if ($obligations === []) {
      return self::DERIVED_UNPAID;
    }

    $allPaid = true;
    $hasPartial = false;
    $hasAnyPaid = false;

    foreach ($obligations as $obligation) {
      $status = $obligation['status'] ?? null;
      $paidAmount = (int) ($obligation['paidAmount'] ?? 0);

      if ($status !== self::DERIVED_PAID) {
        $allPaid = false;
      }

      if ($status === self::DERIVED_PARTIAL) {
        $hasPartial = true;
      }

      if ($paidAmount > 0) {
        $hasAnyPaid = true;
      }
    }

    if ($allPaid) {
      return self::DERIVED_PAID;
    }

    if ($hasPartial || $hasAnyPaid) {
      return self::DERIVED_PARTIAL;
    }

    return self::DERIVED_UNPAID;
  }

  /**
   * A displayed status counts toward money totals only when it is `posted` or
   * `corrected` (contract §5.1, §9.1, §9.6).
   */
  private function isEffectiveTransactionStatus($displayStatus)
  {
    return $displayStatus === self::DISPLAY_POSTED || $displayStatus === self::DISPLAY_CORRECTED;
  }

  /**
   * Only `payment_transactions.status = 'verified'` increases paid amounts
   * (decision D5).
   */
  private function isEffectiveJamaahPaymentStatus($rawStatus)
  {
    return $rawStatus === self::PAYMENT_STATUS_VERIFIED;
  }

  /**
   * Only `organization_transactions.status = 'posted'` counts as effective
   * organization money (decision D5).
   */
  private function isEffectiveOrganizationStatus($rawStatus)
  {
    return $rawStatus === self::ORGANIZATION_STATUS_POSTED;
  }

  // =========================================================================
  // SHARED QUERY PLUMBING (tasks.md §3.1–§3.5)
  // =========================================================================

  /**
   * Prepare and run one read-only statement with named parameters.
   *
   * Integer values are bound as `PDO::PARAM_INT`, so `LIMIT` / `OFFSET` stay
   * numeric. Every finance read goes through here, so no user input ever reaches
   * the SQL text (contract §3).
   *
   * @param array<string,mixed> $params named parameters without the leading colon
   * @return array<int,array<string,mixed>>
   */
  private function fetchAllRows($sql, array $params)
  {
    $statement = $this->conn->prepare($sql);

    foreach ($params as $name => $value) {
      $statement->bindValue(
        ':' . $name,
        $value,
        is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
      );
    }

    $statement->execute();

    return $statement->fetchAll(PDO::FETCH_ASSOC);
  }

  /**
   * Run one read-only statement and return its first row, or `null`.
   *
   * Reuses `fetchAllRows()`, so bindings and error handling stay identical for
   * reads that are known to match at most one row (locks, audit lookups).
   *
   * @param array<string,mixed> $params named parameters without the leading colon
   * @return array<string,mixed>|null
   */
  private function fetchOneRow($sql, array $params)
  {
    $rows = $this->fetchAllRows($sql, $params);

    return $rows === [] ? null : $rows[0];
  }

  /**
   * Turn a validated `period` into a half-open WIB datetime range, so the
   * `(zone, occurred_at)` index stays usable instead of a formatted comparison.
   *
   * @param string $period `all`, `YYYY-MM`, or `YYYY-Qn`
   * @return array{start:string,end:string}|null
   */
  private function resolvePeriodBounds($period)
  {
    if ($period === self::FILTER_ALL) {
      return null;
    }

    $wib = new DateTimeZone(self::WIB_TIMEZONE);
    $start = null;

    // 1. a month starts on day 1 and ends one month later
    if (preg_match('/^(\d{4})-(\d{2})$/', (string) $period, $matches) === 1) {
      $start = new DateTimeImmutable($matches[1] . '-' . $matches[2] . '-01 00:00:00', $wib);
      $end = $start->modify('+1 month');
    } elseif (preg_match('/^(\d{4})-Q([1-4])$/', (string) $period, $matches) === 1) {
      // 2. a quarter starts on the first month of Q1–Q4 and spans three months
      $startMonth = (((int) $matches[2]) - 1) * 3 + 1;
      $start = new DateTimeImmutable(sprintf('%s-%02d-01 00:00:00', $matches[1], $startMonth), $wib);
      $end = $start->modify('+3 months');
    }

    if ($start === null) {
      return null;
    }

    return [
      'start' => $start->format('Y-m-d H:i:s'),
      'end' => $end->format('Y-m-d H:i:s'),
    ];
  }

  /**
   * Turn the validated `startDate` / `endDate` pair into a half-open WIB
   * datetime range: `startDate 00:00:00` inclusive, `endDate + 1 day 00:00:00`
   * exclusive. The filter is therefore inclusive on the WIB date of
   * `occurredAt` (contract §7.6) while `paid_at` / `occurred_at` stays
   * index-friendly.
   *
   * @param string $startDate validated date or `all`
   * @param string $endDate   validated date or `all`
   * @return array{start:string|null,end:string|null}
   */
  private function resolveDateRangeBounds($startDate, $endDate)
  {
    $start = null;
    $end = null;

    // 1. the start is inclusive from midnight WIB
    if ($startDate !== self::FILTER_ALL) {
      $start = $startDate . ' 00:00:00';
    }

    // 2. the end is exclusive at midnight WIB of the following day
    if ($endDate !== self::FILTER_ALL) {
      $end = (new DateTimeImmutable($endDate . ' 00:00:00', new DateTimeZone(self::WIB_TIMEZONE)))
        ->modify('+1 day')
        ->format('Y-m-d H:i:s');
    }

    return ['start' => $start, 'end' => $end];
  }

  /**
   * Escape the LIKE metacharacters so `search` stays a literal substring
   * (decision D7); `%`, `_`, and `\` are never wildcards.
   */
  private function buildLikePattern($search)
  {
    // 1. the backslash has to be escaped first, then the two wildcards
    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $search);

    return '%' . $escaped . '%';
  }

  // =========================================================================
  // ORGANIZATION LEDGER READ MODEL (tasks.md §3.3, §3.5)
  // =========================================================================

  /**
   * Build the SQL predicate shared by every organization read.
   *
   * A leader scope arrives locked as `scope.zone`, so the same `t.zone = :zone`
   * clause covers both roles; an admin `all` adds no clause. Filters are appended
   * in a fixed order and bound by name, never interpolated.
   *
   * @param array<string,mixed> $scope   resolved scope
   * @param array<string,mixed> $filters `search`, `type`, `period`
   * @param array<string,mixed> $params  collected bindings
   */
  private function buildOrganizationWhere(array $scope, array $filters, array &$params)
  {
    $clauses = [];

    // 1. the zone scope: admin `all` means every zone, a leader is locked to the session zone
    $zone = $this->trimOrNull($scope['zone'] ?? null);

    if ($zone !== null && $zone !== self::FILTER_ALL) {
      $clauses[] = 't.zone = :zoneFilter';
      $params['zoneFilter'] = $zone;
    }

    // 2. `type` is an exact enum comparison
    $type = $filters['type'] ?? self::FILTER_ALL;

    if ($type !== self::FILTER_ALL) {
      $clauses[] = 't.type = :typeFilter';
      $params['typeFilter'] = $type;
    }

    // 3. `period` is a WIB range, inclusive at the start and exclusive at the end
    $bounds = $this->resolvePeriodBounds($filters['period'] ?? self::FILTER_ALL);

    if ($bounds !== null) {
      $clauses[] = 't.occurred_at >= :periodStart AND t.occurred_at < :periodEnd';
      $params['periodStart'] = $bounds['start'];
      $params['periodEnd'] = $bounds['end'];
    }

    // 4. `search` matches description, party, or reference as a literal substring
    $search = (string) ($filters['search'] ?? '');

    if ($search !== '') {
      $pattern = $this->buildLikePattern($search);
      $clauses[] = "(
        t.description LIKE :searchDescription ESCAPE '\\\\'
        OR t.party_name LIKE :searchParty ESCAPE '\\\\'
        OR t.reference_no LIKE :searchReference ESCAPE '\\\\'
      )";
      $params['searchDescription'] = $pattern;
      $params['searchParty'] = $pattern;
      $params['searchReference'] = $pattern;
    }

    return $clauses === [] ? '1 = 1' : implode(' AND ', $clauses);
  }

  /**
   * Aggregate one organization summary: money from effective (`posted`) rows
   * only, `transactionCount` from rows of any status (contract §7.4).
   *
   * `corrected` is derived in Phase 2 and never stored, so `posted` is the only
   * effective raw status today (decision D12).
   *
   * @param array<string,mixed> $scope   resolved scope
   * @param array<string,mixed> $filters `search`, `type`, `period`; empty for the header
   * @return array{totalIncome:int,totalExpense:int,balance:int,transactionCount:int}
   */
  private function fetchOrganizationSummary(array $scope, array $filters)
  {
    $params = [];
    $where = $this->buildOrganizationWhere($scope, $filters, $params);

    // 1. pending and void rows must never reach a money total
    $sql = "
      SELECT
        COALESCE(SUM(CASE WHEN t.type = 'income' AND t.status = 'posted' THEN t.amount_idr ELSE 0 END), 0) AS total_income,
        COALESCE(SUM(CASE WHEN t.type = 'expense' AND t.status = 'posted' THEN t.amount_idr ELSE 0 END), 0) AS total_expense,
        COUNT(*) AS transaction_count
      FROM organization_transactions t
      WHERE {$where}
    ";

    $rows = $this->fetchAllRows($sql, $params);
    $row = $rows[0] ?? [];

    $totalIncome = $this->toIdrInt($row['total_income'] ?? 0, 'organization total income');
    $totalExpense = $this->toIdrInt($row['total_expense'] ?? 0, 'organization total expense');

    return [
      'totalIncome' => $totalIncome,
      'totalExpense' => $totalExpense,
      'balance' => $totalIncome - $totalExpense,
      'transactionCount' => (int) ($row['transaction_count'] ?? 0),
    ];
  }

  /**
   * Fetch one page of organization rows, newest `occurred_at` first, and
   * normalize each row to the contract §6.5 shape.
   *
   * @param array<string,mixed> $scope   resolved scope
   * @param array<string,mixed> $filters `search`, `type`, `period`
   * @param int                 $limit   page size
   * @param int                 $offset  zero-based row offset
   * @return array<int,array<string,mixed>>
   */
  private function fetchOrganizationPage(array $scope, array $filters, $limit, $offset)
  {
    $params = [];
    $where = $this->buildOrganizationWhere($scope, $filters, $params);
    $params['rowLimit'] = (int) $limit;
    $params['rowOffset'] = (int) $offset;

    // 1. LEFT JOIN keeps a deleted actor or jamaah as null instead of dropping the row
    $sql = "
      SELECT
        t.id,
        t.reference_no,
        t.zone,
        t.type,
        t.amount_idr,
        t.description,
        t.party_name,
        t.related_user_id,
        t.occurred_at,
        t.status,
        t.notes,
        actor.nama_lengkap AS recorded_by_name,
        related.nama_lengkap AS related_full_name
      FROM organization_transactions t
      LEFT JOIN users actor ON actor.id = t.recorded_by
      LEFT JOIN users related ON related.id = t.related_user_id
      WHERE {$where}
      ORDER BY t.occurred_at DESC, t.id DESC
      LIMIT :rowLimit OFFSET :rowOffset
    ";

    $rows = $this->fetchAllRows($sql, $params);
    $items = [];

    // 2. normalize before responding so the raw DB enum never leaks
    foreach ($rows as $row) {
      $items[] = $this->normalizeOrganizationRow($row);
    }

    return $items;
  }

  /**
   * Map one `organization_transactions` row to the contract §6.5 shape:
   * `void` becomes `cancelled`, a `correct` audit row overlays `corrected`,
   * `direction` follows `type`, and `relatedJamaah` is only present while the
   * linked account still exists.
   *
   * @param array<string,mixed> $row           joined row
   * @param bool|null           $hasCorrection explicit badge, `null` to derive it (D5)
   * @return array<string,mixed>
   */
  private function normalizeOrganizationRow(array $row, $hasCorrection = null)
  {
    $type = (string) $row['type'];
    $occurredAt = $this->formatWibTimestamp($row['occurred_at']);
    $relatedFullName = $this->nullIfBlank($row['related_full_name']);

    // 1. an explicit flag wins; otherwise the audit trail supplies the D5 badge
    $hasCorrection = $hasCorrection === null
      ? $this->shouldTreatAsCorrected(self::AUDIT_ENTITY_ORGANIZATION, $row, null)
      : $hasCorrection === true;

    return [
      'id' => (int) $row['id'],
      'referenceNo' => (string) $row['reference_no'],
      'occurredAt' => $occurredAt,
      'date' => $occurredAt === null ? null : substr($occurredAt, 0, 10),
      'type' => $type,
      'description' => (string) $row['description'],
      'party' => $this->nullIfBlank($row['party_name']),
      'amount' => $this->toIdrInt($row['amount_idr'], 'organization amount'),
      'direction' => $type === 'expense' ? 'out' : 'in',
      'relatedJamaah' => $relatedFullName === null ? null : [
        'userId' => (int) $row['related_user_id'],
        'fullName' => $relatedFullName,
      ],
      'zone' => (string) $row['zone'],
      'status' => $this->normalizeTransactionStatus(self::STATUS_SOURCE_ORGANIZATION, $row['status'], $hasCorrection),
      'notes' => $this->nullIfBlank($row['notes']),
      'recordedBy' => $this->nullIfBlank($row['recorded_by_name']),
    ];
  }

  /**
   * Distinct `YYYY-MM` periods of the caller's zone scope, newest first.
   * Derived from the rows, never hardcoded (contract §7.4).
   *
   * @param array<string,mixed> $scope resolved scope
   * @return array<int,string>
   */
  private function fetchOrganizationPeriods(array $scope)
  {
    $params = [];
    $where = $this->buildOrganizationWhere($scope, [], $params);

    // 1. any status counts here: the select must stay usable for every filter
    $sql = "
      SELECT DISTINCT DATE_FORMAT(t.occurred_at, '%Y-%m') AS period_key
      FROM organization_transactions t
      WHERE {$where}
      ORDER BY period_key DESC
    ";

    $periods = [];

    foreach ($this->fetchAllRows($sql, $params) as $row) {
      $period = $this->nullIfBlank($row['period_key']);

      if ($period !== null) {
        $periods[] = $period;
      }
    }

    return $periods;
  }

  // =========================================================================
  // ZONE SUMMARY READ MODEL (tasks.md §5.2)
  // =========================================================================

  /**
   * The zone rows this request may return: all six for an unlocked (admin)
   * scope with `zone: "all"`, one for an admin zone filter, and always the
   * locked session zone for a leader (contract §7.5).
   *
   * @param array<string,mixed> $scope resolved scope
   * @return array<int,string>
   */
  private function resolveZoneSummaryZones(array $scope)
  {
    $zone = $this->trimOrNull($scope['zone'] ?? null);

    // 1. a locked scope can only return its own zone, whatever the body said
    if (($scope['zoneLocked'] ?? false) === true) {
      return $zone === null ? [] : [$zone];
    }

    // 2. an admin `all` is the whole zero-filled alphabet A–F
    if ($zone === null || $zone === self::FILTER_ALL) {
      return self::ZONES;
    }

    // 3. a validated single zone yields exactly one row
    return in_array($zone, self::ZONES, true) ? [$zone] : self::ZONES;
  }

  /**
   * Organization money and row counts per zone, grouped in SQL.
   *
   * Effective (`posted`) rows feed the money totals; `transactionCount` counts
   * rows of any status (contract §7.5). `period` bounds the WIB transaction date.
   * This block never sees a batch: organization rows carry no kloter.
   *
   * @param array<int,string>   $zones  requested zone rows
   * @param string              $period `all`, `YYYY-MM`, or `YYYY-Qn`
   * @return array<string,array<string,int>>
   */
  private function fetchZoneOrganizationTotals(array $zones, $period)
  {
    if ($zones === []) {
      return [];
    }

    $params = [];
    $clauses = [];

    // 1. a single zone is filtered in SQL; the full alphabet needs no zone clause
    if (count($zones) === 1) {
      $clauses[] = 't.zone = :zoneSummaryZone';
      $params['zoneSummaryZone'] = $zones[0];
    }

    // 2. the period is a half-open WIB range, as in the organization list
    $bounds = $this->resolvePeriodBounds($period);

    if ($bounds !== null) {
      $clauses[] = 't.occurred_at >= :zoneSummaryPeriodStart AND t.occurred_at < :zoneSummaryPeriodEnd';
      $params['zoneSummaryPeriodStart'] = $bounds['start'];
      $params['zoneSummaryPeriodEnd'] = $bounds['end'];
    }

    $where = $clauses === [] ? '1 = 1' : implode(' AND ', $clauses);

    // 3. money counts posted rows only, the row count counts every status
    $sql = "
      SELECT
        t.zone AS zone_key,
        COALESCE(SUM(CASE WHEN t.type = 'income' AND t.status = 'posted' THEN t.amount_idr ELSE 0 END), 0) AS total_income,
        COALESCE(SUM(CASE WHEN t.type = 'expense' AND t.status = 'posted' THEN t.amount_idr ELSE 0 END), 0) AS total_expense,
        COUNT(*) AS transaction_count
      FROM organization_transactions t
      WHERE {$where}
      GROUP BY t.zone
    ";

    $byZone = [];

    foreach ($this->fetchAllRows($sql, $params) as $row) {
      $zone = $this->nullIfBlank($row['zone_key']);

      if ($zone === null) {
        continue;
      }

      $byZone[$zone] = [
        'totalIncome' => $this->toIdrInt($row['total_income'] ?? 0, 'zone organization income'),
        'totalExpense' => $this->toIdrInt($row['total_expense'] ?? 0, 'zone organization expense'),
        'transactionCount' => (int) ($row['transaction_count'] ?? 0),
      ];
    }

    return $byZone;
  }

  /**
   * Pilgrim money and jamaah counts per zone, reusing the one scoped jamaah
   * aggregate (`buildJamaahAggregateRowsSql()`), so verified-only money and the
   * zero-obligation exclusion stay identical to the list action.
   *
   * `batch` narrows this block only; the organization block is never narrowed by
   * a kloter (contract §7.1 / §7.5, BR-01/BR-13/BR-14).
   *
   * @param array<string,mixed> $scope resolved scope
   * @param array<int,string>   $zones requested zone rows
   * @return array<string,array<string,mixed>>
   */
  private function fetchZonePilgrimTotals(array $scope, array $zones)
  {
    if ($zones === []) {
      return [];
    }

    // 1. the aggregate is either restricted to one zone or grouped over all of them
    $pilgrimScope = $scope;
    $pilgrimScope['zone'] = count($zones) === 1 ? $zones[0] : self::FILTER_ALL;

    $params = [];
    $rowsSql = $this->buildJamaahAggregateRowsSql($pilgrimScope, '', self::FILTER_ALL, $params);

    $sql = "
      SELECT
        grouped.zona AS zone_key,
        COALESCE(SUM(grouped.total_obligation), 0) AS total_obligation,
        COALESCE(SUM(grouped.total_paid), 0) AS total_paid,
        COUNT(*) AS jamaah_count
      FROM ({$rowsSql}) grouped
      GROUP BY grouped.zona
    ";

    $byZone = [];

    foreach ($this->fetchAllRows($sql, $params) as $row) {
      $zone = $this->nullIfBlank($row['zone_key']);

      if ($zone === null) {
        continue;
      }

      $byZone[$zone] = [
        'totalObligation' => $this->toIdrInt($row['total_obligation'] ?? 0, 'zone pilgrim obligation'),
        'totalPaid' => $this->toIdrInt($row['total_paid'] ?? 0, 'zone pilgrim paid'),
        'jamaahCount' => (int) ($row['jamaah_count'] ?? 0),
      ];
    }

    return $byZone;
  }

  /**
   * Assemble one contract §7.5 zone row.
   *
   * The two domains stay strictly separate: `pilgrim` is batch-narrowed pilgrim
   * money, `organization` is zone/period-scoped organization cash. The flat
   * `totalIncome` / `totalExpense` / `balance` / `transactionCount` fields mirror
   * the `organization` block for the documented §7.5 chart shape.
   *
   * @param string              $zone             zone letter
   * @param array<string,mixed> $organizationRow  `fetchZoneOrganizationTotals()` row (may be empty)
   * @param array<string,mixed> $pilgrimRow       `fetchZonePilgrimTotals()` row (may be empty)
   * @return array<string,mixed>
   */
  private function buildZoneSummaryRow($zone, array $organizationRow, array $pilgrimRow)
  {
    // 1. organization money: zone and period scoped, effective rows only
    $totalIncome = (int) ($organizationRow['totalIncome'] ?? 0);
    $totalExpense = (int) ($organizationRow['totalExpense'] ?? 0);
    $transactionCount = (int) ($organizationRow['transactionCount'] ?? 0);

    // 2. pilgrim money: batch narrowed, verified rows only
    $totalObligation = (int) ($pilgrimRow['totalObligation'] ?? 0);
    $totalPaid = (int) ($pilgrimRow['totalPaid'] ?? 0);

    $pilgrim = [
      'totalObligation' => $totalObligation,
      'totalPaid' => $totalPaid,
      'totalOutstanding' => max($totalObligation - $totalPaid, 0),
      'paidPercentage' => min(100.0, $this->toPercentage($totalPaid, $totalObligation)),
      'jamaahCount' => (int) ($pilgrimRow['jamaahCount'] ?? 0),
    ];

    $organization = [
      'totalIncome' => $totalIncome,
      'totalExpense' => $totalExpense,
      'balance' => $totalIncome - $totalExpense,
      'transactionCount' => $transactionCount,
    ];

    return [
      'zone' => $zone,
      'pilgrim' => $pilgrim,
      'organization' => $organization,
      'totalIncome' => $organization['totalIncome'],
      'totalExpense' => $organization['totalExpense'],
      'balance' => $organization['balance'],
      'transactionCount' => $organization['transactionCount'],
    ];
  }

  /**
   * Sum the returned zone rows into `totals`, keeping both money domains apart.
   *
   * @param array<int,array<string,mixed>> $rows assembled zone rows
   * @return array<string,array<string,int|float>>
   */
  private function buildZoneSummaryTotals(array $rows)
  {
    $totalObligation = 0;
    $totalPaid = 0;
    $jamaahCount = 0;
    $totalIncome = 0;
    $totalExpense = 0;

    foreach ($rows as $row) {
      $totalObligation += (int) $row['pilgrim']['totalObligation'];
      $totalPaid += (int) $row['pilgrim']['totalPaid'];
      $jamaahCount += (int) $row['pilgrim']['jamaahCount'];
      $totalIncome += (int) $row['organization']['totalIncome'];
      $totalExpense += (int) $row['organization']['totalExpense'];
    }

    return [
      'pilgrim' => [
        'totalObligation' => $totalObligation,
        'totalPaid' => $totalPaid,
        'totalOutstanding' => max($totalObligation - $totalPaid, 0),
        'paidPercentage' => min(100.0, $this->toPercentage($totalPaid, $totalObligation)),
        'jamaahCount' => $jamaahCount,
      ],
      'organization' => [
        'totalIncome' => $totalIncome,
        'totalExpense' => $totalExpense,
        'balance' => $totalIncome - $totalExpense,
      ],
    ];
  }

  // =========================================================================
  // PILGRIM PAYMENT AGGREGATE (tasks.md §3.1)
  // =========================================================================

  /**
   * Build the contract §7.1 `pilgrimSummary` from one scoped aggregate query.
   *
   * Transactions are pre-aggregated per obligation, so joining a payment item or
   * a second transaction can never multiply `amount_idr` and inflate `totalPaid`.
   * The D2 manual override is applied per obligation before the jamaah status is
   * derived. Only `batch` narrows this block.
   *
   * @param array<string,mixed> $scope resolved scope
   * @return array<string,mixed>
   */
  private function buildPilgrimSummary(array $scope)
  {
    $params = [];
    $clauses = [];

    // 1. the zone scope applies to both roles; batch narrows only this summary
    $zone = $this->trimOrNull($scope['zone'] ?? null);

    if ($zone !== null && $zone !== self::FILTER_ALL) {
      $clauses[] = 'u.zona = :zoneFilter';
      $params['zoneFilter'] = $zone;
    }

    $batch = $this->trimOrNull($scope['batch'] ?? null);

    if ($batch !== null && $batch !== self::FILTER_ALL) {
      // 2. decision D2: the active kloter wins, then the newest departure row
      $clauses[] = "(
        SELECT k.kloter
        FROM keberangkatan k
        WHERE k.user_id = u.id
        ORDER BY (k.status_jamaah = 'aktif') DESC, k.id DESC
        LIMIT 1
      ) = :batchValue";
      $params['batchValue'] = $batch;
    }

    // 3. the verified sum is grouped per obligation before it meets the obligation row
    $sql = "
      SELECT
        u.id AS user_id,
        o.id AS obligation_id,
        o.amount_idr AS obligation_amount,
        o.status AS stored_status,
        o.status_note,
        COALESCE(tx.paid_amount, 0) AS paid_amount
      FROM users u
      JOIN user_payment_obligations o ON o.user_id = u.id
      LEFT JOIN (
        SELECT obligation_id, SUM(amount_idr) AS paid_amount
        FROM payment_transactions
        WHERE status = 'verified'
        GROUP BY obligation_id
      ) tx ON tx.obligation_id = o.id
      WHERE " . ($clauses === [] ? '1 = 1' : implode(' AND ', $clauses)) . "
      ORDER BY u.id ASC, o.id ASC
    ";

    $jamaah = [];

    // 4. one pass builds the per-jamaah totals and the per-obligation statuses
    foreach ($this->fetchAllRows($sql, $params) as $row) {
      $userId = (int) $row['user_id'];
      $amount = $this->toIdrInt($row['obligation_amount'], 'pilgrim obligation amount');
      $paidAmount = $this->toIdrInt($row['paid_amount'], 'pilgrim obligation paid amount');

      if (!isset($jamaah[$userId])) {
        $jamaah[$userId] = [
          'totalObligation' => 0,
          'totalPaid' => 0,
          'obligations' => [],
        ];
      }

      $jamaah[$userId]['totalObligation'] += $amount;
      $jamaah[$userId]['totalPaid'] += $paidAmount;
      $jamaah[$userId]['obligations'][] = [
        'status' => $this->normalizeObligationStatus(
          $amount,
          $paidAmount,
          $row['stored_status'],
          $row['status_note']
        ),
        'paidAmount' => $paidAmount,
      ];
    }

    // 5. aggregate per jamaah, then collapse to the summary counters
    $totalObligation = 0;
    $totalPaid = 0;
    $paidJamaah = 0;
    $partialJamaah = 0;
    $unpaidJamaah = 0;

    foreach ($jamaah as $entry) {
      $totalObligation += $entry['totalObligation'];
      $totalPaid += $entry['totalPaid'];

      $status = $this->normalizeJamaahAggregateStatus($entry['obligations']);

      if ($status === self::DERIVED_PAID) {
        $paidJamaah++;
      } elseif ($status === self::DERIVED_PARTIAL) {
        $partialJamaah++;
      } else {
        $unpaidJamaah++;
      }
    }

    $totalObligation = $this->toIdrInt($totalObligation, 'pilgrim total obligation');
    $totalPaid = $this->toIdrInt($totalPaid, 'pilgrim total paid');

    // 6. the contract caps the percentage at 100 even when a jamaah overpaid
    return [
      'totalObligation' => $totalObligation,
      'totalPaid' => $totalPaid,
      'totalOutstanding' => max($totalObligation - $totalPaid, 0),
      'paidPercentage' => min(100.0, $this->toPercentage($totalPaid, $totalObligation)),
      'totalJamaah' => count($jamaah),
      'paidJamaah' => $paidJamaah,
      'partialJamaah' => $partialJamaah,
      'unpaidJamaah' => $unpaidJamaah,
    ];
  }

  // =========================================================================
  // JAMAAH PAYMENT LIST (tasks.md §3.1, §3.5, §4.2)
  // =========================================================================

  /**
   * Collapse the effective scope back to the caller's role scope.
   *
   * The unfiltered header cards ignore an admin `zone` / `batch` filter, while a
   * leader stays locked to the session zone (contract §6.2, §7.2).
   *
   * @param array<string,mixed> $scope resolved scope
   * @return array<string,mixed>
   */
  private function buildRoleScope(array $scope)
  {
    if (($scope['zoneLocked'] ?? false) === true) {
      return $scope;
    }

    return [
      'zone' => self::FILTER_ALL,
      'batch' => self::FILTER_ALL,
      'zoneLocked' => false,
      'batchLocked' => false,
    ];
  }

  /**
   * The per-obligation status expression used by the SQL aggregate. It mirrors
   * `normalizeObligationStatus()` exactly: the D2 manual override wins, then the
   * verified ratio decides (contract §9.3).
   */
  private function jamaahObligationStatusSql()
  {
    return "
      CASE
        WHEN o.status = 'paid' AND NULLIF(TRIM(o.status_note), '') IS NOT NULL THEN 'paid'
        WHEN COALESCE(tx.paid_amount, 0) <= 0 THEN 'unpaid'
        WHEN COALESCE(tx.paid_amount, 0) < o.amount_idr THEN 'partial'
        ELSE 'paid'
      END
    ";
  }

  /**
   * Build the one scoped jamaah aggregate query (tasks.md §3.1).
   *
   * `users` → `user_payment_obligations` → `payment_items` → a subquery that
   * pre-aggregates `verified` `payment_transactions` per obligation, so the join
   * can never multiply `amount_idr`. `batch` is resolved with the D2 precedence
   * (`keberangkatan.kloter`, active departure first). The aggregate status is
   * derived in SQL from the same expression as the PHP normalizer, so the list,
   * its counters, and the ordering agree.
   *
   * Zone scope and the D2 batch both run in SQL before `LIMIT`, so a leader
   * count is already scoped (contract §9.12). Search and status narrow the
   * derived rows, never the underlying money.
   *
   * @param array<string,mixed>  $scope  resolved scope
   * @param string               $search trimmed literal search
   * @param string               $status `all`, `paid`, `partial`, or `unpaid`
   * @param array<string,mixed>  $params collected bindings
   */
  private function buildJamaahAggregateRowsSql(array $scope, $search, $status, array &$params)
  {
    $innerClauses = ["u.role = 'user'"];

    // 1. the zone scope is index-friendly and identical for both roles
    $zone = $this->trimOrNull($scope['zone'] ?? null);

    if ($zone !== null && $zone !== self::FILTER_ALL) {
      $innerClauses[] = 'u.zona = :zoneFilter';
      $params['zoneFilter'] = $zone;
    }

    $statusExpr = $this->jamaahObligationStatusSql();

    // 2. one user row becomes one aggregate row; no per-jamaah query follows
    $innerSql = "
      SELECT
        u.id AS user_id,
        u.nama_lengkap AS full_name,
        u.nomor_porsi AS nomor_porsi,
        u.zona AS zona,
        (
          SELECT k.kloter
          FROM keberangkatan k
          WHERE k.user_id = u.id
          ORDER BY (k.status_jamaah = 'aktif') DESC, k.id DESC
          LIMIT 1
        ) AS batch_key,
        SUM(o.amount_idr) AS total_obligation,
        SUM(COALESCE(tx.paid_amount, 0)) AS total_paid,
        COUNT(o.id) AS total_items,
        SUM(CASE WHEN {$statusExpr} = 'paid' THEN 1 ELSE 0 END) AS paid_items,
        SUM(CASE WHEN {$statusExpr} = 'partial' THEN 1 ELSE 0 END) AS partial_items,
        SUM(
          CASE
            WHEN {$statusExpr} = 'partial' OR COALESCE(tx.paid_amount, 0) > 0 THEN 1
            ELSE 0
          END
        ) AS touched_items,
        MAX(tx.last_paid_at) AS last_payment_at
      FROM users u
      JOIN user_payment_obligations o ON o.user_id = u.id
      JOIN payment_items pi ON pi.id = o.payment_item_id
      LEFT JOIN (
        SELECT
          obligation_id,
          SUM(amount_idr) AS paid_amount,
          MAX(paid_at) AS last_paid_at
        FROM payment_transactions
        WHERE status = 'verified'
        GROUP BY obligation_id
      ) tx ON tx.obligation_id = o.id
      WHERE " . implode(' AND ', $innerClauses) . "
      GROUP BY u.id, u.nama_lengkap, u.nomor_porsi, u.zona
    ";

    $outerClauses = [];

    // 3. the D2 batch filter also applies to the derived batch column
    $batch = $this->trimOrNull($scope['batch'] ?? null);

    if ($batch !== null && $batch !== self::FILTER_ALL) {
      $outerClauses[] = 'jrow.batch_key = :batchFilter';
      $params['batchFilter'] = $batch;
    }

    // 4. search is a literal substring over the name and the nomor porsi (D7)
    if ($search !== '') {
      $pattern = $this->buildLikePattern($search);
      $outerClauses[] = "(
        jrow.full_name LIKE :searchFullName ESCAPE '\\\\'
        OR jrow.nomor_porsi LIKE :searchNomorPorsi ESCAPE '\\\\'
      )";
      $params['searchFullName'] = $pattern;
      $params['searchNomorPorsi'] = $pattern;
    }

    // 5. the derived aggregate status is an exact enum comparison
    if ($status !== self::FILTER_ALL) {
      $outerClauses[] = 'jrow.aggregate_status = :statusFilter';
      $params['statusFilter'] = $status;
    }

    $outerWhere = $outerClauses === [] ? '1 = 1' : implode(' AND ', $outerClauses);

    return "
      SELECT
        jrow.user_id,
        jrow.full_name,
        jrow.nomor_porsi,
        jrow.zona,
        jrow.batch_key,
        jrow.total_obligation,
        jrow.total_paid,
        jrow.total_items,
        jrow.paid_items,
        jrow.partial_items,
        jrow.unpaid_items,
        jrow.aggregate_status,
        jrow.last_payment_at
      FROM (
        SELECT
          agg.user_id,
          agg.full_name,
          agg.nomor_porsi,
          agg.zona,
          agg.batch_key,
          agg.total_obligation,
          agg.total_paid,
          agg.total_items,
          agg.paid_items,
          agg.partial_items,
          (agg.total_items - agg.paid_items - agg.partial_items) AS unpaid_items,
          CASE
            WHEN agg.paid_items = agg.total_items THEN 'paid'
            WHEN agg.touched_items > 0 THEN 'partial'
            ELSE 'unpaid'
          END AS aggregate_status,
          agg.last_payment_at
        FROM ({$innerSql}) agg
      ) jrow
      WHERE {$outerWhere}
    ";
  }

  /**
   * Sum one set of scoped jamaah rows into the list counters.
   *
   * `total_jamaah` is the matching jamaah count, so it also drives
   * `pagination.total` (contract §9.7).
   *
   * @param array<string,mixed> $scope  resolved scope
   * @param string              $search trimmed literal search
   * @param string              $status `all`, `paid`, `partial`, or `unpaid`
   * @return array<string,mixed>
   */
  private function fetchJamaahAggregateSummary(array $scope, $search, $status)
  {
    $params = [];
    $rowsSql = $this->buildJamaahAggregateRowsSql($scope, $search, $status, $params);

    // 1. jamaah with zero obligations never reach this derived table
    $sql = "
      SELECT
        COALESCE(SUM(filtered.total_obligation), 0) AS total_obligation,
        COALESCE(SUM(filtered.total_paid), 0) AS total_paid,
        COUNT(*) AS total_jamaah,
        COALESCE(SUM(CASE WHEN filtered.aggregate_status = 'paid' THEN 1 ELSE 0 END), 0) AS paid_jamaah,
        COALESCE(SUM(CASE WHEN filtered.aggregate_status = 'partial' THEN 1 ELSE 0 END), 0) AS partial_jamaah,
        COALESCE(SUM(CASE WHEN filtered.aggregate_status = 'unpaid' THEN 1 ELSE 0 END), 0) AS unpaid_jamaah
      FROM ({$rowsSql}) filtered
    ";

    $rows = $this->fetchAllRows($sql, $params);

    return $rows[0] ?? [];
  }

  /**
   * Fetch one page of scoped jamaah rows in the contract order:
   * `unpaid` → `partial` → `paid`, then `fullName` ASC, then `userId` ASC.
   *
   * @param array<string,mixed> $scope  resolved scope
   * @param string              $search trimmed literal search
   * @param string              $status `all`, `paid`, `partial`, or `unpaid`
   * @param int                 $limit  page size
   * @param int                 $offset zero-based row offset
   * @return array<int,array<string,mixed>>
   */
  private function fetchJamaahAggregatePage(array $scope, $search, $status, $limit, $offset)
  {
    $params = [
      'rowLimit' => (int) $limit,
      'rowOffset' => (int) $offset,
    ];
    $rowsSql = $this->buildJamaahAggregateRowsSql($scope, $search, $status, $params);

    // 1. the status rank lives in SQL so pagination is deterministic
    $sql = "
      SELECT *
      FROM ({$rowsSql}) ordered
      ORDER BY
        CASE ordered.aggregate_status
          WHEN 'unpaid' THEN 0
          WHEN 'partial' THEN 1
          ELSE 2
        END ASC,
        ordered.full_name ASC,
        ordered.user_id ASC
      LIMIT :rowLimit OFFSET :rowOffset
    ";

    $items = [];

    // 2. normalize before responding so raw SQL types never leak
    foreach ($this->fetchAllRows($sql, $params) as $row) {
      $items[] = $this->normalizeJamaahPaymentRow($row);
    }

    return $items;
  }

  /**
   * Map one aggregate row to the contract §6.4 `JamaahPaymentRow`.
   *
   * @param array<string,mixed> $row aggregate row
   * @return array<string,mixed>
   */
  private function normalizeJamaahPaymentRow(array $row)
  {
    $totalObligation = $this->toIdrInt($row['total_obligation'], 'jamaah total obligation');
    $totalPaid = $this->toIdrInt($row['total_paid'], 'jamaah total paid');

    return [
      'userId' => (int) $row['user_id'],
      'fullName' => (string) $row['full_name'],
      'nomorPorsi' => $this->nullIfBlank($row['nomor_porsi']),
      'zone' => $this->nullIfBlank($row['zona']),
      'batch' => $this->nullIfBlank($row['batch_key']),
      'totalObligation' => $totalObligation,
      'totalPaid' => $totalPaid,
      'totalOutstanding' => max($totalObligation - $totalPaid, 0),
      'paidPercentage' => min(100.0, $this->toPercentage($totalPaid, $totalObligation)),
      'status' => (string) $row['aggregate_status'],
      'lastPaymentAt' => $this->formatWibTimestamp($row['last_payment_at']),
    ];
  }

  /**
   * Build one summary block. `filteredSummary` omits `paidPercentage` because
   * the stat cards read the unfiltered `summary` (contract §7.2).
   *
   * @param array<string,mixed> $row               aggregate counters
   * @param bool                $includePercentage `true` for `summary`
   * @return array<string,mixed>
   */
  private function buildJamaahSummaryBlock(array $row, $includePercentage)
  {
    $totalObligation = $this->toIdrInt($row['total_obligation'] ?? 0, 'jamaah summary obligation');
    $totalPaid = $this->toIdrInt($row['total_paid'] ?? 0, 'jamaah summary paid');

    $block = [
      'totalObligation' => $totalObligation,
      'totalPaid' => $totalPaid,
      'totalOutstanding' => max($totalObligation - $totalPaid, 0),
    ];

    if ($includePercentage === true) {
      $block['paidPercentage'] = min(100.0, $this->toPercentage($totalPaid, $totalObligation));
    }

    $block['totalJamaah'] = (int) ($row['total_jamaah'] ?? 0);
    $block['paidJamaah'] = (int) ($row['paid_jamaah'] ?? 0);
    $block['partialJamaah'] = (int) ($row['partial_jamaah'] ?? 0);
    $block['unpaidJamaah'] = (int) ($row['unpaid_jamaah'] ?? 0);

    return $block;
  }

  /**
   * `filterOptions.batches`: the distinct D2 kloter values of the scoped jamaah
   * rows, never hardcoded (contract §7.2, tasks.md §3.5). A leader can only see
   * the batches of the session zone because the scope is already locked.
   *
   * @param array<string,mixed> $scope resolved scope
   * @return array<int,string>
   */
  private function fetchJamaahBatchOptions(array $scope)
  {
    $params = [];
    $rowsSql = $this->buildJamaahAggregateRowsSql($scope, '', self::FILTER_ALL, $params);

    $sql = "
      SELECT DISTINCT scoped.batch_key
      FROM ({$rowsSql}) scoped
      WHERE scoped.batch_key IS NOT NULL
    ";

    $batches = [];

    foreach ($this->fetchAllRows($sql, $params) as $row) {
      $batch = $this->nullIfBlank($row['batch_key']);

      if ($batch !== null) {
        $batches[] = $batch;
      }
    }

    // 1. kloter values are often numeric; natural order keeps 9 before 10
    usort($batches, 'strnatcmp');

    return $batches;
  }

  // =========================================================================
  // JAMAAH PAYMENT DETAIL (tasks.md §3.2, §4.3)
  // =========================================================================

  /**
   * Load one jamaah identity plus the D2 batch. Returns `null` when the id is
   * not an existing jamaah account, so the action can answer `400` and never
   * treat a body id as an identity authority.
   *
   * @param int $userId validated `userId`
   * @return array<string,mixed>|null
   */
  private function fetchJamaahIdentity($userId)
  {
    $sql = "
      SELECT
        u.id,
        u.nama_lengkap,
        u.nomor_porsi,
        u.zona,
        (
          SELECT k.kloter
          FROM keberangkatan k
          WHERE k.user_id = u.id
          ORDER BY (k.status_jamaah = 'aktif') DESC, k.id DESC
          LIMIT 1
        ) AS batch_key
      FROM users u
      WHERE u.id = :userId AND u.role = 'user'
      LIMIT 1
    ";

    $rows = $this->fetchAllRows($sql, ['userId' => (int) $userId]);

    if ($rows === []) {
      return null;
    }

    $row = $rows[0];

    return [
      'userId' => (int) $row['id'],
      'fullName' => (string) $row['nama_lengkap'],
      'nomorPorsi' => $this->nullIfBlank($row['nomor_porsi']),
      'zone' => $this->nullIfBlank($row['zona']),
      'batch' => $this->nullIfBlank($row['batch_key']),
    ];
  }

  /**
   * Load every obligation of one jamaah normalized to the contract §6.7 shape.
   *
   * `payment_items` is joined without an `is_active` filter, so obligations of a
   * deactivated item survive with their history (BR-09). Verified money comes
   * from a per-obligation pre-aggregate and the D2 override is honored.
   *
   * @param int $userId validated `userId`
   * @return array<int,array<string,mixed>>
   */
  private function fetchJamaahObligations($userId)
  {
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
        WHERE status = 'verified'
        GROUP BY obligation_id
      ) tx ON tx.obligation_id = o.id
      WHERE o.user_id = :userId
      ORDER BY o.id ASC
    ";

    $obligations = [];

    foreach ($this->fetchAllRows($sql, ['userId' => (int) $userId]) as $row) {
      $amount = $this->toIdrInt($row['amount_idr'], 'obligation amount');
      $paidAmount = $this->toIdrInt($row['paid_amount'], 'obligation paid amount');

      $obligations[] = [
        'id' => (int) $row['id'],
        'paymentItemId' => (int) $row['payment_item_id'],
        'name' => (string) $row['name'],
        'description' => $this->nullIfBlank($row['description']),
        'category' => (string) $row['category'],
        'amount' => $amount,
        'paidAmount' => $paidAmount,
        'remainingAmount' => max($amount - $paidAmount, 0),
        'status' => $this->normalizeObligationStatus(
          $amount,
          $paidAmount,
          $row['stored_status'],
          $row['status_note']
        ),
        'dueDate' => $this->formatDateOnly($row['due_date']),
        'lastPaymentAt' => $paidAmount > 0 ? $this->formatWibTimestamp($row['last_paid_at']) : null,
      ];
    }

    return $obligations;
  }

  /**
   * Build the contract §7.3 detail `summary` from normalized obligations.
   *
   * `totalItems = paidItems + partialItems + unpaidItems`, `totalPaid` is the
   * verified-only sum, and `nextDueDate` is the earliest deadline among the
   * obligations that are not paid yet (contract §7.3).
   *
   * @param array<int,array<string,mixed>> $obligations normalized rows
   * @return array<string,mixed>
   */
  private function buildJamaahDetailSummary(array $obligations)
  {
    $totalObligation = 0;
    $totalPaid = 0;
    $paidItems = 0;
    $partialItems = 0;
    $unpaidItems = 0;
    $nextDueDate = null;

    foreach ($obligations as $obligation) {
      // 1. accumulate money and the final post-override status counts
      $totalObligation += (int) $obligation['amount'];
      $totalPaid += (int) $obligation['paidAmount'];

      if ($obligation['status'] === self::DERIVED_PAID) {
        $paidItems++;
      } elseif ($obligation['status'] === self::DERIVED_PARTIAL) {
        $partialItems++;
      } else {
        $unpaidItems++;
      }

      // 2. the next deadline is the earliest one on a non-paid obligation
      if (
        $obligation['status'] !== self::DERIVED_PAID
        && $obligation['dueDate'] !== null
        && ($nextDueDate === null || $obligation['dueDate'] < $nextDueDate)
      ) {
        $nextDueDate = $obligation['dueDate'];
      }
    }

    $totalObligation = $this->toIdrInt($totalObligation, 'detail total obligation');
    $totalPaid = $this->toIdrInt($totalPaid, 'detail total paid');

    return [
      'totalObligation' => $totalObligation,
      'totalPaid' => $totalPaid,
      'totalOutstanding' => max($totalObligation - $totalPaid, 0),
      'paidPercentage' => min(100.0, $this->toPercentage($totalPaid, $totalObligation)),
      'totalItems' => count($obligations),
      'paidItems' => $paidItems,
      'partialItems' => $partialItems,
      'unpaidItems' => $unpaidItems,
      'nextDueDate' => $nextDueDate,
    ];
  }

  /**
   * Load the newest transactions of one jamaah normalized to the contract §6.8
   * `AdminTransaction` shape: the frozen FX snapshot is copied as stored (the
   * live `exchange_rates` cache is never queried) and the status is normalized
   * with the D6 map.
   *
   * @param int $userId validated `userId`
   * @param int $limit  validated `transactionLimit`
   * @return array<int,array<string,mixed>>
   */
  private function fetchJamaahTransactions($userId, $limit)
  {
    $params = [
      'userId' => (int) $userId,
      'rowLimit' => (int) $limit,
    ];

    // 1. order by the payment timestamp, then the id as the stable tie-breaker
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
      WHERE t.user_id = :userId
      ORDER BY t.paid_at DESC, t.id DESC
      LIMIT :rowLimit
    ";

    $transactions = [];

    foreach ($this->fetchAllRows($sql, $params) as $row) {
      $transactions[] = $this->normalizeAdminTransactionRow($row);
    }

    return $transactions;
  }

  /**
   * Map one joined `payment_transactions` row to the contract §6.8 shape.
   *
   * `currency` is always `IDR`; the foreign amount, rate, and rate date are only
   * emitted for a payment that recorded an original currency, and they are the
   * stored snapshot rather than a recomputed value.
   *
   * @param array<string,mixed> $row joined row
   * @return array<string,mixed>
   */
  private function normalizeAdminTransactionRow(array $row)
  {
    $originalCurrency = $this->nullIfBlank($row['original_currency']);
    $originalCurrency = $originalCurrency === null ? null : strtoupper($originalCurrency);
    $hasForeignAmount = $originalCurrency !== null;

    return [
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
      'status' => $this->normalizeTransactionStatus(self::STATUS_SOURCE_JAMAAH, $row['status']),
      'notes' => $this->nullIfBlank($row['notes']),
      'recordedBy' => $this->nullIfBlank($row['recorded_by_name']),
    ];
  }

  /**
   * Count every transaction row of one jamaah, independent of the page limit
   * (contract §7.3 `transactionsTotal`).
   *
   * @param int $userId validated `userId`
   */
  private function countJamaahTransactions($userId)
  {
    $sql = "SELECT COUNT(*) AS total_rows FROM payment_transactions WHERE user_id = :userId";

    $rows = $this->fetchAllRows($sql, ['userId' => (int) $userId]);

    return (int) ($rows[0]['total_rows'] ?? 0);
  }

  // =========================================================================
  // MONTHLY ACTIVITY WINDOW (tasks.md §3.5)
  // =========================================================================

  /**
   * Build the contract §7.1 `monthlyActivity`: exactly six ascending WIB months
   * (the current one plus the previous five), zero-filled, organization-only.
   *
   * @param array<string,mixed> $scope resolved scope
   * @return array<int,array{month:string,income:int,expense:int}>
   */
  private function buildMonthlyActivity(array $scope)
  {
    // 1. anchor the window to the current WIB month, never to the PHP default zone
    $wib = new DateTimeZone(self::WIB_TIMEZONE);
    $currentMonth = (new DateTimeImmutable('now', $wib))
      ->modify('first day of this month')
      ->setTime(0, 0, 0);
    $windowStart = $currentMonth->modify('-5 months');
    $windowEnd = $currentMonth->modify('+1 month');

    $params = [
      'windowStart' => $windowStart->format('Y-m-d H:i:s'),
      'windowEnd' => $windowEnd->format('Y-m-d H:i:s'),
    ];
    $clauses = [
      "t.status = 'posted'",
      't.occurred_at >= :windowStart',
      't.occurred_at < :windowEnd',
    ];

    // 2. the same zone scope as every other organization read
    $zone = $this->trimOrNull($scope['zone'] ?? null);

    if ($zone !== null && $zone !== self::FILTER_ALL) {
      $clauses[] = 't.zone = :zoneFilter';
      $params['zoneFilter'] = $zone;
    }

    $sql = "
      SELECT
        DATE_FORMAT(t.occurred_at, '%Y-%m') AS month_key,
        COALESCE(SUM(CASE WHEN t.type = 'income' THEN t.amount_idr ELSE 0 END), 0) AS income_amount,
        COALESCE(SUM(CASE WHEN t.type = 'expense' THEN t.amount_idr ELSE 0 END), 0) AS expense_amount
      FROM organization_transactions t
      WHERE " . implode(' AND ', $clauses) . "
      GROUP BY month_key
    ";

    $byMonth = [];

    foreach ($this->fetchAllRows($sql, $params) as $row) {
      $byMonth[(string) $row['month_key']] = $row;
    }

    // 3. zero-fill the six buckets so the chart always has six points
    $activity = [];

    for ($offset = 5; $offset >= 0; $offset--) {
      $month = $currentMonth->modify('-' . $offset . ' months')->format('Y-m');
      $row = $byMonth[$month] ?? null;

      $activity[] = [
        'month' => $month,
        'income' => $this->toIdrInt($row['income_amount'] ?? 0, 'monthly income'),
        'expense' => $this->toIdrInt($row['expense_amount'] ?? 0, 'monthly expense'),
      ];
    }

    return $activity;
  }

  // =========================================================================
  // LEDGER ROW MERGE (tasks.md §3.4)
  // =========================================================================

  /**
   * The ledger filter set an action uses when it wants no filter at all.
   *
   * @return array<string,string>
   */
  private function emptyLedgerFilters()
  {
    return [
      'search' => '',
      'type' => self::FILTER_ALL,
      'status' => self::FILTER_ALL,
      'startDate' => self::FILTER_ALL,
      'endDate' => self::FILTER_ALL,
    ];
  }

  /**
   * Selectable values for a history filter: the enum without the `all` sentinel,
   * so the list mirrors `filterOptions.zones` (concrete values only).
   *
   * @param array<int,string> $values validated enum
   * @return array<int,string>
   */
  private function buildLedgerEnumOptions(array $values)
  {
    $options = [];

    foreach ($values as $value) {
      if ($value !== self::FILTER_ALL) {
        $options[] = $value;
      }
    }

    return $options;
  }

  /**
   * Whether the `type` filter includes pilgrim payment rows.
   */
  private function ledgerIncludesJamaahPayments($type)
  {
    return $type === self::FILTER_ALL || $type === 'jamaah_payment';
  }

  /**
   * Whether the `type` filter includes organization rows.
   */
  private function ledgerIncludesOrganizationPayments($type)
  {
    return $type === self::FILTER_ALL
      || $type === 'organization_income'
      || $type === 'organization_expense';
  }

  /**
   * Translate one display status into the raw `payment_transactions.status` that
   * produces it. Returns `null` for `corrected`, which is derived and never
   * stored, so that filter matches no row in Phase 1.
   */
  private function resolveJamaahLedgerStatus($displayStatus)
  {
    if ($displayStatus === self::FILTER_ALL) {
      return self::FILTER_ALL;
    }

    $map = self::JAMAAH_RAW_STATUS_BY_DISPLAY;

    return $map[$displayStatus] ?? null;
  }

  /**
   * Translate one display status into the raw `organization_transactions.status`.
   * Returns `null` for `corrected` for the same reason as the jamaah map.
   */
  private function resolveOrganizationLedgerStatus($displayStatus)
  {
    if ($displayStatus === self::FILTER_ALL) {
      return self::FILTER_ALL;
    }

    $map = self::ORGANIZATION_RAW_STATUS_BY_DISPLAY;

    return $map[$displayStatus] ?? null;
  }

  /**
   * Ledger predicate for the pilgrim source: zone scope, inclusive WIB date
   * range, literal search over the ledger-visible columns, and the display
   * status translated back to the raw enum.
   *
   * @param array<string,mixed> $scope   resolved scope
   * @param array<string,mixed> $filters ledger filters
   * @param array<string,mixed> $params  collected bindings
   */
  private function buildJamaahLedgerWhere(array $scope, array $filters, array &$params)
  {
    $clauses = [];

    // 1. the pilgrim ledger row carries the current jamaah zone, never a body value
    $zone = $this->trimOrNull($scope['zone'] ?? null);

    if ($zone !== null && $zone !== self::FILTER_ALL) {
      $clauses[] = 'u.zona = :ledgerJamaahZone';
      $params['ledgerJamaahZone'] = $zone;
    }

    // 2. inclusive WIB date range on `paid_at`
    $bounds = $this->resolveDateRangeBounds(
      $filters['startDate'] ?? self::FILTER_ALL,
      $filters['endDate'] ?? self::FILTER_ALL
    );

    if ($bounds['start'] !== null) {
      $clauses[] = 't.paid_at >= :ledgerJamaahStart';
      $params['ledgerJamaahStart'] = $bounds['start'];
    }

    if ($bounds['end'] !== null) {
      $clauses[] = 't.paid_at < :ledgerJamaahEnd';
      $params['ledgerJamaahEnd'] = $bounds['end'];
    }

    // 3. literal search over reference, description (item name), and party (name)
    $search = (string) ($filters['search'] ?? '');

    if ($search !== '') {
      $pattern = $this->buildLikePattern($search);
      $clauses[] = "(
        t.reference_no LIKE :ledgerJamaahReference ESCAPE '\\\\'
        OR pi.name LIKE :ledgerJamaahItem ESCAPE '\\\\'
        OR u.nama_lengkap LIKE :ledgerJamaahName ESCAPE '\\\\'
      )";
      $params['ledgerJamaahReference'] = $pattern;
      $params['ledgerJamaahItem'] = $pattern;
      $params['ledgerJamaahName'] = $pattern;
    }

    // 4. the display status maps back to the raw enum; `corrected` matches nothing
    $rawStatus = $this->resolveJamaahLedgerStatus($filters['status'] ?? self::FILTER_ALL);

    if ($rawStatus === null) {
      $clauses[] = '1 = 0';
    } elseif ($rawStatus !== self::FILTER_ALL) {
      $clauses[] = 't.status = :ledgerJamaahStatus';
      $params['ledgerJamaahStatus'] = $rawStatus;
    }

    return $clauses === [] ? '1 = 1' : implode(' AND ', $clauses);
  }

  /**
   * Ledger predicate for the organization source: zone scope, organization
   * `type`, inclusive WIB date range, literal search, and the display status
   * translated back to the raw enum.
   *
   * @param array<string,mixed> $scope   resolved scope
   * @param array<string,mixed> $filters ledger filters
   * @param array<string,mixed> $params  collected bindings
   */
  private function buildOrganizationLedgerWhere(array $scope, array $filters, array &$params)
  {
    $clauses = [];

    // 1. the same zone scope as every other organization read
    $zone = $this->trimOrNull($scope['zone'] ?? null);

    if ($zone !== null && $zone !== self::FILTER_ALL) {
      $clauses[] = 't.zone = :ledgerOrganizationZone';
      $params['ledgerOrganizationZone'] = $zone;
    }

    // 2. the history type narrows the organization type
    $type = $filters['type'] ?? self::FILTER_ALL;

    if ($type === 'organization_income') {
      $clauses[] = "t.type = 'income'";
    } elseif ($type === 'organization_expense') {
      $clauses[] = "t.type = 'expense'";
    }

    // 3. inclusive WIB date range on `occurred_at`
    $bounds = $this->resolveDateRangeBounds(
      $filters['startDate'] ?? self::FILTER_ALL,
      $filters['endDate'] ?? self::FILTER_ALL
    );

    if ($bounds['start'] !== null) {
      $clauses[] = 't.occurred_at >= :ledgerOrganizationStart';
      $params['ledgerOrganizationStart'] = $bounds['start'];
    }

    if ($bounds['end'] !== null) {
      $clauses[] = 't.occurred_at < :ledgerOrganizationEnd';
      $params['ledgerOrganizationEnd'] = $bounds['end'];
    }

    // 4. literal search over reference, description, and party
    $search = (string) ($filters['search'] ?? '');

    if ($search !== '') {
      $pattern = $this->buildLikePattern($search);
      $clauses[] = "(
        t.reference_no LIKE :ledgerOrganizationReference ESCAPE '\\\\'
        OR t.description LIKE :ledgerOrganizationDescription ESCAPE '\\\\'
        OR t.party_name LIKE :ledgerOrganizationParty ESCAPE '\\\\'
      )";
      $params['ledgerOrganizationReference'] = $pattern;
      $params['ledgerOrganizationDescription'] = $pattern;
      $params['ledgerOrganizationParty'] = $pattern;
    }

    // 5. the display status maps back to the raw enum; `corrected` matches nothing
    $rawStatus = $this->resolveOrganizationLedgerStatus($filters['status'] ?? self::FILTER_ALL);

    if ($rawStatus === null) {
      $clauses[] = '1 = 0';
    } elseif ($rawStatus !== self::FILTER_ALL) {
      $clauses[] = 't.status = :ledgerOrganizationStatus';
      $params['ledgerOrganizationStatus'] = $rawStatus;
    }

    return $clauses === [] ? '1 = 1' : implode(' AND ', $clauses);
  }

  /**
   * Count and money totals for the pilgrim half of the ledger.
   *
   * `total_rows` counts any status; `effective_amount` sums `verified` rows only
   * (contract §7.6, decision D5).
   *
   * @param array<string,mixed> $scope   resolved scope
   * @param array<string,mixed> $filters ledger filters
   * @return array{totalRows:int,effectiveAmount:int}
   */
  private function fetchJamaahLedgerTotals(array $scope, array $filters)
  {
    $params = [];
    $where = $this->buildJamaahLedgerWhere($scope, $filters, $params);

    $sql = "
      SELECT
        COUNT(*) AS total_rows,
        COALESCE(SUM(CASE WHEN t.status = 'verified' THEN t.amount_idr ELSE 0 END), 0) AS effective_amount
      FROM payment_transactions t
      JOIN users u ON u.id = t.user_id
      JOIN user_payment_obligations o ON o.id = t.obligation_id
      JOIN payment_items pi ON pi.id = o.payment_item_id
      WHERE {$where}
    ";

    $row = $this->fetchAllRows($sql, $params)[0] ?? [];

    return [
      'totalRows' => (int) ($row['total_rows'] ?? 0),
      'effectiveAmount' => $this->toIdrInt($row['effective_amount'] ?? 0, 'ledger jamaah payment total'),
    ];
  }

  /**
   * Count and money totals for the organization half of the ledger.
   *
   * `total_rows` counts any status; income and expense sum `posted` rows only
   * (contract §7.6, decision D5).
   *
   * @param array<string,mixed> $scope   resolved scope
   * @param array<string,mixed> $filters ledger filters
   * @return array{totalRows:int,incomeAmount:int,expenseAmount:int}
   */
  private function fetchOrganizationLedgerTotals(array $scope, array $filters)
  {
    $params = [];
    $where = $this->buildOrganizationLedgerWhere($scope, $filters, $params);

    $sql = "
      SELECT
        COUNT(*) AS total_rows,
        COALESCE(SUM(CASE WHEN t.type = 'income' AND t.status = 'posted' THEN t.amount_idr ELSE 0 END), 0) AS income_amount,
        COALESCE(SUM(CASE WHEN t.type = 'expense' AND t.status = 'posted' THEN t.amount_idr ELSE 0 END), 0) AS expense_amount
      FROM organization_transactions t
      WHERE {$where}
    ";

    $row = $this->fetchAllRows($sql, $params)[0] ?? [];

    return [
      'totalRows' => (int) ($row['total_rows'] ?? 0),
      'incomeAmount' => $this->toIdrInt($row['income_amount'] ?? 0, 'ledger organization income'),
      'expenseAmount' => $this->toIdrInt($row['expense_amount'] ?? 0, 'ledger organization expense'),
    ];
  }

  /**
   * Build the contract §7.6 summary block over the merged ledger.
   *
   * `totalTransactions` counts rows of any status. The three money fields count
   * effective rows only and never mix domains: organization income/expense come
   * from `organization_transactions`, `totalJamaahPayment` from `verified`
   * pilgrim rows (BR-01/BR-13/BR-14).
   *
   * @param array<string,mixed> $scope   resolved scope
   * @param array<string,mixed> $filters ledger filters
   * @return array{totalTransactions:int,totalIncome:int,totalExpense:int,totalJamaahPayment:int}
   */
  private function buildLedgerSummaryBlock(array $scope, array $filters)
  {
    $type = $filters['type'] ?? self::FILTER_ALL;

    // 1. a type filter that excludes a source contributes nothing from it
    $jamaahTotals = $this->ledgerIncludesJamaahPayments($type)
      ? $this->fetchJamaahLedgerTotals($scope, $filters)
      : ['totalRows' => 0, 'effectiveAmount' => 0];

    $organizationTotals = $this->ledgerIncludesOrganizationPayments($type)
      ? $this->fetchOrganizationLedgerTotals($scope, $filters)
      : ['totalRows' => 0, 'incomeAmount' => 0, 'expenseAmount' => 0];

    return [
      'totalTransactions' => $jamaahTotals['totalRows'] + $organizationTotals['totalRows'],
      'totalIncome' => $organizationTotals['incomeAmount'],
      'totalExpense' => $organizationTotals['expenseAmount'],
      'totalJamaahPayment' => $jamaahTotals['effectiveAmount'],
    ];
  }

  /**
   * Fetch one merged ledger page.
   *
   * The global page can only be composed from the top `offset + limit` rows of
   * each source, so both queries are capped there instead of loading the whole
   * history. The merged rows are sorted `occurredAt DESC, id DESC` and sliced in
   * PHP, matching the contract tie-break exactly.
   *
   * @param array<string,mixed> $scope   resolved scope
   * @param array<string,mixed> $filters ledger filters
   * @param int                 $limit   page size
   * @param int                 $offset  zero-based row offset
   * @return array<int,array<string,mixed>>
   */
  private function fetchLedgerSlice(array $scope, array $filters, $limit, $offset)
  {
    $cap = (int) $offset + (int) $limit;
    $ledger = [];
    $type = $filters['type'] ?? self::FILTER_ALL;

    // 1. each source is filtered in SQL and capped at the deepest needed row
    if ($this->ledgerIncludesJamaahPayments($type)) {
      foreach ($this->fetchJamaahLedgerRows($scope, $filters, $cap) as $row) {
        $ledger[] = $row;
      }
    }

    if ($this->ledgerIncludesOrganizationPayments($type)) {
      foreach ($this->fetchOrganizationLedgerRows($scope, $filters, $cap) as $row) {
        $ledger[] = $row;
      }
    }

    // 2. one stable merged order, then the requested window
    return array_slice($this->sortLedgerRows($ledger), (int) $offset, (int) $limit);
  }

  /**
   * Sort ledger rows `occurredAt DESC, id DESC`.
   *
   * `occurredAt` is always a `+07:00` ISO-8601 string, so a plain string compare
   * is chronological; the reference string breaks same-instant ties.
   *
   * @param array<int,array<string,mixed>> $ledger merged rows
   * @return array<int,array<string,mixed>>
   */
  private function sortLedgerRows(array $ledger)
  {
    usort($ledger, function ($left, $right) {
      $comparison = strcmp((string) $right['occurredAt'], (string) $left['occurredAt']);

      if ($comparison !== 0) {
        return $comparison;
      }

      return strcmp((string) $right['id'], (string) $left['id']);
    });

    return $ledger;
  }

  /**
   * Build `recentTransactions`: both sources mapped to the contract §6.6
   * `LedgerRow`, merged, sorted `occurredAt DESC, id DESC`, and sliced.
   *
   * @param array<string,mixed> $scope resolved scope
   * @param int                 $limit validated `recentLimit`
   * @return array<int,array<string,mixed>>
   */
  private function buildRecentTransactions(array $scope, $limit)
  {
    // 1. the global top N can only come from the top N of each source
    $ledger = [];

    foreach ($this->fetchOrganizationPage($scope, [], $limit, 0) as $row) {
      $ledger[] = $this->mapOrganizationRowToLedgerRow($row);
    }

    foreach ($this->fetchRecentJamaahPayments($scope, $limit) as $row) {
      $ledger[] = $row;
    }

    // 2. newest first; the ledger reference breaks ties so the slice is stable
    return array_slice($this->sortLedgerRows($ledger), 0, $limit);
  }

  /**
   * Map a normalized organization row to the contract §6.6 `LedgerRow`.
   *
   * @param array<string,mixed> $row contract §6.5 row
   * @return array<string,mixed>
   */
  private function mapOrganizationRowToLedgerRow(array $row)
  {
    $description = (string) $row['description'];

    return [
      'id' => (string) $row['referenceNo'],
      'sourceId' => (int) $row['id'],
      'type' => $row['type'] === 'expense' ? 'organization_expense' : 'organization_income',
      'occurredAt' => $row['occurredAt'],
      'date' => $row['date'],
      'party' => $row['party'] === null ? $description : (string) $row['party'],
      'zone' => (string) $row['zone'],
      'description' => $description,
      'direction' => (string) $row['direction'],
      'amount' => (int) $row['amount'],
      'status' => (string) $row['status'],
      'jamaah' => $row['relatedJamaah'],
      'paymentItemName' => null,
      'notes' => $row['notes'],
      'recordedBy' => $row['recordedBy'],
    ];
  }

  /**
   * Fetch organization ledger rows for one filter set, newest first.
   *
   * The row is normalized with `normalizeOrganizationRow()` and then mapped with
   * `mapOrganizationRowToLedgerRow()`, so both list surfaces share one shape.
   *
   * @param array<string,mixed> $scope   resolved scope
   * @param array<string,mixed> $filters ledger filters
   * @param int                 $limit   row cap
   * @return array<int,array<string,mixed>>
   */
  private function fetchOrganizationLedgerRows(array $scope, array $filters, $limit)
  {
    $params = ['ledgerOrganizationLimit' => (int) $limit];
    $where = $this->buildOrganizationLedgerWhere($scope, $filters, $params);

    $sql = "
      SELECT
        t.id,
        t.reference_no,
        t.zone,
        t.type,
        t.amount_idr,
        t.description,
        t.party_name,
        t.related_user_id,
        t.occurred_at,
        t.status,
        t.notes,
        actor.nama_lengkap AS recorded_by_name,
        related.nama_lengkap AS related_full_name
      FROM organization_transactions t
      LEFT JOIN users actor ON actor.id = t.recorded_by
      LEFT JOIN users related ON related.id = t.related_user_id
      WHERE {$where}
      ORDER BY t.occurred_at DESC, t.id DESC
      LIMIT :ledgerOrganizationLimit
    ";

    $ledger = [];

    foreach ($this->fetchAllRows($sql, $params) as $row) {
      $ledger[] = $this->mapOrganizationRowToLedgerRow($this->normalizeOrganizationRow($row));
    }

    return $ledger;
  }

  /**
   * Fetch the newest pilgrim payments in scope as `LedgerRow` rows. Any status is
   * included; only the money totals exclude non-verified rows.
   *
   * @param array<string,mixed> $scope resolved scope
   * @param int                 $limit row cap
   * @return array<int,array<string,mixed>>
   */
  private function fetchRecentJamaahPayments(array $scope, $limit)
  {
    return $this->fetchJamaahLedgerRows($scope, $this->emptyLedgerFilters(), $limit);
  }

  /**
   * Fetch pilgrim ledger rows for one filter set, newest first.
   *
   * @param array<string,mixed> $scope   resolved scope
   * @param array<string,mixed> $filters ledger filters
   * @param int                 $limit   row cap
   * @return array<int,array<string,mixed>>
   */
  private function fetchJamaahLedgerRows(array $scope, array $filters, $limit)
  {
    $params = ['ledgerJamaahLimit' => (int) $limit];
    $where = $this->buildJamaahLedgerWhere($scope, $filters, $params);

    $sql = "
      SELECT
        t.id,
        t.reference_no,
        t.amount_idr,
        t.paid_at,
        t.status,
        t.notes,
        u.id AS user_id,
        u.nama_lengkap AS user_full_name,
        u.zona,
        pi.name AS payment_item_name,
        recorder.nama_lengkap AS recorded_by_name
      FROM payment_transactions t
      JOIN users u ON u.id = t.user_id
      JOIN user_payment_obligations o ON o.id = t.obligation_id
      JOIN payment_items pi ON pi.id = o.payment_item_id
      LEFT JOIN users recorder ON recorder.id = t.recorded_by
      WHERE {$where}
      ORDER BY t.paid_at DESC, t.id DESC
      LIMIT :ledgerJamaahLimit
    ";

    $ledger = [];

    foreach ($this->fetchAllRows($sql, $params) as $row) {
      $occurredAt = $this->formatWibTimestamp($row['paid_at']);

      $ledger[] = [
        'id' => (string) $row['reference_no'],
        'sourceId' => (int) $row['id'],
        'type' => 'jamaah_payment',
        'occurredAt' => $occurredAt,
        'date' => $occurredAt === null ? null : substr($occurredAt, 0, 10),
        'party' => (string) $row['user_full_name'],
        'zone' => $this->nullIfBlank($row['zona']),
        'description' => (string) $row['payment_item_name'],
        'direction' => 'in',
        'amount' => $this->toIdrInt($row['amount_idr'], 'jamaah ledger amount'),
        'status' => $this->normalizeTransactionStatus(self::STATUS_SOURCE_JAMAAH, $row['status']),
        'jamaah' => [
          'userId' => (int) $row['user_id'],
          'fullName' => (string) $row['user_full_name'],
        ],
        'paymentItemName' => $this->nullIfBlank($row['payment_item_name']),
        'notes' => $this->nullIfBlank($row['notes']),
        'recordedBy' => $this->nullIfBlank($row['recorded_by_name']),
      ];
    }

    return $ledger;
  }

  /**
   * Zone options for the shared filter select: the fixed A–F alphabet for an
   * admin, the locked session zone for a leader (contract §7.4).
   *
   * @param array<string,mixed> $scope resolved scope
   * @return array<int,string>
   */
  private function buildZoneFilterOptions(array $scope)
  {
    $zone = $this->trimOrNull($scope['zone'] ?? null);

    // 1. a locked scope can only offer its own zone
    if (($scope['zoneLocked'] ?? false) === true && $zone !== null) {
      return [$zone];
    }

    return self::ZONES;
  }

  // =========================================================================
  // PAYMENT ITEM READ MODEL (tasks.md §3.1, contract §8.1)
  // =========================================================================

  /**
   * Count every payment item for the design 01 summary cards (contract §8.1).
   *
   * The summary is unfiltered by design, so no `WHERE` clause is applied and
   * inactive items are counted too.
   *
   * @return array{totalItems:int,activeItems:int,inactiveItems:int,categoryCounts:array{pilgrimPayment:int,holyLandPayment:int}}
   */
  private function fetchPaymentItemSummary()
  {
    $row = $this->fetchOneRow(
      "SELECT
          COUNT(*) AS total_items,
          COALESCE(SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END), 0) AS active_items,
          COALESCE(SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END), 0) AS inactive_items,
          COALESCE(SUM(CASE WHEN category = 'pilgrim_payment' THEN 1 ELSE 0 END), 0) AS pilgrim_items,
          COALESCE(SUM(CASE WHEN category = 'holy_land_payment' THEN 1 ELSE 0 END), 0) AS holy_land_items
        FROM payment_items",
      []
    );

    $row = $row === null ? [] : $row;

    return [
      'totalItems' => (int) ($row['total_items'] ?? 0),
      'activeItems' => (int) ($row['active_items'] ?? 0),
      'inactiveItems' => (int) ($row['inactive_items'] ?? 0),
      'categoryCounts' => [
        'pilgrimPayment' => (int) ($row['pilgrim_items'] ?? 0),
        'holyLandPayment' => (int) ($row['holy_land_items'] ?? 0),
      ],
    ];
  }

  /**
   * Build the SQL predicate shared by the item list and its counter.
   *
   * Filters are appended in a fixed order and bound by name, never
   * interpolated. `search` stays a literal substring because `%`, `_`, and `\`
   * are escaped by `buildLikePattern()` and the pattern names an explicit
   * escape character (contract §8.1).
   *
   * @param array<string,mixed> $filters `search`, `category`, `status`
   * @param array<string,mixed> $params  collected bindings
   */
  private function buildPaymentItemWhere(array $filters, array &$params)
  {
    $clauses = [];

    // 1. `category` is an exact enum comparison
    $category = $filters['category'] ?? self::FILTER_ALL;

    if ($category !== self::FILTER_ALL) {
      $clauses[] = 'category = :categoryFilter';
      $params['categoryFilter'] = $category;
    }

    // 2. `status` maps onto the `is_active` flag; `all` keeps both states
    $status = $filters['status'] ?? self::FILTER_ALL;

    if ($status === 'active') {
      $clauses[] = 'is_active = 1';
    } elseif ($status === 'inactive') {
      $clauses[] = 'is_active = 0';
    }

    // 3. `search` matches name or description as a literal substring
    $search = (string) ($filters['search'] ?? '');

    if ($search !== '') {
      $pattern = $this->buildLikePattern($search);
      $clauses[] = "(
        name LIKE :searchName ESCAPE '\\\\'
        OR description LIKE :searchDescription ESCAPE '\\\\'
      )";
      $params['searchName'] = $pattern;
      $params['searchDescription'] = $pattern;
    }

    return $clauses === [] ? '1 = 1' : implode(' AND ', $clauses);
  }

  /**
   * Count the items that match the current filters (contract §8.1).
   *
   * @param array<string,mixed> $filters `search`, `category`, `status`
   */
  private function countPaymentItems(array $filters)
  {
    $params = [];
    $where = $this->buildPaymentItemWhere($filters, $params);

    $row = $this->fetchOneRow(
      "SELECT COUNT(*) AS total_items FROM payment_items WHERE {$where}",
      $params
    );

    return (int) ($row['total_items'] ?? 0);
  }

  /**
   * Fetch one page of payment items, active first (contract §8.1).
   *
   * Order is `is_active DESC, created_at DESC, id DESC`, so the list is stable
   * even when several items share a creation second.
   *
   * @param array<string,mixed> $filters `search`, `category`, `status`
   * @return array<int,array<string,mixed>>
   */
  private function fetchPaymentItemPage(array $filters, $limit, $offset)
  {
    $params = [];
    $where = $this->buildPaymentItemWhere($filters, $params);
    $params['itemLimit'] = (int) $limit;
    $params['itemOffset'] = (int) $offset;

    $rows = $this->fetchAllRows(
      "SELECT id, name, description, category, amount_idr, is_active, created_at, updated_at
        FROM payment_items
        WHERE {$where}
        ORDER BY is_active DESC, created_at DESC, id DESC
        LIMIT :itemLimit OFFSET :itemOffset",
      $params
    );

    $items = [];

    foreach ($rows as $row) {
      $items[] = $this->normalizePaymentItemRow($row);
    }

    return $items;
  }

  /**
   * Map a `payment_items` row to the contract §7.1 `PaymentItem` shape.
   *
   * `amount` is an IDR integer and `isActive` a JSON boolean, never `0` / `1`;
   * `description` collapses to `null` when blank (contract §5).
   *
   * @param array<string,mixed> $row `payment_items` row
   * @return array<string,mixed>
   */
  private function normalizePaymentItemRow(array $row)
  {
    return [
      'id' => (int) ($row['id'] ?? 0),
      'name' => (string) ($row['name'] ?? ''),
      'description' => $this->nullIfBlank($row['description'] ?? null),
      'category' => (string) ($row['category'] ?? ''),
      'amount' => $this->toIdrInt($row['amount_idr'] ?? 0, 'Payment item amount'),
      'isActive' => (int) ($row['is_active'] ?? 0) === 1,
      'createdAt' => $this->formatWibTimestamp($row['created_at'] ?? null),
      'updatedAt' => $this->formatWibTimestamp($row['updated_at'] ?? null),
    ];
  }

  // =========================================================================
  // PAYMENT ITEM BULK ASSIGNMENT (tasks.md §3.2, contract §8.2)
  // =========================================================================

  /**
   * Assign one item to every `role = 'user'` account (decision D10).
   *
   * A single bulk `INSERT ... SELECT` keeps the assignment atomic with the item
   * insert. `amount_idr` snapshots the item amount, `status` starts `unpaid`,
   * and `due_date` stays `NULL` because the create form has no due-date field.
   * `uq_user_item` plus `ON DUPLICATE KEY UPDATE id = id` turns a repeated
   * assignment into a no-op, and the cohort count separates inserted rows from
   * skipped ones (contract §8.2).
   *
   * @param int $itemId payment item just inserted
   * @param int $amount IDR amount snapshot
   * @return array{assignedCount:int,skippedCount:int}
   */
  private function assignPaymentItemToJamaah($itemId, $amount)
  {
    // 1. the target set is every legacy jamaah account; there is no active flag
    $cohortRow = $this->fetchOneRow(
      "SELECT COUNT(*) AS jamaah_count FROM users WHERE role = 'user'",
      []
    );
    $cohortCount = (int) ($cohortRow['jamaah_count'] ?? 0);

    // 2. one bulk insert; a duplicate key leaves the existing obligation untouched
    $statement = $this->conn->prepare(
      "INSERT INTO user_payment_obligations (user_id, payment_item_id, amount_idr, status, due_date)
        SELECT u.id, :payment_item_id, :amount_idr, 'unpaid', NULL
        FROM users u
        WHERE u.role = 'user'
        ON DUPLICATE KEY UPDATE user_payment_obligations.id = user_payment_obligations.id"
    );
    $statement->bindValue(':payment_item_id', (int) $itemId, PDO::PARAM_INT);
    $statement->bindValue(':amount_idr', (int) $amount, PDO::PARAM_INT);
    $statement->execute();

    // 3. affected rows counts inserted rows; a duplicate no-op contributes zero
    $assignedCount = (int) $statement->rowCount();

    return [
      'assignedCount' => $assignedCount,
      'skippedCount' => max($cohortCount - $assignedCount, 0),
    ];
  }

  /**
   * Collapse `null` and whitespace-only text to `null`, keep other scalars as
   * trimmed strings. Keeps `scope` free of `""` values (contract §4.4).
   */
  private function trimOrNull($value)
  {
    if ($value === null) {
      return null;
    }

    $text = trim((string) $value);

    return $text === '' ? null : $text;
  }

  // =========================================================================
  // HOLY LAND PAYMENT REPORT READ MODEL (tasks.md §4.1–§4.2, contract §9.1)
  // =========================================================================

  /**
   * Build the unfiltered summary cards and the obligation status breakdown.
   *
   * Both blocks ignore every request filter (D12 / tasks §0.E rule 10); the
   * report is admin-only and Global, so the caller scope adds no `WHERE`. Money
   * comes from a per-obligation pre-aggregate of `verified` transactions, so a
   * join can never multiply a transaction per obligation. `transactionCount`
   * counts rows of any status, hence its own count.
   *
   * @return array{summary:array<string,mixed>,statusBreakdown:array<string,mixed>}
   */
  private function fetchHolyLandAggregates()
  {
    $statusExpr = $this->jamaahObligationStatusSql();

    // 1. obligations are the base: totals, status counts, distinct jamaah
    $row = $this->fetchOneRow(
      "SELECT
          COUNT(*) AS total_obligations,
          COALESCE(SUM(o.amount_idr), 0) AS total_obligation,
          COALESCE(SUM(COALESCE(tx.paid_amount, 0)), 0) AS total_paid,
          COUNT(DISTINCT o.user_id) AS jamaah_count,
          COALESCE(SUM(CASE WHEN {$statusExpr} = 'paid' THEN 1 ELSE 0 END), 0) AS paid_count,
          COALESCE(SUM(CASE WHEN {$statusExpr} = 'partial' THEN 1 ELSE 0 END), 0) AS partial_count
        FROM user_payment_obligations o
        JOIN payment_items pi ON pi.id = o.payment_item_id
        LEFT JOIN (
          SELECT obligation_id, SUM(amount_idr) AS paid_amount
          FROM payment_transactions
          WHERE status = 'verified'
          GROUP BY obligation_id
        ) tx ON tx.obligation_id = o.id
        WHERE pi.category = 'holy_land_payment'",
      []
    );

    $row = $row === null ? [] : $row;

    // 2. transactionCount is independent of the obligation status counts
    $transactionRow = $this->fetchOneRow(
      "SELECT COUNT(*) AS transaction_count
        FROM payment_transactions pt
        JOIN user_payment_obligations o ON o.id = pt.obligation_id
        JOIN payment_items pi ON pi.id = o.payment_item_id
        WHERE pi.category = 'holy_land_payment'",
      []
    );

    $totalObligations = (int) ($row['total_obligations'] ?? 0);
    $totalObligation = $this->toIdrInt($row['total_obligation'] ?? 0, 'holy land total obligation');
    $totalPaid = $this->toIdrInt($row['total_paid'] ?? 0, 'holy land total paid');
    $paidCount = (int) ($row['paid_count'] ?? 0);
    $partialCount = (int) ($row['partial_count'] ?? 0);

    // 3. unpaid is the remainder, so the three statuses always sum to the total
    $unpaidCount = max($totalObligations - $paidCount - $partialCount, 0);

    return [
      'summary' => [
        'totalObligation' => $totalObligation,
        'totalPaid' => $totalPaid,
        'totalOutstanding' => max($totalObligation - $totalPaid, 0),
        'paidPercentage' => $this->toPercentage($totalPaid, $totalObligation),
        'jamaahCount' => (int) ($row['jamaah_count'] ?? 0),
        'transactionCount' => (int) ($transactionRow['transaction_count'] ?? 0),
      ],
      'statusBreakdown' => [
        'totalObligations' => $totalObligations,
        'paid' => [
          'count' => $paidCount,
          'percentage' => $this->toPercentage($paidCount, $totalObligations),
        ],
        'partial' => [
          'count' => $partialCount,
          'percentage' => $this->toPercentage($partialCount, $totalObligations),
        ],
        'unpaid' => [
          'count' => $unpaidCount,
          'percentage' => $this->toPercentage($unpaidCount, $totalObligations),
        ],
      ],
    ];
  }

  /**
   * Build the SQL predicate shared by both Holy Land tables.
   *
   * Every query joins `user_payment_obligations o` → `payment_items pi` →
   * `users u` plus the verified pre-aggregate `tx`, so one predicate serves the
   * transaction list and the obligation list. `status` compares the derived
   * owning-obligation status, never the raw transaction enum. The date range is
   * passed only by the transaction query (D12) and stays half-open on the WIB
   * date of `paid_at`.
   *
   * @param array<string,mixed> $filters `searchJamaah`, `searchItem`, `zone`, `status`
   * @param array{start:string|null,end:string|null}|null $dateBounds
   * @param array<string,mixed> $params collected bindings
   */
  private function buildHolyLandWhere(array $filters, $dateBounds, array &$params)
  {
    $clauses = ["pi.category = 'holy_land_payment'"];

    // 1. searchJamaah is a literal substring of the jamaah full name
    $searchJamaah = (string) ($filters['searchJamaah'] ?? '');

    if ($searchJamaah !== '') {
      $clauses[] = "u.nama_lengkap LIKE :searchJamaah ESCAPE '\\\\'";
      $params['searchJamaah'] = $this->buildLikePattern($searchJamaah);
    }

    // 2. searchItem is a literal substring of the current item name
    $searchItem = (string) ($filters['searchItem'] ?? '');

    if ($searchItem !== '') {
      $clauses[] = "pi.name LIKE :searchItem ESCAPE '\\\\'";
      $params['searchItem'] = $this->buildLikePattern($searchItem);
    }

    // 3. zone narrows on the jamaah current zone; `all` adds no clause
    $zone = $this->trimOrNull($filters['zone'] ?? null);

    if ($zone !== null && $zone !== self::FILTER_ALL) {
      $clauses[] = 'u.zona = :zoneFilter';
      $params['zoneFilter'] = $zone;
    }

    // 4. status is the owning obligation status, override and verified sum included
    $status = $filters['status'] ?? self::FILTER_ALL;

    if ($status !== self::FILTER_ALL) {
      $clauses[] = '(' . $this->jamaahObligationStatusSql() . ') = :statusFilter';
      $params['statusFilter'] = $status;
    }

    // 5. the date range applies to the transaction paid_at only
    if (is_array($dateBounds)) {
      if (($dateBounds['start'] ?? null) !== null) {
        $clauses[] = 'pt.paid_at >= :paidAtStart';
        $params['paidAtStart'] = $dateBounds['start'];
      }

      if (($dateBounds['end'] ?? null) !== null) {
        $clauses[] = 'pt.paid_at < :paidAtEnd';
        $params['paidAtEnd'] = $dateBounds['end'];
      }
    }

    return implode(' AND ', $clauses);
  }

  /**
   * Count the transactions that match every filter, dates included.
   *
   * @param array<string,mixed> $filters `searchJamaah`, `searchItem`, `zone`, `status`
   * @param array{start:string|null,end:string|null} $dateBounds
   */
  private function countHolyLandTransactions(array $filters, array $dateBounds)
  {
    $params = [];
    $where = $this->buildHolyLandWhere($filters, $dateBounds, $params);

    $row = $this->fetchOneRow(
      "SELECT COUNT(*) AS total_rows
        FROM payment_transactions pt
        JOIN user_payment_obligations o ON o.id = pt.obligation_id
        JOIN payment_items pi ON pi.id = o.payment_item_id
        JOIN users u ON u.id = o.user_id
        LEFT JOIN (
          SELECT obligation_id, SUM(amount_idr) AS paid_amount
          FROM payment_transactions
          WHERE status = 'verified'
          GROUP BY obligation_id
        ) tx ON tx.obligation_id = o.id
        WHERE {$where}",
      $params
    );

    return (int) ($row['total_rows'] ?? 0);
  }

  /**
   * Fetch one page of the report transaction history (contract §9.1).
   *
   * One row per `payment_transactions.id`: the obligation and item joins are
   * one-to-one and the verified money is pre-aggregated per obligation, so no
   * transaction is duplicated. Ordering is `paid_at DESC, id DESC`.
   *
   * @param array<string,mixed> $filters `searchJamaah`, `searchItem`, `zone`, `status`
   * @param array{start:string|null,end:string|null} $dateBounds
   * @return array<int,array<string,mixed>>
   */
  private function fetchHolyLandTransactions(array $filters, array $dateBounds, $limit, $offset)
  {
    $params = [];
    $where = $this->buildHolyLandWhere($filters, $dateBounds, $params);
    $params['rowLimit'] = (int) $limit;
    $params['rowOffset'] = (int) $offset;

    $rows = $this->fetchAllRows(
      "SELECT
          pt.id,
          pt.reference_no,
          pt.obligation_id,
          pt.amount_idr,
          pt.original_currency,
          pt.original_amount,
          pt.exchange_rate,
          pt.exchange_rate_date,
          pt.method,
          pt.paid_at,
          pt.status,
          pt.notes,
          u.id AS user_id,
          u.nama_lengkap,
          u.zona,
          pi.id AS payment_item_id,
          pi.name AS payment_item_name,
          pi.category,
          o.amount_idr AS obligation_amount,
          o.status AS stored_status,
          o.status_note,
          COALESCE(tx.paid_amount, 0) AS obligation_paid_amount,
          recorder.nama_lengkap AS recorded_by_name,
          EXISTS (
            SELECT 1
            FROM finance_audit_logs al
            WHERE al.entity_type = 'jamaah_payment'
              AND al.entity_id = pt.id
              AND al.action_type = 'correct'
          ) AS has_correction
        FROM payment_transactions pt
        JOIN user_payment_obligations o ON o.id = pt.obligation_id
        JOIN payment_items pi ON pi.id = o.payment_item_id
        JOIN users u ON u.id = o.user_id
        LEFT JOIN (
          SELECT obligation_id, SUM(amount_idr) AS paid_amount
          FROM payment_transactions
          WHERE status = 'verified'
          GROUP BY obligation_id
        ) tx ON tx.obligation_id = o.id
        LEFT JOIN users recorder ON recorder.id = pt.recorded_by
        WHERE {$where}
        ORDER BY pt.paid_at DESC, pt.id DESC
        LIMIT :rowLimit OFFSET :rowOffset",
      $params
    );

    $transactions = [];

    foreach ($rows as $row) {
      $transactions[] = $this->normalizeHolyLandTransactionRow($row);
    }

    return $transactions;
  }

  /**
   * Map one joined row to the contract §7.3 `HolyLandTransaction` shape.
   *
   * `status` is the owning obligation status (design 02 badge/filter) while
   * `paymentStatus` is the D5 display status of the transaction itself. The
   * frozen FX snapshot is copied as stored; `exchange_rates` is never queried.
   *
   * @param array<string,mixed> $row joined row
   * @return array<string,mixed>
   */
  private function normalizeHolyLandTransactionRow(array $row)
  {
    $originalCurrency = $this->nullIfBlank($row['original_currency']);
    $originalCurrency = $originalCurrency === null ? null : strtoupper($originalCurrency);
    $hasForeignAmount = $originalCurrency !== null;

    return [
      'id' => (int) $row['id'],
      'referenceNo' => (string) $row['reference_no'],
      'obligationId' => (int) $row['obligation_id'],
      'paidAt' => $this->formatWibTimestamp($row['paid_at']),
      'date' => $this->formatDateOnly($row['paid_at']),
      'jamaah' => [
        'userId' => (int) $row['user_id'],
        'fullName' => (string) $row['nama_lengkap'],
      ],
      'zone' => $this->nullIfBlank($row['zona']),
      'paymentItemId' => (int) $row['payment_item_id'],
      'paymentItemName' => (string) $row['payment_item_name'],
      'category' => (string) $row['category'],
      'amount' => $this->toIdrInt($row['amount_idr'], 'holy land transaction amount'),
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
      'status' => $this->normalizeObligationStatus(
        $row['obligation_amount'],
        $row['obligation_paid_amount'],
        $row['stored_status'],
        $row['status_note']
      ),
      'paymentStatus' => $this->normalizeTransactionStatus(
        self::STATUS_SOURCE_JAMAAH,
        $row['status'],
        (int) ($row['has_correction'] ?? 0) === 1
      ),
      'notes' => $this->nullIfBlank($row['notes']),
      'recordedBy' => $this->nullIfBlank($row['recorded_by_name']),
    ];
  }

  /**
   * Count the obligations that match every filter except the date range.
   *
   * @param array<string,mixed> $filters `searchJamaah`, `searchItem`, `zone`, `status`
   */
  private function countHolyLandObligations(array $filters)
  {
    $params = [];
    $where = $this->buildHolyLandWhere($filters, null, $params);

    $row = $this->fetchOneRow(
      "SELECT COUNT(*) AS total_rows
        FROM user_payment_obligations o
        JOIN payment_items pi ON pi.id = o.payment_item_id
        JOIN users u ON u.id = o.user_id
        LEFT JOIN (
          SELECT obligation_id, SUM(amount_idr) AS paid_amount
          FROM payment_transactions
          WHERE status = 'verified'
          GROUP BY obligation_id
        ) tx ON tx.obligation_id = o.id
        WHERE {$where}",
      $params
    );

    return (int) ($row['total_rows'] ?? 0);
  }

  /**
   * Fetch one page of the report obligation detail (contract §9.1).
   *
   * Inactive payment items are included (BR-09). `batch` resolves through
   * `keberangkatan.kloter` with the D2 precedence (active departure first, then
   * the newest row). Ordering is `jamaah.fullName ASC, obligationId ASC`.
   *
   * @param array<string,mixed> $filters `searchJamaah`, `searchItem`, `zone`, `status`
   * @return array<int,array<string,mixed>>
   */
  private function fetchHolyLandObligations(array $filters, $limit, $offset)
  {
    $params = [];
    $where = $this->buildHolyLandWhere($filters, null, $params);
    $params['rowLimit'] = (int) $limit;
    $params['rowOffset'] = (int) $offset;

    $rows = $this->fetchAllRows(
      "SELECT
          o.id AS obligation_id,
          o.amount_idr,
          o.status AS stored_status,
          o.status_note,
          o.due_date,
          u.id AS user_id,
          u.nama_lengkap,
          u.zona,
          pi.id AS payment_item_id,
          pi.name AS payment_item_name,
          (
            SELECT k.kloter
            FROM keberangkatan k
            WHERE k.user_id = u.id
            ORDER BY (k.status_jamaah = 'aktif') DESC, k.id DESC
            LIMIT 1
          ) AS batch_key,
          COALESCE(tx.paid_amount, 0) AS paid_amount,
          tx.last_paid_at
        FROM user_payment_obligations o
        JOIN payment_items pi ON pi.id = o.payment_item_id
        JOIN users u ON u.id = o.user_id
        LEFT JOIN (
          SELECT
            obligation_id,
            SUM(amount_idr) AS paid_amount,
            MAX(paid_at) AS last_paid_at
          FROM payment_transactions
          WHERE status = 'verified'
          GROUP BY obligation_id
        ) tx ON tx.obligation_id = o.id
        WHERE {$where}
        ORDER BY u.nama_lengkap ASC, o.id ASC
        LIMIT :rowLimit OFFSET :rowOffset",
      $params
    );

    $obligations = [];

    foreach ($rows as $row) {
      $obligations[] = $this->normalizeHolyLandObligationRow($row);
    }

    return $obligations;
  }

  /**
   * Map one joined row to the contract §7.4 `HolyLandObligation` shape.
   *
   * `paidAmount` counts verified rows only and `remainingAmount` never goes
   * negative. `lastPaymentAt` stays `null` until a verified payment exists.
   *
   * @param array<string,mixed> $row joined row
   * @return array<string,mixed>
   */
  private function normalizeHolyLandObligationRow(array $row)
  {
    $amount = $this->toIdrInt($row['amount_idr'], 'holy land obligation amount');
    $paidAmount = $this->toIdrInt($row['paid_amount'], 'holy land obligation paid amount');

    return [
      'obligationId' => (int) $row['obligation_id'],
      'jamaah' => [
        'userId' => (int) $row['user_id'],
        'fullName' => (string) $row['nama_lengkap'],
      ],
      'zone' => $this->nullIfBlank($row['zona']),
      'batch' => $this->nullIfBlank($row['batch_key']),
      'paymentItemId' => (int) $row['payment_item_id'],
      'paymentItemName' => (string) $row['payment_item_name'],
      'amount' => $amount,
      'paidAmount' => $paidAmount,
      'remainingAmount' => max($amount - $paidAmount, 0),
      'status' => $this->normalizeObligationStatus(
        $amount,
        $paidAmount,
        $row['stored_status'],
        $row['status_note']
      ),
      'dueDate' => $this->formatDateOnly($row['due_date']),
      'lastPaymentAt' => $paidAmount > 0
        ? $this->formatWibTimestamp($row['last_paid_at'])
        : null,
    ];
  }

  // =========================================================================
  // MUTATION: PILGRIM PAYMENT (tasks.md §5.1, §5.2, contract §10.1)
  // =========================================================================

  /**
   * Record one pilgrim payment in IDR or SAR (contract §10.1, FR-10–FR-15, FR-19).
   *
   * Both roles own this action, so the caller is resolved through
   * `getFinanceContext()` and a leader stays inside the session zone: the
   * owning jamaah's `users.zona` is compared with `requireLeaderZoneMatch()`
   * before any write. The new row is always `pending`, so `paidAmount` keeps
   * counting `verified` rows only and the returned obligation may still show
   * the pre-payment amounts (the example in §10.1 does exactly that).
   *
   * Field order follows D15: target id + existence → currency → amount →
   * rate → text → date. The IDR credit comes from `amount`; a SAR credit comes
   * from `originalAmount`, is converted with the verified snapshot (D6), and
   * freezes `original_currency`, `original_amount`, `exchange_rate`, and
   * `exchange_rate_date` on the transaction. A missing snapshot answers `400`
   * `errors.exchangeRate` before any write (D7). The remaining-balance guard
   * needs the locked obligation, so the converted overpayment `400` is answered
   * after `lockObligation()` and an explicit rollback — nothing is written when
   * it fires.
   */
  public function recordJamaahPayment($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller from the session; the scope is server-built only
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $scope = $context['scope'];

    // 2. validate the target first, then the enums, amount, rate, text, and date
    $obligationId = $this->validateObligationId($data, $errors);
    $this->assertObligationExists($obligationId, $errors);
    $currency = $this->validatePaymentCurrency($data, $errors);
    $amount = null;
    $originalAmount = null;
    $sarSnapshot = null;

    if ($currency === self::CURRENCY_SAR) {
      // 2a. the IDR credit must be omitted on a SAR payment (contract §10.1)
      $this->assertAmountOmitted($data, 'amount', $errors);

      // 2b. the original SAR amount must be positive with at most two decimals
      $originalAmount = $this->assertSarAmount($data, 'originalAmount', true, $errors);
    } else {
      $amount = $this->assertIdrAmount($data, 'amount', true, $errors);
    }

    // 2c. resolve the verified snapshot before any write; a null one fails closed (D7)
    if ($currency === self::CURRENCY_SAR && $errors === []) {
      $sarSnapshot = $this->requireSarRate($errors);
    }

    $method = $this->validateMethod($data, $errors);
    $notes = $this->validateNotes($data, $errors);
    $note = $this->validateNote($data, false, $errors);
    $paidAt = $this->validatePaidAt($data, $errors, true);
    $this->assertValidInput($errors);

    try {
      // 3. one transaction owns the payment and its single audit row
      $this->beginMutation();

      // 4. lock the owning obligation before any balance calculation
      $lockedObligation = $this->lockObligation($obligationId);

      if ($lockedObligation === null) {
        // the row disappeared between the existence check and the lock
        $this->rollbackMutation();
        $this->collectError($errors, 'obligationId', self::MSG_OBLIGATION_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
        $this->assertValidInput($errors);
      }

      // 5. read the obligation context from the locked row
      $obligation = $this->fetchObligationContext($obligationId);

      if ($obligation === null) {
        throw new RuntimeException('recordJamaahPayment(): locked obligation could not be read back');
      }

      // 6. a leader may only pay for a jamaah inside the session zone
      if (
        ($scope['zoneLocked'] ?? false) === true
        && $this->trimOrNull($obligation['jamaahZone']) !== $this->trimOrNull($scope['zone'] ?? null)
      ) {
        // respond() refuses to emit with an open transaction, so close it first
        $this->rollbackMutation();
        $this->requireLeaderZoneMatch($scope, $obligation['jamaahZone']);
      }

      // 7. convert a SAR credit with the frozen snapshot (contract §10.1)
      if ($currency === self::CURRENCY_SAR) {
        $amount = $this->computeIdrFromSar($originalAmount, $sarSnapshot['rate']);
      }

      // 8. the locked remaining balance is the overpayment ceiling (§10.1)
      if ($amount > $obligation['remainingAmount']) {
        $this->rollbackMutation();
        $this->collectError($errors, 'amount', self::MSG_AMOUNT_OVERPAYMENT, self::VALIDATION_STAGE_AMOUNT);
        $this->assertValidInput($errors);
      }

      // 9. insert the pending credit with the frozen FX snapshot and a TRX reference
      $originalCurrency = $currency === self::CURRENCY_SAR ? self::CURRENCY_SAR : null;
      $exchangeRate = $originalCurrency === null ? null : $sarSnapshot['rate'];
      $exchangeRateDate = $originalCurrency === null ? null : $sarSnapshot['rateDate'];
      $transactionId = 0;

      $referenceNo = $this->withReferenceRetry(
        self::REFERENCE_TABLE_JAMAAH,
        self::REFERENCE_PREFIX_JAMAAH,
        $paidAt,
        function ($referenceNo) use ($obligationId, $obligation, $amount, $originalCurrency, $originalAmount, $exchangeRate, $exchangeRateDate, $method, $paidAt, $notes, $context, &$transactionId) {
          $insert = $this->conn->prepare(
            'INSERT INTO payment_transactions
              (obligation_id, user_id, reference_no, amount_idr, currency,
                original_currency, original_amount, exchange_rate, exchange_rate_date,
                method, paid_at, status, notes, recorded_by)
            VALUES
              (:obligation_id, :user_id, :reference_no, :amount_idr, :currency,
                :original_currency, :original_amount, :exchange_rate, :exchange_rate_date,
                :method, :paid_at, :status, :notes, :recorded_by)'
          );

          $insert->bindValue(':obligation_id', (int) $obligationId, PDO::PARAM_INT);
          $insert->bindValue(':user_id', (int) $obligation['userId'], PDO::PARAM_INT);
          $insert->bindValue(':reference_no', $referenceNo, PDO::PARAM_STR);
          $insert->bindValue(':amount_idr', (int) $amount, PDO::PARAM_INT);
          $insert->bindValue(':currency', self::CURRENCY_IDR, PDO::PARAM_STR);
          $insert->bindValue(':original_currency', $originalCurrency, $originalCurrency === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
          $insert->bindValue(':original_amount', $originalAmount, $originalAmount === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
          $insert->bindValue(':exchange_rate', $exchangeRate, $exchangeRate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
          $insert->bindValue(':exchange_rate_date', $exchangeRateDate, $exchangeRateDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
          $insert->bindValue(':method', $method, $method === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
          $insert->bindValue(':paid_at', $paidAt, PDO::PARAM_STR);
          $insert->bindValue(':status', self::PAYMENT_STATUS_PENDING, PDO::PARAM_STR);
          $insert->bindValue(':notes', $notes, $notes === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
          $insert->bindValue(':recorded_by', (int) ($context['user']['id'] ?? 0), PDO::PARAM_INT);
          $insert->execute();

          $transactionId = (int) $this->conn->lastInsertId();
        }
      );

      if ($transactionId <= 0) {
        throw new RuntimeException('recordJamaahPayment(): transaction insert returned no row id');
      }

      // 10. read the stored row back so the payload and the snapshot agree
      $transactionRow = $this->fetchJamaahPaymentRow($transactionId);

      if ($transactionRow === null) {
        throw new RuntimeException('recordJamaahPayment(): inserted payment could not be read back');
      }

      // 11. one create audit row: jamaah zone, TRX reference, no before snapshot
      $auditId = $this->insertFinanceAuditLog(
        $context,
        self::AUDIT_ACTION_CREATE,
        self::AUDIT_ENTITY_JAMAAH_PAYMENT,
        $transactionId,
        $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_JAMAAH_PAYMENT, $transactionRow),
        $obligation['jamaahZone'],
        null,
        $this->buildJamaahPaymentSnapshot($transactionRow, false),
        $note
      );

      // 12. the payment only exists once the audit row commits too
      $this->commitMutation();

      $this->respond(
        200,
        'success',
        'Pembayaran jamaah berhasil dicatat.',
        [
          'capabilities' => $context['capabilities'],
          'scope' => $scope,
          'transaction' => $this->buildRecordedJamaahPaymentPayload($transactionRow),
          'obligation' => $this->buildObligationSummaryPayload($obligation),
          'auditId' => $auditId,
        ]
      );
    } catch (Throwable $e) {
      $this->rollbackMutation();
      $this->respondServerError('Failed to record the jamaah payment', $e);
    }
  }

  // =========================================================================
  // MUTATION: PILGRIM PAYMENT CORRECTION (tasks.md §5.3, contract §10.2)
  // =========================================================================

  /**
   * Correct one existing pilgrim payment (contract §10.2, FR-57–FR-59, BR-16).
   *
   * Both roles own this action, so the caller is resolved through
   * `getFinanceContext()` and a leader may only correct a payment whose owning
   * jamaah sits in the session zone (`requireLeaderZoneMatch()`).
   *
   * A `rejected` row is immutable. A `verified` row stays `verified` in the
   * source table, so it remains money-effective and later reads derive the
   * `corrected` badge from the `correct` audit row written here (D5). The
   * obligation status is re-derived from the verified money with any manual
   * override (`status_note` non-blank) preserved; `paidAmount` and
   * `remainingAmount` are derived columns, never stored.
   *
   * The currency transition decides the credit: `SAR → SAR` reuses the frozen
   * `exchange_rate` / `exchange_rate_date` and only recomputes `amount`,
   * `IDR → SAR` needs a fresh verified snapshot (D6/D7), and `SAR → IDR`
   * requires `amount` and clears the four FX columns.
   *
   * Field order follows D15: target id + existence → currency → amount →
   * rate → text → date. The overpayment ceiling excludes this row's own
   * previous verified credit, so a correction is measured against the money the
   * other rows already contributed.
   */
  public function updateJamaahPayment($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller from the session; the scope is server-built only
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $scope = $context['scope'];

    // 2. validate the target first: the row must exist and must be editable
    $transactionId = $this->validateTransactionId($data, $errors);
    $existing = $this->assertJamaahPaymentExists($transactionId, $errors);

    if ($existing !== null) {
      $this->assertJamaahPaymentEditable($existing, $errors);
    }

    // 3. the stored row decides the default currency of the correction
    $storedCurrency = $existing === null
      ? self::CURRENCY_IDR
      : $this->resolveStoredPaymentCurrency($existing);

    // 4. validate the enums, then the conditional amount shape of the result
    $currency = $this->validatePaymentCurrency($data, $errors, false);
    $currency = $currency === null ? $storedCurrency : $currency;

    $amount = null;
    $originalAmount = null;
    $sarSnapshot = null;

    if ($currency === self::CURRENCY_SAR) {
      // 4a. a SAR correction carries the foreign amount, never an IDR amount
      $this->assertAmountOmitted($data, 'amount', $errors);
      $originalAmount = $this->assertSarAmount($data, 'originalAmount', true, $errors);

      // 4b. only a transition into SAR needs a fresh rate; SAR → SAR keeps the frozen one
      if ($storedCurrency !== self::CURRENCY_SAR && $errors === []) {
        $sarSnapshot = $this->requireSarRate($errors);
      }
    } else {
      // 4c. SAR → IDR has no foreign amount left, so the IDR credit is required
      $amountRequired = $storedCurrency === self::CURRENCY_SAR;
      $amount = $this->assertIdrAmount($data, 'amount', $amountRequired, $errors);
    }

    // 4d. text fields are merged later: an absent key keeps the stored value
    $methodProvided = array_key_exists('method', $data);
    $notesProvided = array_key_exists('notes', $data);
    $method = $methodProvided ? $this->validateMethod($data, $errors) : null;
    $notes = $notesProvided ? $this->validateNotes($data, $errors) : null;

    // 4e. a correction always needs its reason; `paidAt` defaults to the stored value
    $note = $this->validateNote($data, true, $errors);
    $paidAt = $this->validatePaidAt($data, $errors, false);
    $this->assertValidInput($errors);

    try {
      // 5. one transaction owns the correction and its single audit row
      $this->beginMutation();

      // 6. lock the payment before reading its before snapshot
      $lockedPayment = $this->lockJamaahPayment($transactionId);

      if ($lockedPayment === null) {
        // the row disappeared between the existence check and the lock
        $this->rollbackMutation();
        $this->collectError($errors, 'transactionId', self::MSG_TRANSACTION_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
        $this->assertValidInput($errors);
      }

      // 7. re-check the rejected guard on the locked row; the pre-check is not authoritative
      if (!$this->assertJamaahPaymentEditable($lockedPayment, $errors)) {
        $this->rollbackMutation();
        $this->assertValidInput($errors);
      }

      // 8. lock the owning obligation before any balance calculation
      $obligationId = (int) $lockedPayment['obligation_id'];
      $lockedObligation = $this->lockObligation($obligationId);

      if ($lockedObligation === null) {
        throw new RuntimeException('updateJamaahPayment(): locked obligation could not be found');
      }

      $obligation = $this->fetchObligationContext($obligationId);

      if ($obligation === null) {
        throw new RuntimeException('updateJamaahPayment(): locked obligation could not be read back');
      }

      // 9. a leader may only correct a payment inside the session zone
      if (
        ($scope['zoneLocked'] ?? false) === true
        && $this->trimOrNull($obligation['jamaahZone']) !== $this->trimOrNull($scope['zone'] ?? null)
      ) {
        // respond() refuses to emit with an open transaction, so close it first
        $this->rollbackMutation();
        $this->requireLeaderZoneMatch($scope, $obligation['jamaahZone']);
      }

      // 10. the before snapshot is read from the locked row (auto-detects an earlier correction)
      $before = $this->buildJamaahPaymentSnapshot($lockedPayment);

      // 11. merge the untouched fields with the stored values, then the FX snapshot
      $storedAmount = $this->toIdrInt($lockedPayment['amount_idr'], 'Stored payment amount');
      $method = $methodProvided ? $method : $this->nullIfBlank($lockedPayment['method']);
      $notes = $notesProvided ? $notes : $this->nullIfBlank($lockedPayment['notes']);
      $paidAt = $paidAt === null ? $lockedPayment['paid_at'] : $paidAt;

      $originalCurrency = null;
      $exchangeRate = null;
      $exchangeRateDate = null;

      if ($currency === self::CURRENCY_SAR) {
        if ($storedCurrency === self::CURRENCY_SAR) {
          // 11a. frozen snapshot: a SAR → SAR correction never fetches a new rate
          $storedRate = $this->toDecimalFloat($lockedPayment['exchange_rate'], 4);
          $storedRateDate = $this->formatDateOnly($lockedPayment['exchange_rate_date']);

          if ($storedRate === null || $storedRateDate === null) {
            // a legacy SAR row without a frozen rate cannot be corrected safely (D7)
            $this->rollbackMutation();
            $this->collectError($errors, 'exchangeRate', self::MSG_EXCHANGE_RATE, self::VALIDATION_STAGE_RATE);
            $this->assertValidInput($errors);
          }

          $sarSnapshot = ['rate' => $storedRate, 'rateDate' => $storedRateDate];
        }

        // 11b. SAR → SAR and IDR → SAR both freeze the rate on the row
        $originalCurrency = self::CURRENCY_SAR;
        $exchangeRate = $sarSnapshot['rate'];
        $exchangeRateDate = $sarSnapshot['rateDate'];
        $amount = $this->computeIdrFromSar($originalAmount, $exchangeRate);
      } else {
        // 11c. SAR → IDR clears every FX field; IDR → IDR keeps the stored credit
        $amount = $amount === null ? $storedAmount : $amount;
      }

      // 12. the overpayment ceiling ignores this row's own verified credit
      $excludedPaidAmount = $lockedPayment['status'] === self::PAYMENT_STATUS_VERIFIED
        ? max($obligation['paidAmount'] - $storedAmount, 0)
        : $obligation['paidAmount'];
      $availableAmount = max($obligation['amount'] - $excludedPaidAmount, 0);

      if ($amount > $availableAmount) {
        $this->rollbackMutation();
        $this->collectError($errors, 'amount', self::MSG_AMOUNT_OVERPAYMENT, self::VALIDATION_STAGE_AMOUNT);
        $this->assertValidInput($errors);
      }

      // 13. rewrite the credit and the FX snapshot; the stored status is never touched
      $update = $this->conn->prepare(
        'UPDATE payment_transactions
          SET amount_idr = :amount_idr,
            currency = :currency,
            original_currency = :original_currency,
            original_amount = :original_amount,
            exchange_rate = :exchange_rate,
            exchange_rate_date = :exchange_rate_date,
            method = :method,
            paid_at = :paid_at,
            notes = :notes
          WHERE id = :transaction_id'
      );
      $update->bindValue(':amount_idr', (int) $amount, PDO::PARAM_INT);
      $update->bindValue(':currency', self::CURRENCY_IDR, PDO::PARAM_STR);
      $update->bindValue(':original_currency', $originalCurrency, $originalCurrency === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $update->bindValue(':original_amount', $originalAmount, $originalAmount === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $update->bindValue(':exchange_rate', $exchangeRate, $exchangeRate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $update->bindValue(':exchange_rate_date', $exchangeRateDate, $exchangeRateDate === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $update->bindValue(':method', $method, $method === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $update->bindValue(':paid_at', $paidAt, PDO::PARAM_STR);
      $update->bindValue(':notes', $notes, $notes === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $update->bindValue(':transaction_id', (int) $transactionId, PDO::PARAM_INT);
      $update->execute();

      // 14. re-derive the obligation status from the verified money (override wins)
      $newPaidAmount = $lockedPayment['status'] === self::PAYMENT_STATUS_VERIFIED
        ? $excludedPaidAmount + $amount
        : $obligation['paidAmount'];
      $derivedStatus = $this->normalizeObligationStatus(
        $obligation['amount'],
        $newPaidAmount,
        $obligation['storedStatus'],
        $obligation['statusNote']
      );

      if ($derivedStatus !== $obligation['storedStatus']) {
        $statusUpdate = $this->conn->prepare(
          'UPDATE user_payment_obligations
            SET status = :status
            WHERE id = :obligation_id'
        );
        $statusUpdate->bindValue(':status', $derivedStatus, PDO::PARAM_STR);
        $statusUpdate->bindValue(':obligation_id', (int) $obligationId, PDO::PARAM_INT);
        $statusUpdate->execute();
      }

      // 15. read the corrected row and the re-derived obligation back
      $transactionRow = $this->fetchJamaahPaymentRow($transactionId);

      if ($transactionRow === null) {
        throw new RuntimeException('updateJamaahPayment(): corrected payment could not be read back');
      }

      $updatedObligation = $this->fetchObligationContext($obligationId);

      if ($updatedObligation === null) {
        throw new RuntimeException('updateJamaahPayment(): recalculated obligation could not be read back');
      }

      // 16. one correct audit row: jamaah zone, TRX reference, full before/after
      $auditId = $this->insertFinanceAuditLog(
        $context,
        self::AUDIT_ACTION_CORRECT,
        self::AUDIT_ENTITY_JAMAAH_PAYMENT,
        (int) $transactionId,
        $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_JAMAAH_PAYMENT, $transactionRow),
        $obligation['jamaahZone'],
        $before,
        $this->buildJamaahPaymentSnapshot($transactionRow, true),
        $note
      );

      // 17. the correction only exists once the audit row commits too
      $this->commitMutation();

      $this->respond(200, 'success', 'Pembayaran jamaah berhasil diperbarui.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'transaction' => $this->buildRecordedJamaahPaymentPayload($transactionRow, true),
        'obligation' => $this->buildObligationSummaryPayload($updatedObligation),
        'auditId' => $auditId,
      ]);
    } catch (Throwable $e) {
      $this->rollbackMutation();
      $this->respondServerError('Failed to update the jamaah payment', $e);
    }
  }

  // =========================================================================
  // MUTATION: PILGRIM PAYMENT VERIFICATION (tasks.md §5.4, contract §10.3)
  // =========================================================================

  /**
   * Verify one pilgrim payment (contract §10.3, FR-15, FR-16).
   *
   * Verification is the only action that makes pilgrim money count: the row
   * moves `pending → verified`, the owning obligation is re-derived from the
   * `verified` rows only, and `paid` is promoted automatically when
   * `paidAmount >= amount` unless a manual override is active (§0.E rule 3).
   *
   * Both roles own this action, so the caller is resolved through
   * `getFinanceContext()` and a leader may only verify a payment whose owning
   * jamaah sits in the session zone (`requireLeaderZoneMatch()`).
   *
   * Re-verifying a `verified` row is idempotent (D4): no second audit row is
   * written, the latest existing `verify` audit id is reused, and a first-ever
   * no-op on legacy data seeds exactly one row. A `rejected` row answers `400`
   * `errors.transactionId` `Transaksi yang ditolak tidak dapat diverifikasi.`
   *
   * Field order follows D15: target id + existence → text.
   */
  public function verifyJamaahPayment($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller from the session; the scope is server-built only
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $scope = $context['scope'];

    // 2. validate the target first: the row must exist and may not be rejected
    $transactionId = $this->validateTransactionId($data, $errors);
    $existing = $this->assertJamaahPaymentExists($transactionId, $errors);

    if ($existing !== null) {
      $this->assertJamaahPaymentVerifiable($existing, $errors);
    }

    // 3. the optional reason is stored on the audit row only
    $note = $this->validateNote($data, false, $errors);
    $this->assertValidInput($errors);

    try {
      // 4. one transaction owns the status change and its single audit row
      $this->beginMutation();

      // 5. lock the payment before reading its before snapshot
      $lockedPayment = $this->lockJamaahPayment($transactionId);

      if ($lockedPayment === null) {
        // the row disappeared between the existence check and the lock
        $this->rollbackMutation();
        $this->collectError($errors, 'transactionId', self::MSG_TRANSACTION_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
        $this->assertValidInput($errors);
      }

      // 6. re-check the rejected guard on the locked row; the pre-check is not authoritative
      if (!$this->assertJamaahPaymentVerifiable($lockedPayment, $errors)) {
        $this->rollbackMutation();
        $this->assertValidInput($errors);
      }

      // 7. lock the owning obligation before any balance calculation
      $obligationId = (int) $lockedPayment['obligation_id'];
      $lockedObligation = $this->lockObligation($obligationId);

      if ($lockedObligation === null) {
        throw new RuntimeException('verifyJamaahPayment(): locked obligation could not be found');
      }

      $obligation = $this->fetchObligationContext($obligationId);

      if ($obligation === null) {
        throw new RuntimeException('verifyJamaahPayment(): locked obligation could not be read back');
      }

      // 8. a leader may only verify a payment inside the session zone
      if (
        ($scope['zoneLocked'] ?? false) === true
        && $this->trimOrNull($obligation['jamaahZone']) !== $this->trimOrNull($scope['zone'] ?? null)
      ) {
        // respond() refuses to emit with an open transaction, so close it first
        $this->rollbackMutation();
        $this->requireLeaderZoneMatch($scope, $obligation['jamaahZone']);
      }

      // 9. D4 idempotency: an already verified row is never written twice
      if ($lockedPayment['status'] === self::PAYMENT_STATUS_VERIFIED) {
        $auditId = $this->findExistingAuditId(
          self::AUDIT_ENTITY_JAMAAH_PAYMENT,
          (int) $transactionId,
          self::AUDIT_ACTION_VERIFY
        );

        $transactionRow = $this->fetchJamaahPaymentRow($transactionId);

        if ($transactionRow === null) {
          throw new RuntimeException('verifyJamaahPayment(): verified payment could not be read back');
        }

        // 9a. a first-ever no-op on legacy data seeds one audit row (D4)
        if ($auditId === null) {
          $auditId = $this->insertFinanceAuditLog(
            $context,
            self::AUDIT_ACTION_VERIFY,
            self::AUDIT_ENTITY_JAMAAH_PAYMENT,
            (int) $transactionId,
            $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_JAMAAH_PAYMENT, $transactionRow),
            $obligation['jamaahZone'],
            $this->buildJamaahPaymentSnapshot($transactionRow, false),
            $this->buildJamaahPaymentSnapshot($transactionRow, false),
            $note
          );
        }

        $this->commitMutation();

        $this->respond(200, 'success', 'Pembayaran jamaah berhasil diverifikasi.', [
          'capabilities' => $context['capabilities'],
          'scope' => $scope,
          'transaction' => $this->buildRecordedJamaahPaymentPayload(
            $transactionRow,
            $this->hasCorrectionAuditRow(self::AUDIT_ENTITY_JAMAAH_PAYMENT, (int) $transactionId)
          ),
          'obligation' => $this->buildObligationSummaryPayload($obligation),
          'auditId' => $auditId,
        ]);
      }

      // 10. the before snapshot is the pending state this row leaves behind
      $before = $this->buildJamaahPaymentSnapshot($lockedPayment, false);

      // 11. only the status changes; every frozen field keeps its stored value
      $update = $this->conn->prepare(
        'UPDATE payment_transactions
          SET status = :status
          WHERE id = :transaction_id'
      );
      $update->bindValue(':status', self::PAYMENT_STATUS_VERIFIED, PDO::PARAM_STR);
      $update->bindValue(':transaction_id', (int) $transactionId, PDO::PARAM_INT);
      $update->execute();

      // 12. the verified credit now counts, so the obligation is re-derived
      $updatedObligation = $this->syncObligationStatus($obligationId, 'verifyJamaahPayment()');

      $transactionRow = $this->fetchJamaahPaymentRow($transactionId);

      if ($transactionRow === null) {
        throw new RuntimeException('verifyJamaahPayment(): verified payment could not be read back');
      }

      // 13. one verify audit row: jamaah zone, TRX reference, posted after snapshot
      $auditId = $this->insertFinanceAuditLog(
        $context,
        self::AUDIT_ACTION_VERIFY,
        self::AUDIT_ENTITY_JAMAAH_PAYMENT,
        (int) $transactionId,
        $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_JAMAAH_PAYMENT, $transactionRow),
        $obligation['jamaahZone'],
        $before,
        $this->buildJamaahPaymentSnapshot($transactionRow, false),
        $note
      );

      // 14. the money only counts once the audit row commits too
      $this->commitMutation();

      $this->respond(200, 'success', 'Pembayaran jamaah berhasil diverifikasi.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'transaction' => $this->buildRecordedJamaahPaymentPayload(
          $transactionRow,
          $this->hasCorrectionAuditRow(self::AUDIT_ENTITY_JAMAAH_PAYMENT, (int) $transactionId)
        ),
        'obligation' => $this->buildObligationSummaryPayload($updatedObligation),
        'auditId' => $auditId,
      ]);
    } catch (Throwable $e) {
      $this->rollbackMutation();
      $this->respondServerError('Failed to verify the jamaah payment', $e);
    }
  }

  // =========================================================================
  // MUTATION: PILGRIM PAYMENT REJECTION (tasks.md §5.4, contract §10.4)
  // =========================================================================

  /**
   * Reject one pilgrim payment (contract §10.4).
   *
   * A rejection never deletes anything and never counts toward paid amounts:
   * the row moves `pending`/`verified → rejected`, reads emit `cancelled`, and
   * the obligation is recomputed from the remaining `verified` rows with any
   * manual override preserved.
   *
   * Both roles own this action, so a leader may only reject a payment whose
   * owning jamaah sits in the session zone.
   *
   * Rejecting an already `rejected` row is idempotent (D4): no second audit row
   * is written, the existing `reject` audit id is reused, and a first-ever
   * no-op on legacy data seeds exactly one row.
   *
   * Field order follows D15: target id + existence → text.
   */
  public function rejectJamaahPayment($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller from the session; the scope is server-built only
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $scope = $context['scope'];

    // 2. validate the target first: the row must exist before any text is read
    $transactionId = $this->validateTransactionId($data, $errors);
    $this->assertJamaahPaymentExists($transactionId, $errors);

    // 3. a rejection always names its reason (contract §10.4)
    $note = $this->validateNote($data, true, $errors);
    $this->assertValidInput($errors);

    try {
      // 4. one transaction owns the status change and its single audit row
      $this->beginMutation();

      // 5. lock the payment before reading its before snapshot
      $lockedPayment = $this->lockJamaahPayment($transactionId);

      if ($lockedPayment === null) {
        // the row disappeared between the existence check and the lock
        $this->rollbackMutation();
        $this->collectError($errors, 'transactionId', self::MSG_TRANSACTION_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
        $this->assertValidInput($errors);
      }

      // 6. lock the owning obligation before any balance calculation
      $obligationId = (int) $lockedPayment['obligation_id'];
      $lockedObligation = $this->lockObligation($obligationId);

      if ($lockedObligation === null) {
        throw new RuntimeException('rejectJamaahPayment(): locked obligation could not be found');
      }

      $obligation = $this->fetchObligationContext($obligationId);

      if ($obligation === null) {
        throw new RuntimeException('rejectJamaahPayment(): locked obligation could not be read back');
      }

      // 7. a leader may only reject a payment inside the session zone
      if (
        ($scope['zoneLocked'] ?? false) === true
        && $this->trimOrNull($obligation['jamaahZone']) !== $this->trimOrNull($scope['zone'] ?? null)
      ) {
        // respond() refuses to emit with an open transaction, so close it first
        $this->rollbackMutation();
        $this->requireLeaderZoneMatch($scope, $obligation['jamaahZone']);
      }

      // 8. D4 idempotency: an already rejected row is never rewritten
      if ($lockedPayment['status'] === self::PAYMENT_STATUS_REJECTED) {
        $auditId = $this->findExistingAuditId(
          self::AUDIT_ENTITY_JAMAAH_PAYMENT,
          (int) $transactionId,
          self::AUDIT_ACTION_REJECT
        );

        $transactionRow = $this->fetchJamaahPaymentRow($transactionId);

        if ($transactionRow === null) {
          throw new RuntimeException('rejectJamaahPayment(): rejected payment could not be read back');
        }

        // 8a. a first-ever no-op on legacy data seeds one audit row (D4)
        if ($auditId === null) {
          $auditId = $this->insertFinanceAuditLog(
            $context,
            self::AUDIT_ACTION_REJECT,
            self::AUDIT_ENTITY_JAMAAH_PAYMENT,
            (int) $transactionId,
            $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_JAMAAH_PAYMENT, $transactionRow),
            $obligation['jamaahZone'],
            $this->buildJamaahPaymentSnapshot($transactionRow),
            $this->buildJamaahPaymentSnapshot($transactionRow, false),
            $note
          );
        }

        $this->commitMutation();

        $this->respond(200, 'success', 'Pembayaran jamaah berhasil ditolak.', [
          'capabilities' => $context['capabilities'],
          'scope' => $scope,
          'transaction' => $this->buildRecordedJamaahPaymentPayload($transactionRow, false),
          'obligation' => $this->buildObligationSummaryPayload($obligation),
          'auditId' => $auditId,
        ]);
      }

      // 9. the before snapshot keeps the previous canonical badge (pending/posted/corrected)
      $before = $this->buildJamaahPaymentSnapshot($lockedPayment);

      // 10. the row is never deleted; only its status becomes rejected
      $update = $this->conn->prepare(
        'UPDATE payment_transactions
          SET status = :status
          WHERE id = :transaction_id'
      );
      $update->bindValue(':status', self::PAYMENT_STATUS_REJECTED, PDO::PARAM_STR);
      $update->bindValue(':transaction_id', (int) $transactionId, PDO::PARAM_INT);
      $update->execute();

      // 11. rejected money leaves the paid total, so the obligation is re-derived
      $updatedObligation = $this->syncObligationStatus($obligationId, 'rejectJamaahPayment()');

      $transactionRow = $this->fetchJamaahPaymentRow($transactionId);

      if ($transactionRow === null) {
        throw new RuntimeException('rejectJamaahPayment(): rejected payment could not be read back');
      }

      // 12. one reject audit row: jamaah zone, TRX reference, cancelled after snapshot
      $auditId = $this->insertFinanceAuditLog(
        $context,
        self::AUDIT_ACTION_REJECT,
        self::AUDIT_ENTITY_JAMAAH_PAYMENT,
        (int) $transactionId,
        $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_JAMAAH_PAYMENT, $transactionRow),
        $obligation['jamaahZone'],
        $before,
        $this->buildJamaahPaymentSnapshot($transactionRow, false),
        $note
      );

      // 13. the rejection only exists once the audit row commits too
      $this->commitMutation();

      $this->respond(200, 'success', 'Pembayaran jamaah berhasil ditolak.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'transaction' => $this->buildRecordedJamaahPaymentPayload($transactionRow, false),
        'obligation' => $this->buildObligationSummaryPayload($updatedObligation),
        'auditId' => $auditId,
      ]);
    } catch (Throwable $e) {
      $this->rollbackMutation();
      $this->respondServerError('Failed to reject the jamaah payment', $e);
    }
  }

  // =========================================================================
  // MUTATION: OBLIGATION STATUS OVERRIDE (tasks.md §5.5, contract §10.5)
  // =========================================================================

  /**
   * Replace one obligation status manually (contract §10.5, FR-17, FR-18, BR-08).
   *
   * Only `user_payment_obligations.status` and `status_note` are written. The
   * obligation amount and every `payment_transactions` row stay frozen, so a
   * manual `paid` may deliberately coexist with `remainingAmount > 0`. While
   * `status_note` is non-null the derived recalculation keeps the overridden
   * status (§0.E rule 3); there is no silent clearing.
   *
   * Both roles own this action, so a leader may only override an obligation
   * whose jamaah sits in the session zone.
   *
   * Field order follows D15: target id + existence → status enum → forced text.
   */
  public function overrideObligationStatus($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller from the session; the scope is server-built only
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $scope = $context['scope'];

    // 2. validate the target first, then the status enum and the forced note
    $obligationId = $this->validateObligationId($data, $errors);
    $this->assertObligationExists($obligationId, $errors);
    $status = $this->validateObligationOverrideStatus($data, $errors);
    $statusNote = $this->validateStatusNote($data, $errors);
    $this->assertValidInput($errors);

    try {
      // 3. one transaction owns the override and its single audit row
      $this->beginMutation();

      // 4. lock the obligation before reading its before snapshot
      $lockedObligation = $this->lockObligation($obligationId);

      if ($lockedObligation === null) {
        // the row disappeared between the existence check and the lock
        $this->rollbackMutation();
        $this->collectError($errors, 'obligationId', self::MSG_OBLIGATION_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
        $this->assertValidInput($errors);
      }

      $obligation = $this->fetchObligationContext($obligationId);

      if ($obligation === null) {
        throw new RuntimeException('overrideObligationStatus(): locked obligation could not be read back');
      }

      // 5. a leader may only override an obligation inside the session zone
      if (
        ($scope['zoneLocked'] ?? false) === true
        && $this->trimOrNull($obligation['jamaahZone']) !== $this->trimOrNull($scope['zone'] ?? null)
      ) {
        // respond() refuses to emit with an open transaction, so close it first
        $this->rollbackMutation();
        $this->requireLeaderZoneMatch($scope, $obligation['jamaahZone']);
      }

      // 6. the before snapshot carries the status the API emitted until now
      $before = $this->buildJamaahObligationSnapshot($lockedObligation, $obligation['status']);

      // 7. only the manual status and its note change; amounts stay frozen
      $update = $this->conn->prepare(
        'UPDATE user_payment_obligations
          SET status = :status,
            status_note = :status_note
          WHERE id = :obligation_id'
      );
      $update->bindValue(':status', $status, PDO::PARAM_STR);
      $update->bindValue(':status_note', $statusNote, PDO::PARAM_STR);
      $update->bindValue(':obligation_id', (int) $obligationId, PDO::PARAM_INT);
      $update->execute();

      $updatedObligation = $this->fetchObligationContext($obligationId);

      if ($updatedObligation === null) {
        throw new RuntimeException('overrideObligationStatus(): overridden obligation could not be read back');
      }

      // 8. one manual_override audit row: OPB reference, note is the statusNote
      $auditId = $this->insertFinanceAuditLog(
        $context,
        self::AUDIT_ACTION_MANUAL_OVERRIDE,
        self::AUDIT_ENTITY_JAMAAH_OBLIGATION,
        (int) $obligationId,
        $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_JAMAAH_OBLIGATION, $lockedObligation),
        $obligation['jamaahZone'],
        $before,
        $this->buildJamaahObligationSnapshot(['status_note' => $statusNote], $status),
        $statusNote
      );

      // 9. the override only exists once the audit row commits too
      $this->commitMutation();

      $this->respond(200, 'success', 'Status kewajiban pembayaran berhasil diubah.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'obligation' => $this->buildObligationSummaryPayload($updatedObligation),
        'auditId' => $auditId,
      ]);
    } catch (Throwable $e) {
      $this->rollbackMutation();
      $this->respondServerError('Failed to override the obligation status', $e);
    }
  }

  // =========================================================================
  // MUTATION: ORGANIZATION CASH (tasks.md §6.1, contract §10.6)
  // =========================================================================

  /**
   * Record one organizational income or expense (contract §10.6, FR-36–FR-41).
   *
   * Both roles own this action, so the caller comes from
   * `getFinanceContext()`. The write zone follows D9: an admin must name a
   * concrete `A`–`F` zone, while a leader is forced to the session zone and any
   * body `zone` is ignored. Only `organization_transactions` is written, so no
   * pilgrim total can move (BR-01/BR-13/BR-14).
   *
   * An optional `relatedUserId` must be an existing `role = 'user'` account
   * inside the resolved write zone; anything else answers `Jamaah tidak
   * ditemukan.`, so a leader can never probe another zone.
   *
   * The row is stored as `posted` with a server-generated `ORG-YYYYMMDD-NNNN`
   * reference, `recorded_by` = session actor, and `direction` derived on read.
   * Exactly one `create` audit row commits with it (§14.3).
   */
  public function recordOrganizationTransaction($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller from the session; the scope is server-built only
    $errors = [];
    $context = $this->getFinanceContext($data, $errors);

    // 2. the write zone is the session zone for a leader, the body zone for an admin
    $zone = $this->resolveOrganizationWriteZone($context, $data, $errors);

    // 3. validate in D15 order: enum, amount, text, linked jamaah, then the date
    $type = $this->validateOrganizationType($data, $errors);
    $amount = $this->assertIdrAmount($data, 'amount', true, $errors);
    $description = $this->validateOrganizationDescription($data, $errors);
    $party = $this->validateParty($data, $errors);
    $relatedUserId = $this->validateRelatedUserId($data, $errors);
    $notes = $this->validateNotes($data, $errors);
    $occurredAt = $this->validateOccurredAt($data, $errors, true);

    // 4. a linked jamaah must exist inside the resolved write zone (D9)
    if ($relatedUserId !== null) {
      $this->assertRelatedJamaahExists($relatedUserId, $zone, $errors);
    }

    $this->assertValidInput($errors);

    try {
      // 5. one transaction owns the row and its single audit row
      $this->beginMutation();

      // 6. the reference is generated inside the transaction, dated by occurredAt
      $referenceNo = $this->nextOrganizationReferenceNo($occurredAt);

      // 7. insert the posted row with the session actor as its recorder
      $insert = $this->conn->prepare(
        'INSERT INTO organization_transactions
          (reference_no, zone, type, amount_idr, description, party_name,
            related_user_id, occurred_at, status, notes, recorded_by)
        VALUES
          (:reference_no, :zone, :type, :amount_idr, :description, :party_name,
            :related_user_id, :occurred_at, :status, :notes, :recorded_by)'
      );

      $insert->bindValue(':reference_no', $referenceNo, PDO::PARAM_STR);
      $insert->bindValue(':zone', $zone, PDO::PARAM_STR);
      $insert->bindValue(':type', $type, PDO::PARAM_STR);
      $insert->bindValue(':amount_idr', (int) $amount, PDO::PARAM_INT);
      $insert->bindValue(':description', $description, PDO::PARAM_STR);
      $insert->bindValue(':party_name', $party, $party === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $insert->bindValue(':related_user_id', $relatedUserId, $relatedUserId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
      $insert->bindValue(':occurred_at', $occurredAt, PDO::PARAM_STR);
      $insert->bindValue(':status', self::ORGANIZATION_STATUS_POSTED, PDO::PARAM_STR);
      $insert->bindValue(':notes', $notes, $notes === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $insert->bindValue(':recorded_by', (int) ($context['user']['id'] ?? 0), PDO::PARAM_INT);
      $insert->execute();

      $transactionId = (int) $this->conn->lastInsertId();

      if ($transactionId <= 0) {
        throw new RuntimeException('recordOrganizationTransaction(): insert returned no row id');
      }

      // 8. read the stored row back so the payload and the snapshot agree
      $transactionRow = $this->fetchOrganizationTransactionRow($transactionId);

      if ($transactionRow === null) {
        throw new RuntimeException('recordOrganizationTransaction(): inserted transaction could not be read back');
      }

      // 9. one create audit row: transaction zone, ORG reference, no before snapshot
      $auditId = $this->insertFinanceAuditLog(
        $context,
        self::AUDIT_ACTION_CREATE,
        self::AUDIT_ENTITY_ORGANIZATION,
        $transactionId,
        $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_ORGANIZATION, $transactionRow),
        $zone,
        null,
        $this->buildOrganizationSnapshot($transactionRow, false),
        null
      );

      // 10. the row only exists once the audit row commits too
      $this->commitMutation();

      $this->respond(200, 'success', 'Transaksi keuangan organisasi berhasil dicatat.', [
        'capabilities' => $context['capabilities'],
        'scope' => $context['scope'],
        'transaction' => $this->normalizeOrganizationRow($transactionRow),
        'auditId' => $auditId,
      ]);
    } catch (Throwable $e) {
      $this->rollbackMutation();
      $this->respondServerError('Failed to record the organization transaction', $e);
    }
  }

  /**
   * Correct one organization cash row, keeping its reference number.
   *
   * The stored enum stays `posted`, so the corrected row keeps counting toward
   * income, expense, and balance while the `corrected` badge is derived from the
   * `finance_audit_logs` trail on every later read (decision D5, contract §10.7).
   *
   * @param array<string,mixed> $data request payload
   */
  public function updateOrganizationTransaction($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller from the session; a body `zone` never widens the scope
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $scope = $context['scope'];

    // 2. the target must exist and must still be editable
    $transactionId = $this->validateTransactionId($data, $errors);
    $existing = $this->assertOrganizationTransactionExists($transactionId, $errors);

    if ($existing !== null) {
      $this->assertOrganizationTransactionEditable($existing, $errors);
    }

    // 3. the write zone defaults to the stored one; only an admin may move the row (D9)
    $storedZone = $existing === null ? null : $this->nullIfBlank($existing['zone']);
    $zone = $this->resolveOrganizationWriteZone($context, $data, $errors, $storedZone);

    // 4. validate in D15 order: enum, amount, text, linked jamaah, then the date
    $type = $this->validateOrganizationType($data, $errors, false);
    $amount = $this->assertIdrAmount($data, 'amount', false, $errors);
    $description = $this->validateOrganizationDescription($data, $errors, false);

    // 4a. an absent text key keeps the stored value; `null` clears it where §10.7 allows
    $partyProvided = array_key_exists('party', $data);
    $party = $partyProvided ? $this->validateParty($data, $errors) : null;
    $relatedProvided = array_key_exists('relatedUserId', $data);
    $relatedUserId = $relatedProvided ? $this->validateRelatedUserId($data, $errors) : null;
    $notesProvided = array_key_exists('notes', $data);
    $notes = $notesProvided ? $this->validateNotes($data, $errors) : null;
    $occurredAt = $this->validateOccurredAt($data, $errors, false);

    // 5. a linked jamaah must exist inside the post-edit zone
    if ($relatedUserId !== null) {
      $this->assertRelatedJamaahExists($relatedUserId, $zone, $errors);
    }

    // 6. a correction always carries its reason
    $note = $this->validateNote($data, true, $errors);
    $this->assertValidInput($errors);

    try {
      // 7. one transaction owns the correction and its single audit row
      $this->beginMutation();

      // 8. lock the row before reading its before snapshot
      $locked = $this->lockOrganizationTransaction($transactionId);

      if ($locked === null) {
        // the row disappeared between the existence check and the lock
        $this->rollbackMutation();
        $this->collectError($errors, 'transactionId', self::MSG_TRANSACTION_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
        $this->assertValidInput($errors);
      }

      // 9. a leader may only correct a row inside the session zone
      if (
        ($scope['zoneLocked'] ?? false) === true
        && $this->trimOrNull($locked['zone']) !== $this->trimOrNull($scope['zone'] ?? null)
      ) {
        // respond() refuses to emit with an open transaction, so close it first
        $this->rollbackMutation();
        $this->requireLeaderZoneMatch($scope, $locked['zone']);
      }

      // 10. re-check the void guard on the locked row; the pre-check is not authoritative
      if (!$this->assertOrganizationTransactionEditable($locked, $errors)) {
        $this->rollbackMutation();
        $this->assertValidInput($errors);
      }

      // 11. the before snapshot is read from the locked row (auto-detects an earlier correction)
      $before = $this->buildOrganizationSnapshot($locked);

      // 12. merge the untouched fields with the stored values
      $type = $type === null ? (string) $locked['type'] : $type;
      $amount = $amount === null
        ? $this->toIdrInt($locked['amount_idr'], 'Stored organization amount')
        : (int) $amount;
      $description = $description === null ? (string) $locked['description'] : $description;
      $party = $partyProvided ? $party : $this->nullIfBlank($locked['party_name']);
      $relatedUserId = $relatedProvided
        ? $relatedUserId
        : ($locked['related_user_id'] === null ? null : (int) $locked['related_user_id']);
      $notes = $notesProvided ? $notes : $this->nullIfBlank($locked['notes']);
      $occurredAt = $occurredAt === null ? (string) $locked['occurred_at'] : $occurredAt;

      // 13. rewrite the mutable columns; `reference_no` and `status` are never touched
      $update = $this->conn->prepare(
        'UPDATE organization_transactions
          SET zone = :zone,
            type = :type,
            amount_idr = :amount_idr,
            description = :description,
            party_name = :party_name,
            related_user_id = :related_user_id,
            occurred_at = :occurred_at,
            notes = :notes
          WHERE id = :transaction_id'
      );
      $update->bindValue(':zone', $zone, PDO::PARAM_STR);
      $update->bindValue(':type', $type, PDO::PARAM_STR);
      $update->bindValue(':amount_idr', (int) $amount, PDO::PARAM_INT);
      $update->bindValue(':description', $description, PDO::PARAM_STR);
      $update->bindValue(':party_name', $party, $party === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $update->bindValue(':related_user_id', $relatedUserId, $relatedUserId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
      $update->bindValue(':occurred_at', $occurredAt, PDO::PARAM_STR);
      $update->bindValue(':notes', $notes, $notes === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
      $update->bindValue(':transaction_id', (int) $transactionId, PDO::PARAM_INT);
      $update->execute();

      // 14. read the corrected row back so the payload and the snapshot agree
      $transactionRow = $this->fetchOrganizationTransactionRow($transactionId);

      if ($transactionRow === null) {
        throw new RuntimeException('updateOrganizationTransaction(): corrected transaction could not be read back');
      }

      // 15. one correct audit row: post-edit zone, original ORG reference, full snapshots
      $auditId = $this->insertFinanceAuditLog(
        $context,
        self::AUDIT_ACTION_CORRECT,
        self::AUDIT_ENTITY_ORGANIZATION,
        (int) $transactionId,
        $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_ORGANIZATION, $transactionRow),
        $this->nullIfBlank($transactionRow['zone']),
        $before,
        $this->buildOrganizationSnapshot($transactionRow, true),
        $note
      );

      // 16. the correction only exists once the audit row commits too
      $this->commitMutation();

      $this->respond(200, 'success', 'Transaksi keuangan organisasi berhasil diperbarui.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'transaction' => $this->normalizeOrganizationRow($transactionRow, true),
        'auditId' => $auditId,
      ]);
    } catch (Throwable $e) {
      $this->rollbackMutation();
      $this->respondServerError('Failed to update the organization transaction', $e);
    }
  }

  /**
   * Cancel one organization cash row without deleting it.
   *
   * The row and every audit row stay in place; `status = 'void'` removes the
   * money from income, expense, balance, and zone summaries while reads emit
   * `cancelled` and keep the line in history (contract §10.8, §14.5).
   *
   * @param array<string,mixed> $data request payload
   */
  public function voidOrganizationTransaction($data)
  {
    // 0. a missing body must behave like an empty one, never a type error
    $data = is_array($data) ? $data : [];

    // 1. resolve the caller from the session; a body `zone` never reaches the scope
    $errors = [];
    $context = $this->getFinanceContext([], $errors);
    $scope = $context['scope'];

    // 2. the target must exist; an already void row is a D4 no-op, not an error
    $transactionId = $this->validateTransactionId($data, $errors);
    $this->assertOrganizationTransactionExists($transactionId, $errors);

    // 3. the cancellation reason is required and lives on the audit row only
    $note = $this->validateNote($data, true, $errors);
    $this->assertValidInput($errors);

    try {
      // 4. one transaction owns the status change and its single audit row
      $this->beginMutation();

      // 5. lock the row before reading its before snapshot
      $locked = $this->lockOrganizationTransaction($transactionId);

      if ($locked === null) {
        // the row disappeared between the existence check and the lock
        $this->rollbackMutation();
        $this->collectError($errors, 'transactionId', self::MSG_TRANSACTION_NOT_FOUND, self::VALIDATION_STAGE_TARGET);
        $this->assertValidInput($errors);
      }

      // 6. a leader may only void a row inside the session zone
      if (
        ($scope['zoneLocked'] ?? false) === true
        && $this->trimOrNull($locked['zone']) !== $this->trimOrNull($scope['zone'] ?? null)
      ) {
        // respond() refuses to emit with an open transaction, so close it first
        $this->rollbackMutation();
        $this->requireLeaderZoneMatch($scope, $locked['zone']);
      }

      // 7. D4 idempotency: an already void row is never written twice
      if ($locked['status'] === self::ORGANIZATION_STATUS_VOID) {
        $auditId = $this->findExistingAuditId(
          self::AUDIT_ENTITY_ORGANIZATION,
          (int) $transactionId,
          self::AUDIT_ACTION_VOID
        );

        $transactionRow = $this->fetchOrganizationTransactionRow($transactionId);

        if ($transactionRow === null) {
          throw new RuntimeException('voidOrganizationTransaction(): voided transaction could not be read back');
        }

        // 7a. a first-ever no-op on legacy data seeds one audit row (D4)
        if ($auditId === null) {
          $snapshot = $this->buildOrganizationSnapshot($transactionRow);

          $auditId = $this->insertFinanceAuditLog(
            $context,
            self::AUDIT_ACTION_VOID,
            self::AUDIT_ENTITY_ORGANIZATION,
            (int) $transactionId,
            $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_ORGANIZATION, $transactionRow),
            $this->nullIfBlank($transactionRow['zone']),
            $snapshot,
            $snapshot,
            $note
          );
        }

        $this->commitMutation();

        $this->respond(200, 'success', 'Transaksi keuangan organisasi berhasil dibatalkan.', [
          'capabilities' => $context['capabilities'],
          'scope' => $scope,
          'transaction' => $this->normalizeOrganizationRow($transactionRow),
          'auditId' => $auditId,
        ]);
      }

      // 8. the before snapshot carries the previous canonical status (posted / corrected)
      $before = $this->buildOrganizationSnapshot($locked);

      // 9. only the status changes; the row and its audit history are never deleted
      $update = $this->conn->prepare(
        'UPDATE organization_transactions
          SET status = :status
          WHERE id = :transaction_id'
      );
      $update->bindValue(':status', self::ORGANIZATION_STATUS_VOID, PDO::PARAM_STR);
      $update->bindValue(':transaction_id', (int) $transactionId, PDO::PARAM_INT);
      $update->execute();

      // 10. read the voided row back so the payload and the snapshot agree
      $transactionRow = $this->fetchOrganizationTransactionRow($transactionId);

      if ($transactionRow === null) {
        throw new RuntimeException('voidOrganizationTransaction(): voided transaction could not be read back');
      }

      // 11. one void audit row: row zone, original ORG reference, canonical cancelled
      $auditId = $this->insertFinanceAuditLog(
        $context,
        self::AUDIT_ACTION_VOID,
        self::AUDIT_ENTITY_ORGANIZATION,
        (int) $transactionId,
        $this->resolveAuditReferenceNo(self::AUDIT_ENTITY_ORGANIZATION, $transactionRow),
        $this->nullIfBlank($transactionRow['zone']),
        $before,
        $this->buildOrganizationSnapshot($transactionRow),
        $note
      );

      // 12. the cancellation only exists once the audit row commits too
      $this->commitMutation();

      $this->respond(200, 'success', 'Transaksi keuangan organisasi berhasil dibatalkan.', [
        'capabilities' => $context['capabilities'],
        'scope' => $scope,
        'transaction' => $this->normalizeOrganizationRow($transactionRow),
        'auditId' => $auditId,
      ]);
    } catch (Throwable $e) {
      $this->rollbackMutation();
      $this->respondServerError('Failed to void the organization transaction', $e);
    }
  }

  /**
   * Read one organization row back with its recorder and jamaah joined.
   *
   * The payload and the audit snapshot must read the same projection, so both
   * use this reader (contract §6.5, §14.3).
   *
   * @param int $transactionId `organization_transactions.id`
   * @return array<string,mixed>|null
   */
  private function fetchOrganizationTransactionRow($transactionId)
  {
    return $this->fetchOneRow(
      'SELECT
          t.id,
          t.reference_no,
          t.zone,
          t.type,
          t.amount_idr,
          t.description,
          t.party_name,
          t.related_user_id,
          t.occurred_at,
          t.status,
          t.notes,
          actor.nama_lengkap AS recorded_by_name,
          related.nama_lengkap AS related_full_name
        FROM organization_transactions t
        LEFT JOIN users actor ON actor.id = t.recorded_by
        LEFT JOIN users related ON related.id = t.related_user_id
        WHERE t.id = :transaction_id
        LIMIT 1',
      ['transaction_id' => (int) $transactionId]
    );
  }

  /**
   * Read one pilgrim payment back with its item and recorder joined.
   *
   * Shared by record / update / verify / reject so the payload and the audit
   * snapshot always read the same projection. Mutations must hold the row lock.
   *
   * @param int $transactionId `payment_transactions.id`
   * @return array<string,mixed>|null
   */
  private function fetchJamaahPaymentRow($transactionId)
  {
    return $this->fetchOneRow(
      'SELECT
          pt.id, pt.obligation_id, pt.user_id, pt.reference_no, pt.amount_idr,
          pt.currency, pt.original_currency, pt.original_amount, pt.exchange_rate,
          pt.exchange_rate_date, pt.method, pt.paid_at, pt.status, pt.notes, pt.recorded_by,
          recorder.nama_lengkap AS recorded_by_name,
          pi.id AS payment_item_id,
          pi.name AS payment_item_name,
          pi.category AS payment_item_category
        FROM payment_transactions pt
        INNER JOIN user_payment_obligations upo ON upo.id = pt.obligation_id
        INNER JOIN payment_items pi ON pi.id = upo.payment_item_id
        LEFT JOIN users recorder ON recorder.id = pt.recorded_by
        WHERE pt.id = :transaction_id
        LIMIT 1',
      ['transaction_id' => (int) $transactionId]
    );
  }

  /**
   * Re-derive one obligation status from its `verified` payments (§0.E rule 1–3).
   *
   * `fetchObligationContext()` sums the `verified` rows only, so `pending` and
   * `rejected` money never counts, and `normalizeObligationStatus()` keeps an
   * active manual override. Only a changed status is written; the amount, the
   * `status_note`, and every transaction row stay untouched.
   *
   * @param int    $obligationId `user_payment_obligations.id`
   * @param string $context      short English label for the fail-closed exception
   * @return array<string,mixed> refreshed obligation context
   */
  private function syncObligationStatus($obligationId, $context)
  {
    // 1. read the fresh verified money after the source write
    $obligation = $this->fetchObligationContext($obligationId);

    if ($obligation === null) {
      throw new RuntimeException($context . ': obligation could not be read back');
    }

    $derivedStatus = $this->normalizeObligationStatus(
      $obligation['amount'],
      $obligation['paidAmount'],
      $obligation['storedStatus'],
      $obligation['statusNote']
    );

    // 2. nothing moved, so nothing is written
    if ($derivedStatus === $obligation['storedStatus']) {
      return $obligation;
    }

    $statement = $this->conn->prepare(
      'UPDATE user_payment_obligations
        SET status = :status
        WHERE id = :obligation_id'
    );
    $statement->bindValue(':status', $derivedStatus, PDO::PARAM_STR);
    $statement->bindValue(':obligation_id', (int) $obligationId, PDO::PARAM_INT);
    $statement->execute();

    // 3. the response and the audit payload read the stored rows only
    $updated = $this->fetchObligationContext($obligationId);

    if ($updated === null) {
      throw new RuntimeException($context . ': recalculated obligation could not be read back');
    }

    return $updated;
  }

  /**
   * Resolve the effective currency of a stored pilgrim payment.
   *
   * A SAR payment stores its IDR credit in `currency = 'IDR'` and keeps the
   * foreign origin in `original_currency = 'SAR'`, so the frozen FX snapshot is
   * the authority. A row without a foreign origin is a plain IDR credit.
   *
   * @param array<string,mixed> $row `payment_transactions` row
   * @return string `IDR` or `SAR`
   */
  private function resolveStoredPaymentCurrency(array $row)
  {
    $currency = strtoupper((string) ($this->nullIfBlank($row['currency'] ?? null) ?? self::CURRENCY_IDR));
    $originalCurrency = strtoupper((string) ($this->nullIfBlank($row['original_currency'] ?? null) ?? ''));

    if ($currency === self::CURRENCY_SAR || $originalCurrency === self::CURRENCY_SAR) {
      return self::CURRENCY_SAR;
    }

    return self::CURRENCY_IDR;
  }

  /**
   * Shape one recorded payment as the contract §10.1 `transaction` block.
   *
   * Keys are `id`, `referenceNo`, `obligationId`, `userId`, `paymentItemId`,
   * `paymentItemName`, `category`, `amount`, `currency`, the four FX fields,
   * `method`, `paidAt`, `status`, `notes`, and `recordedBy`. The IDR path stores
   * no FX snapshot, so those fields emit `null`; `status` is the transaction
   * badge (`pending` for a fresh row, `corrected` for a corrected verified row),
   * never the obligation status.
   *
   * @param array<string,mixed> $row           joined `payment_transactions` row
   * @param bool                $hasCorrection `true` for the response of a correction
   * @return array<string,mixed>
   */
  private function buildRecordedJamaahPaymentPayload(array $row, $hasCorrection = false)
  {
    $originalCurrency = $this->nullIfBlank($row['original_currency']);
    $originalCurrency = $originalCurrency === null ? null : strtoupper($originalCurrency);
    $hasForeignAmount = $originalCurrency !== null;

    return [
      'id' => (int) $row['id'],
      'referenceNo' => (string) $row['reference_no'],
      'obligationId' => (int) $row['obligation_id'],
      'userId' => (int) $row['user_id'],
      'paymentItemId' => (int) $row['payment_item_id'],
      'paymentItemName' => (string) $row['payment_item_name'],
      'category' => (string) $row['payment_item_category'],
      'amount' => $this->toIdrInt($row['amount_idr'], 'recorded payment amount'),
      'currency' => self::CURRENCY_IDR,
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
      'status' => $this->normalizeTransactionStatus(
        self::STATUS_SOURCE_JAMAAH,
        $row['status'],
        $hasCorrection === true
      ),
      'notes' => $this->nullIfBlank($row['notes']),
      'recordedBy' => $this->nullIfBlank($row['recorded_by_name']),
    ];
  }

  /**
   * Shape the contract §7.2 `ObligationSummary` block from the locked context.
   *
   * A fresh payment is `pending`, so `paidAmount` still sums `verified` rows
   * only and `remainingAmount` / `status` deliberately keep their pre-payment
   * values; `verify_jamaah_payment` returns the recalculated obligation.
   *
   * @param array<string,mixed> $obligation `fetchObligationContext()` result
   * @return array<string,mixed>
   */
  private function buildObligationSummaryPayload(array $obligation)
  {
    return [
      'id' => (int) $obligation['obligationId'],
      'paymentItemId' => (int) $obligation['paymentItemId'],
      'paymentItemName' => (string) $obligation['paymentItemName'],
      'category' => (string) $obligation['paymentItemCategory'],
      'amount' => $obligation['amount'],
      'paidAmount' => $obligation['paidAmount'],
      'remainingAmount' => $obligation['remainingAmount'],
      'status' => $obligation['status'],
      'dueDate' => $obligation['dueDate'],
      'lastPaymentAt' => $obligation['lastPaidAt'],
    ];
  }
}
