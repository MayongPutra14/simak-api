# SIMAK Frontend Security & Authentication Contract

Final backend contract for frontend integration. Source of truth: the current backend code (`api/` public entrypoints, `src/` application code, `config/config.php`) plus `docs/security-update/implementation-log.md`.

- Backend base URL (local): `http://localhost/simak_api/api`
- All auth endpoints: JSON request/response, credentials (cookies) required
- Protected API calls: `Authorization: Bearer <accessToken>`

> **Backend layout (2026-12-17):** application code now lives under `src/` (`Auth/`, `Http/`, `Core/`, `Controllers/`, `Services/`); `api/` holds only public HTTP entrypoints. This reorganization changed no URL, request/response shape, cookie, or CSRF header in this contract.

---

## 1. Authentication model

| Piece | What it is | Lifetime | Where it lives |
|---|---|---|---|
| Access Token | Signed JWT (HS256) | 15 minutes (`ACCESS_TOKEN_TTL=900`) | Frontend **memory only** |
| Refresh Token | Opaque random token (64 hex) | 4 hours absolute (`REFRESH_TOKEN_TTL=14400`) | `simak_refresh` **HttpOnly** cookie |
| CSRF Token | Signed `nonce.hmac` value | Same as cookie session | `simak_csrf` readable cookie + `X-CSRF-Token` header |
| Backend Session | `user_sessions` row | 4 hours from login; not extended by refresh | Server / MySQL |

Access-token claims: `iss`, `aud`, `sub` (user id), `iat`, `nbf`, `exp`, `jti`, `sid` (session id). There are **no role or zone claims**; role/zone always come from the database on each request. Do not use the JWT payload for authorization decisions.

Key rules:

- Store the access token in memory (state/store), never in Local Storage, Session Storage, IndexedDB, or a JS-readable cookie.
- The refresh token is never returned in a JSON body and must never be read by JavaScript.
- Every login creates an independent backend session. Logging out one device does not affect other devices.
- A refresh rotates the refresh token. Old refresh tokens must never be retried.

---

## 2. Cookies

### `simak_refresh` (HttpOnly)

```
simak_refresh=<opaque>; path=<COOKIE_PATH>; HttpOnly; SameSite=<COOKIE_SAMESITE>; [Secure]
```

- `HttpOnly`: not readable by JavaScript.
- No `Expires` / `Max-Age`: it is a **session cookie**; the browser drops it when the browser session ends.
- `Secure` follows `COOKIE_SECURE` (must be `true` in production).
- `SameSite` follows `COOKIE_SAMESITE` (`Lax` default; `None` requires `Secure` for cross-site).
- `Path` follows `COOKIE_PATH` (local default `/simak_api/api`).
- The 4-hour expiry is enforced server-side by `user_sessions.expires_at`, not by the cookie.

### `simak_csrf` (readable)

```
simak_csrf=<nonce>.<hmac>; path=<COOKIE_PATH>; SameSite=<COOKIE_SAMESITE>; [Secure]
```

- Deliberately **not** `HttpOnly`: the frontend reads it and echoes it in `X-CSRF-Token`.
- Rotated on every successful login and refresh. After a refresh, update the stored CSRF value from the response body (`data.csrfToken`) or the new cookie.

Both cookies must be sent by the browser: configure the HTTP client with `withCredentials: true` (Axios) or `credentials: 'include'` (fetch).

---

## 3. CSRF contract

Required for **cookie-authenticated** endpoints:

- `POST /refresh.php`
- `POST /logout.php`

Not required for `login.php`, `check-auth.php`, or Bearer-protected API calls.

A request passes CSRF verification only when **all** are true:

1. `X-CSRF-Token` header is present.
2. `simak_csrf` cookie is present.
3. Header value exactly equals the cookie value (`hash_equals`).
4. The cookie is a valid signed token (`nonce.hmac`).
5. `Origin` and/or `Referer` is present and every present value matches an entry in the backend origin allowlist.

