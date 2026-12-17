# PRODUCT REQUIREMENTS DOCUMENT (PRD)
# SIMAK — Security Update & Authentication Modernization

**Document Type:** Product Requirements Document  
**Project:** Silaturahmi Haji Mandiri Karawang (SIMAK)  
**Version:** 1.0.0  
**Status:** Proposed  
**Priority:** High  
**Backend:** PHP Native 8.3 / MySQL  
**Frontend:** React.js + Vite  
**HTTP Client:** Axios  
**Primary Security Standard:** OWASP Top 10 2025, OWASP ASVS, OWASP Cheat Sheet Series

---

# 1. PROJECT OVERVIEW

## 1.1 Background

SIMAK is a web-based information system designed to support the administration and management of independent Hajj pilgrims.

The application provides different functionalities for three user roles:

- **Admin:** Has access to system-wide administration and management functionalities.
- **Leader:** Manages pilgrims and activities within their assigned zone.
- **User (Jamaah):** Accesses personal information, financial obligations, attendance, and other authorized functionalities.

The existing authentication implementation uses two separate mechanisms:

1. Local Storage-based authentication, where user credentials or authentication data are stored on the frontend.
2. PHP Session Cookie authentication, which is currently used by selected functionalities, particularly Finance and Attendance.

This creates an inconsistent authentication architecture. Some application functionalities can remain accessible even when the session used by other functionalities has expired.

Additionally, the existing authentication implementation does not provide a centralized token lifecycle, refresh token rotation, or consistent session revocation.

These conditions introduce potential security risks, including session hijacking, unauthorized access, inconsistent authentication enforcement, and insecure credential storage.

## 1.2 Project Objective

The objective of this security update is to establish a centralized, consistent, and secure authentication architecture across the entire SIMAK application.

The updated system must implement:

- JWT-based Access Token authentication.
- Secure Refresh Token management.
- Refresh Token Rotation.
- Centralized session management.
- Secure login and logout mechanisms.
- Consistent authentication across all protected API endpoints.
- Role-based authorization.
- API security improvements.
- Protection against common web application vulnerabilities.

The implementation must preserve all existing business functionalities and user permissions.

## 1.3 Primary Goals

1. Eliminate authentication credentials stored in Local Storage.
2. Replace the existing mixed authentication implementation with a centralized authentication mechanism.
3. Ensure that all protected functionalities require valid authentication.
4. Automatically refresh expired Access Tokens without interrupting active users.
5. Require users to authenticate again when their browser session is no longer available.
6. Support multiple simultaneous sessions for the same account.
7. Provide backend-controlled session expiration and revocation.
8. Strengthen the security of existing API endpoints.
9. Support flexible frontend and backend deployment configurations.

---

# 2. EXISTING SYSTEM ARCHITECTURE

## 2.1 Technology Stack

| Component | Technology |
|---|---|
| Frontend | React.js |
| Build Tool | Vite |
| HTTP Client | Axios |
| Backend | Native PHP |
| Development PHP | 8.2.12 |
| Production PHP | 8.3 |
| Database | MySQL |
| Frontend Hosting | Vercel |
| Backend Hosting | HyperCloudHost / vPanel |

## 2.2 Current Deployment Configuration

Development deployment:

- Frontend: https://simak-haji.vercel.app/
- Backend: https://simak-api.my.id/api

The final production deployment architecture has not yet been determined.

The security implementation must support two deployment configurations:

**Scenario A — Separate Frontend and Backend**

The frontend and backend operate on different domains.

Example:

- Frontend: `https://simak-haji.vercel.app`
- Backend: `https://simak-api.my.id/api`

**Scenario B — Same Domain**

The frontend and backend operate under the same site.

Example:

- Frontend: `https://simak.my.id`
- Backend: `https://simak.my.id/api`

The authentication architecture must not be tightly coupled to either deployment configuration.

## 2.3 Existing Backend Structure

The current backend follows a modular structure:

```text
project/
│
├── api/
│   ├── admin.php
│   ├── auth.php
│   ├── cron_update_event.php
│   ├── koneksi-example.php
│   ├── koneksi.php
│   ├── leader.php
│   ├── logger.php
│   ├── login.php
│   ├── register.php
│   └── user.php
│
├── controllers/
│   ├── AdminController.php
│   ├── AdminLeaderFinanceController.php
│   ├── AttendanceRecapService.php
│   ├── ExchangeRateService.php
│   ├── JamaahFinanceController.php
│   ├── LeaderController.php
│   └── UserController.php
│
├── database/
├── docs/
├── logs/
├── prompts/
├── scripts/
├── uploads/
│
├── .gitignore
├── AGENTS.md
└── README.md
```

The existing architecture must be audited before making structural modifications.

The implementation should reuse existing components where appropriate instead of unnecessarily rebuilding the entire backend.

## 2.4 Existing Database Tables

The existing database contains:

- `app_settings`
- `attendances`
- `events`
- `exchange_rates`
- `finance_audit_logs`
- `keberangkatan`
- `landing_sections`
- `organization_transactions`
- `payment_items`
- `payment_transactions`
- `user_payment_obligations`
- `users`

The existing `users` table contains the following important authentication fields:

| Column | Description |
|---|---|
| id | Unique user identifier |
| nomor_porsi | User login identifier |
| password | Hashed password |
| role | User authorization role |
| zona | User zone |
| is_completed | Profile completion status |

The existing database uses the following roles:

- `admin`
- `leader`
- `user`

The term `user` represents Jamaah and must not be interpreted as a general replacement for all application roles.

The existing role structure must remain unchanged.

---

# 3. SECURITY SCOPE

