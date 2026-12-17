# SIMAK Security Update — Implementation Log

Live record of completed changes, files touched, database changes, API behavior, and test results.

---

## 2026-12-17 — Phase 1: Security Audit (Completed)

**Status:** Completed and approved by user.
**Database changes:** None.
**Files modified for audit:** None (read-only inspection).
**Files created/updated during Phase 1 close-out:** `docs/security-update/tasks.md` (Phase 1 checked off), `docs/security-update/implementation-log.md` (this log).
**Code/test evidence:** Static backend inspection only; no runtime tests executed yet.

### Current Authentication & Session Flows

- `api/login.php`: verifies `nomor_porsi` + `password` with `password_verify()`, calls `startApiSession()`, regenerates PHP session ID, stores `user_id`, `role`, `zona` in `$_SESSION`. Response returns flat profile fields under `data`; no JWT/access token or nested user object. No rate limiting or security event logging.
- `api/auth.php`: starts PHP session with cookie `lifetime=0`, `Path=/`, `HttpOnly=true`, `Secure` only when HTTPS detected (including `X-Forwarded-Proto`), `SameSite=None` on HTTPS else `Lax`. `getAuthenticatedUser()` reads `$_SESSION['user_id']` and reloads `id, nama_lengkap, role, zona` from `users` on each call.
- No logout endpoint, session revocation, backend session table, or refresh token flow exists; PHP file sessions are used.
- `api/register.php`: public registration; forces `role='user'`, hashes with `PASSWORD_BCRYPT`, no logger, no rate limiting, minimal validation (empty password allowed).
- Session storage is not MySQL-backed; PHP CLI shows `session.save_handler=files`, `session.use_strict_mode=0`.

### Identity/Role/Zone Trust Findings

- **Finance & Attendance services:** `AdminLeaderFinanceController`, `JamaahFinanceController`, and `AttendanceRecapService` resolve identity from the session and enforce role/zone; Finance ignores body `user_id` for identity.
- **`AdminController`:** no authentication or authorization checks on 17 actions; trusts payload `user_id` and `role` (including `create_user` accepting arbitrary role).
- **`LeaderController`:** no session checks; trusts payload `leader_id`, `zone`, and `zone_leader` for authorization; `create_user` accepts role/zone from payload.
- **`UserController`:** trusts payload `user_id` / `userId` for profile read/update, password change, event dashboard/events, and `submit_attendance`; only `get_my_attendance` and the four Jamaah finance actions use session identity.

### Endpoint Classification

| Entrypoint | Actions | Current Enforcement |
|---|---:|---|
| `api/admin.php` | 40 | 20 finance + 3 attendance actions use session role checks; 17 remaining actions (password, kuota, user CRUD, event CRUD, landing) have no auth |
| `api/leader.php` | 36 | 20 finance + 3 attendance actions use session role checks; 13 remaining actions (password, user CRUD, event CRUD) rely on payload `leader_id`/`zone` |
| `api/user.php` | 17 | 5 actions use session (attendance + 4 finance); 6 hadith/doa proxies are intended public; 6 user-data actions trust payload IDs |
| `api/login.php`, `api/register.php` | Public | Arbitrary-origin CORS reflection; no CSRF/rate limiting |
| `api/cron_update_event.php` | CLI/localhost only | `REMOTE_ADDR` gate; no token auth |

### Database & Configuration Readiness/Gaps

- All 12 existing tables are InnoDB. `users.id` is `int(11) signed AUTO_INCREMENT`; `role` is `enum('admin','user','leader')`; `zona` is `enum('A'..'F')`; `password` is `varchar(255)`.
- Existing FKs use signed `int(11)` user IDs; compatible with proposed `user_sessions.user_id INT(11)`.
- `user_sessions` and `refresh_token_history` do not exist yet. No account-disabled/status column exists.
- `database/schema.sql` is a phpMyAdmin dump (MariaDB 10.4.32 noted); `database/migrations.sql` is an append-only SQL log with no migration runner/version table.
- PHP `8.2.12` local (production target `8.3`), Composer `2.10.2`; no `composer.json`, `vendor/`, auto-loader, or JWT library. Extensions available: `openssl`, `hash`, `json`, `mbstring`, `curl`, `pdo`, `pdo_mysql`.
- No `.env` or `.env.example`; `.gitignore` already ignores `.env`. `api/koneksi.php` contains hardcoded local DB credentials and an external API key; `api/koneksi-example.php` has a duplicated placeholder `define`. `PDO::ATTR_EMULATE_PREPARES` is not disabled; connection failure echoes PDO error details.
- CORS duplicated per entrypoint: `admin.php`, `leader.php`, `user.php`, `login.php` reflect arbitrary `Origin` with credentials; `register.php` reflects origin or defaults to `*`. No allowlist, security headers, or HTTPS enforcement.
- Error display is suppressed in `admin.php`, `leader.php`, `user.php`; not in `login.php`, `register.php`, `cron_update_event.php`, or `koneksi.php`. Many controller catches return raw exception messages in JSON.

### Key Risks & Broken Routes Found

- **Critical Broken Access Control:** unauthenticated admin/leader/user actions can manage users/events/landing, change passwords, read/update any profile, and submit attendance for arbitrary `userId`.
- **CORS + CSRF:** arbitrary origin reflection with credentials; no CSRF tokens for cookie-authenticated operations.
- **Auth gaps:** no JWT, refresh rotation/revocation, login rate limiting, logout/session revocation, or security event logging.
- **Logging (`api/logger.php`):** logs request payloads to webroot `logs/` with no deny rule; masks only exact keys `password`, `secret`, `token`, `pin` (`newPassword`, `refreshToken`, `accessToken` not masked); logs PII; login/register not logged.
- **Uploads/XSS:** event materials validate extension allowlist, 10MB limit, sanitized/random filename; no MIME/content checks; `uploads/.htaccess` only sets CORS headers; no `nosniff`/CSP.
- **SQL:** prepared statements widely used; dynamic SQL fragments in `AttendanceRecapService` and allowlisted column maps in Admin/Leader controllers are internally controlled; explicit injection tests still needed.
- **Secrets:** hardcoded external API key in gitignored `api/koneksi.php` and Cloudinary credentials in gitignored `scripts/cleanup_cloudinary.php`; recommend rotation/centralization in Phase 2 configuration work. Values intentionally not recorded here.
- **Broken route/script:** `api/user.php` `update_user_profile` calls undefined `$adminController`; `api/cron_update_event.php` requires `__DIR__ . '/api/koneksi.php'` (wrong path); event status sync duplicated in controllers and cron.
- **Contract mismatches:** login response lacks `accessToken`/nested `user`; attendance failures return HTTP 200; admin/leader finance role-denied uses 401 instead of 403 where PRD expects 403.

### Next Step

Await user approval of the proposed Phase 2.1 (Configuration & Dependencies) file/config changes before implementation.

---

## 2026-12-17 — Phase 2.1: Environment Configuration & Dependencies (Completed)

**Status:** Completed; awaiting approval before Phase 2.2.
**Database changes:** None.

### Files created / modified

- `composer.json`, `composer.lock` (new): adds `firebase/php-jwt` `v7.3.1` and `vlucas/phpdotenv` `v5.8.1`. Firebase PHP-JWT was pinned to `^7.3` because Composer 2.10 blocks all 6.x releases (security advisory `PKSA-y2cr-5h3j-g3ys`). `vendor/` installed locally and gitignored.
- `.env.example` (new, tracked): placeholder template for `APP_ENV`, `APP_URL`, `FRONTEND_ORIGINS`, `JWT_SECRET`, `JWT_ISSUER`, `JWT_AUDIENCE`, `ACCESS_TOKEN_TTL=900`, `REFRESH_TOKEN_TTL=14400`, `COOKIE_SECURE`, `COOKIE_SAMESITE`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `AHMAD_SANUSI_API_KEY`, `AHMAD_SANUSI_BASE_URL`.
- `.env` (new, gitignored): local DB settings (`localhost:3306/simak_db`, user `root`, empty password), generated 64-hex local `JWT_SECRET`, `COOKIE_SECURE=false`, `COOKIE_SAMESITE=Lax`, local frontend origins. `AHMAD_SANUSI_API_KEY` left empty (placeholder) pending key rotation.
- `config/config.php` (new): loads Composer autoloader and `.env` via `Dotenv::createImmutable(...)->safeLoad()`; exposes read-only `simak_config()` accessor with groups `app`, `cors`, `jwt`, `cookie`, `db`, `external` and dotted lookup (`simak_config('db.host')`). Validates required keys, `JWT_SECRET` length (>= 32), `APP_ENV` allowlist, `COOKIE_SAMESITE` allowlist, positive TTLs. Config errors return a generic JSON 500 naming only the missing/invalid key, never values. No token logic included.
- `api/koneksi.php` (modified, gitignored): requires `config/config.php`; DB credentials and `AHMAD_SANUSI_API_KEY` / `AHMAD_SANUSI_BASE_URL` constants now read from config. DSN, PDO options, and error behavior unchanged.
- `api/koneksi-example.php` (modified): env-based template with the duplicated placeholder `define` removed.
- `.gitignore` (modified): `/vendor/` added; `.env` already ignored; `api/koneksi.php` remains ignored.

### Tests / verification

- `php -l` passed on `config/config.php`, `api/koneksi.php`, `api/koneksi-example.php`.
- Config-load smoke check: loaded expected `APP_ENV`, 3 CORS origins, `JWT_ISSUER`, TTLs 900/14400, cookie flags, `DB_*` values, secret length 64; dotted lookup and unknown-key fallback worked.
- Autoload smoke check: `Firebase\JWT\JWT` and `Dotenv\Dotenv` classes load (`firebase/php-jwt v7.3.1`, `vlucas/phpdotenv v5.8.1`).
- Negative validation test: short `JWT_SECRET` rejected (exit 1) with a key-only message.
- `git check-ignore` confirmed `.env`, `vendor/autoload.php`, and `api/koneksi.php` are ignored; `.env.example` is tracked.
- DB connectivity via `api/koneksi.php` not verified: local MySQL and Apache are not running (`SQLSTATE[HY000] [2002]` connection refused). Config resolved the correct DSN values; re-run a `SELECT 1` through `api/koneksi.php` after starting MySQL.
- Notes: `AHMAD_SANUSI_API_KEY` is empty in local `.env`, so hadith/doa proxy endpoints need the key set (recommend rotating the previously hardcoded key). `api/koneksi.php` still echoes the PDO exception message on DB failure (existing behavior preserved; planned for Phase 5.4).