If both `Origin` and `Referer` are sent, both must be trusted. Do not strip these headers.

Failure behavior:

- `refresh.php`: HTTP **401**, clears both cookies, body below.
- `logout.php`: HTTP **401**, body below (cookies are cleared only on the success path).

---

## 4. CORS

- The backend echoes an allowed origin exactly: `Access-Control-Allow-Origin: <origin>` plus `Access-Control-Allow-Credentials: true`. It never uses `*` with credentials.
- Allowlist comes from `FRONTEND_ORIGINS` (comma-separated, exact scheme + host + port). Local examples: `http://localhost:5173`, `http://127.0.0.1:5173`, `http://localhost:3000`.
- Any request carrying a **disallowed** `Origin` gets HTTP **403** before authentication:

```json
{"status":"failed","status_code":"Forbidden","message":"Origin tidak diizinkan."}
```

- Preflight `OPTIONS` from an allowed origin returns 200 with `Access-Control-Allow-Methods` and `Access-Control-Allow-Headers`; a disallowed origin gets 403.
- Requests without an `Origin` header (server-to-server, curl) are not CORS-blocked.
- Allowed headers: `Content-Type`, `Authorization`, `X-Requested-With`; `X-CSRF-Token` is additionally allowed on `refresh.php`/`logout.php`.
- Responses include `Vary: Origin`.

---

## 5. Endpoint contracts

### 5.1 `POST /login.php`

Request:

```http
POST /api/login.php
Origin: http://localhost:5173
Content-Type: application/json
```

```json
{"nomor_porsi":"<string>","password":"<string>"}
```

`nomor_porsi` is trimmed, max 50 chars; `password` max 1024 chars.

Success: HTTP 200, sets `simak_refresh` + `simak_csrf`.

```json
{
  "status": "success",
  "message": "Login berhasil",
  "data": {
    "accessToken": "<jwt>",
    "csrfToken": "<nonce.hmac>",
    "user": {
      "id": 123,
      "fullName": "Nama Lengkap",
      "portionNumber": "1234567890",
      "role": "admin | leader | user",
      "zone": "A | B | C | D | E | F | null",
      "photoUrl": "https://... | null",
      "isCompleted": false
    },
    "id": 123,
    "fullName": "Nama Lengkap",
    "portionNumber": "1234567890",
    "role": "admin | leader | user",
    "zone": "A | B | C | D | E | F | null",
    "photoUrl": "https://... | null",
    "isCompleted": false
  }
}
```

The flat fields after `user` duplicate the same profile for the current legacy frontend. New frontend code should use `data.accessToken`, `data.csrfToken`, and `data.user`.

Invalid credentials, unknown account, and missing/oversized fields: HTTP 400 with the same generic body (no account-existence leak):

```json
{"status":"failed","status_code":"Bad Request","message":"Nomor Porsi atau Password salah"}
```

Rate limited: HTTP 429 plus `Retry-After: <seconds>`.

```json
{"status":"failed","status_code":"Too Many Requests","message":"Terlalu banyak percobaan login. Silakan coba lagi nanti."}
```

Server failure: HTTP 500.

```json
{"status":"failed","status_code":"Internal Server Error","message":"Login gagal diproses"}
```

### 5.2 `POST /refresh.php`

Request (no body required):

```http
POST /api/refresh.php
Origin: http://localhost:5173
X-CSRF-Token: <csrfToken>
Cookie: simak_refresh=...; simak_csrf=...
```

Success: HTTP 200, rotates both cookies.

```json
{
  "status": "success",
  "message": "Token refreshed successfully",
  "data": {
    "accessToken": "<jwt>",
    "csrfToken": "<nonce.hmac>"
  }
}
```

Failure: HTTP 401, clears `simak_refresh` and `simak_csrf`.

```json
{"status":"failed","status_code":"Unauthorized","message":"Sesi tidak valid atau telah berakhir. Silakan login kembali."}
```