The project will prioritize vulnerabilities relevant to information systems, LMS platforms, and academic management applications.

The implementation will focus on seven security areas.

| No. | Security Area | Priority |
|---|---|---|
| 1 | Broken Access Control | Critical |
| 2 | Identification and Authentication Failures | Critical |
| 3 | Injection / SQL Injection | Critical |
| 4 | Cross-Site Scripting (XSS) | High |
| 5 | Cross-Site Request Forgery (CSRF) | High |
| 6 | Security Misconfiguration | High |
| 7 | Cryptographic Failures | High |

These priorities represent the initial project risk assessment. The actual presence and severity of individual vulnerabilities must be established through the security audit.

## 3.1 Broken Access Control

The system must prevent users from accessing resources or functionalities outside their authorization scope.

Examples:

- Jamaah cannot access another Jamaah's private information.
- Jamaah cannot access administrative endpoints.
- Leader cannot manage users outside their authorized zone.
- Leader cannot perform administrative actions.
- Admin retains the existing administrative permissions.

All authorization decisions must be enforced by the backend.

Frontend route protection and hidden navigation menus must never be treated as sufficient authorization controls.

## 3.2 Identification and Authentication Failures

The system must prevent:

- Unauthorized API access.
- Token theft risks caused by insecure frontend storage.
- Session fixation.
- Refresh token replay.
- Unauthorized session reuse.
- Authentication bypass.
- Inconsistent authentication across endpoints.

## 3.3 SQL Injection

All database operations involving external input must use parameterized queries.

The backend must avoid directly concatenating user-controlled values into SQL statements.

Existing PDO prepared statements should be preserved and audited.

## 3.4 Cross-Site Scripting (XSS)

The frontend and backend must prevent untrusted input from being interpreted as executable JavaScript or HTML.

Requirements:

- Avoid unsafe HTML rendering.
- Sanitize user-generated HTML when rich-text functionality is required.
- Validate uploaded file types and content.
- Escape output according to its rendering context.
- Implement an appropriate Content Security Policy.

## 3.5 Cross-Site Request Forgery (CSRF)

Cookie-authenticated endpoints must implement CSRF protection.

This includes refresh and logout operations.

The implementation must use an appropriate CSRF protection mechanism, such as a synchronizer token or signed double-submit cookie.

The backend must also validate trusted request origins where appropriate.

## 3.6 Security Misconfiguration

The implementation must review:

- CORS configuration.
- Cookie attributes.
- HTTPS enforcement.
- HTTP security headers.
- Error handling.
- Production debug configuration.
- Sensitive information exposure.
- Publicly accessible configuration files.

## 3.7 Cryptographic Failures

The implementation must ensure:

- Passwords remain securely hashed.
- Refresh tokens are stored as hashes.
- JWT secrets are securely managed.
- HTTPS is enforced in production.
- Sensitive authentication information is not exposed in logs or API responses.

---

# 4. TARGET AUTHENTICATION ARCHITECTURE

## 4.1 Authentication Strategy

SIMAK will implement a centralized authentication architecture using:

**JWT Access Token + Opaque Refresh Token.**

The Access Token will use JWT, while the Refresh Token will use a cryptographically secure random token.

The Refresh Token does not need to be JWT.

Using an opaque Refresh Token provides simpler server-side session revocation, token rotation, and replay detection.

## 4.2 Token Configuration

The following values are the initial security requirements.

| Configuration | Value |
|---|---|
| Access Token Type | JWT |
| Access Token Lifetime | 15 minutes |
| Refresh Token Type | Opaque Random Token |
| Refresh Token Lifetime | 4 hours |
| Refresh Token Rotation | Enabled |
| Access Token Storage | Frontend memory |
| Refresh Token Storage | HttpOnly Cookie |
| Refresh Token Database Storage | SHA-256 hash |
| Token Transport | HTTPS |
| Session Management | Backend-controlled |

The Refresh Token lifetime represents an absolute session expiration, not a sliding expiration.

Every successful refresh must rotate the token but must not extend the original four-hour expiration.

## 4.3 Access Token Requirements

The backend must generate a signed JWT after successful authentication.

The JWT must contain appropriate claims, including:

- `iss`: Token issuer.
- `aud`: Intended API audience.
- `sub`: Authenticated user identifier.
- `iat`: Issued timestamp.
- `nbf`: Not-before timestamp, where applicable.
- `exp`: Expiration timestamp.
- `jti`: Unique token identifier.
- `sid`: Associated session identifier.

Additional claims may be included when justified.

The backend must:

- Use a maintained JWT library compatible with PHP.
- Never implement JWT cryptographic signing or verification manually.
- Pin an explicitly approved signing algorithm.
- Reject unexpected algorithms.
- Validate issuer, audience, expiration, and required claims.
- Use a strong secret or private key managed outside source control.

The frontend must never be responsible for validating JWT authorization decisions.

## 4.4 Access Token Storage

Access Tokens must only be stored in application memory.

Prohibited storage locations:

- Local Storage.
- Session Storage.
- IndexedDB.
- Persistent browser storage.

The Access Token must be attached to protected API requests through the Axios Authorization header:

`Authorization: Bearer <access_token>`

The frontend may retain non-sensitive user profile information for interface rendering.

However, profile information must not be treated as proof of authentication.

## 4.5 Refresh Token Storage

The Refresh Token must be stored in an HttpOnly cookie.

Required cookie attributes:

| Attribute | Requirement |
|---|---|
| HttpOnly | true |
| Secure | true in production |
| Path | Restricted to refresh-related endpoints where practical |
| SameSite | Configurable based on deployment |
| Persistent Expires | Not set |
| Persistent Max-Age | Not set |

