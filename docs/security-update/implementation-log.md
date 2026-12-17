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
