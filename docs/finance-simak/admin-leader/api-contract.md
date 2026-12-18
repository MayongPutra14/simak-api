# API Contract — Admin & Leader Finance (Shared Read Scope)

**Status:** Phase 1 contract — read-only shared surface. Updated for Security Update Phase 4: protected actions use the Bearer JWT middleware (401 authentication, 403 authorization); legacy `PHPSESSID` remains a temporary transition fallback only.
**Audience:** PHP backend and React frontend.
**Source:** `docs/finance-simak/prd-finance-feture-en-v2.md` §5.1–§5.2, §6, §7.6, §7.9, §8, §10.2–§10.3, §12–§13; the five HTML designs in `docs/finance-simak/admin-leader/designs/`; and `docs/finance-simak/jamaah/frontend-api-reference.md`.
**Table reuse:** `payment_items`, `user_payment_obligations`, `payment_transactions`, `exchange_rates` exactly as defined in `docs/finance-simak/jamaah/api-contract.md` §9. Do not recreate or alter them.

---

## 1. Scope

### 1.1 In scope (shared by Admin and Leader)

- Financial overview for pilgrim payments and organization cash (design 01).
- Jamaah payment summary list and per-jamaah drill-down (design 03).
- Organization zone finance list (design 02).
- Per-zone finance summary (design 04).
- Unified transaction history across both domains (design 05).
- `capabilities` and `scope` metadata so the same React component can hide Admin-only actions.

### 1.2 Out of scope / deferred to Phase 2

| Group | Deferred capabilities |
| ----- | --------------------- |
| Admin-only | `payment_items` create/update/deactivate and bulk apply; obligation assignment/generation; manual obligation status override with note; audit-log read; Holy Land Payment report; standalone live exchange-rate action. |
| Mutations (role-scoped) | Record/verify/reject jamaah payment; create/update/void organization finance transaction; transaction correction. |

No payment gateway, proof upload, USD support, or duplicate Holy Land transaction table is part of this contract.

---

## 2. Transport & role routing

| Item | Admin | Leader |
| ---- | ----- | ------ |
| Method / URL | `POST <VITE_API_BASE_URL>/admin.php` | `POST <VITE_API_BASE_URL>/leader.php` |
| Dev base | `http://localhost/simak_api/api` | `http://localhost/simak_api/api` |
| Prod base | `https://simak-api.my.id/api` | `https://simak-api.my.id/api` |
| Body dispatch | `body.action` | `body.action` |
| Query string | **None** — all parameters live in the JSON body | **None** |
| Request header | `Content-Type: application/json` | `Content-Type: application/json` |
| Auth header | `Authorization: Bearer <accessToken>` preferred; legacy `PHPSESSID` fallback only while `AUTH_LEGACY_SESSION_FALLBACK=true` | Same |
| Credentials | axios instance with `withCredentials: true` (auth cookies + temporary fallback) | axios instance with `withCredentials: true` |
| CORS | Entrypoint reflects `Origin` + `Access-Control-Allow-Credentials: true` | Same |

The same `action` name is implemented once and mounted on both entrypoints. Role is resolved from the verified auth middleware context and fresh `users` row, never from the request body.

### 2.1 Auth prerequisite

Log in through `login.php` and send the returned Access Token as `Authorization: Bearer <accessToken>`. During Phases 4–7 the middleware may accept the legacy `PHPSESSID` cookie when enabled and no Authorization header is present.

| Guard | Response |
| ----- | -------- |
| No / invalid / expired session | `401` · `Sesi login tidak valid, silakan login kembali.` |
| `admin.php` called by non-admin | `403` · `Endpoint ini hanya dapat diakses oleh admin.` |
| `leader.php` called by non-leader | `403` · `Endpoint ini hanya dapat diakses oleh leader.` |
| Leader session has no assigned zone | `403` · `Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.` |
| Leader sends `zone` / `batch` in the body | Ignored. Server uses the session scope; never widen it. |
| Leader requests a jamaah outside their zone | `403` · `Anda tidak memiliki akses ke data di luar zona Anda.` |

### 2.2 Frontend client rule

- Admin calls post to `admin.php`; Leader calls post to `leader.php`.
- Reuse the existing per-role axios instances in `src/utils/admin/api.js` and `src/utils/leader/api.js`; do not introduce a third axios client.
- Request and response fields in this finance contract use **camelCase**, matching the Jamaah finance contract. Do not copy the legacy attendance `per_page` convention.

---

## 3. Scope resolution (critical for the PHP backend)

The backend must resolve scope **before** running any query.

```php
// Authenticated context from AuthMiddleware; never read from the request body.
$role = $auth['role'] ?? null;

if ($role === 'admin') {
    $zone  = $body['zone']  ?? 'all';   // optional filter
    $batch = $body['batch'] ?? 'all';   // optional kloter filter
} elseif ($role === 'leader') {
    $zone  = $auth['zone'] ?? null;    // ignore body zone
    $batch = $auth['batch'] ?? 'all';  // body batch never widens scope
    if (!$zone) {
        fail(403, 'Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.');
    }
} else {
    fail(401, 'Sesi login tidak valid, silakan login kembali.');
}
```

| Action | Admin default | Admin optional filters | Leader effective scope |
| ------ | ------------- | ---------------------- | ---------------------- |
| `get_finance_overview` | All zones / all kloter | `zone`, `batch` (batch narrows `pilgrimSummary` only) | Session zone; body filters ignored |
| `get_jamaah_payment_summary` | All zones / all kloter | `search`, `zone`, `batch`, `status`, `page`, `perPage` | Session zone; body `zone`/`batch` ignored |
| `get_jamaah_payment_detail` | Any jamaah | `userId`, `transactionLimit` | Session zone only; cross-zone `userId` → `403` |
| `get_organization_finance` | All zones | `search`, `type`, `zone`, `period`, `page`, `perPage` | Session zone; body `zone` ignored |
| `get_zone_finance_summary` | All zones A–F or one zone | `zone`, `period` | Session zone only; `zones` has one row |
| `get_finance_transaction_history` | All zones | `search`, `type`, `zone`, `status`, `startDate`, `endDate`, `page`, `perPage` | Session zone; body `zone` ignored |