The cookie must be a browser session cookie.

The backend must also enforce the four-hour absolute expiration through database records.

The system must not rely exclusively on browser cookie expiration.

### Deployment-specific cookie configuration

For same-site frontend and backend deployments, use an appropriate `SameSite=Lax` configuration where possible.

For genuinely cross-site deployments, `SameSite=None; Secure` may be required.

Cross-site deployment must also account for browser restrictions on third-party cookies.

The implementation must not assume that enabling `SameSite=None` guarantees cookie availability.

If the selected browser or hosting environment blocks the required cookie behavior, the deployment must support an alternative architecture, such as same-site custom subdomains or a reverse proxy.

Cookie configuration must be environment-driven rather than hardcoded.

---

# 5. SESSION MANAGEMENT

## 5.1 Session Architecture

Every successful login must create an independent session.

A user may have multiple active sessions simultaneously.

Example:

- Admin logs in using a laptop.
- The same Admin logs in using a smartphone.
- Both sessions remain active independently.

A new login must not automatically revoke existing sessions.

## 5.2 Session Database

The backend must introduce dedicated database storage for authentication sessions.

The proposed primary table is:

`user_sessions`

Recommended columns:

| Column | Type | Description |
|---|---|---|
| id | BIGINT | Primary key |
| user_id | INT | References users.id |
| session_id | VARCHAR(64) | Unique session identifier |
| refresh_token_hash | CHAR(64) | Current refresh token hash |
| expires_at | DATETIME | Absolute expiration |
| revoked_at | DATETIME | Revocation timestamp |
| created_at | DATETIME | Session creation |
| last_used_at | DATETIME | Last successful refresh |
| user_agent | VARCHAR(500) | Browser information |

Recommended constraints:

- Primary key on `id`.
- Unique index on `session_id`.
- Index on `user_id`.
- Index on `expires_at`.
- Foreign key to `users.id` where compatible with the existing schema.

The implementation must review the existing database engine, column types, and foreign key compatibility before migration.

### Refresh Token History

The system must also maintain sufficient token history to detect reuse of previously rotated Refresh Tokens.

A dedicated table may be introduced:

`refresh_token_history`

Recommended fields:

- `id`
- `session_id`
- `token_hash`
- `used_at`

The table must have appropriate indexes and uniqueness constraints.

The system must never store raw Refresh Tokens in the database.

## 5.3 Session Expiration

A session becomes invalid when:

- Its absolute expiration is reached.
- The session is revoked.
- The associated user no longer exists.
- The associated account is no longer permitted to authenticate, according to the account status rules available in the application.

The backend must validate session status when processing protected requests.

## 5.4 Browser Closure Behavior

The system must use session cookies rather than persistent cookies for Refresh Tokens.

Expected behavior:

1. User logs in.
2. Backend creates a session.
3. Browser receives the session cookie.
4. User closes the browser.
5. The browser session cookie is normally discarded.
6. User opens the application again.
7. The frontend cannot restore authentication without a valid refresh credential.
8. User is redirected to the login page.

Important limitation:

Some browsers can restore session cookies when restoring a previous browser session.

Therefore, session-cookie expiration is a best-effort mechanism and cannot guarantee detection of every browser closure.

The backend must still enforce its own session expiration and revocation rules.

## 5.5 Session Revocation

The backend must support revoking the current session.

Revocation must:

- Mark the session as revoked.
- Invalidate its Refresh Token.
- Prevent subsequent token refresh.
- Prevent protected API requests associated with that session.

The implementation must ensure that a revoked session cannot continue using an otherwise unexpired JWT.

The backend may achieve this by validating the associated session identifier against active session records during protected requests.

Global logout across all devices is not required in this project version.

## 5.6 Refresh Token Rotation

Every successful refresh operation must generate a new Refresh Token.

The rotation process:

1. Receive the Refresh Token from the HttpOnly cookie.
2. Hash the received token.
3. Locate the corresponding active session.
4. Validate its expiration and revocation status.
5. Verify that the token matches the current session token.
6. Generate a new cryptographically secure Refresh Token.
7. Store the new token hash.
8. Record the previous token in the refresh token history.
9. Generate a new Access Token.
10. Set the new Refresh Token cookie.
11. Return the new Access Token.

All database operations involved in rotation must be performed atomically using transactions and appropriate row locking or conditional updates.

### Refresh Token Reuse Detection

If a previously rotated token is presented again:

- Identify the associated session.
- Revoke that session.
- Reject the request.
- Require the user to authenticate again.

This behavior protects against Refresh Token replay.

Concurrent refresh operations must be handled safely to avoid incorrectly revoking a valid session.

---

# 6. AUTHENTICATION API REQUIREMENTS

## 6.1 Login Endpoint

Endpoint:

`POST /api/login.php`

Responsibilities:

- Accept `nomor_porsi` and `password`.
- Validate request input.
- Retrieve the corresponding user.
- Verify the password using `password_verify()`.
- Apply rate limiting.
- Generate a new session.
- Generate an Access Token.
- Generate an opaque Refresh Token.
- Store the Refresh Token hash.
- Set the Refresh Token cookie.
- Return user profile information and Access Token.

The existing user response structure must remain compatible where practical.

Expected response:

```json
{
  "status": "success",
  "message": "Login berhasil",
  "data": {
    "accessToken": "<jwt_access_token>",
    "user": {
      "id": 1,
      "fullName": "Admin",
      "portionNumber": "0011223344",
      "role": "admin",
      "zone": null,
      "photoUrl": null,
      "isCompleted": true
    }
  }
}
```