This covers missing/invalid/mismatched CSRF, missing refresh cookie, unknown/expired/revoked session, and refresh-token reuse.

Wrong method: HTTP 405, `Allow: POST, OPTIONS`.

```json
{"status":"failed","status_code":"Method Not Allowed","message":"Metode tidak diizinkan"}
```

Other server failure: HTTP 500.

```json
{"status":"failed","status_code":"Internal Server Error","message":"Refresh gagal diproses"}
```

### 5.3 `POST /logout.php`

Request:

```http
POST /api/logout.php
Origin: http://localhost:5173
X-CSRF-Token: <csrfToken>
Cookie: simak_refresh=...; simak_csrf=...
```

No access token is required. The session tied to the refresh cookie is revoked, then both cookies are cleared.

Success: HTTP 200.

```json
{"status":"success","message":"Logout berhasil"}
```

CSRF failure: HTTP 401.

```json
{"status":"failed","status_code":"Unauthorized","message":"Permintaan tidak valid"}
```

Wrong method: HTTP 405 with the same method-not-allowed body as refresh.

Calling logout with no refresh cookie still returns 200 and clears cookies, but revokes nothing.

### 5.4 `GET /check-auth.php`

Request:

```http
GET /api/check-auth.php
Authorization: Bearer <accessToken>
```

No cookies are read. This validates the access token **and** its backend session, then returns fresh profile data.

Success: HTTP 200.

```json
{
  "status": "success",
  "authenticated": true,
  "data": {
    "id": 123,
    "fullName": "Nama Lengkap",
    "portionNumber": "1234567890",
    "role": "admin | leader | user",
    "zone": "A | B | C | D | E | F | null",
    "photoUrl": "https://... | null",
    "isCompleted": false
  }
}
```

Missing/invalid/expired token or invalid/expired/revoked session: HTTP 401.

```json
{"status":"failed","authenticated":false,"status_code":"Unauthorized","message":"Sesi tidak valid atau telah berakhir. Silakan login kembali."}
```

Wrong method: HTTP 405, `Allow: GET, OPTIONS`.

Server failure: HTTP 500.

```json
{"status":"failed","authenticated":false,"status_code":"Internal Server Error","message":"Gagal memeriksa sesi"}
```

---

## 6. Protected API requests

```http
POST /api/user.php
Authorization: Bearer <accessToken>
Content-Type: application/json
```

- Identity, role, and zone are resolved server-side from the token session plus `users`. Never send or trust `role`/`user_id` for authorization.
- Role boundaries: `admin.php` requires `admin`; `leader.php` requires `leader` with an assigned zone; `user.php` requires `user` (Jamaah) except public actions.

Authentication failure: HTTP 401.

```json
{"status":"failed","status_code":"Unauthorized","message":"Sesi login tidak valid, silakan login kembali."}
```

Authorization failure: HTTP 403 (role or zone).

```json
{"status":"failed","status_code":"Forbidden","message":"Anda tidak memiliki akses ke endpoint ini."}
```

Entrypoints may use a more specific 403 message, e.g. `Endpoint ini hanya dapat diakses oleh admin.` or `Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.`

Unknown action: HTTP 404 from the entrypoint.

---

## 7. Token lifecycle and frontend state machine

Recommended states: `initializing`, `authenticated`, `refreshing`, `unauthenticated`.

### App start / page reload

1. Access token is gone (memory only), but `simak_refresh` + `simak_csrf` may still exist.
2. Call `POST /refresh.php` with the CSRF header.
3. On 200: store the new access token and CSRF token in memory, then `GET /check-auth.php` to load the profile.
4. On 401: clear auth state and show login. Do not retry refresh.
5. If the browser was fully closed, session cookies are gone: refresh returns 401, so login is required.

### During a session