---

## 2026-12-17 — Phase 2.2: JWT Library & Token Service (Completed)

**Status:** Completed; awaiting approval before Phase 2.3.
**Database changes:** None. Endpoints, middleware, and `login.php` untouched.

### Files created / modified

- `composer.json` (modified): added PSR-4 autoload `Simak\` → `src/`; ran `composer dump-autoload`.
- `src/Auth/TokenService.php` (new):
  - Constructor reads `jwt.secret`, `jwt.issuer`, `jwt.audience`, `jwt.access_ttl` from `config/config.php` (requires it if not loaded yet). Algorithm hardcoded to `HS256` via `Firebase\JWT\Key`.
  - `issueAccessToken(array $user, string $sessionId): string` — claims `iss`, `aud`, `sub` (int), `iat`, `nbf`, `exp` (iat + `ACCESS_TOKEN_TTL`), `jti` (32-hex random), `sid`; no role/zone claims.
  - `validateAccessToken(string $jwt): array` — `JWT::decode` with pinned HS256 key (rejects other algs, including `none`), converts library failures to `TokenException`, then explicitly verifies `iss`, `aud` (string or array), `sub` (positive int), `iat`/`nbf`/`exp` (ints), `jti` and `sid` (non-empty strings). Returns validated claims. No clock leeway (library default 0).
  - `generateRefreshToken(): string` — `bin2hex(random_bytes(32))` (64 hex chars).
  - `hashRefreshToken(string $token): string` — `hash('sha256', $token)` (64 hex chars).
  - All JWT signing/verification goes through the library; no manual crypto.
- `src/Auth/TokenException.php` (new): typed `Simak\Auth\TokenException extends \RuntimeException` for service failures. Not wired into any endpoint yet.

### Tests / verification

- `php -l` passed on `src/Auth/TokenService.php`, `src/Auth/TokenException.php`; `composer dump-autoload` succeeded.
- CLI smoke test (30 checks, all passed):
  - Round-trip: `sub=7`, `sid`, `iss`, `aud`, `exp-iat=900`, `nbf=iat`, `jti` 32-hex, header `alg=HS256`, no role/zone claims.
  - Rejections: tampered signature, tampered payload, wrong `iss`, wrong `aud`, expired token (message "Access token has expired."), HS512-alg token, `alg=none`, empty/garbage token, string `sub`, missing `sid`, missing `jti`, empty `sid` / missing user id on issue.
  - Audience array containing expected audience accepted.
  - Refresh token: 64 hex, two calls differ, SHA-256 hash deterministic/64-hex/differs per token and does not equal raw token.
- Test script kept outside the repo in the temp directory; nothing added to the project.

---

## 2026-12-17 — Phase 2.3: Database Migrations (Completed)

**Status:** Completed; awaiting approval before Phase 2.4.
**Files modified:** `database/migrations.sql` (new 2026-12-17 section appended), `database/schema.sql` (both tables added in dump sections: CREATE TABLE, Indexes, AUTO_INCREMENT, Constraints).
**No existing tables or `users` data altered.** No PHP changes.

### Database changes (applied to local `simak_db`)

Created 2 InnoDB tables (charset `utf8mb4`, collation `utf8mb4_general_ci`):

- `user_sessions`: `id BIGINT(20) AUTO_INCREMENT PK`, `user_id INT(11) NOT NULL`, `session_id VARCHAR(64) NOT NULL`, `refresh_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL`, `expires_at DATETIME NOT NULL`, `revoked_at DATETIME NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`, `last_used_at DATETIME NULL`, `user_agent VARCHAR(500) NULL`.
  - `UNIQUE KEY uq_session_id (session_id)`, `KEY idx_user_id (user_id)`, `KEY idx_expires_at (expires_at)`.
  - `CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE`.
- `refresh_token_history`: `id BIGINT(20) AUTO_INCREMENT PK`, `session_id VARCHAR(64) NOT NULL`, `token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL`, `used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`.
  - `KEY idx_session_id (session_id)`, `UNIQUE KEY uq_session_token (session_id, token_hash)`.
  - No FK, so history can outlive session rows.

**Rollback SQL** (documented in `migrations.sql` header):
```sql
DROP TABLE IF EXISTS `refresh_token_history`;
DROP TABLE IF EXISTS `user_sessions`;
```

### Tests / verification

- Live connectivity via `api/koneksi.php`: `SELECT 1` OK; server MariaDB 10.4.32; database `simak_db`; `users` engine InnoDB, `users.id` = `int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY` (180 rows) — FK-compatible.
- Migration section executed against local `simak_db`; both tables created.
- Verification queries confirmed: correct columns/types/defaults/nullability/auto_increment; `ascii`/`ascii_bin` on both hash columns; all indexes present; FK `fk_user_sessions_user` → `users(id)` with `ON DELETE CASCADE`.
- Existing 12 tables unchanged; `users` row count still 180.
- `database/schema.sql` imported cleanly into a throwaway database (`simak_schema_check_tmp`, 14 tables, `user_sessions` FK present), then dropped.

---

## 2026-12-17 — Phase 2.4: Session Validation & Rotation (Completed — Phase 2 Gate Reached)

**Status:** Completed; Phase 2 finished. Awaiting approval before Phase 3.1.
**Database changes:** None (tables from 2.3 used; test rows removed). Endpoints, `login.php`, `auth.php`, middleware untouched.

### Files created

- `src/Auth/SessionException.php` (new): typed `RuntimeException` with reason constants `invalid`, `expired`, `revoked`, `reused` and `getReason()`.
- `src/Auth/SessionService.php` (new): constructor injects `PDO` + `TokenService`; reads `jwt.refresh_ttl`. All timestamps use UTC (`UTC_TIMESTAMP()` / `gmdate`).
  - `createSession(int $userId, ?string $userAgent = null): array` — 32-hex `session_id` (`random_bytes(16)`), opaque refresh token from `TokenService`, stores only SHA-256 hash, `expires_at = now UTC + REFRESH_TOKEN_TTL` (absolute, no sliding), truncates `user_agent` to 500; returns `sessionId`, `refreshToken`, `expiresAt`.
  - `validateSession(string $sessionId): array` — joins `users` to confirm user exists; rejects missing/revoked/expired sessions with typed reasons; returns `sessionId`, `userId`, `role`, `zona`, `expiresAt`, `lastUsedAt`, `userAgent`.
  - `rotateRefreshToken(string $rawToken): array` — single transaction; `SELECT ... FOR UPDATE` on `user_sessions` by current hash; on active match inserts old hash into `refresh_token_history` (`used_at = UTC_TIMESTAMP()`), updates session hash + `last_used_at`, keeps original `expires_at`; returns new raw token, `sessionId`, `userId`, `role`, `zona`, `expiresAt`, `userAgent`. If hash is not current but found in `refresh_token_history`: inside 5-second grace window (`GRACE_WINDOW_SECONDS`) rejects with reason `reused` without revoking (duplicate/concurrent refresh); outside grace locks the session row, sets `revoked_at`, commits, and throws `reused`.
  - `revokeSession(string $sessionId): bool` — sets `revoked_at = UTC_TIMESTAMP()` only when currently null; returns true when newly revoked.

### Tests / verification

- `php -l` passed on both files; `composer dump-autoload` succeeded (70 classes).
- CLI test script (40/40 checks passed) using a disposable test user, cleaned up afterwards:
  - createSession: 32-hex session id, 64-hex refresh token, `expiresAt` ~ UTC+14400s, DB stores SHA-256 hash only (raw token absent), user agent/created_at stored, `last_used_at` null.
  - validateSession: returns userId/role/zona/session metadata; unknown/empty session → `invalid`.
  - Rotation: new different token, absolute expiry unchanged (no sliding), DB hash updated, `last_used_at` set, old hash recorded in history, new raw token not in history.
  - Grace window: immediate replay of old token → `reused`, session NOT revoked and still valid.
  - Replay outside grace (history backdated 10s): `reused` and session revoked; validation → `revoked`; rotating with current token → `revoked` with hash unchanged.
  - revokeSession: true first, false on repeat/unknown; validate after → `revoked`.
  - Expiry: backdated `expires_at` → validate and rotate both `expired`, session not revoked and hash unchanged.
  - Invalid/empty refresh token → `invalid`; invalid create user id → `invalid`.
  - User deletion cascade: session gone → validate/rotate `invalid`.
- Post-test DB state verified clean: `users=180`, `user_sessions=0`, `refresh_token_history=0`.

---

## 2026-12-17 — Phase 3.1: Login Endpoint (`POST /api/login.php`) (Completed)

**Status:** Completed; awaiting approval before Phase 3.2.
**Database changes:** None (uses `user_sessions` from 2.3; no schema or migration edits).

### Files created / modified

- `.env.example` (modified, tracked): added `COOKIE_PATH=/api` placeholder.
- `.env` (modified, gitignored): added `COOKIE_PATH=/simak_api/api` for local XAMPP path layout.
- `config/config.php` (modified): added `cookie.path` from `COOKIE_PATH` (default `/`); validation rejects paths not starting with `/`, and rejects `COOKIE_SAMESITE=None` with `COOKIE_SECURE=false`.
- `src/Auth/AuthCookie.php` (new): `Simak\Auth\AuthCookie` with `COOKIE_NAME = 'simak_refresh'`, `setRefreshToken(string)` (session cookie: no `Expires`/`Max-Age`), `clearRefreshToken()` (empty value, past `expires`, same attributes so browsers remove it), and `send()` applying env-driven `path`/`secure`/`samesite` with `httponly=true`, no `domain`. No read method yet (Phase 3.2).
- `api/login.php` (modified): integrated with `TokenService` + `SessionService` + `AuthCookie`.

### Endpoint behavior — `POST /api/login.php`

- **Accepted payloads:** JSON body or `application/x-www-form-urlencoded`/form-data with `nomor_porsi` (trimmed, non-empty string, max 50 chars) and `password` (non-empty string, max 1024 chars). `OPTIONS` preflight unchanged (200).
- **Verification:** `password_verify()` against `users.password`; unknown accounts run a fixed dummy bcrypt verify so both failure paths take similar time; `password_needs_rehash($hash, PASSWORD_DEFAULT)` rehashes and updates `users.password` (rehash failure logged via `error_log`, never blocks login).
- **Session creation:** one new independent `user_sessions` row per login (`SessionService::createSession()`, user agent stored); existing sessions are not revoked. Only the SHA-256 hash of the refresh token is stored.
- **Access token:** `TokenService::issueAccessToken()` (`HS256`, claims `iss`, `aud`, `sub`, `iat`, `nbf`, `exp` = +900s, `jti`, `sid`; no role/zone claims).
- **Legacy PHP session kept temporarily:** `startApiSession()`, `session_regenerate_id(true)`, `$_SESSION['user_id'|'role'|'zona']` set as before so unmigrated endpoints keep working. Legacy PHP session cookie settings are unchanged (`Path=/`, `HttpOnly`, `SameSite=Lax/None` by HTTPS detection).
- **Success response (HTTP 200):**
  ```json
  {
    "status": "success",
    "message": "Login berhasil",
    "data": {
      "accessToken": "<jwt>",
      "user": { "id": 1, "fullName": "...", "portionNumber": "...", "role": "user", "zone": "A", "photoUrl": null, "isCompleted": true },
      "id": 1, "fullName": "...", "portionNumber": "...", "role": "user", "zone": "A", "photoUrl": null, "isCompleted": true
    }
  }
  ```
  Nested `user` matches PRD 6.1; flat fields are duplicated temporarily for the current frontend until F2. Never returned: password, password hash, raw refresh token, session id, JWT secret.
- **Failure response (HTTP 400):** all failure modes (invalid/missing/oversized input, wrong password, unknown `nomor_porsi`, malformed JSON) return the same body `{"status":"failed","status_code":"Bad Request","message":"Nomor Porsi atau Password salah"}`. No refresh cookie is set and no session row is created. Session/token exceptions return generic HTTP 500 `Login gagal diproses` and log the reason (no values) via `error_log`.
- **Cookie behavior (success only):** `Set-Cookie: simak_refresh=<64 hex>; path=/simak_api/api; HttpOnly; SameSite=Lax` locally (`COOKIE_SECURE=false`); no `Expires`, no `Max-Age`, no `Domain`. Production must set `COOKIE_PATH` to the deployment API path and `COOKIE_SECURE=true` (required for `SameSite=None`).
- **Unchanged:** CORS header logic (still reflects request `Origin`; centralized allowlist is Phase 5), legacy `api/auth.php`, all other endpoints.

### Tests / verification

- `php -l` passed on `api/login.php`, `src/Auth/AuthCookie.php`, `config/config.php`; `composer dump-autoload` regenerated autoload (71 classes).
- Config CLI checks: `cookie.path=/simak_api/api`, `secure=false`, `samesite=Lax`; `COOKIE_PATH=bad` rejected (exit 1); `COOKIE_SAMESITE=None` + `COOKIE_SECURE=false` rejected (exit 1).
- HTTP smoke suite against `http://localhost/simak_api/api/login.php` with a disposable test user (34/34 checks passed, cleaned up; DB back to `users=180`, `user_sessions=0`, `refresh_token_history=0`):
  - valid JSON login → 200, success envelope, 3-part JWT, nested `user` + flat aliases, no `password`/`refreshToken`/hash strings in body;
  - `simak_refresh` cookie: 64 hex, `HttpOnly`, `SameSite=Lax`, `Path=/simak_api/api`, no `Expires`/`Max-Age`, no `Secure` locally, no `Domain`; `PHPSESSID` still set;
  - JWT claims: `sub` = test user id, 32-hex `sid`, `exp-iat=900`, no role/zone; validates via `TokenService::validateAccessToken()`;
  - `user_sessions` row: `refresh_token_hash` = SHA-256 of cookie token (not raw), `TIMESTAMPDIFF(created_at, expires_at)=14400`, `revoked_at` NULL;
  - wrong password and unknown `nomor_porsi` → identical 400 bodies, no `simak_refresh` cookie, no new session row;
  - invalid inputs (empty, missing, array types, 51-char nomor, 1025-char password, malformed JSON) → identical generic 400, no 500s;
  - form-encoded login succeeds and creates its own session;
  - repeated logins for one account → 4 distinct sessions, all active (`revoked_at` NULL);
  - legacy session: `GET /api/user.php?action=get_my_attendance` with the login's `PHPSESSID` → `status: success`; without cookie → `status: failed`.