The response must never include:

- Raw Refresh Token.
- Password.
- Password hash.
- JWT signing secret.
- Internal session credentials.

Authentication errors must not reveal whether a particular account exists.

## 6.2 Refresh Endpoint

Endpoint:

`POST /api/refresh.php`

Responsibilities:

- Read the Refresh Token from its HttpOnly cookie.
- Validate the token.
- Validate the associated session.
- Enforce absolute expiration.
- Detect token reuse.
- Rotate the Refresh Token.
- Generate a new Access Token.
- Return the new Access Token.

The Refresh Token must never be accepted from Local Storage, Session Storage, request JSON, or query parameters.

Expected response:

```json
{
  "status": "success",
  "message": "Token refreshed successfully",
  "data": {
    "accessToken": "<new_jwt_access_token>"
  }
}
```

If refresh fails, the backend must return an appropriate unauthorized response and clear the relevant authentication cookies.

## 6.3 Logout Endpoint

Endpoint:

`POST /api/logout.php`

Responsibilities:

- Identify the current session.
- Revoke the current session in MySQL.
- Invalidate the Refresh Token.
- Clear the Refresh Token cookie.
- Return a successful logout response.

Logout must remain possible even when the Access Token has expired, provided the Refresh Token and CSRF validation are valid.

## 6.4 Check Authentication Endpoint

Endpoint:

`GET /api/check-auth.php`

Responsibilities:

- Validate the supplied Access Token.
- Validate the associated session.
- Retrieve current user information.
- Retrieve the current role and zone from the database.
- Return the current authentication status.

This endpoint must not treat frontend profile information as an authentication credential.

Expected response:

```json
{
  "status": "success",
  "authenticated": true,
  "data": {
    "id": 1,
    "fullName": "Admin",
    "portionNumber": "0011223344",
    "role": "admin",
    "zone": null,
    "photoUrl": null,
    "isCompleted": true
  }
}
```

---

# 7. BACKEND AUTHENTICATION MIDDLEWARE

## 7.1 Centralized Authentication

The existing session-based authentication implementation in `api/auth.php` must be audited and migrated to a centralized token-based authentication mechanism.

The new authentication middleware must:

1. Read the Authorization header.
2. Extract the Bearer Access Token.
3. Validate the JWT signature.
4. Validate token claims.
5. Check expiration.
6. Retrieve the associated session.
7. Confirm that the session remains active.
8. Retrieve the current user from the database.
9. Return the authenticated user context.

The authenticated user context must contain:

- User ID.
- Full name.
- Current role.
- Current zone.
- Session ID.

The role and zone used for authorization must come from trusted backend data.

## 7.2 Existing Endpoint Integration

All protected endpoints must use the new authentication middleware.

Endpoints to audit include:

- `api/admin.php`
- `api/leader.php`
- `api/user.php`
- Finance-related API operations.
- Attendance-related API operations.
- Other protected endpoints discovered during the audit.

No protected endpoint may continue relying exclusively on `PHPSESSID` or frontend-stored user information.

Public endpoints must remain accessible without authentication when their business requirements explicitly allow it.

## 7.3 Authorization Preservation

The existing role structure must remain:

| Database Role | Application Role |
|---|---|
| admin | Admin |
| leader | Leader |
| user | Jamaah |

Existing permission boundaries must be preserved.

The backend must independently validate:

- Role permissions.
- Zone restrictions.
- Resource ownership.
- Requested operation permissions.

The frontend must not be trusted to enforce authorization.

---

# 8. FRONTEND AUTHENTICATION REQUIREMENTS

## 8.1 Centralized Axios Instance

The existing Axios configuration must be upgraded into a centralized authentication-aware API client.

Responsibilities:

- Attach the current Access Token.
- Include credentials where required.
- Handle authentication errors.
- Manage token refresh.
- Retry failed requests safely.
- Prevent duplicated refresh requests.

All protected API requests should use the centralized Axios instance.

## 8.2 Request Interceptor

The request interceptor must:

1. Retrieve the current Access Token from application memory.
2. Attach it to the Authorization header.
3. Send the request through the configured API client.

Example:

```javascript
config.headers.Authorization = `Bearer ${accessToken}`;
```

The frontend must not retrieve authentication credentials from Local Storage.

## 8.3 Response Interceptor

The response interceptor must detect HTTP 401 responses.

Expected behavior:

1. Detect an unauthorized response.
2. Determine whether the request has already been retried.
3. Request a new Access Token through the refresh endpoint.
4. Wait for the refresh operation if another request is already refreshing.
5. Update the in-memory Access Token.
6. Retry the original request once.
7. If refresh fails, clear authentication state and redirect to login.

The implementation must prevent infinite retry loops.

HTTP 403 responses must not automatically trigger token refresh. They represent authorization denial, not necessarily authentication expiration.

## 8.4 Concurrent Refresh Protection

Implement a single-flight refresh mechanism.

If several API requests receive HTTP 401 simultaneously, only one refresh request should be sent.

Other requests must wait for the same refresh operation.

After a successful refresh, waiting requests may retry with the new Access Token.

## 8.5 Authentication State

The frontend must have a centralized authentication state.

Recommended states:

- `initializing`
- `authenticated`
- `unauthenticated`
- `refreshing`

The authentication state must not be initialized as authenticated merely because user information exists in Local Storage.

The frontend must establish authentication through a valid Access Token or a successful refresh operation.

## 8.6 Protected Routes

All protected routes must use the centralized authentication state.

Expected behavior:

- Unauthenticated users are redirected to login.
- Authenticated users can access authorized pages.
- Users cannot access pages restricted to other roles.
- Expired authentication is handled through the refresh mechanism.
- Failed refresh operations result in logout and redirection.