- Attach the access token to protected calls.
- On a protected-call **401**: run one refresh, then retry the original request **once**.
- On **403**: do not refresh; show a forbidden message or adjust navigation.
- On refresh **401**: clear state and redirect to login.
- Never retry a failed refresh and never send the same refresh token twice.

### Single-flight refresh (mandatory)

Refresh rotates the token. The backend allows a ~5-second grace window for duplicate refreshes: the duplicate gets 401 without revoking. Outside that window, reuse of the old token **revokes the whole session**.

Implement one shared in-flight refresh promise:

- Queue every 401 while a refresh is running.
- After it resolves, retry each queued request once with the new token.
- After it rejects with 401, fail all queued requests and go to login.
- Cap retries (one per request) to prevent loops.

### Logout

1. Call `POST /logout.php` with the CSRF header and cookies.
2. Clear the in-memory access token, CSRF token, profile, and auth state regardless of the response.
3. Navigate to login. Other devices stay logged in.

### Multiple sessions

Each login is independent. There is no "logout all devices" endpoint. A stolen/old access token stops working when its session is revoked or expires.

---

## 8. Status-code handling matrix

| Status | Meaning | Frontend action |
|---|---|---|
| 200 | Success | Use the JSON body |
| 400 | Login validation / wrong credentials | Show the generic login error |
| 401 | Invalid/missing/expired access token, session revoked, or refresh/CSRF failure | Try one refresh (protected calls); on refresh 401 go to login |
| 403 | Authenticated but wrong role/zone, or untrusted Origin | Do not refresh; show forbidden or fix CORS config |
| 404 | Unknown action | Treat as a frontend routing bug |
| 405 | Wrong HTTP method | Fix the call |
| 429 | Login rate limited | Wait `Retry-After` seconds, then retry manually |
| 500 | Server failure | Show a generic error; do not loop-retry |

Remember: `401` = "who are you?", `403` = "I know who you are, but you may not do this" (or the origin is not trusted).

---

## 9. Rate limiting

- Applies to failed logins in `login.php`.
- Limits: 5 failures per account and 15 failures per IP within 15 minutes.
- Block starts at 30 seconds and doubles per consecutive block, capped at 15 minutes.
- Response: HTTP 429, `Retry-After: <seconds>`, JSON body shown in §5.1.
- A successful login resets the account counter.
- Frontend: disable the submit button while waiting, count down from `Retry-After`, and never auto-retry.

---

## 10. Deployment notes

### Same-site (frontend and API on the same site)

Example: `http://localhost:5173` + `http://localhost/simak_api/api`.

- `SameSite=Lax` works.
- `COOKIE_SECURE=false` is acceptable only for local plain HTTP.
- Add the exact frontend origin to `FRONTEND_ORIGINS`.

### Cross-site (different registrable domains)

- Set `COOKIE_SAMESITE=None` **and** `COOKIE_SECURE=true`; both cookies then need HTTPS.
- Auth endpoints return 403 when `APP_ENV=production` and the request is not HTTPS.
- `FRONTEND_ORIGINS` must list the exact frontend origin(s); no wildcard.
- The frontend must use `withCredentials: true`.
- Browser third-party-cookie restrictions can still block cookies; this must be verified in the target browsers (deferred to frontend testing).

### Relevant environment keys (server-side)

| Key | Purpose | Default |
|---|---|---|
| `FRONTEND_ORIGINS` | CORS + CSRF origin allowlist | required |
| `COOKIE_SECURE` | `Secure` on both cookies | `true` |
| `COOKIE_SAMESITE` | `Lax` / `None` / `Strict` | `Lax` |
| `COOKIE_PATH` | Cookie path | `/` (`/simak_api/api` locally) |
| `ACCESS_TOKEN_TTL` | Access-token seconds | `900` |
| `REFRESH_TOKEN_TTL` | Absolute session seconds | `14400` |
| `APP_ENV`, `APP_DEBUG` | Production error handling | `production`, `false` |