- Rehash test: user seeded with bcrypt cost 4 logged in → hash upgraded to cost 10, password still verifies, response contains no hash; second login with current cost leaves hash unchanged; leading/trailing spaces in `nomor_porsi` trimmed. (DB left clean: `users=180`, `user_sessions=0`, `refresh_token_history=0`.)
- Test scripts kept in the external temp directory; nothing added to the project.
- Note: login response emits two `PHPSESSID` `Set-Cookie` headers (pre-regeneration and post-regeneration) — pre-existing behavior of `session_start()` + `session_regenerate_id(true)`, browsers apply the last value.

---

## 2026-12-17 — Phase 3.2: Refresh Endpoint (`POST /api/refresh.php`) (Completed)

**Status:** Completed; awaiting approval before Phase 3.3.
**Database changes:** None (uses existing `user_sessions` / `refresh_token_history`; no schema or migration edits).

### Files created / modified

- `src/Auth/AuthCookie.php` (modified): added `getRefreshToken(): ?string` — reads only `$_COOKIE['simak_refresh']`, returns null for missing/empty/non-string values.
- `api/refresh.php` (new): refresh endpoint; no legacy PHP session started, body ignored.

### Endpoint behavior — `POST /api/refresh.php`

- **Method:** `OPTIONS` → 200 preflight; `POST` allowed; any other method → HTTP 405 `{"status":"failed","status_code":"Method Not Allowed","message":"Metode tidak diizinkan"}` with `Allow: POST, OPTIONS` (checked before DB/config load).
- **Input:** refresh token read **only** from the `simak_refresh` cookie via `AuthCookie::getRefreshToken()`. Tokens supplied in JSON body, form body, or query string without the cookie are ignored and rejected as missing.
- **Processing:** `SessionService::rotateRefreshToken()` validates active/non-expired session and user existence, swaps the refresh hash atomically, records the old hash in `refresh_token_history`, and detects reuse (inside ~5s grace window → `reused` without revoking; outside → session revoked). On success, `TokenService::issueAccessToken(['id' => userId], sessionId)` mints a new 15-minute JWT from the rotated row's fresh `userId`/`sessionId` (no role/zone claims).
- **Success response (HTTP 200):**
  ```json
  {
    "status": "success",
    "message": "Token refreshed successfully",
    "data": { "accessToken": "<new_jwt_access_token>" }
  }
  ```
  Never includes refresh token, session id, password, or hash.
- **Success cookie:** rotated raw token set via `AuthCookie::setRefreshToken()`: `Set-Cookie: simak_refresh=<new 64 hex>; path=/simak_api/api; HttpOnly; SameSite=Lax` locally — no `Expires`/`Max-Age`, no `Domain`.
- **Failure response (HTTP 401):** `invalid`, `expired`, `revoked`, `reused`, malformed token, or missing cookie all return the identical body `{"status":"failed","status_code":"Unauthorized","message":"Sesi tidak valid atau telah berakhir. Silakan login kembali."}` and clear the cookie via `AuthCookie::clearRefreshToken()` (empty/deleted value, past `expires`, same path/attributes). Only the `SessionException` reason constant is written to `error_log` (no token values).
- **Unexpected failure (HTTP 500):** DB/token-minting exceptions return generic `Refresh gagal diproses`, reason logged, cookie not cleared.
- **CSRF behavior:** not yet implemented — `refresh.php` currently relies on cookie attributes only. CSRF token binding/validation for refresh (and logout) is scheduled in Phase 3.5; documented here as pending.
- **Unchanged:** CORS origin reflection (centralized in Phase 5), legacy PHP session behavior, `login.php`.

### Tests / verification

- `php -l` passed on `api/refresh.php` and `src/Auth/AuthCookie.php`.
- HTTP suite against `http://localhost/simak_api/api/refresh.php` with a disposable test user (30/30 checks passed; cleanup left `users=180`, `user_sessions=0`, `refresh_token_history=0`):
  - valid rotation → 200 with PRD shape, new 64-hex cookie with correct attributes and no Expires/Max-Age, new JWT (`sub`/`sid` match, `exp-iat=900`, no role/zona, validates via `TokenService`), no secrets in body; DB hash = SHA-256(new), old hash in history, `expires_at` unchanged (no sliding), `last_used_at` set;
  - old token replay inside grace → 401 generic + cookie cleared, session not revoked and hash unchanged; new token still rotates successfully;
  - old token replay outside grace (history backdated 10s) → 401 + cookie cleared, session revoked; latest token then → 401 + clear;
  - expired session (backdated `expires_at`) → 401 + cookie cleared, session not revoked, hash unchanged;
  - revoked session → 401 + cookie cleared;
  - missing cookie, garbage cookie, token only in JSON / query / form → 401 + cookie cleared; the untouched session remained active and usable;
  - `GET`/`PUT` → 405 with `Allow: POST` and no cookie change; `OPTIONS` → 200 preflight;
  - consecutive rotations with the latest token succeed with the same `sid`.
- Test script kept in the external temp directory; nothing added to the project.

---

## 2026-12-17 — Phase 3.3: Logout (`POST /api/logout.php`) & Check Authentication (`GET /api/check-auth.php`) (Completed)

**Status:** Completed; awaiting approval before Phase 3.5.
**Database changes:** None.

### Files created / modified

- `src/Auth/SessionService.php` (modified): added `revokeByRefreshToken(string $rawToken): bool` — hashes the raw token and sets `revoked_at = UTC_TIMESTAMP()` on the matching active session; returns true when newly revoked.
- `api/logout.php` (new): POST only (`OPTIONS` 200 preflight, other methods 405 + `Allow: POST, OPTIONS`); revokes session by `simak_refresh` cookie hash, clears `simak_refresh` via `AuthCookie::clearRefreshToken()`, destroys the legacy PHP session (and clears `PHPSESSID`) when that cookie is present; always returns HTTP 200 `{"status":"success","message":"Logout berhasil"}` (idempotent; DB errors logged via `error_log`, cookie still cleared).
- `api/check-auth.php` (new): GET only (`OPTIONS` 200, other methods 405 + `Allow: GET, OPTIONS`); reads `Authorization: Bearer <token>` (`HTTP_AUTHORIZATION` / `REDIRECT_HTTP_AUTHORIZATION` / `getallheaders()` fallback), validates JWT via `TokenService::validateAccessToken()`, validates active session via `SessionService::validateSession(sid)`, requires session `userId === sub`, then loads fresh profile/role/zone from `users`.
- Filename follows `tasks.md` / PRD 6.4 (`check-auth.php`, hyphenated).