Existing route structures and navigation behavior must be preserved.

## 8.7 User Profile Storage

The frontend may retain non-sensitive user information for interface rendering.

Permitted information includes:

- `id`
- `fullName`
- `portionNumber`
- `role`
- `zone`
- `photoUrl`
- `isCompleted`

However:

- These values must not be treated as authentication proof.
- They must not grant API access.
- They must be refreshed from trusted backend responses.
- Any stale profile data must be cleared after authentication failure.

---

# 9. CORS AND CSRF SECURITY

## 9.1 CORS Configuration

The current CORS implementation reflects arbitrary request origins.

This behavior must be replaced with an explicit origin allowlist.

Example configuration:

```php
$allowedOrigins = [
    'https://simak-haji.vercel.app',
    'https://simak.my.id'
];
```

The actual list must be configurable through the deployment environment.

Requirements:

- Reject untrusted origins.
- Never reflect arbitrary origins.
- Use `Access-Control-Allow-Credentials: true` only where required.
- Never combine credentialed requests with wildcard origins.
- Handle OPTIONS preflight requests correctly.
- Set `Vary: Origin` when dynamically selecting an allowed origin.
- Restrict allowed HTTP methods.
- Restrict allowed request headers.

CORS must not be treated as a replacement for authentication or authorization.

## 9.2 CSRF Protection

Cookie-authenticated operations must use a dedicated CSRF protection mechanism.

The implementation must:

- Generate unpredictable CSRF tokens.
- Bind tokens to the relevant session.
- Validate CSRF tokens on protected cookie-authenticated operations.
- Validate request origin where appropriate.
- Reject missing or invalid CSRF tokens.
- Prevent cross-site state-changing requests.

The CSRF mechanism must work with both supported deployment configurations.

## 9.3 Cookie Configuration

All authentication cookies must be configured through centralized backend configuration.

Production cookies must use:

- `Secure`
- `HttpOnly` for Refresh Tokens
- Appropriate `SameSite`
- Restricted paths
- No unnecessary persistent expiration

The frontend must use Axios `withCredentials: true` for endpoints requiring cookie transport.

---

# 10. ADDITIONAL SECURITY REQUIREMENTS

## 10.1 Password Security

The existing password implementation uses:

```php
password_hash($password, PASSWORD_DEFAULT);
```

And:

```php
password_verify($password, $storedHash);
```

These mechanisms must be preserved.

Additional requirements:

- Never store plaintext passwords.
- Never return password hashes through API responses.
- Use `password_needs_rehash()` where appropriate.
- Maintain compatibility with existing password hashes.
- Avoid unnecessary password resets during migration.

## 10.2 Login Rate Limiting

Implement protection against brute-force login attempts.

Requirements:

- Limit repeated failed login attempts.
- Apply throttling based on appropriate identifiers, including account and IP address.
- Use progressive delay or temporary throttling.
- Avoid permanent account lockouts that could be abused for denial of service.
- Return generic authentication errors.
- Log security-relevant events without recording credentials.

Rate limiting must work across multiple application instances if the deployment architecture requires it.

## 10.3 SQL Injection Protection

Audit all relevant SQL operations.

Requirements:

- Use PDO prepared statements.
- Validate user input.
- Avoid unsafe dynamic SQL construction.
- Validate dynamic column names and sort directions against explicit allowlists.
- Preserve existing database relationships.

## 10.4 XSS Protection

Audit frontend and backend rendering.

Requirements:

- Avoid unsafe HTML injection.
- Sanitize HTML where necessary.
- Validate uploaded content.
- Escape output correctly.
- Configure suitable security headers.
- Apply an appropriate Content Security Policy without breaking existing application functionality.

## 10.5 HTTP Security Headers

The backend and frontend hosting configuration must implement suitable security headers.

Consider:

- `X-Content-Type-Options: nosniff`
- `Referrer-Policy`
- `Content-Security-Policy`
- `Strict-Transport-Security` for HTTPS production deployments
- Appropriate frame protection through CSP `frame-ancestors`

The implementation must account for the fact that frontend and backend may be hosted separately.

## 10.6 Logging Security

Security logs must not contain:

- Passwords.
- Raw Access Tokens.
- Raw Refresh Tokens.
- Cookie values.
- JWT signing secrets.
- Sensitive authentication headers.

Relevant security events should be logged, including:

- Successful login.
- Failed login.
- Successful token refresh.
- Refresh token reuse detection.
- Logout.
- Session revocation.
- Rejected authentication attempts.
- Authorization failures.

Existing `logger.php` and `finance_audit_logs` must be reviewed before creating additional logging mechanisms.

---

# 11. DEPLOYMENT CONFIGURATION

## 11.1 Environment Configuration

Security-sensitive configuration must not be hardcoded.

The backend must support environment-based configuration.

Recommended configuration variables:

```env
APP_ENV=production

APP_URL=https://simak.my.id

FRONTEND_ORIGINS=https://simak-haji.vercel.app

JWT_SECRET=<strong-secret>

JWT_ISSUER=https://simak-api.my.id

JWT_AUDIENCE=simak-api

ACCESS_TOKEN_TTL=900

REFRESH_TOKEN_TTL=14400

COOKIE_SECURE=true

COOKIE_SAMESITE=Lax
```

These values are examples of configuration requirements.

The final implementation must adapt issuer, audience, origins, and cookie settings to the actual deployment architecture.

For asymmetric JWT signing, use appropriate private/public key configuration instead of a shared JWT secret.

## 11.2 Deployment Scenarios

The system must support:

**Scenario A: Cross-site deployment**

Frontend and backend operate on different sites.

The backend must use explicit CORS configuration and the appropriate cookie settings.

The implementation must document browser compatibility limitations related to third-party cookies.

**Scenario B: Same-site deployment**

Frontend and backend operate on the same site.

The system should support same-site cookie configuration and appropriate CORS restrictions.

The frontend must not need source-code modifications simply because the backend URL changes.

## 11.3 HTTPS Enforcement

Production authentication endpoints must require HTTPS.

Sensitive credentials and tokens must never be transmitted over unencrypted HTTP.

---

# 12. MIGRATION STRATEGY

## 12.1 General Requirements

The migration must be performed carefully to avoid disrupting existing SIMAK functionality.

Before implementation, the AI Agent must inspect:

- Existing authentication files.
- Existing session usage.
- All API entry points.
- Existing Axios instances.
- Local Storage usage.
- Protected routes.
- Role authorization.
- Finance authentication.
- Attendance authentication.

The agent must document findings before changing the existing architecture.

## 12.2 Migration Steps

**Phase 1 — Security Audit**

- Identify all authentication mechanisms.
- Identify all session-dependent endpoints.
- Identify all protected API endpoints.
- Identify existing Local Storage credentials.
- Identify existing authorization checks.
- Identify CORS and cookie configurations.
- Identify possible security vulnerabilities.

Deliverable: Security Audit Report.

**Phase 2 — Backend Authentication Foundation**

- Implement centralized authentication configuration.
- Integrate a maintained JWT library.
- Implement Access Token generation and validation.
- Implement Refresh Token generation.
- Implement session database tables.
- Implement session validation.
- Implement Refresh Token rotation.

**Phase 3 — Authentication API**

- Upgrade login endpoint.
- Implement refresh endpoint.
- Implement logout endpoint.
- Implement check-auth endpoint.
- Implement CSRF protection.
- Implement login rate limiting.

**Phase 4 — Backend Endpoint Migration**

- Integrate authentication middleware.
- Migrate admin endpoints.
- Migrate leader endpoints.
- Migrate user endpoints.
- Migrate Finance endpoints.
- Migrate Attendance endpoints.
- Audit all remaining protected endpoints.

**Phase 5 — Frontend Migration**

- Implement centralized Axios instance.
- Implement request interceptor.
- Implement response interceptor.
- Implement single-flight refresh.
- Implement authentication state.
- Update protected routes.
- Update login and logout flows.
- Remove Local Storage-based authentication.

**Phase 6 — Security Hardening**

- Fix CORS configuration.
- Implement security headers.
- Audit SQL queries.
- Audit XSS risks.
- Implement CSRF protection.
- Review error handling and logging.

**Phase 7 — Testing and Verification**

- Perform authentication tests.
- Perform authorization tests.
- Perform token expiration tests.
- Perform session revocation tests.
- Perform cross-origin cookie tests.
- Perform regression tests.

**Phase 8 — Legacy Authentication Removal**

Only after successful verification:

- Remove obsolete PHP session authentication.
- Remove unused authentication functions.
- Remove old authentication-related frontend logic.
- Remove obsolete cookie dependencies.
- Verify that no protected endpoint still accepts legacy authentication.

The legacy system must not be removed before the new system has been verified.

---

# 13. FUNCTIONAL REQUIREMENTS

| ID | Requirement | Priority |
|---|---|---|
| AUTH-001 | Users can log in using nomor_porsi and password | Critical |
| AUTH-002 | Backend verifies passwords securely | Critical |
| AUTH-003 | Backend generates JWT Access Tokens | Critical |
| AUTH-004 | Access Tokens expire after 15 minutes | Critical |
| AUTH-005 | Refresh Tokens expire after 4 hours | Critical |
| AUTH-006 | Refresh Tokens use HttpOnly cookies | Critical |
| AUTH-007 | Refresh Token rotation is implemented | Critical |
| AUTH-008 | Refresh Token reuse is detected | Critical |
| AUTH-009 | Users can log out from the current session | Critical |
| AUTH-010 | Authentication is centralized | Critical |
| AUTH-011 | All protected endpoints validate authentication | Critical |
| AUTH-012 | Existing role permissions are preserved | Critical |
| AUTH-013 | Multiple simultaneous sessions are supported | High |
| AUTH-014 | Browser session restoration does not bypass backend validation | High |
| AUTH-015 | Frontend uses in-memory Access Token storage | Critical |
| AUTH-016 | Axios interceptors manage token refresh | High |
| AUTH-017 | Failed refresh redirects users to login | Critical |
| AUTH-018 | CSRF protection is implemented for cookie-authenticated operations | High |
| AUTH-019 | CORS uses an explicit allowlist | High |
| AUTH-020 | Login rate limiting is implemented | High |
| AUTH-021 | Existing user profile data remains compatible | High |
| AUTH-022 | Deployment configuration supports both domain scenarios | High |

---

# 14. NON-FUNCTIONAL REQUIREMENTS

## 14.1 Performance

- Authentication middleware must avoid unnecessary database operations.
- Database indexes must support efficient session lookups.
- Refresh requests must not create unnecessary sessions.
- Concurrent refresh requests must be handled safely.
- Token validation must not introduce significant API latency.

## 14.2 Maintainability

- Authentication logic must be centralized.
- Avoid duplicating token validation across controllers.
- Use reusable backend middleware.
- Keep environment-specific configuration outside application logic.
- Maintain clear separation between authentication and authorization.

## 14.3 Compatibility

