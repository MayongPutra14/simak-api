<?php

/**
 * Shared Admin & Leader finance controller (read-only, role-scoped).
 *
 * Phase 2.1 scope (tasks.md §2.1): the JSON response envelope and the generic
 * server-error branch. No action is routed yet.
 *
 * Phase 2.2 scope (tasks.md §2.2): the session guard, the entrypoint role,
 * the zone/batch scope resolver, and the `capabilities` / `scope` builders.
 * Every future action must call `getFinanceContext()` before reading a payload
 * field or running a query.
 *
 * Contract rules encoded here:
 * - `data` is present on `200` only; error responses never carry partial data.
 * - `400` failures name the first offending field in `errors` (validators land
 *   in Phase 2.3).
 * - `401` covers a missing session, a wrong entrypoint role, and a leader
 *   without an assigned zone, each with its exact Indonesian message.
 * - `500` messages are generic; the cause is written to `error_log` only.
 * - Leader scope is read from the PHP session and can never be widened by the
 *   body `zone` / `batch` (contract §3).
 *
 * Reference: docs/finance-simak/admin-leader/api-contract.md §2–§4, §6, §8
 */

require_once __DIR__ . '/../api/auth.php';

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

  /** The fixed zone alphabet; no other value is a valid zone. */
  private const ZONES = ['A', 'B', 'C', 'D', 'E', 'F'];

  /** One fixed copy per role; tests and future actions must not paraphrase it. */
  private const MSG_SESSION_INVALID = 'Sesi login tidak valid, silakan login kembali.';
  private const MSG_ADMIN_ONLY = 'Endpoint ini hanya dapat diakses oleh admin.';
  private const MSG_LEADER_ONLY = 'Endpoint ini hanya dapat diakses oleh leader.';
  private const MSG_LEADER_NO_ZONE = 'Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.';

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
   * Must be the first call of every action, before any payload field is read
   * and before any query runs. The returned `scope` is the effective scope;
   * a body `zone` / `batch` is only honored for an admin.
   *
   * @param array<string,mixed> $data raw decoded request body
   * @return array{user:array<string,mixed>,role:string,capabilities:array<string,mixed>,scope:array<string,mixed>}
   */
  public function getFinanceContext($data)
  {
    // 1. the entrypoint decides which role this request may serve
    $expectedRole = $this->resolveEntrypointRole();

    // 2. the session (refreshed from `users`) is the only identity authority
    $authUser = $this->requireSessionRole($expectedRole);

    // 3. build the metadata pair shared by every 200 response
    return [
      'user' => $authUser,
      'role' => $expectedRole,
      'capabilities' => $this->buildCapabilities($expectedRole),
      'scope' => $this->buildScope($expectedRole, $authUser, is_array($data) ? $data : []),
    ];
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

  // =========================================================================
  // CAPABILITIES AND SCOPE BUILDERS (tasks.md §2.2, contract §6)
  // =========================================================================

  /**
   * Build the contract §6.1 `capabilities` block.
   *
   * `canManage` describes role entitlement only. `writeActionsEnabled` stays
   * `false` for both roles in this phase, so the shared UI hides deferred
   * write buttons even for an admin.
   *
   * @return array{role:string,canManage:bool,canViewAllZones:bool,canViewAuditLog:bool,writeActionsEnabled:bool}
   */
  private function buildCapabilities($role)
  {
    $isAdmin = $role === self::ROLE_ADMIN;

    return [
      'role' => $role,
      'canManage' => $isAdmin,
      'canViewAllZones' => $isAdmin,
      'canViewAuditLog' => $isAdmin,
      'writeActionsEnabled' => false,
    ];
  }

  /**
   * Build the effective contract §6.2 `scope` block.
   *
   * Admin: `zone` / `batch` come from the validated body (`all` default) and
   * stay unlocked. Leader: `zona` comes from the session and is locked; body
   * filters are ignored. `api/auth.php` never stores a batch, so a leader
   * reports `batch: "all"` with `batchLocked: false` (decision D3).
   *
   * @param array<string,mixed> $authUser session user
   * @param array<string,mixed> $data     raw request body
   * @return array{zone:string,batch:string,zoneLocked:bool,batchLocked:bool}
   */
  private function buildScope($role, array $authUser, array $data)
  {
    if ($role === self::ROLE_ADMIN) {
      return [
        'zone' => $this->readAdminScopeValue($data, 'zone'),
        'batch' => $this->readAdminScopeValue($data, 'batch'),
        'zoneLocked' => false,
        'batchLocked' => false,
      ];
    }

    // 1. the session zone is mandatory for a leader; blank means unassigned
    $zone = $this->trimOrNull($_SESSION['zona'] ?? ($authUser['zona'] ?? null));

    if ($zone === null) {
      $this->respond(401, 'failed', self::MSG_LEADER_NO_ZONE);
    }

    // 2. a leader batch would come from the session only, never from the body
    $batch = $this->trimOrNull($_SESSION['batch'] ?? ($authUser['batch'] ?? null));
    $batch = $batch === null ? self::FILTER_ALL : $batch;

    return [
      'zone' => $zone,
      'batch' => $batch,
      'zoneLocked' => true,
      'batchLocked' => $batch !== self::FILTER_ALL,
    ];
  }

  /**
   * Read an admin scope filter (`zone` / `batch`) with the `all` default.
   *
   * Phase 2.2 only normalizes the value to a trimmed string so downstream SQL
   * always receives a string. The strict `A`–`F` / 20-character validation and
   * the `400` envelope arrive with the Phase 2.3 validators; until then a
   * non-scalar value degrades to `all` instead of breaking the request.
   */
  private function readAdminScopeValue(array $data, $field)
  {
    if (!array_key_exists($field, $data)) {
      return self::FILTER_ALL;
    }

    $value = $data[$field];

    if (!is_string($value) && !is_int($value) && !is_float($value)) {
      return self::FILTER_ALL;
    }

    $text = $this->trimOrNull($value);

    return $text === null ? self::FILTER_ALL : $text;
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
}