### Endpoint behavior — `POST /api/logout.php`

- **Payload:** none; the session is identified solely from the `simak_refresh` cookie.
- **Success response (HTTP 200):** `{"status":"success","message":"Logout berhasil"}` — returned with or without cookies, and even when the Access Token is expired/absent (logout never validates the JWT).
- **Cookie behavior:** clears `simak_refresh` (empty/deleted value, past `expires`, `HttpOnly`, `Path=/simak_api/api`); when `PHPSESSID` is sent, clears it (`Path=/`) and destroys the PHP session.
- **CSRF behavior:** pending Phase 3.5, same as refresh/login.

### Endpoint behavior — `GET /api/check-auth.php`

- **Input:** `Authorization: Bearer <jwt>` only; query/body ignored.
- **Success response (HTTP 200):** `{"status":"success","authenticated":true,"data":{"id":..,"fullName":..,"portionNumber":..,"role":..,"zone":..,"photoUrl":..,"isCompleted":..}}` — profile and role/zone always read fresh from MySQL (role/zone are not trusted from frontend or token).
- **Failure response (HTTP 401):** missing/malformed header, invalid/expired/tampered JWT, wrong `iss`/`aud`, unknown/expired/revoked session, subject/session mismatch, or missing user → identical generic body `{"status":"failed","authenticated":false,"status_code":"Unauthorized","message":"Sesi tidak valid atau telah berakhir. Silakan login kembali."}`. Cookie is not cleared (no side effects).
- **Unexpected failure (HTTP 500):** generic `Gagal memeriksa sesi`, logged via `error_log` (no token values).

### Tests / verification

- `php -l` passed on `src/Auth/SessionService.php`, `api/logout.php`, `api/check-auth.php`.
- HTTP suite against local Apache/MySQL with a disposable user (33/33 checks passed; cleanup left `users=180`, `user_sessions=0`, `refresh_token_history=0`):
  - check-auth valid Bearer → 200 with PRD shape; profile/zone/is_completed changed in DB are reflected immediately (fresh DB read); no password/hash/token/sid/cookie in response;
  - 401 generic for: no header, Basic scheme, garbage token, tampered signature, expired JWT, wrong issuer, wrong audience, unknown session, subject mismatch, revoked session, expired session; no `Set-Cookie`;
  - `POST` → 405 with `Allow: GET`; `OPTIONS` → 200;
  - logout with refresh + PHPSESSID → 200, both cookies cleared, DB session revoked, subsequent check-auth/refresh rejected, legacy session destroyed;
  - logout without cookies → 200 + refresh cookie cleared; garbage token → 200 + cleared; expired-access + valid refresh → 200 and session revoked; legacy-only cookie → cleared/destroyed without touching token session;
  - `GET` logout → 405 with `Allow: POST`; `OPTIONS` → 200.
- Test script kept in the external temp directory; nothing added to the project.

---

## 2026-12-17 — Phase 3.5 (CSRF) & Phase 3.6 (Login Rate Limiting) (Completed — Phase 3 Gate Reached)

**Status:** Completed; Phase 3 finished. Awaiting approval before Phase 4.
**Database changes:** new table `login_rate_limits` (no existing tables altered).

### Files created / modified

- `database/migrations.sql` (modified): appended 2026-12-17 migration for `login_rate_limits`.
- `database/schema.sql` (modified): added `login_rate_limits` table structure + indexes.
- `src/Auth/CsrfService.php` (new): signed double-submit CSRF tokens — `issue()` returns `<32-hex nonce>.<HMAC-SHA256('csrf:'.nonce, JWT_SECRET)>` and sets `simak_csrf` cookie (non-HttpOnly by design, `Secure`/`SameSite`/`Path` from config, session cookie); `verify()` requires `X-CSRF-Token` header matching the cookie via `hash_equals`, valid HMAC, and `Origin`/`Referer` matching `FRONTEND_ORIGINS` (all present candidates must match; missing both rejected); `clearCookie()`.
- `src/Auth/RateLimitService.php` (new): DB-backed account + IP throttling with UTC timestamps, hashed identifiers, transactional `FOR UPDATE` upsert.
- `api/login.php` (modified): issues CSRF token (`data.csrfToken` + `simak_csrf` cookie) on success; enforces rate limiting before credential check; records failures for unknown account and wrong password; resets account row on success.
- `api/refresh.php` (modified): validates CSRF before touching the refresh token (rejected requests never rotate/revoke); success response adds `data.csrfToken` and re-issues `simak_csrf`; failure clears both `simak_refresh` and `simak_csrf`.
- `api/logout.php` (modified): validates CSRF before revoking/destroying anything; CSRF failure → `401` generic `Permintaan tidak valid` with no cookie cleared and no revocation; success clears `simak_refresh`, `simak_csrf`, and legacy `PHPSESSID` session.
- `api/login.php`, `refresh.php`, `logout.php`: `Access-Control-Allow-Headers` on refresh/logout now includes `X-CSRF-Token`.

### Database change (applied to local `simak_db`)