- Preserve existing API business logic.
- Preserve the existing database tables unless changes are required for security.
- Preserve the existing role structure.
- Preserve existing frontend navigation.
- Preserve existing Finance and Attendance functionality.

## 14.4 Reliability

- Failed refresh operations must not leave users in an inconsistent authentication state.
- Session rotation must use database transactions.
- Invalid sessions must never be restored.
- Authentication failures must be handled consistently.

---

# 15. ACCEPTANCE CRITERIA

The security update is considered complete only when all mandatory acceptance criteria pass.

## 15.1 Login

- [ ] Admin can log in successfully.
- [ ] Leader can log in successfully.
- [ ] Jamaah can log in successfully.
- [ ] Invalid credentials are rejected.
- [ ] Passwords are never returned by the API.
- [ ] Access Token is returned successfully.
- [ ] Refresh Token is issued through an HttpOnly cookie.
- [ ] Refresh Token is stored only as a hash in the database.
- [ ] Login rate limiting works.

## 15.2 Access Token

- [ ] Access Token is stored only in frontend memory.
- [ ] Access Token expires after 15 minutes.
- [ ] Expired Access Tokens cannot access protected endpoints.
- [ ] Invalid JWT signatures are rejected.
- [ ] Invalid issuer or audience is rejected.
- [ ] Revoked sessions cannot continue using an otherwise valid Access Token.

## 15.3 Refresh Token

- [ ] Valid Refresh Tokens generate new Access Tokens.
- [ ] Every successful refresh rotates the Refresh Token.
- [ ] Previous Refresh Tokens cannot be reused.
- [ ] Reuse detection revokes the affected session.
- [ ] Refresh Tokens expire after four hours from initial login.
- [ ] Refresh Tokens cannot be accessed through JavaScript.
- [ ] Refresh Tokens cannot be supplied through Local Storage or request parameters.

## 15.4 Session Management

- [ ] Multiple devices can maintain independent sessions.
- [ ] Logging in on another device does not revoke existing sessions.
- [ ] Logout revokes the current session.
- [ ] Revoked sessions cannot refresh tokens.
- [ ] Browser session cookies are configured without persistent expiration.
- [ ] Restored or stale sessions cannot bypass backend validation.

## 15.5 Authorization

- [ ] Admin permissions remain unchanged.
- [ ] Leader permissions remain restricted to authorized zones.
- [ ] Jamaah permissions remain restricted to authorized resources.
- [ ] Unauthorized role access returns HTTP 403.
- [ ] Missing or invalid authentication returns HTTP 401.
- [ ] Manipulating frontend role information does not grant additional permissions.

## 15.6 Frontend

- [ ] Axios request interceptor attaches the Access Token.
- [ ] Axios response interceptor detects HTTP 401.
- [ ] Concurrent requests share one refresh operation.
- [ ] Original requests are retried only once.
- [ ] Failed refresh redirects users to login.
- [ ] Authentication state is centralized.
- [ ] Local Storage is not used to store authentication credentials.

## 15.7 API Security

- [ ] CORS rejects untrusted origins.
- [ ] Credentialed requests never use wildcard origins.
- [ ] CSRF protection works on cookie-authenticated operations.
- [ ] SQL queries use parameterized statements.
- [ ] XSS-related rendering risks are addressed.
- [ ] Security-sensitive information is not exposed in logs.
- [ ] Production errors do not expose stack traces or internal configuration.

## 15.8 Deployment

- [ ] Authentication works with same-site deployment.
- [ ] Authentication works with supported cross-site deployment.
- [ ] Cookie behavior is verified in supported browsers.
- [ ] HTTPS is enforced in production.
- [ ] Environment configuration does not expose secrets.

---

# 16. SECURITY TESTING REQUIREMENTS

The AI Agent must provide test evidence for the following scenarios.

| Test ID | Test Scenario | Expected Result |
|---|---|---|
| SEC-001 | Login with valid credentials | Success |
| SEC-002 | Login with invalid password | Rejected |
| SEC-003 | Access endpoint without token | HTTP 401 |
| SEC-004 | Access endpoint with expired token | HTTP 401 |
| SEC-005 | Access endpoint with manipulated JWT | HTTP 401 |
| SEC-006 | Refresh using valid token | New tokens issued |
| SEC-007 | Reuse an old Refresh Token | Session revoked |
| SEC-008 | Refresh after four-hour expiration | Rejected |
| SEC-009 | Logout current session | Session revoked |
| SEC-010 | Use token after session revocation | Rejected |
| SEC-011 | Jamaah accesses admin endpoint | HTTP 403 |
| SEC-012 | Leader accesses another zone's restricted data | Rejected |
| SEC-013 | Request from untrusted origin | CORS rejected |
| SEC-014 | CSRF token missing or invalid | Request rejected |
| SEC-015 | SQL Injection payload | No unauthorized database operation |
| SEC-016 | XSS payload rendered in user content | Not executed |
| SEC-017 | Multiple simultaneous refresh requests | One coordinated refresh |
| SEC-018 | Browser reopened without valid session cookie | Login required |
| SEC-019 | Login from multiple devices | Independent sessions |
| SEC-020 | Existing Finance and Attendance operations | Continue working correctly |

Testing must be performed in a controlled environment before production deployment.

---

# 17. AI AGENT IMPLEMENTATION GUIDELINES

This section defines mandatory instructions for the AI coding agent.

## 17.1 Audit Before Implementation

The agent must inspect the existing codebase before making modifications.

The agent must not assume that the current authentication implementation is consistent across all endpoints.

The agent must identify:

- Existing PHP session usage.
- Authentication functions.
- Protected API endpoints.
- Existing authorization logic.
- Axios configurations.
- Local Storage usage.
- Existing Finance and Attendance authentication.
- Database dependencies.