SQL scoping notes:

- Leader queries must append `AND u.zona = :session_zone` (pilgrim) or `AND t.zone = :session_zone` (organization).
- Admin queries use `(:zone = 'all' OR u.zona = :zone)` and `(:batch = 'all' OR u.kloter = :batch)`.
- Never build scope with string interpolation.
- Pre-aggregate transactions per obligation before joining, otherwise a multi-join multiplies `amount_idr` and inflates `paidAmount`.

`batch` is the JSON name for the kloter. It maps to the legacy `users.kloter` / `users.batch` column depending on the real schema.

Never trust body `leader_id`, `user_id`, `zone`, or `batch` for scope. Only the verified auth middleware context identifies the leader and the assigned zone/kloter.

---

## 4. Envelopes, status codes, and data types

### 4.1 Success (`200`)

```json
{ "status": "success", "message": "…", "data": {} }
```

`data` is always present and never `null`. `capabilities` and `scope` are present on every `200`.

### 4.2 Validation failure (`400`)

```json
{
  "status": "failed",
  "message": "Parameter permintaan tidak valid.",
  "errors": { "perPage": "perPage harus bilangan bulat antara 5 dan 50." }
}
```

`errors` always contains exactly one field: the first offending field.

### 4.3 Auth failure (`401` / `403`) / server error (`500`)

`401` (missing/invalid authentication):

```json
{ "status": "failed", "message": "Sesi login tidak valid, silakan login kembali." }
```

`403` (authenticated but not authorized) uses the same envelope with the exact Indonesian role/zone/cross-zone message shown in §8.

`500`:

```json
{ "status": "error", "message": "Terjadi kesalahan pada server. Silakan coba lagi." }
```

| Code | `status` | `data` | `errors` | When |
| ---- | -------- | ------ | -------- | ---- |
| `200` | `success` | always present | omitted | Handled. |
| `400` | `failed` | omitted | always present, one field | Invalid filter, malformed JSON, unknown action, out-of-range page. |
| `401` | `failed` | omitted | omitted | No / invalid / expired session. |
| `403` | `failed` | omitted | omitted | Wrong entrypoint role, leader without zone, cross-zone detail. |
| `500` | `error` | omitted | omitted | DB failure, unexpected exception. Never leaks SQL or stack traces. |

Rules:

- `message` is Indonesian and safe to render verbatim.
- Never return `200` + `status: "failed"`.
- Unknown `action` returns `400` with `errors.action` (this replaces the legacy `404` router branch).
- The frontend reads errors from `error.response.data.message` and falls back to a generic Indonesian message when the body is not JSON.

### 4.4 Strict data types

| Kind | JSON form | Example |
| ---- | --------- | ------- |
| IDR money | raw integer `number`, no `"Rp"`, no separators, no decimals | `45000000` |
| Foreign amount | `number`, max 2 decimals | `3529.41` |
| Exchange rate | `number`, max 4 decimals | `4250` |
| Percentage | `number`, 0–100, 1 decimal | `74.3` |
| Date | `YYYY-MM-DD` | `"2025-05-14"` |
| Timestamp | ISO-8601 `+07:00` (WIB) | `"2025-05-14T14:22:00+07:00"` |
| Numeric IDs | `number` | `42` |
| Ledger reference | `string` | `"TRX-2025-0128"` |
| Booleans | `true` / `false` | `true` |
| Empty list | `[]` | `"items": []` |
| Empty scalar | `null` — never `""`, `"NULL"`, `"-"` | `"dueDate": null` |

`pagination.totalPages` is `0` when the result set is empty. `balance` may be negative; individual `amount` values are always positive.

---

## 5. Enums & display labels

| Field | API value | UI label (Indonesian) |
| ----- | --------- | --------------------- |
| obligation `category` | `pilgrim_payment` | Pembayaran Jamaah |
| obligation `category` | `holy_land_payment` | Pembayaran Tanah Suci |
| jamaah aggregate `status` | `paid` | Lunas |
| jamaah aggregate `status` | `partial` | Dibayar Sebagian |
| jamaah aggregate `status` | `unpaid` | Belum Lunas |
| organization `type` | `income` | Pemasukan |
| organization `type` | `expense` | Pengeluaran |
| history `type` | `jamaah_payment` | Pembayaran Jamaah |
| history `type` | `organization_income` | Pemasukan Organisasi |
| history `type` | `organization_expense` | Pengeluaran Organisasi |
| transaction `status` (Admin/Leader) | `posted` | Berhasil |
| transaction `status` (Admin/Leader) | `pending` | Menunggu |
| transaction `status` (Admin/Leader) | `corrected` | Dikoreksi |
| transaction `status` (Admin/Leader) | `cancelled` | Dibatalkan |
| ledger `direction` | `in` | Masuk |
| ledger `direction` | `out` | Keluar |

### 5.1 Status normalization

Admin/Leader views normalize the four design badges. The source database enums are preserved internally.

| DB source | Raw status | API `status` | Counts in money totals |
| --------- | ---------- | ------------ | ---------------------- |
| `payment_transactions` | `verified` | `posted` | **yes** |
| `payment_transactions` | `pending` | `pending` | no |
| `payment_transactions` | `rejected` | `cancelled` | no |
| `organization_transactions` | `posted` | `posted` | yes |
| `organization_transactions` | `pending` | `pending` | no |
| `organization_transactions` | `void` | `cancelled` | no |
| either, live row with a correction record | unchanged | `corrected` | yes |

`corrected` is derived from the correction/audit record, never stored as a status. Phase 1 never emits it; it is reserved for Phase 2 corrections. Only `posted` and `corrected` rows count toward money totals.

---

## 6. Shared response objects

### 6.1 `capabilities`