`JWT_SECRET`, `JWT_ISSUER`, `JWT_AUDIENCE`, and DB credentials stay server-side and must never be shipped to the frontend.

---

## 11. Deferred frontend verification (from Phase 6)

| ID | Backend status | Frontend must verify |
|---|---|---|
| SEC-016 | API returns JSON only, never an HTML execution context | Sanitize/escape all rendered user content; confirm no `<script>`/event-handler execution in the UI |
| SEC-017 | Atomic rotation verified: concurrent refreshes yield one 200 and one 401, no revocation | Single-flight refresh across tabs/windows in the browser |
| SEC-018 | No refresh cookie or stale token -> 401 | Browser reopen/session restore always requires a valid refresh cookie, otherwise login |

---

## 12. Backend reference appendix (Phase 8 requirements)

### Security Audit Report

The full audit is in `docs/security-update/implementation-log.md` (Phase 1) and the PRD. Summary: the old backend trusted payload `user_id`, used PHP `$_SESSION` for only one endpoint, had duplicated per-entrypoint CORS, no centralized auth, no token/refresh model, no CSRF, and no login throttling. All of these were addressed in Phases 2–7.

### Authentication Architecture

`login.php` verifies credentials -> creates a `user_sessions` row -> issues a 15-minute JWT -> sets the HttpOnly refresh cookie + CSRF cookie. Protected entrypoints use `AuthMiddleware` (Bearer JWT -> session row -> fresh `users` row -> role/zone guard). `refresh.php` rotates the opaque token atomically; `logout.php` revokes it. Legacy PHP session authentication and the `PHPSESSID` fallback were removed in Phase 7.

### Database Migration Documentation

The security update added three tables (documented in `database/migrations.sql` and `database/schema.sql`):

- `user_sessions` (refresh hash, absolute expiry, revocation, user agent; FK to `users` with `ON DELETE CASCADE`)
- `refresh_token_history` (used refresh hashes for reuse detection)
- `login_rate_limits` (hashed account/IP counters, block state)

Rollback statements are recorded in the migration log. No table or column was dropped or silently altered.

### API Endpoint Documentation

`login.php`, `refresh.php`, `logout.php`, `check-auth.php` are documented above. Protected entrypoints: `user.php`, `admin.php`, `leader.php`.

### Environment Configuration Documentation

See §10. Secrets live only in the gitignored `.env` (or deployment secrets); `.env.example` documents keys without real values.

### Deployment Instructions

1. Apply `database/migrations.sql` (or use `database/schema.sql` for a fresh install).
2. Set production `.env` values: `APP_ENV=production`, `APP_DEBUG=false`, HTTPS, `COOKIE_SECURE=true`, the deployment `COOKIE_SAMESITE`/`COOKIE_PATH`, strong `JWT_SECRET` (32+ chars), `JWT_ISSUER`, `JWT_AUDIENCE`, `FRONTEND_ORIGINS`.
3. Serve the API over HTTPS and keep `config/`, `database/`, `docs/`, `logs/`, `src/`, and `.env` blocked by `.htaccess`.
4. Build the frontend with its API base URL from environment configuration.

### Security Testing Report

`docs/security-update/implementation-log.md` records the Phase 4 live suite (75/75), Phase 5 suites (38/38, 31/31), Phase 6 (26/26, SEC-001…SEC-020), and Phase 7 (10/10, legacy auth rejected). SEC-016/017/018 remain frontend verification items (§11).

### Known Limitations

- Access tokens are stateless JWTs: revocation is enforced by the session check, but a token remains cryptographically valid until expiry; every protected endpoint checks the session.
- Refresh tokens are session cookies: closing the browser discards them even though the server row may live up to 4 hours.
- Cross-site cookies may be blocked by browser third-party-cookie policies.
- No "logout all devices" endpoint exists.
- XSS execution, cross-tab refresh coordination, and browser-reopen behavior still need frontend verification.
