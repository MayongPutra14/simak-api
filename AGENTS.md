# SIMAK API — agent notes

Plain PHP + MySQL backend (no framework, build step, or test suite; Composer provides autoloading plus `firebase/php-jwt` and `vlucas/phpdotenv`). Code comments mix Indonesian and English; keep that style.

## Run and verify

- Served by XAMPP Apache from `C:\xampp\htdocs\simak_api`, so endpoints are `http://localhost/simak_api/api/<file>.php`.
- MySQL `simak_db` on `localhost:3306`, user `root`, empty password. Connection lives in `src/Core/koneksi.php`, which is gitignored — create it from `src/Core/koneksi-example.php` and fill in DB + external service credentials (values come from `.env` via `config/config.php`).
- There is no install/build/lint/test command. Verify changes by calling the affected endpoint against a running Apache + MySQL; request/response history is appended to `logs/api_request_YYYY-MM-DD.log`.

## Architecture

- `api/` holds **only public HTTP entrypoints** (`login.php`, `logout.php`, `refresh.php`, `check-auth.php`, `register.php`, `admin.php`, `leader.php`, `user.php`, `cron_update_event.php`); the public URL contract is `http://localhost/simak_api/api/<file>.php`. Each entrypoint bootstraps through `src/Core/http.php` (CORS, security headers, error handling); the logged entrypoints also require `src/Core/middleware.php` for `logIncomingRequest()`, then load `src/Core/koneksi.php` and delegate to a controller or service via `switch ($action)` (`?action=` or JSON/form body). Adding an endpoint means adding a `case` in the matching entrypoint **and** a controller method.
- Role split: `api/user.php` is shared (plus public hadith/doa proxy and exchange-rate actions), `api/admin.php` and `api/leader.php` hold role-specific actions. `login.php`, `logout.php`, `refresh.php`, `check-auth.php`, and `register.php` are standalone: no controller, no request logger.
- Controllers live in `src/Controllers/` (`AdminController`, `LeaderController`, `UserController`, `AdminLeaderFinanceController`, `JamaahFinanceController`) and reusable services in `src/Services/` (`AttendanceRecapService`, `ExchangeRateService`); shared bootstrap/helpers are in `src/Core/`. Admin and Leader controllers are largely duplicated — apply shared fixes to both. Each returns JSON through a private `response($statusCode, $statusText, $message, $data)` helper and exits.
- Composer PSR-4 maps `Simak\` to `src/` and is used by the namespaced classes in `src/Auth/` and `src/Http/`; controllers and services are global classes loaded with `require_once`.
- Event status (`mendatang`/`live`/`selesai`) is derived from `NOW()` and synced in two places: `syncEventStatuses()` inside the controllers and `api/cron_update_event.php`. Change both.
- Images are Cloudinary URLs stored in `users.gambar`; event materials are uploaded through multipart `$_FILES['material']` into `uploads/` and stored as `uploads/<filename>` in `events.file_path`.

## Gotchas

- Auth is centralized: `src/Auth/AuthMiddleware` validates the Bearer JWT, checks the `user_sessions` row, reloads the `users` row, and enforces role/zone (`admin.php` = admin, `leader.php` = leader + assigned zone, `user.php` = user). `login.php` issues the JWT plus refresh/CSRF cookies; `refresh.php` rotates them; `logout.php` revokes the session. Never trust `user_id` or `role` from the payload.
- `src/Core/http.php` sets `error_reporting(E_ALL)`, `display_errors=0`, and `log_errors=1`; errors are shown only when `APP_ENV` is local/testing and `APP_DEBUG=true`. Otherwise fatals surface as empty 500s, so use `logs/` and `error_log` for diagnosis.
- `api/cron_update_event.php` is gated to CLI or localhost; it requires `src/Core/koneksi.php` and syncs event statuses.
- Secrets are kept out of tracked files: `src/Core/koneksi.php` (gitignored) reads `.env` through `config/config.php`. Real credentials also appear in gitignored `scripts/cleanup_cloudinary.php` and prompt files. Do not add real credentials to tracked files. `src/Core/koneksi.php`, `.env`, `prompts/`, `scripts/`, `uploads/`, `logs/`, and `vendor/` are gitignored.
- `.htaccess` denies direct HTTP access to `config/`, `database/`, `docs/`, `logs/`, `prompts/`, `scripts/`, `src/`, and `vendor/`. Never move an entrypoint into `src/`, and never call a `src/Core/*.php` helper directly over HTTP.
- `prompts/` contains stale Indonesian working notes from earlier sessions, not documentation of record. Trust the code and route tables instead.
- Requests may be JSON or form-data, and the entrypoints fall back to `$_POST`; file endpoints require multipart so `$_FILES` is populated.
- CORS is centralized in `src/Http/HttpSecurity.php` and driven by `FRONTEND_ORIGINS` (comma-separated exact origins; the local `.env` lists `localhost:5173`, `127.0.0.1:5173`, `localhost:3000`). Disallowed origins get 403; update `.env` when the frontend origin changes.
- Commit messages follow Conventional Commits (`feat:`, `fix(scope):`).

## Backend Architecture & Routing Conventions

- **Action-Based POST Routing**: All API requests use HTTP `POST` routed via a `switch ($action)` dispatcher (e.g., `case 'get_profile':`, `case 'update_password':`). Use `snake_case` for all `action` names.
- **Controller & Request Handling**: Delegate business logic from the `switch ($action)` router directly to the appropriate controller method (e.g., `$userController->getMyAttendance($requestData)`).
- **Security & Auth**: Always extract the authenticated `user_id` from the verified session/token middleware—never trust raw user IDs passed in `$requestData` payloads.
- **API Contract Alignment**: Follow `docs/api-contract-attendance.md` (and any future feature contracts in `docs/`) strictly for JSON response wrappers, field names (`camelCase` or project standard), data types, and nullability rules.
- **Documentation & Task Tracking**: Refer to `docs/` for PRDs and API contracts before writing endpoint code.
- **Database Schema Reference**: Always inspect `database/schema.sql` to verify exact table names, column names, and data types before writing SQL queries.

## Database Schema & Migration Safety Rules

- **Schema Reference**: Always read `database/schema.sql` before writing SQL queries to match exact table and column names.
- **No Silent Schema Changes**: NEVER modify, drop, or alter existing production tables/columns silently. Always ask for explicit approval before proposing any database schema change.
- **Migration Log (`database/migrations.sql`)**: Whenever a schema change (new table, new column, or altered column) is approved, append the exact `ALTER TABLE` / `CREATE TABLE` query to `database/migrations.sql` with a date comment, update `database/schema.sql`, and explicitly list every SQL change in your final response so it can be safely applied to production.
