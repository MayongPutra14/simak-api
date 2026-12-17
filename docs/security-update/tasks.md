# SIMAK Security Update — Implementation Tasks

Source: `docs/security-update/prd-security-update.md`
Backend stack: Native PHP 8.3 (dev 8.2.12) / MySQL / PDO, no framework or Composer currently.
Frontend stack (planned at the bottom): React.js + Vite + Axios.

---

## Strict Rules

> These rules apply to every phase below. Do not skip or relax them without explicit user approval.

- Execute tasks strictly step by step, phase by phase. Pause and wait for user approval before moving to the next phase or sub-phase.
- Keep code comments minimal, simple, and in English. Do not over-comment every line.
- Do NOT modify, create, or delete any project files unless strictly required, and ALWAYS ask for permission first.
- Do NOT alter the existing database structure or data unless urgent/required by the PRD, and ALWAYS ask for permission first.
- Maintain a live log at `docs/security-update/implementation-log.md` documenting every completed change, file touched, database change, exact API endpoint, payload, cookie/CSRF behavior, and test result.
- Preserve all existing business logic, role structure (`admin`, `leader`, `user`), zone rules, Finance rules, Attendance rules, and existing user password hashes.
- Legacy authentication must not be removed before the new authentication system is implemented and verified.
- Report every planned database change before applying it, append approved changes to `database/migrations.sql`, update `database/schema.sql`, and list all SQL changes in the response.
- Never store secrets, real credentials, raw tokens, passwords, or cookie values in tracked files, logs, or API responses.

---

## Phase 1 — Security Audit

### 1.1 Authentication & Session Audit
- [ ] Inventory every authentication mechanism currently in use (PHP session via `api/auth.php`, session creation in `api/login.php`, payload `user_id` trust, frontend Local Storage assumptions).
- [ ] Map every usage of `$_SESSION`, `session_start()`, `auth.php`, and `getAuthenticatedUser()` across `api/` and `controllers/`.
- [ ] Identify every protected, public, and finance/attendance endpoint across `api/admin.php`, `api/leader.php`, `api/user.php`, `api/register.php`, `api/login.php`, and `api/cron_update_event.php`.
- [ ] Document current authorization checks (role checks, zone checks, resource ownership) in `AdminController`, `LeaderController`, `UserController`, `AdminLeaderFinanceController`, `JamaahFinanceController`, `AttendanceRecapService`, and `ExchangeRateService`.
- [ ] Identify every place where `user_id` or `role` is trusted from request payload instead of verified backend identity.
- [ ] Audit current CORS headers and cookie settings in each entrypoint (`admin.php`, `leader.php`, `user.php`, `login.php`, `register.php`).
- [ ] Audit `api/logger.php` and `finance_audit_logs` for sensitive data exposure and logging coverage.
- [ ] Record all audit findings in `docs/security-update/implementation-log.md` before changing any code.

### 1.2 Database & Configuration Audit
- [ ] Review `database/schema.sql` and `database/migrations.sql`: engines, column types, `users.id` type, existing indexes, and foreign key compatibility for `user_sessions` and `refresh_token_history`.
- [ ] Review configuration handling in `api/koneksi.php` (gitignored), `api/koneksi-example.php`, and all hardcoded secret/credential locations.
- [ ] Review PHP error handling, `error_reporting`, `display_errors`, and production debug configuration.
- [ ] Review file upload handling (`uploads/`, `events.file_path`) and input validation paths.

### 1.3 Phase 1 Gate
- [ ] Produce a brief Security Audit Report summary and confirm findings with the user.
- [ ] Pause for approval before starting Phase 2.

---

## Phase 2 — Backend Authentication Foundation

### 2.1 Environment Configuration
- [ ] Propose centralized environment configuration (`.env` or equivalent) covering `APP_ENV`, `APP_URL`, `FRONTEND_ORIGINS`, `JWT_SECRET` (or key paths), `JWT_ISSUER`, `JWT_AUDIENCE`, `ACCESS_TOKEN_TTL`, `REFRESH_TOKEN_TTL`, `COOKIE_SECURE`, `COOKIE_SAMESITE`.
- [ ] Ask permission before creating/editing configuration files and updating `api/koneksi-example.php`.
- [ ] Ensure secrets remain outside source control and gitignored.