The agent must provide an audit summary before implementation.

## 17.2 Preserve Existing Functionality

The agent must not:

- Rebuild unrelated modules.
- Change business logic unnecessarily.
- Change the existing role structure.
- Change zone-based authorization rules.
- Modify Finance business rules.
- Modify Attendance business rules.
- Remove existing functionality without an explicit requirement.

## 17.3 Database Migration

All database changes must use versioned SQL migration files.

Requirements:

- Do not delete existing user records.
- Do not modify existing password hashes unnecessarily.
- Use appropriate indexes and constraints.
- Document database changes.
- Provide rollback considerations.
- Verify migration compatibility with the existing MySQL database.

## 17.4 Security Implementation

The agent must:

- Use maintained cryptographic libraries.
- Never implement JWT cryptography manually.
- Use cryptographically secure random token generation.
- Store only hashed Refresh Tokens.
- Use database transactions for token rotation.
- Prevent race conditions.
- Validate authentication on the backend.
- Keep secrets outside source control.
- Avoid exposing sensitive data in logs.

## 17.5 Implementation Workflow

The agent must follow this sequence:

1. Inspect the existing project.
2. Produce a Security Audit Report.
3. Identify affected files and dependencies.
4. Propose the implementation structure.
5. Implement database migrations.
6. Implement backend authentication.
7. Integrate authentication middleware.
8. Migrate protected API endpoints.
9. Implement frontend authentication.
10. Apply additional security hardening.
11. Execute security tests.
12. Execute regression tests.
13. Document the final implementation.

The agent must not perform a large, uncontrolled rewrite.

Changes should be incremental and verifiable.

## 17.6 Documentation Requirements

The agent must provide:

- Security Audit Report.
- Updated Authentication Architecture.
- Database Migration Documentation.
- API Endpoint Documentation.
- Environment Configuration Documentation.
- Deployment Instructions.
- Security Testing Report.
- Known Limitations.

---

# 18. OUT OF SCOPE

The following features are not required in this project version:

- Multi-factor authentication (MFA).
- Social login.
- OAuth2 / OpenID Connect integration.
- Logout from all devices.
- Passwordless authentication.
- Biometric authentication.
- Device fingerprint-based authentication.
- Mandatory password reset for all existing users.
- Complete redesign of the SIMAK application.

These features may be considered in future security updates.

---

# 19. PROJECT SUCCESS METRICS

The project is considered successful when:

1. All protected API endpoints use centralized authentication.
2. No authentication credentials remain in Local Storage.
3. Access Token expiration is enforced.
4. Refresh Token rotation works correctly.
5. Refresh Token reuse is detected.
6. Session revocation is enforced.
7. Existing role permissions remain intact.
8. Existing Finance and Attendance functionalities continue working.
9. CORS and CSRF protections are verified.
10. Both deployment configurations are documented and tested.
11. All mandatory acceptance criteria pass.
12. No known critical or high-severity vulnerability introduced by the update remains unresolved.

---

# 20. FINAL TECHNICAL DECISIONS

The following decisions form the baseline for implementation.

| Item | Final Decision |
|---|---|
| Authentication Architecture | JWT Access Token + Opaque Refresh Token |
| Access Token Lifetime | 15 minutes |
| Refresh Token Lifetime | 4 hours absolute |
| Refresh Token Rotation | Required |
| Refresh Token Reuse Detection | Required |
| Access Token Storage | Application Memory |
| Refresh Token Storage | HttpOnly Session Cookie |
| Refresh Token Database Storage | SHA-256 Hash |
| Session Management | MySQL |
| Concurrent Sessions | Allowed |
| Current Session Logout | Required |
| Logout All Devices | Not Required |
| Browser Closure Behavior | Require login when session cookie is unavailable |
| Authentication Middleware | Centralized |
| Authorization | Backend-enforced RBAC |
| Password Hashing | Existing PHP password_hash() |
| Frontend HTTP Client | Axios with Interceptors |
| CORS | Explicit Allowlist |
| CSRF | Required for cookie-authenticated operations |
| Backend | PHP Native 8.3 |
| Database | MySQL |
| Deployment | Same-site and cross-site configurations supported |

---

# 21. REFERENCES

The implementation should follow the official security documentation below.

1. OWASP Top 10 2025  
   https://owasp.org/Top10/

2. OWASP Application Security Verification Standard (ASVS)  
   https://owasp.org/www-project-application-security-verification-standard/

3. OWASP Authentication Cheat Sheet  
   https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html

4. OWASP Session Management Cheat Sheet  
   https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html

5. OWASP JSON Web Token Cheat Sheet  
   https://cheatsheetseries.owasp.org/cheatsheets/JSON_Web_Token_for_Java_Cheat_Sheet.html

6. OWASP Cross-Site Request Forgery Prevention Cheat Sheet  
   https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html

7. OWASP Cross-Origin Resource Sharing Cheat Sheet  
   https://cheatsheetseries.owasp.org/cheatsheets/Cross-Origin_Resource_Sharing_Cheat_Sheet.html

8. PHP Password Hashing Documentation  
   https://www.php.net/manual/en/book.password.php

9. PHP Session Security Documentation  
   https://www.php.net/manual/en/session.security.ini.php

10. PHP JWT Implementation Reference — Firebase PHP-JWT  
    https://github.com/firebase/php-jwt

---

**END OF PRODUCT REQUIREMENTS DOCUMENT**

**Document Version:** 1.0.0  
**Project:** SIMAK Security Update  
**Status:** Ready for Technical Review and AI Agent Implementation Planning