Admin:

```json
{
  "role": "admin",
  "canManage": true,
  "canViewAllZones": true,
  "canViewAuditLog": true,
  "writeActionsEnabled": false
}
```

Leader:

```json
{
  "role": "leader",
  "canManage": false,
  "canViewAllZones": false,
  "canViewAuditLog": false,
  "writeActionsEnabled": false
}
```

`canManage` describes role entitlement. `writeActionsEnabled` is `false` for both roles in Phase 1, so the shared UI can hide deferred buttons even for Admin.

### 6.2 `scope`

Admin default:

```json
{ "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false }
```

Admin with filters:

```json
{ "zone": "A", "batch": "14", "zoneLocked": false, "batchLocked": false }
```

Leader:

```json
{ "zone": "A", "batch": "14", "zoneLocked": true, "batchLocked": true }
```

`scope` is the **effective** scope after server resolution. A leader with no assigned batch uses `"batch": "all"` and `"batchLocked": false`.

### 6.3 `pagination`

```json
{ "page": 1, "perPage": 10, "total": 178, "totalPages": 18 }
```

`totalPages = ceil(total / perPage)`, `0` when `total = 0`.

### 6.4 `JamaahPaymentRow`

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `userId` | number | no | React key |
| `fullName` | string | no | Display name |
| `nomorPorsi` | string | yes | Identity disambiguation |
| `zone` | string | yes | `"A"`–`"F"` |
| `batch` | string | yes | Kloter |
| `totalObligation` | number | no | Sum of `user_payment_obligations.amount_idr` |
| `totalPaid` | number | no | Sum of `verified` transactions only |
| `totalOutstanding` | number | no | `max(totalObligation - totalPaid, 0)` |
| `paidPercentage` | number | no | 0–100, 1 decimal |
| `status` | enum | no | `paid` \| `partial` \| `unpaid` |
| `lastPaymentAt` | string | yes | Latest `verified` `paid_at`; `null` when none |

### 6.5 `OrganizationTransaction`

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `id` | number | no | React key |
| `referenceNo` | string | no | Unique human reference |
| `occurredAt` | string | no | ISO-8601 `+07:00`; org date at `00:00:00+07:00` when no time is captured |
| `date` | string | no | WIB `YYYY-MM-DD` |
| `type` | enum | no | `income` \| `expense` |
| `description` | string | no | Free-text purpose |
| `party` | string | yes | Source or recipient |
| `amount` | number | no | Positive IDR integer |
| `direction` | enum | no | `in` \| `out` |
| `relatedJamaah` | object | yes | `{ userId, fullName }` or `null` |
| `zone` | string | no | `"A"`–`"F"` |
| `status` | enum | no | `posted` \| `pending` \| `corrected` \| `cancelled` |
| `notes` | string | yes | Additional note |
| `recordedBy` | string | yes | Actor display name; `null` when the account no longer exists |

### 6.6 `LedgerRow`

Used by `recentTransactions` and `get_finance_transaction_history.items`.

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `id` | string | no | `reference_no`; stable React key |
| `sourceId` | number | no | Source table primary key |
| `type` | enum | no | `jamaah_payment` \| `organization_income` \| `organization_expense` |
| `occurredAt` | string | no | ISO-8601 `+07:00`; drives sorting |
| `date` | string | no | WIB `YYYY-MM-DD` |
| `party` | string | no | Jamaah name, or organization source/recipient |
| `zone` | string | no | Current jamaah zone for pilgrim rows; transaction zone for organization rows |
| `description` | string | no | Payment item name / notes / organization description |
| `direction` | enum | no | `in` for jamaah payment and org income, `out` for org expense |
| `amount` | number | no | Positive IDR integer; sign is rendered from `direction` |
| `status` | enum | no | `posted` \| `pending` \| `corrected` \| `cancelled` |
| `jamaah` | object | yes | `{ userId, fullName }` for pilgrim rows; linked jamaah for org rows; otherwise `null` |
| `paymentItemName` | string | yes | Pilgrim rows only; `null` for organization rows |
| `notes` | string | yes | Transaction note |
| `recordedBy` | string | yes | Actor display name |

### 6.7 `Obligation`

Identical to the Jamaah contract (`frontend-api-reference.md` §3.1): `id`, `paymentItemId`, `name`, `description`, `category`, `amount`, `paidAmount`, `remainingAmount`, `status`, `dueDate`, `lastPaymentAt`. `paidAmount` counts `verified` rows only; `remainingAmount = max(amount - paidAmount, 0)`.

### 6.8 `AdminTransaction`

Identical to the Jamaah contract (`frontend-api-reference.md` §3.2) with one difference: `status` is normalized to `posted` / `pending` / `corrected` / `cancelled`. All other fields stay the same: `id`, `referenceNo`, `obligationId`, `paymentItemName`, `category`, `amount`, `currency`, `originalCurrency`, `originalAmount`, `exchangeRate`, `exchangeRateDate`, `method`, `paidAt`, `notes`, `recordedBy`.

The exchange-rate fields are frozen snapshots. `exchange_rates` is never queried live by these read endpoints.

---

## 7. Actions

All request bodies are JSON objects with an `action` plus optional fields. Omitted, `null`, or `""` means the default. `"all"` means no filter. Validation failures return `400` with the first offending field.

### 7.1 `get_finance_overview`

Design 01 — financial overview.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `zone` | string | `"all"` | `all` or `A`–`F` | Anything else (Admin only; Leader ignored) |
| `batch` | string | `"all"` | `all` or trimmed text ≤ 20 chars | Not text or > 20 chars (Admin only; Leader ignored) |
| `recentLimit` | number | `5` | integer 1–20 | Outside bounds, fraction, boolean, array |

`batch` narrows `pilgrimSummary` only. `organizationSummary`, `monthlyActivity`, and `recentTransactions` remain zone-scoped.

```json
{
  "action": "get_finance_overview",
  "zone": "all",
  "batch": "all",
  "recentLimit": 5
}
```