### 2.2 JWT Library & Token Service
- [ ] Ask permission before adding a maintained JWT library compatible with PHP 8.2/8.3 (e.g., Firebase PHP-JWT via Composer or vendored dependency).
- [ ] Implement a central token service: Access Token generation/validation with pinned algorithm and claim validation (`iss`, `aud`, `sub`, `iat`, `nbf`, `exp`, `jti`, `sid`).
- [ ] Implement cryptographically secure opaque Refresh Token generation and SHA-256 hashing; never persist raw tokens.
- [ ] Ensure JWT signing/verification uses the library only (no manual crypto).

### 2.3 Database Migrations (Approval Required)
- [ ] Propose migrations for `user_sessions` (id, user_id, unique session_id, refresh_token_hash, expires_at, revoked_at, created_at, last_used_at, user_agent).
- [ ] Propose migrations for `refresh_token_history` (id, session_id, token_hash, used_at) with indexes/constraints.
- [ ] Ask explicit permission before creating any table or index.
- [ ] After approval, append exact SQL to `database/migrations.sql`, update `database/schema.sql`, and document rollback considerations in the implementation log.

### 2.4 Session Validation & Rotation
- [ ] Implement session lookup/validation: active status, absolute 4-hour expiry, revoked status, existing user check, and current role/zone retrieval from `users`.
- [ ] Implement Refresh Token rotation using a database transaction with row locking/conditional updates.
- [ ] Implement reuse detection: record previous tokens in history, revoke the affected session on replay, and reject the request.
- [ ] Handle concurrent refresh requests safely without incorrectly revoking a valid session.
- [ ] Log Phase 2 results in `docs/security-update/implementation-log.md`.
- [ ] Pause for approval before starting Phase 3.

---

## Phase 3 — Authentication API

### 3.1 Login (`POST /api/login.php`)
- [ ] Upgrade login to accept `nomor_porsi` and `password`, validate input, verify via `password_verify()`, and apply `password_needs_rehash()` where appropriate.
- [ ] Create an independent session per login (multiple simultaneous devices allowed).
- [ ] Return JWT Access Token and compatible user profile fields in the PRD response structure; never return password, hash, raw refresh token, or secrets.
- [ ] Set Refresh Token as an HttpOnly browser session cookie (no persistent Expires/Max-Age; environment-driven Secure/SameSite/Path).
- [ ] Store only the Refresh Token hash in the database.
- [ ] Return generic authentication errors that do not reveal account existence.
- [ ] Document exact endpoint, payload, response, cookie behavior, and test results in the implementation log.

### 3.2 Refresh (`POST /api/refresh.php`)
- [ ] Read Refresh Token only from the HttpOnly cookie; reject tokens from JSON, form, query, Local Storage, or Session Storage.
- [ ] Validate token and session, enforce absolute expiration, detect reuse, rotate token, and issue a new Access Token.
- [ ] Return the PRD refresh response shape and clear auth cookies on failure.
- [ ] Document exact endpoint, payload, cookie behavior, CSRF behavior, and test results.

### 3.3 Logout (`POST /api/logout.php`)
- [ ] Identify and revoke the current session in MySQL, invalidate the Refresh Token, clear the cookie, and return success.
- [ ] Ensure logout works with an expired Access Token when the Refresh Token and CSRF validation are valid.
- [ ] Document exact endpoint, payload, cookie behavior, and test results.

### 3.4 Check Authentication (`GET /api/check-auth.php`)
- [ ] Validate the Bearer Access Token and active session, then retrieve fresh user, role, and zone from the database.
- [ ] Return the PRD authentication status response; never treat frontend profile data as proof of authentication.
- [ ] Document exact endpoint, payload, response, and test results.

### 3.5 CSRF Protection
- [ ] Implement unpredictable CSRF tokens bound to the session for cookie-authenticated operations (refresh, logout, and any other cookie-authenticated state-changing endpoints).
- [ ] Validate CSRF tokens and request origins; reject missing/invalid tokens.
- [ ] Ensure the mechanism works for both same-site and cross-site deployment scenarios.
- [ ] Document CSRF token issuance/validation, cookie behavior, and test results.

### 3.6 Login Rate Limiting
- [ ] Implement brute-force protection based on account and IP with progressive delay or temporary throttling and no permanent lockout.
- [ ] Ensure rate limiting works across multiple application instances if deployment requires it.
- [ ] Log security events without recording credentials, tokens, or sensitive values.
- [ ] Log Phase 3 results and pause for approval before starting Phase 4.