```sql
CREATE TABLE `login_rate_limits` (
  `scope` enum('account','ip') NOT NULL,
  `identifier_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `failed_count` int(11) NOT NULL DEFAULT 0,
  `block_count` int(11) NOT NULL DEFAULT 0,
  `window_started_at` datetime NOT NULL,
  `blocked_until` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`scope`,`identifier_hash`),
  KEY `idx_blocked_until` (`blocked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

Rollback: `DROP TABLE IF EXISTS `login_rate_limits`;`. No user FK (unknown accounts must be throttled too); identifiers stored only as `SHA-256('account:' . lowercase(trim(nomor_porsi)))` / `SHA-256('ip:' . REMOTE_ADDR)`.

### CSRF behavior

- Mechanism: signed double-submit cookie (PRD §3.5 allowed alternative to a server-stored synchronizer token); token is not stored in DB and is not directly tied to a session row, but requires the readable `simak_csrf` cookie plus the matching `X-CSRF-Token` header and a trusted origin. Frontend must keep the token from login/refresh responses in memory and send it on refresh/logout.
- Same-site: `COOKIE_SAMESITE=Lax`; cross-site: `COOKIE_SAMESITE=None` + `COOKIE_SECURE=true` (enforced by config validation); custom header + CORS allowlist (`FRONTEND_ORIGINS`) work in both.
- `simak_csrf` cookie: Path `COOKIE_PATH` (`/simak_api/api` local), `HttpOnly=false` (must be readable), `SameSite`/`Secure` from config, no `Expires`/`Max-Age`.
- Rotation: new CSRF token issued on every login and successful refresh; cleared on refresh failure and logout.

### Rate limiting behavior

- Limits: 5 failed attempts per account or 15 per IP within a 15-minute window.
- Blocking: temporary block starts at 30s per scope, doubles per consecutive block, capped at 900s (15 min) via `min()`; never permanent. `block_count` decays after 24h without activity. Window/counter reset after 900s.
- Response when blocked: HTTP `429` with `Retry-After` header and generic body `{"status":"failed","status_code":"Too Many Requests","message":"Terlalu banyak percobaan login. Silakan coba lagi nanti."}` — same for existing/unknown accounts, and checked before password verification. Unblocked failures keep the existing generic `400` body.
- Multi-instance: state lives in MySQL (`login_rate_limits`), no per-process state.
- Logging: `error_log` records `[login] failed authentication attempt`, `[refresh] csrf rejected`, `[logout] csrf rejected`, and limiter storage errors; no credentials, tokens, IPs, or account numbers.

### Phase 3 results summary

- 3.1 login, 3.2 refresh, 3.3 logout, 3.4 check-auth, 3.5 CSRF, 3.6 rate limiting all implemented and smoke-tested against local Apache/MySQL.
- No legacy `api/auth.php` behavior removed; legacy PHP session still issued by login and destroyed by logout.

### Tests / verification

- `php -l` passed on `src/Auth/CsrfService.php`, `src/Auth/RateLimitService.php`, `api/login.php`, `api/refresh.php`, `api/logout.php`; `composer dump-autoload` (73 classes).
- `database/schema.sql` imported cleanly into throwaway DB `simak_schema_check_tmp` (15 tables, `login_rate_limits` structure/indexes verified), then dropped.
- Combined HTTP suite (35/35 checks passed): login returns `csrfToken` + readable `simak_csrf` cookie; refresh rejects missing/wrong/mismatched token, untrusted/missing origin with `401` + clears both cookies and does not rotate/revoke session; valid refresh rotates and returns new `csrfToken`; Referer-only trusted origin accepted; logout rejects bad CSRF with `401` and no revocation/clear; valid logout clears both cookies and revokes session; login failure counter reset on success; 5 account failures → `429` even with correct password; unknown account throttled identically; escalation 30s → 60s → cap 900s; block expiry allows login; IP throttle after 15 failures across accounts; only 64-hex hashes stored, no raw account/IP/password values.
- Regression: Phase 3.1 login suite re-run after changes (34/34 passed).
- Post-test state clean: `users=180`, `user_sessions=0`, `refresh_token_history=0`, `login_rate_limits=0`; test script kept in external temp directory.

---

## 2026-12-17 — Phase 4: Central Authentication Middleware & Endpoint Migration (Completed)

**Status:** Completed; paused for approval before Phase 5.
**Database changes:** None. No schema/table/column changes and no `database/migrations.sql` or `database/schema.sql` edits.

### Files created / modified

- `src/Auth/AuthMiddleware.php` (new): centralized auth middleware. Reads `Authorization: Bearer <token>` (including `getallheaders()` fallback), validates JWT via `TokenService::validateAccessToken()`, validates active session via `SessionService::validateSession($claims['sid'])`, enforces `session.userId === claims.sub`, and loads fresh `users` data (`id`, `nama_lengkap`, `nomor_porsi`, `role`, `zona`, `gambar`, `is_completed`). Context keys: `userId`, `fullName`, `portionNumber`, `role`, `zone`, `sessionId` (`null` for legacy), `photoUrl`, `isCompleted`. Provides `current()`, `authenticate()`, `requireAuth()` (401), `requireRole()` (403), `requireLeaderZone()` (403), `reject()`.
- `api/middleware.php` (new): shared entrypoint bootstrap loading `config/config.php` (autoload/config), `api/logger.php`, and `api/auth.php` without changing entrypoint response/CORS contracts.
- `api/auth.php` (modified): compatibility shim; `startApiSession()` retained for legacy login/logout transition; `getAuthenticatedUser(PDO $conn)` now delegates to `AuthMiddleware::authenticate()` and returns the legacy `id`/`nama_lengkap`/`role`/`zona` shape.
- `config/config.php` (modified): added `auth.legacy_session_fallback` from `AUTH_LEGACY_SESSION_FALLBACK` (default `false`).
- `.env` (local, gitignored; modified): `AUTH_LEGACY_SESSION_FALLBACK=true` for Phases 4–7 transition.
- `.env.example` (modified): documented `AUTH_LEGACY_SESSION_FALLBACK=false`.
- `api/admin.php` (modified): shared bootstrap; all admin actions guarded by middleware with `requireRole('admin')` before payload routing.
- `api/leader.php` (modified): shared bootstrap; all leader actions guarded by middleware with `requireLeaderZone()` before payload routing.
- `api/user.php` (modified): shared bootstrap; public allowlist (`search_hadith`, `get_hadith_books`, `get_hadith_by_books`, `search_doa_by_query`, `get_doa_categories`, `get_doa_by_category`, `get_exchange_rate`) stays open; all other actions require role `user`. Fixed `update_user_profile` to call `$userController->updateUserProfile($requestData)` instead of undefined `$adminController`.
- `api/cron_update_event.php` (modified): fixed wrong require path `__DIR__ . '/api/koneksi.php'` → `__DIR__ . '/koneksi.php'`; CLI/localhost gate unchanged, no middleware.
- `controllers/AdminController.php` (modified): `updatePassword()` identity from `AuthMiddleware::current()` instead of payload `user_id`; defensive 401 if context missing/wrong role.
- `controllers/LeaderController.php` (modified): identity/zone from middleware context via private `authContext()`/`authZone()`; removed payload `leader_id`/`zone`/`zone_leader` for caller identity in `createUser`, `getUsers`, `getUserDetail`, `updateUserProfile`, `editUsers`, `updateDocument`, `deleteUser`, `getEvents`, `getEventDetail`, `updateEvent`, `deleteEvent`, `updatePassword`; `createUser` now forces `role='user'` and zone from auth context; cross-zone/role/zone-missing denials use 403. Event target zone remains a validated business field, and `updateEvent` still enforces the existing event zone matches the leader zone.
- `controllers/UserController.php` (modified): private `authContext()`; identity for `updatePassword`, `getProfile`, `updateUserProfile`, `getDashboardEvent`, `getEvents`, `getMyAttendance`, `submitAttendance` comes from middleware; claimed `user_id`/`userId` mismatch in profile/attendance/submit flows returns 403; `get_event_dashboard`/`get_events` ignore body/GET identity and use authenticated user; `get_my_attendance` returns 401/403 instead of legacy 200+failed.
- `controllers/JamaahFinanceController.php` (modified): `requireJamaahSession()` uses middleware-backed bridge; 401 missing auth, 403 non-jamaah role; `getExchangeRate` public (no auth); comments updated.
- `controllers/AttendanceRecapService.php` (modified): `resolveScope()` uses middleware directly (401 missing/invalid auth, 403 wrong role/leader without zone, 500 unexpected); out-of-zone event detail/history denials now HTTP 403 instead of 200+failed; response helper accepts status code; comments updated.
- `controllers/AdminLeaderFinanceController.php` (modified): `requireSessionRole()` uses middleware-backed bridge; wrong role, leader without zone, cross-zone detail/target, and admin-only action on `leader.php` now return 403; removed direct `$_SESSION` reads in `buildScope()` and uses verified context only.
- Contract docs updated to match Phase 4 status rules (`401` authentication, `403` authorization) and Bearer auth/temporary legacy fallback: `docs/finance-simak/admin_only/api-contract.md`, `docs/finance-simak/admin-leader/api-contract.md`, `docs/finance-simak/jamaah/api-contract.md`, `docs/api-contract-attendance.md`, `docs/api-contract-admin-leader-attendance.md`.
- `docs/security-update/tasks.md` (modified): Phase 4 checkboxes checked.

### Auth middleware behavior

- **Bearer path:** `Authorization: Bearer <JWT>` is validated for signature/algorithm/claims (`iss`, `aud`, `sub`, `iat`, `nbf`, `exp`, `jti`, `sid`); active session must exist and not be expired/revoked; session user must match JWT `sub`; fresh role/zone/profile are always read from `users`. Never trusts payload role/zone/identity.
- **Temporary legacy fallback:** only when `AUTH_LEGACY_SESSION_FALLBACK=true`, **no** `Authorization` header is present, and a valid legacy `$_SESSION['user_id']` exists; role/zone are refreshed from `users`. Any `Authorization` header (even malformed/non-Bearer or invalid Bearer) is authoritative and never falls back to `PHPSESSID`.
- **Rejections:** HTTP `401` `{"status":"failed","status_code":"Unauthorized","message":"Sesi login tidak valid, silakan login kembali."}` for missing/invalid/expired/revoked authentication; HTTP `403` `{"status":"failed","status_code":"Forbidden","message":"<Indonesian denial>"}` for authenticated-but-not-authorized role/zone/ownership/action denials. Unexpected middleware failures return generic 500. Error logs record reasons/category only, never raw tokens/secrets.

### Endpoint / action migration summary

| Entrypoint | Protection | Identity source after migration | Payload identity handling |
| ---------- | ---------- | ------------------------------- | ------------------------- |
| `api/admin.php` | All actions require role `admin` | Middleware context/fresh `users` row | `update_password` ignores payload `user_id`; admin target `user_id` remains target selection for admin user-management actions |
| `api/leader.php` | All actions require role `leader` + assigned zone | Middleware context/fresh `users` row | Payload `leader_id`, `zone`, `zone_leader` ignored for caller identity/authorization; `create_user` forces role `user` and zone from context |
| `api/user.php` | Public: `search_hadith`, `get_hadith_books`, `get_hadith_by_books`, `search_doa_by_query`, `get_doa_categories`, `get_doa_by_category`, `get_exchange_rate`. Protected: all other actions require role `user`. | Middleware context/fresh `users` row | `update_password`, `get_profile`, `update_user_profile`, `get_my_attendance`, `submit_attendance`, `get_event_dashboard`, `get_events` use authenticated user; mismatched claimed identity returns 403 where checked, otherwise payload identity is ignored. `update_user_profile` now works through `UserController`. |
| Finance/Attendance controllers | Role/zone/ownership middleware-backed guards | Middleware context/fresh `users` row | Cross-zone, wrong-role, cross-user, leader-no-zone and admin-only-action denials now HTTP 403; ordinary validation/application failures unchanged |
| `api/login.php`, `refresh.php`, `logout.php`, `check-auth.php`, `register.php` | Audited, no Phase 4 changes required | Existing Phase 3 JWT/refresh/session logic (login still sets legacy `$_SESSION` fields temporarily for transition) | No payload identity trust added |
| `api/cron_update_event.php` | CLI/localhost gate unchanged | No auth middleware (cron) | Path fixed; event status sync unchanged |

### Status-code changes from legacy contracts

- Role/zone/ownership/admin-only-action denials previously returned `401` in finance/attendance controllers (or `200` + `status:"failed"` in attendance services) now return HTTP `403`; missing/invalid authentication remains HTTP `401`.
- `JamaahFinanceController`: non-jamaah role on protected finance actions changed `401` → `403`.
- `AttendanceRecapService`: auth failures `401`/`403`; cross-zone event detail/history `403`; other application failures remain `200` + `status:"failed"`.
- `UserController::get_my_attendance`: auth/role/ownership failures changed from HTTP `200` + `status:"failed"` to `401`/`403`.
- `get_exchange_rate` became public per approved Decision 4.

### Verification

- `php -l` passed on all changed/created PHP files: `src/Auth/AuthMiddleware.php`, `api/middleware.php`, `api/auth.php`, `api/admin.php`, `api/leader.php`, `api/user.php`, `api/cron_update_event.php`, `config/config.php`, `controllers/AdminController.php`, `controllers/LeaderController.php`, `controllers/UserController.php`, `controllers/JamaahFinanceController.php`, `controllers/AttendanceRecapService.php`, `controllers/AdminLeaderFinanceController.php`.
- `composer dump-autoload -o` succeeded (74 classes).
- Live HTTP suite against local Apache (`http://localhost/simak_api/api`) with synthetic temporary test users (external temp script, not committed): **75/75 checks passed**.
  - **401 checks:** no token on admin/leader/user protected actions, garbage Bearer, tampered signature, expired JWT, wrong issuer, wrong audience, subject/session mismatch, revoked session after logout, malformed/non-Bearer Authorization header with valid legacy jar, legacy-only session when flag off.
  - **403 checks:** jamaah/leader on `admin.php`, jamaah/admin on `leader.php`, admin on `user.php` protected action, leader without zone, leader cross-zone user detail/edit, jamaah cross-user `get_my_attendance` / `update_user_profile` / `submit_attendance`, admin/leader on jamaah finance, jamaah on admin finance, leader admin-only finance action, leader cross-zone attendance event detail/history.
  - **Success/regression checks:** admin/leader `get_users_list`, `get_finance_overview`, `get_attendance_recap`, `get_event_attendance_detail`; leader `create_user` forced `role='user'` with server zone; admin/leader/jamaah `update_password` changed only authenticated self and ignored payload target; `get_profile` returned authenticated user only; `update_user_profile` self and admin target; `get_event_dashboard`/`get_events`; jamaah finance summary; public hadith/doa/exchange-rate actions not 401/403; `check-auth.php` valid Bearer 200 and missing token 401; legacy fallback accepted admin PHPSESSID with flag on and rejected jamaah with 403; legacy-only rejected 401 with flag off while Bearer still works 200; `cron_update_event.php` CLI completed without path error.
- Post-test DB cleaned: `users=180`, `user_sessions=0`, `refresh_token_history=0`, `login_rate_limits=0`, zero temporary test users/rows remaining; `.env` restored to original local value (`AUTH_LEGACY_SESSION_FALLBACK=true`); no secrets/tokens recorded in this log.

---

## 2026-12-17 — Phase 5.1: CORS & HTTP Security Headers (Completed)

**Status:** Completed; awaiting approval before Phase 5.2.
**Database changes:** None. No schema, table, data, migration, or config file changes.

### Files created / modified

- `src/Http/HttpSecurity.php` (new): centralized HTTP security handler.
  - Uses `cors.origins` from `FRONTEND_ORIGINS` as the exact-match origin allowlist.
  - `OPTIONS` preflight for allowed origins returns `200` with restricted `Access-Control-Allow-Methods` and `Access-Control-Allow-Headers`; requests with an untrusted `Origin` return `403` JSON with no `Access-Control-Allow-*` approval headers.
  - Sets `Vary: Origin`; sends `Access-Control-Allow-Origin` and `Access-Control-Allow-Credentials: true` only for allowed origins.
  - Sets `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'`, and `X-Frame-Options: DENY`.
  - Sends `Strict-Transport-Security: max-age=31536000; includeSubDomains` only when `APP_ENV=production` over HTTPS (detected via HTTPS server vars/port/`X-Forwarded-Proto`).
  - Enforces HTTPS in production for authentication profiles (`login`, `register`, `refresh`, `logout`, `check-auth`) with generic `403` JSON; local/development unchanged.
- `api/http.php` (new): shared entrypoint bootstrap that loads `config/config.php` and calls `HttpSecurity::apply()` for the selected profile.
- `api/admin.php`, `api/leader.php`, `api/user.php` (modified): replaced per-file reflected CORS/preflight blocks with profile `api`; allowed methods `GET, POST, OPTIONS`; headers `Content-Type, Authorization, X-Requested-With`; content-type `application/json; charset=UTF-8`.
- `api/login.php`, `api/register.php` (modified): replaced CORS/preflight blocks with profile `login` / `register`; allowed methods `POST, GET, OPTIONS`; headers `Content-Type, Authorization, X-Requested-With`; content-type `application/json`.
- `api/refresh.php`, `api/logout.php` (modified): replaced CORS/preflight blocks with profiles `refresh` / `logout`; allowed methods `POST, OPTIONS`; headers `Content-Type, Authorization, X-Requested-With, X-CSRF-Token`; content-type `application/json`.
- `api/check-auth.php` (modified): replaced CORS/preflight block with profile `check-auth`; allowed methods `GET, OPTIONS`; headers `Content-Type, Authorization, X-Requested-With`; content-type `application/json`.
- `api/cron_update_event.php`: unchanged (CLI/localhost only, not a browser API endpoint).

### Behavior summary

- Existing response bodies, status codes, JSON contracts, role boundaries, CSRF checks, cookies, and temporary `AUTH_LEGACY_SESSION_FALLBACK` behavior are preserved for trusted/no-Origin requests.
- Requests with an allowlisted `Origin` receive exact-origin CORS headers; requests with an untrusted `Origin` (including preflight) are rejected with HTTP `403` `{"status":"failed","status_code":"Forbidden","message":"Origin tidak diizinkan."}`.
- Requests without an `Origin` header remain accepted and receive no `Access-Control-Allow-*` headers; `OPTIONS` without `Origin` still returns `200`.
- Security headers are emitted on normal responses, errors (`401`/`405`), rejections, and preflight responses.
- Local/development requests emit no HSTS; production HTTPS responses emit HSTS. Production plain-HTTP requests to authentication endpoints are rejected before body/session processing.

### Tests / verification

- `php -l` passed on all 10 new/modified PHP files (`src/Http/HttpSecurity.php`, `api/http.php`, `api/admin.php`, `api/leader.php`, `api/user.php`, `api/login.php`, `api/refresh.php`, `api/logout.php`, `api/check-auth.php`, `api/register.php`).
- `composer dump-autoload -o` succeeded (75 classes).
- Live HTTP checks against local Apache/MySQL (`http://localhost/simak_api/api`):
  - All 8 HTTP entrypoints: allowed-origin preflight returned `200` with exact `Access-Control-Allow-Origin: http://localhost:5173`, `Access-Control-Allow-Credentials: true`, `Vary: Origin`, expected restricted `Access-Control-Allow-Methods`/`Access-Control-Allow-Headers`, and all security headers.
  - All 8 entrypoints: untrusted origin (`https://evil.example`) returned `403` JSON with `Vary: Origin` and no `Access-Control-Allow-*` headers.
  - `check-auth.php` with allowed origin and no token returned `401`, preserved response body, and included CORS/security headers; without `Origin` returned `401` with no `Access-Control-Allow-*` headers.
  - `refresh.php` `GET` with allowed origin returned `405` with `Allow: POST, OPTIONS`, CORS/security headers; `POST` without CSRF returned generic `401` and cleared `simak_refresh`/`simak_csrf` cookies as before.
  - `logout.php` without CSRF returned generic `401`; `login.php` empty JSON payload returned generic `400`; both preserved existing response shapes.
  - `OPTIONS` without `Origin` returned `200`.
  - No `Strict-Transport-Security` header emitted locally (`APP_ENV=local`).
- Production behavior simulation (temporary external router setting `APP_ENV=production`, not committed):
  - Plain HTTP `check-auth.php` returned `403` HTTPS-required JSON.
  - HTTPS-detected request (`X-Forwarded-Proto: https`) returned normal `401` and included `Strict-Transport-Security: max-age=31536000; includeSubDomains`.
- Post-test cleanup: temporary external test files removed; no database rows or project files beyond the listed Phase 5.1 changes modified.

---

## 2026-12-17 — Phase 5.2: SQL Injection & Input Validation (Completed)

**Status:** Completed; awaiting approval before 5.3 close-out / Phase 5 gate.
**Database changes:** None. No schema, table, data, migration, or config file changes.

### Audit result

- Every controller query is a PDO prepared statement. No user input is concatenated into SQL.
- Dynamic identifiers come from hard-coded maps/constants only (`$columnMap`, `$docColumnMap`, `$statusExpr`, `AUDIT_*` constants, named placeholders built in `AdminLeaderFinanceController`).
- No request-controlled column names or sort directions exist; `ORDER BY` clauses are fixed strings.
- `AttendanceRecapService` interpolated `LIMIT`/`OFFSET` from integer values; now cast explicitly at the sink as defense in depth.

### Files modified

- `controllers/AttendanceRecapService.php`: three paginated queries now use `LIMIT " . (int) $perPage . " OFFSET " . (int) $offset`. Output unchanged.
- `controllers/AdminController.php` (`updateEvent`): `event_id` validated as int; `category`, `zone` (`A`–`F`/`umum`), and `status` validated against enum allowlists (invalid values return `400`); `timeStart`/`timeEnd` rejected when unparsable; latitude/longitude cast to float. Valid payloads behave as before.
- `api/admin.php`, `api/leader.php`, `api/user.php`: decoded JSON is used only when it is an array; scalar/malformed JSON falls back to `$_POST` (existing fallback).
- `api/register.php`: array guard; string type/length checks; rejects empty password and `nomor_porsi` over 50 chars or password over 1024 chars with `400`. Valid registration unchanged (`PASSWORD_BCRYPT`, role forced to `user`).
- `api/logger.php`: scalar JSON payloads are no longer passed to `array_walk_recursive()` (previously caused an empty HTTP 500). Scalar payloads fall back to `$_POST`.

### Tests / verification

- `php -l` passed on all changed files; `composer dump-autoload -o` (76 classes).
- Live HTTP suite against local Apache/MySQL with disposable admin, leader, and jamaah users (external temp script, not committed): **38/38 checks passed**.
  - Injection payloads (`' OR 1=1 --`, `UNION SELECT`, `1; DROP TABLE users`, oversized `per_page`) on attendance recap filters/pagination and finance audit search returned no `500` and no SQL error text; `per_page` stayed capped at 100.
  - Scalar and list JSON bodies returned clean responses (`200` / `404`) instead of `500`.
  - `update_event` rejected invalid `status`, `zone`, and `category` with `400`, and accepted a valid payload.
  - Register rejected an empty password (`400`) and still accepted valid data (`200`).
  - Regression: `get_users_list`, `get_attendance_recap`, `get_finance_overview`, jamaah→admin endpoint `403`, missing token `401`, public exchange-rate endpoint `200`.
- Cleanup verified: `users=180`, `user_sessions=0`, `refresh_token_history=0`, `login_rate_limits=0`; no test uploads left.

---

## 2026-12-17 — Phase 5.3: XSS & File Upload Review (Completed)

**Status:** Completed; awaiting approval before Phase 5.5 gate.
**Database changes:** None.

### XSS audit result

- Backend output is JSON only (`json_encode`) in every controller and entrypoint; there is no server-side HTML rendering and no `echo` of raw user content (only `cron_update_event.php` echoes a CLI message).
- Stored free text is returned verbatim as JSON data: `landing_sections.content` (rich JSON/HTML), event `nama_event`/`deskripsi_event`, user profile fields, and material file names/paths.
- No backend escaping is applied because escaping JSON data would corrupt it. The XSS risk is at render time in the frontend.

### Frontend XSS risks (for the later frontend phase)

- `landing_sections.content` can contain arbitrary HTML/JSON and must be sanitized before any `dangerouslySetInnerHTML` or equivalent rendering.
- Event name/description/location/speaker and user profile text must be rendered as text (React escapes by default); never interpolate into `innerHTML`.
- `photoUrl`/`gambar` and `file_path` are server-provided URLs; the frontend must not treat them as trusted HTML and should restrict schemes to `https`.
- Uploaded material filenames are sanitized server-side, but the frontend must still escape them when displayed.
- The API's JSON responses must be parsed, never inserted into the DOM as a string.

### File upload audit & fixes

- Uploads are event materials only; profile images are Cloudinary URL strings, not file uploads.
- New `src/Http/UploadValidator.php`: extension allowlist (`pdf`, `doc`, `docx`, `ppt`, `pptx`, `xls`, `xlsx`), 10 MB limit, `is_uploaded_file()` check, and `finfo` MIME allowlist per extension. Returns an error code (`extension`, `size`, `content`).
- `controllers/AdminController.php`, `controllers/LeaderController.php`: `createEvent` and `updateEvent` use the shared validator. Admin `updateEvent` previously had no size or content check; both controllers now reject a PHP/HTML payload renamed to an allowed document extension.
- `uploads/.htaccess` (rewritten) + `.gitignore` (`!uploads/.htaccess`): added `X-Content-Type-Options: nosniff`, `Content-Disposition: attachment`, and a `FilesMatch` deny for executable script extensions. Stored filenames remain sanitized + randomized, and old-file cleanup/rollback unlink behavior is unchanged.

### Tests / verification

- Same live suite as 5.2 (38/38 checks passed overall), including:
  - valid PDF accepted on `create_event` for admin and leader;
  - PHP content renamed `.pdf` rejected with `400` for admin and leader;
  - >10 MB material rejected with `400` on `update_event` for admin and leader;
  - served material returns `X-Content-Type-Options: nosniff` and `Content-Disposition: attachment`;
  - event text containing `<script>`/`onerror` is stored and returned verbatim as JSON data (documented as a frontend escaping requirement).
- Note: `Content-Disposition: attachment` changes material links from inline view to download; this was included in the approved 5.3 plan.
- Cleanup verified: no test uploads, `users=180`, sessions/history/rate-limit tables empty.

---

## 2026-12-17 — Phase 5.4: Error Handling & Logging (Completed)

**Status:** Completed; Phase 5 gate reached. Awaiting approval before Phase 6.
**Database changes:** None. No schema, table, data, migration, or config file changes.

### Files created / modified

- `api/logger.php` (modified): recursive redaction by case-insensitive key substring (`password`, `passwd`, `token`, `secret`, `pin`, `authorization`, `cookie`, `csrf`, `api_key`, `apikey`, `credential`, `session`) replaces the old exact-key list; payloads over 8 KB are truncated. No headers or cookies are logged.
- `config/config.php` (modified): added `app.debug` from `APP_DEBUG` (default `false`).
- `.env.example` (modified) and local `.env` (gitignored): documented/set `APP_DEBUG=false`.
- `api/http.php` (modified): centralized error handling (`error_reporting(E_ALL)`, `display_errors=0`, `log_errors=1`); display is enabled only when `APP_ENV` is `local`/`testing` and `APP_DEBUG=true`.
- `api/admin.php`, `api/leader.php`, `api/user.php` (modified): removed per-file `error_reporting(0)` / `display_errors=0` in favor of the centralized setting.
- `api/koneksi.php` (gitignored) and `api/koneksi-example.php` (modified): DB connection failures log details server-side and return a generic message unless local debug is enabled.
- `controllers/AdminController.php`, `controllers/LeaderController.php`, `controllers/UserController.php` (modified): the private `response()` helper logs any `5xx` message and returns the fixed text `Terjadi kesalahan pada server.`; the edit-user `400` catch keeps intentional business messages but returns a generic message for `PDOException`.
- `api/login.php`, `api/refresh.php`, `api/logout.php`, `src/Auth/AuthMiddleware.php` (modified): added one-line `[security]` events (login success/failure, refresh success, refresh-token reuse detected, session revoked, logout, authentication rejected, authorization denied for role/zone) with no credentials, tokens, cookies, or raw headers.
- `api/cron_update_event.php` (modified): CLI failure output is generic; details go to `error_log`.
- `.htaccess` (new, project root): denies web access to dotfiles/dot-directories, `config/`, `database/`, `docs/`, `logs/`, `prompts/`, `scripts/`, `vendor/`, and `.sql`/`.log`/`.lock`/`composer.*` files; `api/` and `uploads/` remain reachable.
- `docs/security-update/tasks.md` (modified): 5.4 and 5.5 checked.

### Finance audit review

- `finance_audit_logs` stores actor/role, entity type/id, reference, zone, before/after finance snapshots, and a note. It contains no passwords or authentication tokens; left unchanged, and no additional logging system was introduced.

### Tests / verification

- `php -l` passed on all 16 changed/new PHP files.
- Direct HTTP exposure matrix: `.env`, `.env.example`, `logs/*.log`, `database/schema.sql`, `composer.json`, `composer.lock`, `vendor/autoload.php`, `docs/...` now return `403`; `uploads/materi_*.pdf` and `api/user.php?action=get_exchange_rate` still return `200`.
- Live HTTP suite (disposable admin/jamaah users, external temp script, not committed): **31/31 checks passed**.
  - Error handling: a forced FK `PDOException` returned a generic message with no `SQLSTATE`, `PDO`, path, or SQL text; no unintended data change.
  - Log masking: sentinel values for `password`, `newPassword`, `accessToken`, `refreshToken`, `csrfToken`, `authorization`, `cookie`, `api_key` never appeared in the request log (only `********`); the Bearer token was not logged.
  - Security events: login success/failure, refresh success, old-token reuse detection, session revocation, and logout each appeared once in the PHP error log; no password values were logged.
  - Refresh rotation, replay rejection, logout, CORS untrusted-origin `403` and allowed-origin preflight `200` all behaved as before.
  - Regressions: admin `get_users_list`/attendance recap/finance overview `200`; jamaah on admin `403`; missing token `401`; public exchange rate `200`; valid PDF upload accepted; PHP content renamed `.pdf` rejected.
- Cleanup verified: `users=180`, `user_sessions=0`, `refresh_token_history=0`, `login_rate_limits=0`, `events=14`; no test uploads.

### Phase 5 gate

- Phase 5.1–5.4 are complete and verified. Paused for approval before Phase 6 (Backend Testing & Verification).

---

## 2026-12-17 — Phase 6: Backend Testing & Verification (Completed)

**Status:** Completed and verified; awaiting approval before Phase 7.
**Database changes:** None. No schema, table, data, migration, or config file changes. Disposable test rows were created and fully removed.

### Files created / modified

- `docs/security-update/tasks.md` (modified): Phase 6 items checked, except the Phase 7 pause gate.
- `docs/security-update/implementation-log.md` (modified): this evidence entry.
- No application source, config, `.env`, or database schema file was changed.

### Test setup

- External temporary PHP harness in the user temp directory (not committed), live HTTP against `http://localhost/simak_api/api`.
- Five disposable users (admin, leader zone A, jamaah zone A, jamaah zone B, rate-limit user) with a known password; all removed afterwards.
- Expired, tampered, forged-issuer/audience, wrong-secret, and `alg=none` JWTs were crafted externally from the existing configuration; no `.env` change and no secret was recorded.
- Finance and Attendance checks used read-only actions only; no business data was written.
- DB snapshot before and after: `users=180`, `user_sessions=0`, `refresh_token_history=0`, `login_rate_limits=0`, `events=14`.

### Results: 26/26 checks passed

- **SEC-001 PASS** — valid login for admin, leader, and jamaah; access token TTL 900s; no role/zone claims; 32-hex `sid`.
- **SEC-002 PASS** — invalid password and unknown account both return HTTP 400 with the same generic message and no user data.
- **SEC-003 PASS** — `user.php`, `admin.php`, `leader.php`, `check-auth.php`, and a `Basic` scheme all rejected with HTTP 401 when unauthenticated.
- **SEC-004 PASS** — expired (correctly signed) access token rejected with HTTP 401 by a protected endpoint and `check-auth`.
- **SEC-005 PASS** — tampered claims, wrong issuer, wrong audience, wrong secret, and `alg=none` all rejected with HTTP 401.
- **SEC-006 PASS** — valid refresh returns a new access token and rotates both refresh and CSRF cookies; no refresh token in the body.
- **SEC-007 PASS** — old refresh token reused after the grace window returns 401, revokes the session, and invalidates its access token.
- **SEC-008 PASS** — refresh after the session's absolute expiry returns 401; its access token also returns 401.
- **SEC-009 PASS** — logout returns 200 and sets `revoked_at` for the current session.
- **SEC-010 PASS** — a still-valid access token and refresh cookie are rejected after revocation.
- **SEC-011 PASS** — jamaah→admin 403, leader→admin 403, admin→admin 200, jamaah→leader 403; body `role`/`user_id` spoofing grants nothing, and `get_profile` returns the caller's own id.
- **SEC-012 PASS** — a leader assigned zone A requesting zone B (`zona`/`zone` in the body) still gets scope `A` and zone-A rows only; cross-user attendance access returns 403.
- **SEC-013 PASS** — untrusted `Origin` gets HTTP 403 with no `Access-Control-Allow-Origin` (request and preflight); trusted origin is echoed with `Access-Control-Allow-Credentials: true`. Browser enforcement is noted as frontend.
- **SEC-014 PASS** — refresh/logout rejected with 401 for missing, wrong, cookie-less, and mismatched CSRF tokens; a valid token still refreshes (200).
- **SEC-015 PASS** — SQLi payloads in login and admin `id` returned 400, no unauthorized rows were exposed, `users` was unchanged, and the `DROP TABLE` payload left the table intact.
- **SEC-016 PASS (backend half)** — profile containing `<script>` is returned as `application/json`, never as an HTML document. Actual execution must be checked in the frontend.
- **SEC-017 PASS (backend half)** — two simultaneous refreshes produced exactly one 200 and one 401, did not revoke the session, and the winner's token refreshed again. Cross-tab coordination belongs to the frontend.
- **SEC-018 PASS (backend half)** — refresh without a cookie and a restored/stale access token both return 401. Browser reopen behavior must be checked in the frontend.
- **SEC-019 PASS** — two logins create distinct sessions; logging out device 1 leaves device 2's token working (200).
- **SEC-020 PASS** — 16/16 read-only Finance and Attendance endpoints returned 200 across jamaah, leader, and admin.
- **TASK PASS** — refresh cookie is `HttpOnly`, `SameSite=Lax`, path-scoped, and has no `Expires`/`Max-Age`; CSRF cookie is readable; five failed logins followed by a correct password returned 429 with `Retry-After: 30`.
- **TASK PASS** — DB restored exactly to baseline; zero test users, sessions, history, or rate-limit rows remain.

### Deferred to the frontend/browser phase

- SEC-016: real XSS execution in the rendered UI.
- SEC-017: one coordinated refresh across tabs/windows.
- SEC-018: browser reopen and session-restore behavior.

### Phase 6 gate

- Phase 6 is complete and verified. Paused for approval before Phase 7 (Legacy Authentication Removal).

---

## 2026-12-17 — Phase 7: Legacy Authentication Removal (Completed)

**Status:** Completed and verified; awaiting approval before Phase 8.
**Database changes:** None. No schema, table, column, migration, or data change.

### Files created / modified

- `api/login.php` (modified): removed the `api/auth.php` include and the legacy session block (`startApiSession()`, `session_regenerate_id()`, `$_SESSION['user_id'|'role'|'zona']`). JWT, refresh cookie, CSRF, rate-limit reset, and the response are unchanged.
- `api/logout.php` (modified): removed the `api/auth.php` include and the `PHPSESSID` destroy/clear block. Refresh-token revocation, cookie clearing, and the response are unchanged.
- `src/Auth/AuthMiddleware.php` (modified): Bearer-only `authenticate()`; removed the `auth.legacy_session_fallback` branch and `resolveLegacySession()`. Guards and the `401`/`403` responses are unchanged.
- `api/auth.php` (modified): removed `startApiSession()`; kept `getAuthenticatedUser(PDO)` as a thin middleware wrapper still used by `JamaahFinanceController` and `AdminLeaderFinanceController`.
- `config/config.php` (modified): removed the `auth.legacy_session_fallback` entry.
- `.env.example` and local `.env` (gitignored; modified): removed `AUTH_LEGACY_SESSION_FALLBACK`.
- `api/middleware.php` (modified): removed the obsolete `api/auth.php` bootstrap.
- `controllers/AttendanceRecapService.php` (modified): removed the unused `api/auth.php` include (it uses `AuthMiddleware` directly).
- `docs/security-update/tasks.md` (modified): Phase 7 items checked except the Phase 8 pause gate.

### Verification

- **Pre-check:** with the fallback still enabled, a valid `PHPSESSID`-only request to `user.php?action=get_profile` returned HTTP 200, confirming the legacy path was active.
- `php -l` passed on all seven changed PHP files.
- `grep` over backend PHP found zero remaining `$_SESSION`, `session_start`, `session_regenerate_id`, `session_destroy`, `session_name`, `startApiSession`, or `legacy_session_fallback` references.
- No Composer or autoload change was made, so `composer dump-autoload` was not needed.
- Live HTTP suite with disposable admin/leader/Jamaah users (external temp script, not committed): **10/10 checks passed**.
  - Login returns JWT + refresh + CSRF and **no** `PHPSESSID` cookie.
  - A valid legacy `PHPSESSID`-only request is now **401** on `user.php`, `admin.php`, and `leader.php` (previously 200).
  - JWT Bearer auth works for all three roles (200); missing token is 401; jamaah→admin is 403.
  - Refresh rotates (200), old-token reuse returns 401 and revokes the session, and the rotated access token is rejected afterwards.
  - Logout returns 200, revokes the session, and the old access token returns 401.
  - Missing CSRF returns 401; untrusted origin returns 403 without `Access-Control-Allow-Origin`.
  - Nine business/public endpoints returned 200 (Jamaah attendance/events/finance, Leader attendance/finance/zones, Admin users/finance, public exchange rate).
  - Five failed logins followed by a correct password return 429 with `Retry-After`.
- **Cleanup:** the temporary session file and test script were deleted; `users=180`, `user_sessions=0`, `refresh_token_history=0`, `login_rate_limits=0`, `events=14`.

### Phase 7 gate

- Phase 7 is complete and verified. Paused for approval before Phase 8 (Final Backend Documentation).

---

## 2026-12-17 — Phase 8: Final Backend Documentation (Completed)

**Status:** Completed; awaiting approval before frontend work.
**Database changes:** None. Documentation-only update: no application source, config, `.env`, or database change.

### Files created / modified

- `docs/security-update/fe-security-documentation.md` (new): the finalized frontend integration contract.
- `docs/security-update/tasks.md` (modified): all Backend checkboxes across Phases 1–8 checked; the Phase 8 pause gate and every Frontend item remain unchecked.
- `docs/security-update/implementation-log.md` (modified): this entry.

### Documented contract

- Exact `login.php`, `refresh.php`, `logout.php`, and `check-auth.php` methods, request shapes, success bodies, and `400`/`401`/`403`/`405`/`429`/`500` error bodies.
- Access JWT (15 minutes, memory only, no role/zone claims) and opaque refresh token (`simak_refresh`, HttpOnly, session cookie, 4-hour absolute server expiry, rotation, reuse revocation).
- CSRF (`simak_csrf` cookie + `X-CSRF-Token`, required on refresh/logout, Origin/Referer allowlist, failure behavior).
- CORS allowlist and `403` behavior, `withCredentials`, single-flight refresh, `401` vs `403` handling, `429` + `Retry-After`.
- Same-site vs cross-site deployment, environment keys, and deferred SEC-016/SEC-017/SEC-018 frontend verification.
- Appendix covering the PRD-required Security Audit Report, Authentication Architecture, Database Migration Documentation, API Endpoint Documentation, Environment Configuration, Deployment Instructions, Security Testing Report, and Known Limitations.

### Verification

- Content checked against the actual backend code (`api/login.php`, `api/refresh.php`, `api/logout.php`, `api/check-auth.php`, `src/Auth/*`, `config/config.php`) and the recorded Phase 4–7 test evidence.
- No code, config, `.env`, or DB command was run for this phase; the working tree's application-code diff is unchanged from the Phase 7 end state.
- Database unchanged: `users=180`, `user_sessions=0`, `refresh_token_history=0`, `login_rate_limits=0`, `events=14`.
- Remaining unchecked Backend item: the Phase 8 pause gate (`Pause for approval before starting any Frontend work`). All Frontend-phase items remain unchecked as planned.

### Phase 8 gate

- Backend documentation is complete. Paused for approval before Frontend work.

---

## 2026-12-17 — Post-Phase 8: Safe Folder Reorganization into `src/` (Completed)

**Status:** Completed and verified. Read-only plan approved before execution.
**Database changes:** None. No business logic, security behavior, DB schema, or public API URL changed.

### Files moved

- `controllers/AdminController.php`, `LeaderController.php`, `UserController.php`, `AdminLeaderFinanceController.php`, `JamaahFinanceController.php` -> `src/Controllers/`.
- `controllers/AttendanceRecapService.php`, `ExchangeRateService.php` -> `src/Services/`.
- `api/http.php`, `logger.php`, `middleware.php`, `auth.php`, `koneksi-example.php` -> `src/Core/`.
- `api/koneksi.php` (gitignored) -> `src/Core/koneksi.php`.
- `api/` now contains only public HTTP entrypoints: `admin.php`, `check-auth.php`, `cron_update_event.php`, `leader.php`, `login.php`, `logout.php`, `refresh.php`, `register.php`, `user.php`.
- Supporting folders (`config/`, `database/`, `docs/`, `logs/`, `prompts/`, `scripts/`, `uploads/`, `vendor/`) and `src/Auth/`, `src/Http/` stayed at root.

### Path/reference updates

- Entrypoints: every `require_once __DIR__` now points to `../src/Core/...`, `../src/Controllers/...`, or `../src/Services/...`.
- `src/Core/http.php`, `auth.php`, `koneksi.php`, `koneksi-example.php`, `middleware.php`: config path `../config` -> `../../config`.
- `src/Core/logger.php`: log dir `dirname(__DIR__)` -> `dirname(__DIR__, 2)` so logs stay in root `logs/`.
- `src/Controllers/AdminController.php` and `LeaderController.php`: `AttendanceRecapService` require -> `../Services/`; four upload/material paths `../uploads/` and `../` -> `../../uploads/` and `../../`.
- `src/Controllers/JamaahFinanceController.php` and `AdminLeaderFinanceController.php`: `../api/auth.php` -> `../Core/auth.php`; `ExchangeRateService` -> `../Services/`.
- No namespace changes: controllers/services remain global classes loaded via `require_once`; `Simak\` PSR-4 still maps to `src/` for `src/Auth` and `src/Http`.
- `composer.json`: added `exclude-from-classmap` for `/src/Controllers/`, `/src/Services/`, `/src/Core/` so optimized autoload generation does not warn about intentionally non-PSR-4 global classes.
- `.gitignore`: `api/koneksi.php` -> `src/Core/koneksi.php`.
- `.htaccess`: added `src` to the denied non-public directories.

### Verification (actual results)

- `composer dump-autoload -o`: succeeded, "Generated optimized autoload files containing 76 classes", no PSR-4 warnings.
- `php -l` on every PHP file outside `vendor/`: all passed.
- Stale-path grep over `api/` and `src/`: no stale references (searched `controllers/`, `/../uploads/`, `api/auth.php`, `/http.php`, `/koneksi.php`, `/middleware.php`).
- Apache + MySQL were started from the local XAMPP binaries for the smoke tests, then stopped again.
- `GET /simak_api/api/http.php` -> 404; `GET /simak_api/src/Core/koneksi.php` -> 403; `GET /simak_api/src/Controllers/AdminController.php` -> 403.
- `GET /simak_api/api/check-auth.php` (no token) -> 401 expected body.
- `POST /simak_api/api/login.php` with wrong credentials -> 400 generic `Nomor Porsi atau Password salah`.
- `POST admin.php`, `leader.php`, `user.php` without auth -> 401 `Sesi login tidak valid...` (proves the full Core/Controllers require chain and middleware bootstrap).
- `POST user.php` public `get_exchange_rate` -> 200 with SAR/IDR snapshot (`rate` 4908.27, `rateDate` 2026-12-17), exercising `src/Services/ExchangeRateService.php`.
- `POST refresh.php` and `logout.php` without CSRF/cookies -> 401 expected bodies.
- `php api/cron_update_event.php` -> exit 0, "Event Status Sync Completed. Updated to Selesai: 0, Updated to Live: 0".
- Path resolution check: `src/Controllers/../../uploads` -> project `uploads/`; `src/Core/../../config/config.php` -> project `config/config.php`; `src/Core/../../logs` -> project `logs/`.
- Request logging still appends to root `logs/api_request_2026-12-17.log`.

### Not executed / limitations

- A successful login -> refresh -> logout -> check-auth round trip with a real token was not run because the local database has no known test credential, and creating or resetting a user would modify data. The unauthenticated 400/401 paths and the public service action exercise the same bootstrap, configuration, DB connection, middleware, and service loading.

### Frontend contract

- Unchanged: public URLs remain `/simak_api/api/<entrypoint>.php`, and request/response shapes, cookies (`simak_refresh`, `simak_csrf`), and CSRF headers are untouched.

---

## 2026-12-17 — Follow-up: AGENTS.md alignment & `update_user_profile` check (Completed)

**Database changes:** None. No application code changed.

- `AGENTS.md` updated to match the current backend: `src/` layout (`Controllers/`, `Services/`, `Core/`), `src/Core/koneksi.php`, `api/` as public entrypoints only, centralized JWT/session auth and CORS, current error-handling behavior, and `.htaccess` blocking `src/`.
- `api/user.php` left untouched: `update_user_profile` already routes to `UserController::updateUserProfile()` (fixed in `7ae3979`), guarded by `AuthMiddleware` role `user`; the controller derives `userId` from the session and rejects a mismatched payload `user_id`.
- Verification: `php -l api/user.php` passed; unauthenticated `update_user_profile` and `get_profile` returned 401 JSON (no fatal/undefined variable); public `get_exchange_rate` returned 200; all three requests appear in `logs/api_request_2026-12-17.log`; no recent PHP fatal/undefined errors in the Apache error log.
