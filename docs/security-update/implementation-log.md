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