---

## Phase 4 — Backend Endpoint Migration

### 4.1 Central Authentication Middleware
- [ ] Replace/migrate `api/auth.php` session logic into centralized middleware that reads `Authorization: Bearer <token>`, validates JWT signature/claims/expiry, verifies active session, and loads the current user.
- [ ] Provide authenticated user context: user ID, full name, current role, current zone, session ID.
- [ ] Ensure authorization always uses backend-trusted role and zone.
- [ ] Distinguish HTTP 401 (missing/invalid authentication) and HTTP 403 (authorization denial).

### 4.2 Entrypoint Migration
- [ ] Add a shared header/CORS/config bootstrap without breaking existing response contracts.
- [ ] Migrate `api/admin.php` actions to centralized middleware and remove payload-based identity trust.
- [ ] Migrate `api/leader.php` actions to centralized middleware and remove payload-based identity trust.
- [ ] Migrate `api/user.php` actions; keep explicitly public endpoints (hadith/doa proxies as determined by audit) accessible without authentication.
- [ ] Fix or explicitly gate the known broken `update_user_profile` route in `api/user.php` only with approval; preserve existing behavior contract.
- [ ] Audit Finance endpoints in `AdminLeaderFinanceController` and `JamaahFinanceController` for middleware identity and role/ownership validation.
- [ ] Audit Attendance endpoints in `AdminLeaderFinanceController`, `AttendanceRecapService`, and `UserController` (`get_my_attendance`, recaps, history) for middleware identity and role/zone validation.
- [ ] Audit `register.php`, `login.php`, `cron_update_event.php`, and any remaining protected endpoints.
- [ ] Verify Leader zone restrictions and Jamaah resource ownership checks match existing rules.
- [ ] Document each migrated endpoint/action, payload changes (if any), and test results in the implementation log.
- [ ] Pause for approval before starting Phase 5.

---

## Phase 5 — Security Hardening

### 5.1 CORS & HTTP Security Headers
- [ ] Replace per-entrypoint wildcard/reflected CORS with a centralized allowlist driven by environment configuration.
- [ ] Set `Vary: Origin`, restrict methods/headers, allow credentials only for trusted origins, and handle `OPTIONS` preflight correctly.
- [ ] Add security headers (`X-Content-Type-Options: nosniff`, `Referrer-Policy`, appropriate CSP/frame protection, HSTS for HTTPS production).
- [ ] Enforce HTTPS for authentication endpoints in production.

### 5.2 SQL Injection & Input Validation
- [ ] Audit all controllers for string-concatenated SQL and replace with PDO prepared statements where found.
- [ ] Validate dynamic column names and sort directions against explicit allowlists.
- [ ] Validate request inputs and types consistently without changing business rules.

### 5.3 XSS & File Upload Review
- [ ] Audit backend output and rich-text/HTML handling; sanitize or escape as appropriate for context.
- [ ] Audit file upload validation (type, extension, content, stored path) for events/materials and profile images.
- [ ] Document frontend-rendering XSS risks for the later frontend phase.

### 5.4 Error Handling & Logging
- [ ] Ensure production errors do not leak stack traces, paths, SQL, credentials, or configuration; keep local debugging controllable.
- [ ] Update `api/logger.php` to mask/omit passwords, tokens, Authorization headers, cookies, and secrets; avoid logging raw sensitive auth data.
- [ ] Add security event logging (login success/failure, refresh, reuse detection, logout, revocation, rejected auth, authorization failures) without sensitive values.
- [ ] Review `finance_audit_logs` compatibility and avoid unnecessary new logging systems.

### 5.5 Phase 5 Gate
- [ ] Log hardening changes and pause for approval before starting Phase 6.

---

## Phase 6 — Backend Testing & Verification