```json
{
  "status": "success",
  "message": "Ringkasan keuangan berhasil diambil.",
  "data": {
    "capabilities": {
      "role": "admin",
      "canManage": true,
      "canViewAllZones": true,
      "canViewAuditLog": true,
      "writeActionsEnabled": false
    },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "pilgrimSummary": {
      "totalObligation": 2450000000,
      "totalPaid": 1820000000,
      "totalOutstanding": 630000000,
      "paidPercentage": 74.3,
      "totalJamaah": 178,
      "paidJamaah": 118,
      "partialJamaah": 42,
      "unpaidJamaah": 18
    },
    "organizationSummary": {
      "totalIncome": 385000000,
      "totalExpense": 214500000,
      "balance": 170500000
    },
    "monthlyActivity": [
      { "month": "2025-01", "income": 62000000, "expense": 34000000 },
      { "month": "2025-02", "income": 55000000, "expense": 41000000 },
      { "month": "2025-03", "income": 71000000, "expense": 38000000 },
      { "month": "2025-04", "income": 66000000, "expense": 29000000 },
      { "month": "2025-05", "income": 68000000, "expense": 40000000 },
      { "month": "2025-06", "income": 63000000, "expense": 32500000 }
    ],
    "recentTransactions": [
      {
        "id": "TRX-2025-0128",
        "sourceId": 9001,
        "type": "jamaah_payment",
        "occurredAt": "2025-06-18T10:15:00+07:00",
        "date": "2025-06-18",
        "party": "H. Ahmad Dahlan",
        "zone": "A",
        "description": "Pelunasan Bipih Tahap II",
        "direction": "in",
        "amount": 24500000,
        "status": "posted",
        "jamaah": { "userId": 42, "fullName": "H. Ahmad Dahlan" },
        "paymentItemName": "Bipih 1446H",
        "notes": null,
        "recordedBy": "Admin SIMAK"
      },
      {
        "id": "ORG-2025-0614-0003",
        "sourceId": 503,
        "type": "organization_expense",
        "occurredAt": "2025-06-14T00:00:00+07:00",
        "date": "2025-06-14",
        "party": "Panitia Manasik",
        "zone": "B",
        "description": "Konsumsi & Perlengkapan Manasik",
        "direction": "out",
        "amount": 8750000,
        "status": "posted",
        "jamaah": null,
        "paymentItemName": null,
        "notes": null,
        "recordedBy": "Admin SIMAK"
      }
    ]
  }
}
```

Rules:

- `monthlyActivity` always has exactly 6 entries, ascending: the current WIB month and the previous 5, zero-filled. It is organization-only and never includes pilgrim payments.
- `recentTransactions` includes any status, sorted `occurredAt` DESC then `id` DESC, sliced to `recentLimit`.
- `pilgrimSummary` uses `verified` transactions only.
- `organizationSummary` never includes pilgrim payments (BR-01, BR-13, BR-14).
- All values respect `zone`; `pilgrimSummary` also respects `batch`. There is no separate unfiltered summary in this action.

### 7.2 `get_jamaah_payment_summary`

Design 03 — jamaah payment list.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `search` | string | `""` | trimmed, ≤ 100 chars | Not text or > 100 chars |
| `zone` | string | `"all"` | `all` or `A`–`F` | Anything else (Admin only; Leader ignored) |
| `batch` | string | `"all"` | `all` or trimmed text ≤ 20 chars | Not text or > 20 chars (Admin only; Leader ignored) |
| `status` | string | `"all"` | `all` \| `paid` \| `partial` \| `unpaid` | Anything else |
| `page` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `perPage` | number | `10` | integer 5–50 | Outside bounds, non-integer |

```json
{
  "action": "get_jamaah_payment_summary",
  "search": "",
  "zone": "all",
  "batch": "all",
  "status": "all",
  "page": 1,
  "perPage": 10
}
```

```json
{
  "status": "success",
  "message": "Ringkasan pembayaran jamaah berhasil diambil.",
  "data": {
    "capabilities": {
      "role": "admin",
      "canManage": true,
      "canViewAllZones": true,
      "canViewAuditLog": true,
      "writeActionsEnabled": false
    },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": {
      "totalObligation": 2450000000,
      "totalPaid": 1820000000,
      "totalOutstanding": 630000000,
      "paidPercentage": 74.3,
      "totalJamaah": 178,
      "paidJamaah": 118,
      "partialJamaah": 42,
      "unpaidJamaah": 18
    },
    "filteredSummary": {
      "totalObligation": 110000000,
      "totalPaid": 90000000,
      "totalOutstanding": 20000000,
      "totalJamaah": 2,
      "paidJamaah": 1,
      "partialJamaah": 1,
      "unpaidJamaah": 0
    },
    "items": [
      {
        "userId": 42,
        "fullName": "H. Ahmad Dahlan",
        "nomorPorsi": "1234567890",
        "zone": "A",
        "batch": "14",
        "totalObligation": 55000000,
        "totalPaid": 55000000,
        "totalOutstanding": 0,
        "paidPercentage": 100,
        "status": "paid",
        "lastPaymentAt": "2025-05-14T14:22:00+07:00"
      },
      {
        "userId": 43,
        "fullName": "Hj. Siti Aminah",
        "nomorPorsi": "1234567891",
        "zone": "B",
        "batch": "14",
        "totalObligation": 55000000,
        "totalPaid": 35000000,
        "totalOutstanding": 20000000,
        "paidPercentage": 63.6,
        "status": "partial",
        "lastPaymentAt": "2025-05-10T10:00:00+07:00"
      }
    ],
    "filterOptions": {
      "zones": ["A", "B", "C", "D", "E", "F"],
      "batches": ["14", "15"]
    },
    "pagination": { "page": 1, "perPage": 10, "total": 178, "totalPages": 18 }
  }
}
```

Rules:

- `summary` is unfiltered within the caller's role scope; `filteredSummary` follows `search` / `zone` / `batch` / `status`.
- `filteredSummary` intentionally omits `paidPercentage`; the stat cards use `summary`.
- Aggregate status: all obligations `paid` → `paid`; otherwise any `partial` or any `paidAmount > 0` → `partial`; otherwise `unpaid`. A manual D2 override is honored.
- `lastPaymentAt` is the latest `verified` payment; `null` when none.
- Jamaah with zero obligations are excluded from the list and from every count.
- Ordering: `unpaid` → `partial` → `paid`, then `fullName` ASC, then `userId` ASC.
- Search is a literal, case-insensitive substring over `fullName` + `nomorPorsi`; `%`, `_`, `\` are not wildcards.
- Inactive payment items keep their obligations (BR-09).
- For Leader, `filterOptions.zones` contains only the session zone and `filterOptions.batches` only the visible session scope.

### 7.3 `get_jamaah_payment_detail`

Design 03 — detail modal.

| Field | Type | Required | Default | Accepted | `400` when |
| ----- | ---- | -------- | ------- | -------- | ---------- |
| `userId` | number | yes | — | integer ≥ 1 | Missing, `0`, negative, non-integer |
| `transactionLimit` | number | no | `20` | integer 1–50 | Outside bounds, non-integer |

```json
{
  "action": "get_jamaah_payment_detail",
  "userId": 42,
  "transactionLimit": 1
}
```

```json
{
  "status": "success",
  "message": "Detail pembayaran jamaah berhasil diambil.",
  "data": {
    "capabilities": {
      "role": "leader",
      "canManage": false,
      "canViewAllZones": false,
      "canViewAuditLog": false,
      "writeActionsEnabled": false
    },
    "scope": { "zone": "A", "batch": "14", "zoneLocked": true, "batchLocked": true },
    "jamaah": {
      "userId": 42,
      "fullName": "H. Ahmad Dahlan",
      "nomorPorsi": "1234567890",
      "zone": "A",
      "batch": "14"
    },
    "summary": {
      "totalObligation": 55000000,
      "totalPaid": 55000000,
      "totalOutstanding": 0,
      "paidPercentage": 100,
      "totalItems": 2,
      "paidItems": 2,
      "partialItems": 0,
      "unpaidItems": 0,
      "nextDueDate": null
    },
    "obligations": [
      {
        "id": 501,
        "paymentItemId": 12,
        "name": "Akomodasi Maktab Mina-Arafah",
        "description": "Tenda ber-AC dan fasilitas maktab Armuzna",
        "category": "holy_land_payment",
        "amount": 45000000,
        "paidAmount": 45000000,
        "remainingAmount": 0,
        "status": "paid",
        "dueDate": "2025-04-14",
        "lastPaymentAt": "2025-05-14T14:22:00+07:00"
      },
      {
        "id": 502,
        "paymentItemId": 13,
        "name": "Manasik & Perlengkapan",
        "description": "Buku panduan, syal, dan tas manasik",
        "category": "pilgrim_payment",
        "amount": 10000000,
        "paidAmount": 10000000,
        "remainingAmount": 0,
        "status": "paid",
        "dueDate": "2025-03-01",
        "lastPaymentAt": "2025-04-20T09:00:00+07:00"
      }
    ],
    "transactions": [
      {
        "id": 9001,
        "referenceNo": "TRX-2025-0128",
        "obligationId": 501,
        "paymentItemName": "Akomodasi Maktab Mina-Arafah",
        "category": "holy_land_payment",
        "amount": 15000000,
        "currency": "IDR",
        "originalCurrency": "SAR",
        "originalAmount": 3529.41,
        "exchangeRate": 4250,
        "exchangeRateDate": "2025-05-14",
        "method": "Transfer Bank BSI",
        "paidAt": "2025-05-14T14:22:00+07:00",
        "status": "posted",
        "notes": "Angsuran 2 (Tahap Pelunasan)",
        "recordedBy": "Ust. H. Ridwan"
      }
    ],
    "transactionsTotal": 8
  }
}
```

Rules:

- Leader may only request a jamaah in their session zone; otherwise `403`.
- `obligations` returns every obligation, including obligations for inactive payment items (BR-09).
- `transactions` returns the latest `transactionLimit` rows, `paidAt` DESC then `id` DESC; `transactionsTotal` counts all rows.
- Transaction `status` is normalized in this contract; `paidAmount` still counts only `verified` rows.
- `summary` mirrors the Jamaah obligation summary: `totalItems = paidItems + partialItems + unpaidItems`.
- Only `verified` transactions increase `paidAmount` / `totalPaid`.

### 7.4 `get_organization_finance`

Design 02 — organization zone finance list.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `search` | string | `""` | trimmed, ≤ 100 chars | Not text or > 100 chars |
| `type` | string | `"all"` | `all` \| `income` \| `expense` | Anything else |
| `zone` | string | `"all"` | `all` or `A`–`F` | Anything else (Admin only; Leader ignored) |
| `period` | string | `"all"` | `all`, `YYYY-MM`, or `YYYY-Q1`–`YYYY-Q4` | Invalid shape or year outside 1900–2100 |
| `page` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `perPage` | number | `10` | integer 5–50 | Outside bounds, non-integer |

```json
{
  "action": "get_organization_finance",
  "search": "",
  "type": "all",
  "zone": "all",
  "period": "all",
  "page": 1,
  "perPage": 10
}
```

```json
{
  "status": "success",
  "message": "Daftar keuangan organisasi berhasil diambil.",
  "data": {
    "capabilities": {
      "role": "admin",
      "canManage": true,
      "canViewAllZones": true,
      "canViewAuditLog": true,
      "writeActionsEnabled": false
    },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": {
      "totalIncome": 385000000,
      "totalExpense": 214500000,
      "balance": 170500000,
      "transactionCount": 42
    },
    "filteredSummary": {
      "totalIncome": 25000000,
      "totalExpense": 12750000,
      "balance": 12250000,
      "transactionCount": 2
    },
    "items": [
      {
        "id": 501,
        "referenceNo": "ORG-20250514-0001",
        "occurredAt": "2025-05-14T00:00:00+07:00",
        "date": "2025-05-14",
        "type": "income",
        "description": "Donasi Operasional Sekretariat",
        "party": "H. Ahmad Fauzi (Donatur)",
        "amount": 25000000,
        "direction": "in",
        "relatedJamaah": null,
        "zone": "A",
        "status": "posted",
        "notes": null,
        "recordedBy": "Admin SIMAK"
      },
      {
        "id": 502,
        "referenceNo": "ORG-20250512-0002",
        "occurredAt": "2025-05-12T00:00:00+07:00",
        "date": "2025-05-12",
        "type": "expense",
        "description": "Konsumsi & Perlengkapan Manasik",
        "party": "CV Berkah Catering Karawang",
        "amount": 12750000,
        "direction": "out",
        "relatedJamaah": null,
        "zone": "B",
        "status": "posted",
        "notes": null,
        "recordedBy": "Admin SIMAK"
      }
    ],
    "filterOptions": {
      "zones": ["A", "B", "C", "D", "E", "F"],
      "periods": ["2025-05", "2025-04", "2025-03"]
    },
    "pagination": { "page": 1, "perPage": 10, "total": 42, "totalPages": 5 }
  }
}
```

Rules:

- `summary` is unfiltered within the caller's role scope; `filteredSummary` follows `search` / `type` / `zone` / `period`.
- `balance = totalIncome - totalExpense`; it may be negative.
- Money totals count effective rows only (`posted` / `corrected`). `transactionCount` counts matching rows of any status and equals `pagination.total`.
- `relatedJamaah` is `null` unless the row is linked to an existing jamaah.
- Ordering: `occurredAt` DESC then `id` DESC.
- Search is a literal, case-insensitive substring over `description` + `party` + `referenceNo`.
- `filterOptions.periods` is derived from the scoped rows, descending; never hardcode it.
- For Leader, `filterOptions.zones` contains only the session zone.
- No `batch` parameter: organization rows have no kloter.

### 7.5 `get_zone_finance_summary`

Design 04 — per-zone finance summary.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `zone` | string | `"all"` | `all` or `A`–`F` | Anything else (Admin only; Leader ignored) |
| `period` | string | `"all"` | `all`, `YYYY-MM`, or `YYYY-Q1`–`YYYY-Q4` | Invalid shape or year outside 1900–2100 |

```json
{
  "action": "get_zone_finance_summary",
  "zone": "all",
  "period": "all"
}
```

```json
{
  "status": "success",
  "message": "Ringkasan keuangan zona berhasil diambil.",
  "data": {
    "capabilities": {
      "role": "admin",
      "canManage": true,
      "canViewAllZones": true,
      "canViewAuditLog": true,
      "writeActionsEnabled": false
    },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": {
      "totalIncome": 385000000,
      "totalExpense": 214500000,
      "balance": 170500000,
      "zoneCount": 6
    },
    "zones": [
      { "zone": "A", "totalIncome": 85000000, "totalExpense": 42000000, "balance": 43000000, "transactionCount": 9 },
      { "zone": "B", "totalIncome": 72500000, "totalExpense": 38500000, "balance": 34000000, "transactionCount": 8 },
      { "zone": "C", "totalIncome": 64000000, "totalExpense": 35000000, "balance": 29000000, "transactionCount": 7 },
      { "zone": "D", "totalIncome": 58500000, "totalExpense": 34000000, "balance": 24500000, "transactionCount": 6 },
      { "zone": "E", "totalIncome": 55000000, "totalExpense": 33000000, "balance": 22000000, "transactionCount": 6 },
      { "zone": "F", "totalIncome": 50000000, "totalExpense": 32000000, "balance": 18000000, "transactionCount": 6 }
    ]
  }
}
```

Rules:

- Admin with `zone: "all"` receives all zones A–F, zero-filled when a zone has no rows.
- Admin with a specific `zone` receives exactly one row.
- Leader always receives one row for the session zone, even if the body sends `zone: "all"`.
- `summary` is the sum of the returned `zones`; `zoneCount` is the number of returned rows.
- Money totals count effective rows only (`posted` / `corrected`); `transactionCount` counts rows of any status.
- `period` filters by organization transaction date in WIB.
- All values already respect `zone` and `period`; there is no separate unfiltered summary in this action.
- The `zones` array is also the chart series for design 04.

### 7.6 `get_finance_transaction_history`

Design 05 — unified transaction history.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `search` | string | `""` | trimmed, ≤ 100 chars | Not text or > 100 chars |
| `type` | string | `"all"` | `all` \| `jamaah_payment` \| `organization_income` \| `organization_expense` | Anything else |
| `zone` | string | `"all"` | `all` or `A`–`F` | Anything else (Admin only; Leader ignored) |
| `status` | string | `"all"` | `all` \| `posted` \| `pending` \| `corrected` \| `cancelled` | Anything else |
| `startDate` | string | `"all"` | `all` or `YYYY-MM-DD` | Invalid date |
| `endDate` | string | `"all"` | `all` or `YYYY-MM-DD` | Invalid date, or earlier than `startDate` |
| `page` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `perPage` | number | `10` | integer 5–50 | Outside bounds, non-integer |

```json
{
  "action": "get_finance_transaction_history",
  "search": "",
  "type": "all",
  "zone": "all",
  "status": "all",
  "startDate": "all",
  "endDate": "all",
  "page": 1,
  "perPage": 10
}
```

```json
{
  "status": "success",
  "message": "Riwayat transaksi berhasil diambil.",
  "data": {
    "capabilities": {
      "role": "admin",
      "canManage": true,
      "canViewAllZones": true,
      "canViewAuditLog": true,
      "writeActionsEnabled": false
    },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": {
      "totalTransactions": 128,
      "totalIncome": 385000000,
      "totalExpense": 214500000,
      "totalJamaahPayment": 842500000
    },
    "filteredSummary": {
      "totalTransactions": 2,
      "totalIncome": 0,
      "totalExpense": 0,
      "totalJamaahPayment": 25000000
    },
    "items": [
      {
        "id": "TRX-2025-0128",
        "sourceId": 9001,
        "type": "jamaah_payment",
        "occurredAt": "2025-05-14T10:00:00+07:00",
        "date": "2025-05-14",
        "party": "H. Ahmad Fauzi",
        "zone": "A",
        "description": "Pelunasan Tahap 1 Bipih 1446H",
        "direction": "in",
        "amount": 25000000,
        "status": "posted",
        "jamaah": { "userId": 88, "fullName": "H. Ahmad Fauzi" },
        "paymentItemName": "Bipih 1446H",
        "notes": null,
        "recordedBy": "Admin SIMAK"
      },
      {
        "id": "TRX-2025-0125",
        "sourceId": 9002,
        "type": "jamaah_payment",
        "occurredAt": "2025-05-11T10:00:00+07:00",
        "date": "2025-05-11",
        "party": "Hj. Siti Aminah",
        "zone": "D",
        "description": "Cicilan Setoran Awal Porsi Haji",
        "direction": "in",
        "amount": 15000000,
        "status": "pending",
        "jamaah": { "userId": 43, "fullName": "Hj. Siti Aminah" },
        "paymentItemName": "Setoran Awal Porsi Haji",
        "notes": null,
        "recordedBy": "Admin SIMAK"
      }
    ],
    "filterOptions": {
      "zones": ["A", "B", "C", "D", "E", "F"]
    },
    "pagination": { "page": 1, "perPage": 10, "total": 128, "totalPages": 13 }
  }
}
```

Rules:

- `summary` is unfiltered within the caller's role scope; `filteredSummary` follows every filter.
- `totalTransactions` counts rows of **any** status.
- `totalIncome` and `totalExpense` count effective organization rows only (`posted` / `corrected`).
- `totalJamaahPayment` counts effective pilgrim rows only (`posted` / `corrected`, which originate from `verified`). It is always separate from organization totals.
- `type` mapping: `jamaah_payment` = Pembayaran Jamaah, `organization_income` = Pemasukan Organisasi, `organization_expense` = Pengeluaran Organisasi.
- Search is a literal, case-insensitive substring over `referenceNo` + `description` + `party`.
- Date range is inclusive on the WIB date of `occurredAt`.
- Ordering: `occurredAt` DESC then `id` DESC.
- There is no separate detail action. The row already contains every field shown in the design 05 modal.
- For Leader, `filterOptions.zones` contains only the session zone.
- `batch` is intentionally not exposed here because organization rows have no kloter. Use `get_jamaah_payment_summary` for kloter-scoped pilgrim views.

---

## 8. Exact error catalogue

`400` always uses `"message": "Parameter permintaan tidak valid."` and one `errors` key. The first offending field wins.

| `errors` key | Exact message |
| ------------ | ------------- |
| `action` | `action tidak dikenali.` |
| `body` | `Body permintaan harus berupa JSON yang valid.` |
| `search` | `search harus berupa teks.` / `search maksimal 100 karakter.` |
| `zone` | `zone harus 'all' atau salah satu dari A, B, C, D, E, F.` |
| `batch` | `batch harus 'all' atau berupa teks maksimal 20 karakter.` |
| `type` (organization) | `type harus salah satu dari all, income, expense.` |
| `type` (history) | `type harus salah satu dari all, jamaah_payment, organization_income, organization_expense.` |
| `status` (jamaah) | `status harus salah satu dari all, paid, partial, unpaid.` |
| `status` (history) | `status harus salah satu dari all, posted, pending, corrected, cancelled.` |
| `period` | `period harus 'all', format YYYY-MM, atau YYYY-Q1 sampai YYYY-Q4.` |
| `startDate` | `startDate harus 'all' atau tanggal berformat YYYY-MM-DD.` |
| `endDate` | `endDate harus 'all' atau tanggal berformat YYYY-MM-DD.` |
| `startDate` (range) | `startDate tidak boleh melebihi endDate.` |
| `page` | `page harus bilangan bulat minimal 1.` |
| `perPage` | `perPage harus bilangan bulat antara 5 dan 50.` |
| `recentLimit` | `recentLimit harus bilangan bulat antara 1 dan 20.` |
| `transactionLimit` | `transactionLimit harus bilangan bulat antara 1 dan 50.` |
| `userId` | `userId harus bilangan bulat positif.` |

| Kind | Exact message |
| ---- | ------------- |
| `401` no / invalid session | `Sesi login tidak valid, silakan login kembali.` |
| `403` wrong role on `admin.php` | `Endpoint ini hanya dapat diakses oleh admin.` |
| `403` wrong role on `leader.php` | `Endpoint ini hanya dapat diakses oleh leader.` |
| `403` leader without zone | `Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.` |
| `403` cross-zone detail | `Anda tidak memiliki akses ke data di luar zona Anda.` |
| `500` generic | `Terjadi kesalahan pada server. Silakan coba lagi.` |

---

## 9. Computed rules (backend)

1. `paidAmount(obligation) = SUM(payment_transactions.amount_idr) WHERE status = 'verified'` — pending and rejected are excluded.
2. `remainingAmount = max(amount_idr - paidAmount, 0)`.
3. Obligation `status`: `0` paid → `unpaid`; `0 < paid < amount` → `partial`; `paid >= amount` → `paid`. A D2 override may set `paid` while `remainingAmount > 0`; amounts are never rewritten.
4. Jamaah aggregate status: all obligations `paid` → `paid`; otherwise any `partial` or any `paidAmount > 0` → `partial`; otherwise `unpaid`. This honors D2 overrides.
5. `paidPercentage = round(totalPaid / totalObligation * 100, 1)`, `0` when `totalObligation = 0`.
6. Organization `balance = totalIncome - totalExpense`, using effective rows only.
7. `summary` is unfiltered within the caller's role scope; `filteredSummary` follows filters. `pagination.total` equals the matching row count (`filteredSummary.transactionCount` for organization lists, `filteredSummary.totalTransactions` for history, `totalJamaah` for the jamaah list).
8. `totalPages = ceil(total / perPage)`, `0` when `total = 0`. A page past the last row returns `items: []` with unchanged `total` / `totalPages`.
9. Inactive payment items keep their obligations and history (BR-09) — never filter them out.
10. Organizational donations never reduce pilgrim obligations; pilgrim payments never become organization income (BR-01, BR-13, BR-14).
11. One transaction appears once in the underlying data even when shown in multiple views/reports (BR-12). History reads the same `payment_transactions` rows; no duplicate table.
12. Leader scope is enforced in SQL before any `LIMIT`, so pagination counts are already scoped.

---

## 10. Database contract

### 10.1 Reused tables — no changes

| Table | Use in this contract |
| ----- | -------------------- |
| `payment_items` | Item name, category, active flag. Global, not zone-scoped. |
| `user_payment_obligations` | Per-jamaah obligation snapshot, due date, derived status. |
| `payment_transactions` | Verified/pending/rejected payments, frozen exchange-rate snapshot. |
| `exchange_rates` | Not queried live; only historical fields copied onto transactions are exposed. |

Definitions are identical to `docs/finance-simak/jamaah/api-contract.md` §9. Do not recreate or alter them.

### 10.2 New additive table — `organization_transactions`

```sql
CREATE TABLE organization_transactions (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference_no    VARCHAR(30) NOT NULL,
  zone            CHAR(1) NOT NULL,
  type            ENUM('income','expense') NOT NULL,
  amount_idr      BIGINT UNSIGNED NOT NULL,
  description     VARCHAR(255) NOT NULL,
  party_name      VARCHAR(150) NULL,
  related_user_id INT UNSIGNED NULL,
  occurred_at     DATETIME NOT NULL,
  status          ENUM('posted','pending','void') NOT NULL DEFAULT 'posted',
  notes           VARCHAR(255) NULL,
  recorded_by     INT UNSIGNED NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_org_reference (reference_no),
  KEY idx_zone_date (zone, occurred_at),
  KEY idx_type_status (type, status),
  CONSTRAINT fk_org_user FOREIGN KEY (related_user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_org_actor FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

Notes:

- `amount_idr` is `BIGINT UNSIGNED`; never `FLOAT` / `DOUBLE`.
- `zone` stores `A`–`F`, not `"Zona A"`.
- Phase 1 has no write endpoint, so rows are seeded or created by the Phase 2 flow. Phase 1 reads only `posted` rows as effective.
- `status` includes `pending` and `void` so the unified history shape is future-proof for Phase 2 verification and cancellation.
- `corrected` is derived from the Phase 2 correction/audit record; do not add a `corrected` value to this enum.

### 10.3 Legacy tables — do not alter

`users`, `keberangkatan`, `events`, `attendances`, `app_settings`, `landing_sections`.

Use read-only joins:

- `users` for `fullName`, `nomorPorsi`, `zona`, `kloter`, `role`.
- No new columns, no schema changes, no FKs added to legacy tables.

---

## 11. Page → action map

| Page | Design file | Calls |
| ---- | ----------- | ----- |
| Ringkasan Keuangan | `01-summary-finance-modul-simak-finance.html` | `get_finance_overview` |
| Keuangan Zona Organisasi | `02-finance-zone-organization.html` | `get_organization_finance` |
| Pembayaran Jamaah | `03-jamaah-payment.html` | `get_jamaah_payment_summary`, `get_jamaah_payment_detail` |
| Ringkasan Keuangan Zona | `04-summary-zone-finance.html` | `get_zone_finance_summary` |
| Riwayat Transaksi | `05-transaction-history.html` | `get_finance_transaction_history` |

Filters are sent to the API (server-side), not applied client-side. Reset restores `search: ""`, `type: "all"`, `zone: "all"`, `status: "all"`, `period: "all"`, `startDate: "all"`, `endDate: "all"`, `page: 1`.

---

## 12. Backend acceptance checklist

- [ ] All six actions are `POST` to `admin.php` / `leader.php`, pure JSON body, no query string, `Authorization: Bearer <accessToken>` (or temporary legacy session fallback).
- [ ] Missing/invalid/expired session → `401`; wrong entrypoint role → `403` with the exact Indonesian message.
- [ ] Leader scope is resolved from the verified auth middleware context; body `zone` / `batch` cannot widen it.
- [ ] Leader without a zone → `403`; cross-zone `userId` → `403`.
- [ ] Admin can filter by `zone` / `batch`; leader receives only session-zone data.
- [ ] Every `200` response includes `capabilities` and `scope`.
- [ ] `canManage` is `true` for Admin and `false` for Leader; `writeActionsEnabled` is `false` in Phase 1.
- [ ] Money fields are JSON numbers (`45000000`), never formatted strings.
- [ ] Timestamps are ISO-8601 `+07:00`; dates are `YYYY-MM-DD`.
- [ ] `data` is never `null`; lists are `[]` when empty; `pagination.totalPages` is `0` when empty.
- [ ] `summary` ignores filters; `filteredSummary` follows filters.
- [ ] Only `verified` transactions increase `paidAmount` / `totalPaid` / `totalJamaahPayment`.
- [ ] `totalJamaahPayment` is never added to organization income or expense.
- [ ] History `totalTransactions` counts any status; money totals count effective rows only.
- [ ] `corrected` is derived and never stored as a raw status.
- [ ] `400` responses contain exactly one `errors` key with the exact Indonesian message.
- [ ] `500` never leaks SQL, column names, or stack traces.
- [ ] No `ALTER` / `CREATE` on the six legacy SIMAK tables.
- [ ] The four reused finance tables keep the Jamaah contract schema.