- [ ] Verify login for admin, leader, and Jamaah roles; verify invalid credentials and generic errors.
- [ ] Verify Access Token expiry (15 minutes), invalid signature, invalid issuer/audience, and missing/expired token rejection (HTTP 401).
- [ ] Verify Refresh Token rotation, 4-hour absolute expiry, reuse detection/session revocation, and HttpOnly cookie constraints.
- [ ] Verify revoked session cannot use a still-valid Access Token (`POST /api/logout.php` then protected endpoint).
- [ ] Verify multiple simultaneous sessions per account remain independent.
- [ ] Verify session cookie has no persistent expiration and stale/restored session state cannot bypass backend validation.
- [ ] Verify RBAC: Jamaah blocked from admin endpoints (403), Leader blocked from other zones, Admin permissions preserved.
- [ ] Verify client-supplied role/user_id manipulation does not grant access.
- [ ] Verify CSRF rejection for missing/invalid tokens and untrusted origin CORS rejection.
- [ ] Verify rate limiting behavior on repeated failed logins.
- [ ] Verify SQL injection payloads do not cause unauthorized database operations.
- [ ] Verify existing Finance and Attendance operations still work (regression tests for affected endpoints).
- [ ] Record all test evidence and results in `docs/security-update/implementation-log.md`.
- [ ] Pause for approval before starting Phase 7.

---

## Phase 7 — Legacy Authentication Removal

- [ ] Confirm all protected endpoints use the new middleware and no protected endpoint accepts legacy `PHPSESSID`-only authentication.
- [ ] Remove obsolete PHP session authentication helpers and `$_SESSION` usage from backend files only after verification.
- [ ] Remove obsolete authentication cookies/dependencies.
- [ ] Verify no business functionality regresses after cleanup.
- [ ] Log removals and test results in `docs/security-update/implementation-log.md`.
- [ ] Pause for approval before final backend documentation.

---

## Phase 8 — Final Backend Documentation (Before Frontend Work)

- [ ] Review `docs/security-update/implementation-log.md` for completeness (files touched, DB changes, endpoints, payloads, cookie/CSRF behavior, test results).
- [ ] Create `docs/security-update/fe-security-documentation.md` documenting the finalized backend auth contract for frontend integration: login/refresh/logout/check-auth endpoints, request/response shapes, cookie/CSRF requirements, `withCredentials`, CORS origins, token lifecycle, error status codes, and environment/deployment configuration.
- [ ] Include Security Audit Report, updated Authentication Architecture, Database Migration Documentation, API Endpoint Documentation, Environment Configuration Documentation, Deployment Instructions, Security Testing Report, and Known Limitations as required by the PRD.
- [ ] Pause for approval before starting any Frontend work.

---

## Frontend Phases (High-Level Plan — Execute Only After Backend Documentation Is Approved)

> Detailed frontend tasks will be expanded from `docs/security-update/fe-security-documentation.md` before implementation.

### F1 — Centralized API Client
- [ ] Implement centralized Axios instance with `withCredentials: true` for cookie endpoints and base URL from environment configuration.
- [ ] Add request interceptor that attaches `Authorization: Bearer <accessToken>` from application memory only.
- [ ] Add response interceptor that detects HTTP 401, performs refresh, retries the original request once, and does not refresh on HTTP 403.
- [ ] Implement single-flight refresh protection for concurrent 401 responses and prevent infinite retry loops.
- [ ] Ensure refresh failure clears auth state and redirects to login.

### F2 — Authentication State & Routes
- [ ] Implement centralized authentication state (`initializing`, `authenticated`, `unauthenticated`, `refreshing`).
- [ ] Establish authentication from a valid Access Token or successful refresh; never trust Local Storage profile data as authentication.
- [ ] Update protected routes and role-based navigation using centralized auth state while preserving existing route structures.
- [ ] Update login and logout flows to use the new endpoints, cookie/CSRF behavior, and in-memory Access Token storage.
- [ ] Remove Local Storage/Session Storage/IndexedDB storage of authentication credentials and obsolete legacy auth logic.
- [ ] Keep only permitted non-sensitive profile fields for UI rendering and clear stale profile data on auth failure.

### F3 — Frontend XSS & Security Hardening
- [ ] Audit unsafe HTML rendering and sanitize rich text/content where required.
- [ ] Review upload input validation and secure frontend rendering of user-generated content.
- [ ] Ensure API base URL changes only via configuration, with no source changes between deployment scenarios.

### F4 — Frontend Verification
- [ ] Verify login, refresh, logout, expired-session redirect, and role-restricted navigation across supported browsers.
- [ ] Verify same-site and cross-site cookie behavior and document third-party cookie limitations for cross-site deployment.
- [ ] Verify Local Storage contains no authentication credentials.
- [ ] Record frontend test evidence and results in `docs/security-update/implementation-log.md`.
