# Admin & Leader Finance API — Frontend Integration Reference (v1)

**Status:** Phase 1 read-only surface, verified against XAMPP Apache + MariaDB `simak_db` (Phase 6–7 evidence).
**Scope:** six shared read actions mounted on both `POST api/admin.php` and `POST api/leader.php`.
**Source of truth for behaviour:** `docs/finance-simak/admin-leader/implementation-log.md`. Where this reference and the code disagree, the code wins — report the drift.
**Not in this version:** any write action, payment-gateway or proof upload, USD support, audit log, USD/live exchange-rate lookup, and the `corrected` status as a stored value.

| # | Action | Design page |
| - | ------ | ----------- |
| 1 | `get_finance_overview` | 01 Ringkasan Keuangan |
| 2 | `get_organization_finance` | 02 Keuangan Zona Organisasi |
| 3 | `get_jamaah_payment_summary` | 03 Pembayaran Jamaah (list) |
| 4 | `get_jamaah_payment_detail` | 03 Pembayaran Jamaah (modal) |
| 5 | `get_zone_finance_summary` | 04 Ringkasan Keuangan Zona |
| 6 | `get_finance_transaction_history` | 05 Riwayat Transaksi |

> **Sample-value convention.** Every JSON example below is shape-valid. Values asserted in §4 (totals, counts, summary blocks, the test account IDs, and the fields §4 calls out by name) are seed-verified. Everything else inside an example — row-level amounts, reference numbers, display names, free text, and timestamps — illustrates the type and may differ from your local rows.

---

## 1. Transport, Authentication & Role Scope

### 1.1 Endpoints

| Item | Admin | Leader |
| ---- | ----- | ------ |
| Method / URL | `POST <VITE_API_BASE_URL>/admin.php` | `POST <VITE_API_BASE_URL>/leader.php` |
| Dev base | `http://localhost/simak_api/api` | `http://localhost/simak_api/api` |
| Body | Pure JSON object, action in `body.action` | Same |
| Query string | Never | Never |
| Request header | `Content-Type: application/json` | Same |
| Auth header | None — no `Authorization`, no token in body | Same |
| Credentials | `withCredentials: true` (session cookie `PHPSESSID`) | Same |

```js
// src/utils/admin/api.js / src/utils/leader/api.js — reuse the existing instance
await api.post('', { action: 'get_finance_overview', zone: 'all', batch: 'all', recentLimit: 5 });
```

Do not introduce a third axios client, do not send `per_page`, and never put `user_id`, `leader_id`, `zone`, or `batch` in a query string. Role is resolved from the PHP session, never from the payload.

### 1.2 `capabilities` — server-resolved, same on every `200`

Admin:

```json
{ "role": "admin", "canManage": true, "canViewAllZones": true, "canViewAuditLog": true, "writeActionsEnabled": false }
```

Leader:

```json
{ "role": "leader", "canManage": false, "canViewAllZones": false, "canViewAuditLog": false, "writeActionsEnabled": false }
```

`canManage` is role entitlement. `writeActionsEnabled` is `false` for **both** roles in Phase 1, so record/verify/reject/correct buttons must stay hidden even for Admin. Gate the UI on `capabilities`, not on the logged-in role you stored client-side.

### 1.3 `scope` — the effective scope after server resolution

```json
{ "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false }
```

| Role / input | `scope` |
| ------------ | ------- |
| Admin, no filters | `{ "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false }` |
| Admin, `{ zone: "A", batch: " 14 " }` | `{ "zone": "A", "batch": "14", "zoneLocked": false, "batchLocked": false }` |
| Admin on `get_organization_finance` / `get_finance_transaction_history` with `batch` in the body | `batch` is dropped before scope resolution → always `"batch": "all"` |
| Leader (`zona = "F"`, no session batch) | `{ "zone": "F", "batch": "all", "zoneLocked": true, "batchLocked": false }` |
| Leader with a session batch | `{ "zone": "F", "batch": "14", "zoneLocked": true, "batchLocked": true }` |

Render the zone/batch selects from `scope` + `filterOptions`: when `zoneLocked` is `true` the control is read-only; when `batchLocked` is `true` the batch control is read-only. `scope` always reflects what the server actually used, so it is also the correct value to feed back into the next request.

### 1.4 Leader session-zone lock

| Behaviour | Result |
| --------- | ------ |
| Body `zone` / `batch` sent by a Leader | Ignored for every action; cannot narrow, cannot widen |
| Leader with no assigned zone in `users.zona` | `401` `Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.` |
| Leader `get_zone_finance_summary` with `zone: "all"` | Exactly one row (`zones[0].zone` = session zone) |
| Leader `get_jamaah_payment_detail` for a jamaah outside the session zone | `401` `Anda tidak memiliki akses ke data di luar zona Anda.` |
| Leader `filterOptions.zones` | `[ "<session zone>" ]` |
| Leader `batch` | `"all"` + `batchLocked: false` — `api/auth.php` never stores a batch, so do not build a batch selector expectation around a Leader |

### 1.5 Session prerequisites

| Guard | Response |
| ----- | -------- |
| No / expired session | `401` `Sesi login tidak valid, silakan login kembali.` |
| `admin.php` called by a non-admin session | `401` `Endpoint ini hanya dapat diakses oleh admin.` |
| `leader.php` called by a non-leader session | `401` `Endpoint ini hanya dapat diakses oleh leader.` |

Log in through the existing `login.php` flow first; the response sets the cookie that every finance call rides.

---

## 2. Global Envelope, Data Types & Error Catalogue

### 2.1 Envelopes

| Code | `status` | `data` | `errors` | When |
| ---- | -------- | ------ | -------- | ---- |
| `200` | `success` | Always present, never `null`, `[]` when empty | Absent | Handled |
| `400` | `failed` | Absent | Exactly one key | Invalid filter / missing `userId` / unknown jamaah |
| `401` | `failed` | Absent | Absent | No session, wrong role, Leader without zone, cross-zone detail |
| `404` | legacy text | Absent | Absent | Unknown `action` (legacy router branch kept, see §2.6) |
| `500` | `error` | Absent | Absent | DB / unexpected exception; never leaks SQL or stack text |

Success — every action returns the same wrapper; `capabilities` and `scope` sit **inside** `data`:

```json
{
  "status": "success",
  "message": "Ringkasan keuangan berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canViewAllZones": true, "canViewAuditLog": true, "writeActionsEnabled": false },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false }
  }
}
```

Validation failure:

```json
{
  "status": "failed",
  "message": "Parameter permintaan tidak valid.",
  "errors": { "perPage": "perPage harus bilangan bulat antara 5 dan 50." }
}
```

Auth failure:

```json
{ "status": "failed", "message": "Sesi login tidak valid, silakan login kembali." }
```

Server error:

```json
{ "status": "error", "message": "Terjadi kesalahan pada server. Silakan coba lagi." }
```

Frontend handling: read `error.response.data.message` (verbatim Indonesian) and map `error.response.data.errors` to the offending field; fall back to a generic Indonesian message when the body is not JSON. Never render `200` + `status: "failed"` — that combination does not occur.

### 2.2 Data types

| Kind | JSON form | Example |
| ---- | --------- | ------- |
| IDR money | raw `number`, no `"Rp"`, no separators, no decimals | `45000000` |
| Percentage | `number`, 0–100, 1 decimal, capped at `100` | `63.8` |
| Foreign amount | `number`, max 2 decimals | `1020.41` |
| Exchange rate | `number`, max 4 decimals | `4900` |
| Date | `YYYY-MM-DD` | `"2025-04-14"` |
| Timestamp | ISO-8601 `+07:00` | `"2025-05-14T14:22:00+07:00"` |
| Numeric ID | `number` | `43` |
| Ledger key | `string` (the reference number) | `"SEED-TRX-2025-0006"` |
| Boolean | `true` / `false` | `true` |
| Empty list | `[]` | `"items": []` |
| Empty scalar | `null` — never `""`, `"NULL"`, `"-"` | `"batch": null` |

- `balance` may be negative (expense-only filters); `amount` values are always positive and `direction` carries the sign.
- `pagination.totalPages` is `0` when the result set is empty; a page past the last row returns `items: []` with unchanged `total` / `totalPages`.

### 2.3 Null vs empty — what the UI can rely on

| Case | Value |
| ---- | ----- |
| No rows | `"items": []`, `total: 0`, `totalPages: 0` |
| Unknown/blank scalar (`batch`, `dueDate`, `lastPaymentAt`, `party`, `notes`, `recordedBy`, `relatedJamaah`, `originalCurrency`, `originalAmount`, `exchangeRate`, `exchangeRateDate`) | `null` |
| No jamaah obligations | `"obligations": []`, `summary.totalItems: 0`, `summary.nextDueDate: null` |
| Zone row with no transactions | `totalIncome: 0`, `totalExpense: 0`, `balance: 0`, `transactionCount: 0` |
| `organizationSummary` / list summaries when empty | money `0`, counts `0` |

### 2.4 Status normalization

| Source table | Raw enum | Emitted `status` | Counts toward money |
| ------------ | -------- | ---------------- | ------------------- |
| `payment_transactions` | `verified` | `posted` | **yes** |
| `payment_transactions` | `pending` | `pending` | no |
| `payment_transactions` | `rejected` | `cancelled` | no |
| `organization_transactions` | `posted` | `posted` | **yes** |
| `organization_transactions` | `pending` | `pending` | no |
| `organization_transactions` | `void` | `cancelled` | no |
| correction record (Phase 2) | — | `corrected` | yes |

- Jamaah aggregate / obligation statuses are `paid` | `partial` | `unpaid`; organization `type` is `income` | `expense`; ledger `type` is `jamaah_payment` | `organization_income` | `organization_expense`.
- **`corrected` is never emitted as a row status in Phase 1.** It appears only inside `filterOptions.statuses` of `get_finance_transaction_history` (an accepted filter value that currently matches 0 rows). Do not build a `corrected` badge from live data yet.
- `filterOptions.statuses` is `["posted","pending","corrected","cancelled"]`; `filterOptions.types` is `["jamaah_payment","organization_income","organization_expense"]`. Neither list carries an `all` sentinel — add "Semua" in the UI.

### 2.5 Error catalogue (exact strings)

All `400`s use `"message": "Parameter permintaan tidak valid."` plus exactly one `errors` key; the first offending field wins.

| `errors` key | Exact message |
| ------------ | ------------- |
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
| `userId` (not found) | `Jamaah tidak ditemukan.` |

| Kind | Exact message |
| ---- | ------------- |
| `401` no session | `Sesi login tidak valid, silakan login kembali.` |
| `401` wrong role on `admin.php` | `Endpoint ini hanya dapat diakses oleh admin.` |
| `401` wrong role on `leader.php` | `Endpoint ini hanya dapat diakses oleh leader.` |
| `401` leader without zone | `Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.` |
| `401` cross-zone detail | `Anda tidak memiliki akses ke data di luar zona Anda.` |
| `500` generic | `Terjadi kesalahan pada server. Silakan coba lagi.` |

### 2.6 Unknown action

The six finance cases are additive on the legacy routers. An unrecognised `action` falls through to the legacy branch and answers **`404`** with a plain body `Endpoint tidak ditemukan atau Action salah.` — not the `400`/`errors.action` shape promised by the draft contract. Treat `404` as "wrong action name" in the client.

---

## 3. Shared Read Actions

Omitted, `null`, and `""` all mean "use the default"; `"all"` means "no filter". All requests are JSON objects with `action` plus the fields listed per action.

### 3.0 Shared row shapes

**`JamaahPaymentRow`** (list items)

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `userId` | number | no | React key |
| `fullName` | string | no | Display name |
| `nomorPorsi` | string | yes | Identity disambiguation |
| `zone` | string | yes | `"A"`–`"F"` |
| `batch` | string | yes | Kloter; `null` when blank |
| `totalObligation` | number | no | Sum of obligation amounts |
| `totalPaid` | number | no | Verified transactions only |
| `totalOutstanding` | number | no | `max(totalObligation - totalPaid, 0)` |
| `paidPercentage` | number | no | 0–100, 1 decimal |
| `status` | enum | no | `paid` \| `partial` \| `unpaid` |
| `lastPaymentAt` | string | yes | Latest verified `paid_at` |

**`OrganizationTransaction`** (organization list items)

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `id` | number | no | React key |
| `referenceNo` | string | no | Unique human reference |
| `occurredAt` | string | no | ISO-8601 `+07:00`; date-only rows render `T00:00:00+07:00` |
| `date` | string | no | WIB `YYYY-MM-DD` |
| `type` | enum | no | `income` \| `expense` |
| `description` | string | no | Free-text purpose |
| `party` | string | yes | Source or recipient |
| `amount` | number | no | Positive IDR integer |
| `direction` | enum | no | `in` \| `out` |
| `relatedJamaah` | object | yes | `{ userId, fullName }` or `null` |
| `zone` | string | no | `"A"`–`"F"` |
| `status` | enum | no | `posted` \| `pending` \| `cancelled` |
| `notes` | string | yes | Additional note |
| `recordedBy` | string | yes | Actor name; `null` when the account is gone |

**`LedgerRow`** (overview `recentTransactions` + history `items`)

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `id` | string | no | Reference number; stable React key |
| `sourceId` | number | no | Source table primary key (`id` and `sourceId` are different things) |
| `type` | enum | no | `jamaah_payment` \| `organization_income` \| `organization_expense` |
| `occurredAt` | string | no | ISO-8601 `+07:00`; sorting key |
| `date` | string | no | WIB `YYYY-MM-DD` |
| `party` | string | no | Jamaah name, or organization party (falls back to the description) |
| `zone` | string | yes | Current jamaah zone for pilgrim rows; transaction zone for organization rows |
| `description` | string | no | Payment item name / organization description |
| `direction` | enum | no | `in` for jamaah payment and organization income, `out` for organization expense |
| `amount` | number | no | Positive IDR integer; render the sign from `direction` |
| `status` | enum | no | `posted` \| `pending` \| `cancelled` |
| `jamaah` | object | yes | `{ userId, fullName }` or `null` |
| `paymentItemName` | string | yes | Pilgrim rows only; `null` for organization rows |
| `notes` | string | yes | Transaction note |
| `recordedBy` | string | yes | Actor name |

**`Obligation`** — `id`, `paymentItemId`, `name`, `description`, `category` (`pilgrim_payment` \| `holy_land_payment`), `amount`, `paidAmount`, `remainingAmount`, `status` (`paid` \| `partial` \| `unpaid`), `dueDate` (`YYYY-MM-DD` \| `null`), `lastPaymentAt` (ISO \| `null`).

**`AdminTransaction`** — `id`, `referenceNo`, `obligationId`, `paymentItemName`, `category`, `amount`, `currency` (always `"IDR"`), `originalCurrency`, `originalAmount`, `exchangeRate`, `exchangeRateDate`, `method`, `paidAt`, `status`, `notes`, `recordedBy`. FX fields are frozen snapshots and are `null` for IDR-only rows.

**`pagination`** — `{ "page": 1, "perPage": 10, "total": 27, "totalPages": 3 }`; `total` equals the matching row count of `filteredSummary`.

---

### 3.1 `get_finance_overview`

Design 01. One call returns the four header/chart/list blocks.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `zone` | string | `"all"` | `all` or `A`–`F` | Anything else (Admin; Leader ignored) |
| `batch` | string | `"all"` | `all` or trimmed text ≤ 20 chars | Not text or > 20 chars (Admin; Leader ignored) |
| `recentLimit` | number | `5` | integer 1–20 | Out of range, fraction, boolean, array |

```json
{ "action": "get_finance_overview", "zone": "all", "batch": "all", "recentLimit": 5 }
```

`data` keys: `capabilities`, `scope`, `pilgrimSummary`, `organizationSummary`, `monthlyActivity`, `recentTransactions`.

| Block | Fields |
| ----- | ------ |
| `pilgrimSummary` | `totalObligation`, `totalPaid`, `totalOutstanding`, `paidPercentage`, `totalJamaah`, `paidJamaah`, `partialJamaah`, `unpaidJamaah` |
| `organizationSummary` | `totalIncome`, `totalExpense`, `balance` (no `transactionCount` here) |
| `monthlyActivity` | 6 × `{ month, income, expense }` |
| `recentTransactions` | `LedgerRow[]`, any status |

```json
{
  "status": "success",
  "message": "Ringkasan keuangan berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canViewAllZones": true, "canViewAuditLog": true, "writeActionsEnabled": false },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "pilgrimSummary": {
      "totalObligation": 58000000,
      "totalPaid": 37000000,
      "totalOutstanding": 21000000,
      "paidPercentage": 63.8,
      "totalJamaah": 1,
      "paidJamaah": 0,
      "partialJamaah": 1,
      "unpaidJamaah": 0
    },
    "organizationSummary": { "totalIncome": 156000000, "totalExpense": 67150000, "balance": 88850000 },
    "monthlyActivity": [
      { "month": "2026-07", "income": 0, "expense": 0 },
      { "month": "2026-08", "income": 17200000, "expense": 6300000 },
      { "month": "2026-09", "income": 0, "expense": 0 },
      { "month": "2026-10", "income": 18600000, "expense": 7700000 },
      { "month": "2026-11", "income": 0, "expense": 0 },
      { "month": "2026-12", "income": 12200000, "expense": 4100000 }
    ],
    "recentTransactions": [
      {
        "id": "ORG-2026-1204-0112",
        "sourceId": 27,
        "type": "organization_income",
        "occurredAt": "2026-12-04T09:30:00+07:00",
        "date": "2026-12-04",
        "party": "Donatur Operasional",
        "zone": "A",
        "description": "Donasi operasional sekretariat",
        "direction": "in",
        "amount": 6400000,
        "status": "posted",
        "jamaah": null,
        "paymentItemName": null,
        "notes": null,
        "recordedBy": null
      }
    ]
  }
}
```

Rules and errors:

- `monthlyActivity` is **always** exactly 6 ascending WIB months (current + previous 5), zero-filled, organization-only — never pilgrim payments.
- `batch` narrows `pilgrimSummary` **only**; `organizationSummary`, `monthlyActivity`, and `recentTransactions` stay zone-scoped.
- `recentTransactions` includes any status, ordered `occurredAt DESC, id DESC`, sliced to `recentLimit`; `[]` when empty.
- Only `verified` payments reach `pilgrimSummary`; pilgrim money never becomes organization income.
- Errors: `errors.zone`, `errors.batch`, `errors.recentLimit`.

---

### 3.2 `get_organization_finance`

Design 02. Organization-only ledger with two summary blocks.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `search` | string | `""` | trimmed, ≤ 100 chars | Not text or > 100 chars |
| `type` | string | `"all"` | `all` \| `income` \| `expense` | Anything else |
| `zone` | string | `"all"` | `all` or `A`–`F` | Anything else (Admin; Leader ignored) |
| `period` | string | `"all"` | `all`, `YYYY-MM`, `YYYY-Q1`–`YYYY-Q4`, year 1900–2100 | Bad shape or out-of-range year |
| `page` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `perPage` | number | `10` | integer 5–50 | Out of bounds, non-integer |

```json
{ "action": "get_organization_finance", "search": "", "type": "all", "zone": "all", "period": "all", "page": 1, "perPage": 10 }
```

There is **no** `batch` parameter. If your shared request builder adds one, it is stripped before validation and never echoed (`scope.batch` stays `"all"`).

`data` keys: `capabilities`, `scope`, `summary`, `filteredSummary`, `items`, `filterOptions`, `pagination`.

**Schema B rule — read this before wiring the header cards.** `summary` is **always the full caller role scope**: all zones `A`–`F` for Admin (even while a `zone` filter is active), the locked session zone for Leader. `filteredSummary` follows **every** active filter, `zone` included. `items` and `pagination` follow the same filters as `filteredSummary`.

| Admin request | `summary` | `filteredSummary` | `items` / `pagination.total` |
| ------------- | --------- | ----------------- | ----------------------------- |
| defaults | income `156000000`, expense `67150000`, balance `88850000`, count `27` | identical | 10 rows / `27` |
| `{ "zone": "B" }` | **unchanged** `156000000` / `67150000` / `88850000` / `27` | `26200000` / `15650000` / `10550000` / `4` | 4 rows / `4` |
| `{ "type": "expense" }` | unchanged `27` rows | income `0`, expense `67150000`, balance `-67150000`, count `14` | 14 rows / `14` |
| Leader zone `F` | zone-F only: `22300000` / `9150000` / `13150000` / `4` | identical | 4 rows / `4` |

```json
{
  "status": "success",
  "message": "Daftar keuangan organisasi berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canViewAllZones": true, "canViewAuditLog": true, "writeActionsEnabled": false },
    "scope": { "zone": "A", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": { "totalIncome": 156000000, "totalExpense": 67150000, "balance": 88850000, "transactionCount": 27 },
    "filteredSummary": { "totalIncome": 34000000, "totalExpense": 12150000, "balance": 21850000, "transactionCount": 4 },
    "items": [
      {
        "id": 14,
        "referenceNo": "ORG-2026-1204-0112",
        "occurredAt": "2026-12-04T09:30:00+07:00",
        "date": "2026-12-04",
        "type": "income",
        "description": "Donasi operasional sekretariat",
        "party": "Donatur Operasional",
        "amount": 6400000,
        "direction": "in",
        "relatedJamaah": null,
        "zone": "A",
        "status": "posted",
        "notes": null,
        "recordedBy": null
      }
    ],
    "filterOptions": {
      "zones": ["A", "B", "C", "D", "E", "F"],
      "periods": ["2026-12", "2026-10", "2026-08", "2025-08", "2025-07", "2025-06"]
    },
    "pagination": { "page": 1, "perPage": 10, "total": 4, "totalPages": 1 }
  }
}
```

Rules and errors:

- `balance = totalIncome - totalExpense`, effective rows only; negative values are valid (expense-only filter).
- `transactionCount` counts rows of **any** status and always equals `pagination.total`.
- `filterOptions.periods` is derived from scoped rows, newest first; `filterOptions.zones` is `A`–`F` for Admin and `[ "<session zone>" ]` for Leader.
- `search` is a literal, case-insensitive substring over `referenceNo` + `description` + `party`; `%`, `_`, `\` are **not** wildcards.
- Ordering `occurredAt DESC, id DESC`; `items: []` with `totalPages: 0` when nothing matches.
- Errors: `errors.search`, `errors.type`, `errors.zone`, `errors.period`, `errors.page`, `errors.perPage`.

---

### 3.3 `get_jamaah_payment_summary`

Design 03 list view.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `search` | string | `""` | trimmed, ≤ 100 chars | Not text or > 100 chars |
| `zone` | string | `"all"` | `all` or `A`–`F` | Anything else (Admin; Leader ignored) |
| `batch` | string | `"all"` | `all` or trimmed text ≤ 20 chars | Not text or > 20 chars (Admin; Leader ignored) |
| `status` | string | `"all"` | `all` \| `paid` \| `partial` \| `unpaid` | Anything else |
| `page` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `perPage` | number | `10` | integer 5–50 | Out of bounds, non-integer |

```json
{ "action": "get_jamaah_payment_summary", "search": "", "zone": "all", "batch": "all", "status": "all", "page": 1, "perPage": 10 }
```

`data` keys: `capabilities`, `scope`, `summary`, `filteredSummary`, `items`, `filterOptions`, `pagination`.

- `summary` — unfiltered inside the role scope: `totalObligation`, `totalPaid`, `totalOutstanding`, `paidPercentage`, `totalJamaah`, `paidJamaah`, `partialJamaah`, `unpaidJamaah`.
- `filteredSummary` — same fields **minus `paidPercentage`** (stat cards read `summary`; the footer reads `filteredSummary`).
- `items` — `JamaahPaymentRow[]`; `filterOptions` — `{ zones, batches }`; `pagination.total` = matching jamaah count.

```json
{
  "status": "success",
  "message": "Ringkasan pembayaran jamaah berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canViewAllZones": true, "canViewAuditLog": true, "writeActionsEnabled": false },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": {
      "totalObligation": 58000000,
      "totalPaid": 37000000,
      "totalOutstanding": 21000000,
      "paidPercentage": 63.8,
      "totalJamaah": 1,
      "paidJamaah": 0,
      "partialJamaah": 1,
      "unpaidJamaah": 0
    },
    "filteredSummary": {
      "totalObligation": 58000000,
      "totalPaid": 37000000,
      "totalOutstanding": 21000000,
      "totalJamaah": 1,
      "paidJamaah": 0,
      "partialJamaah": 1,
      "unpaidJamaah": 0
    },
    "items": [
      {
        "userId": 43,
        "fullName": "Gilang Mayong Saputra",
        "nomorPorsi": "1234567890",
        "zone": "A",
        "batch": null,
        "totalObligation": 58000000,
        "totalPaid": 37000000,
        "totalOutstanding": 21000000,
        "paidPercentage": 63.8,
        "status": "partial",
        "lastPaymentAt": "2025-04-20T09:00:00+07:00"
      }
    ],
    "filterOptions": { "zones": ["A", "B", "C", "D", "E", "F"], "batches": [] },
    "pagination": { "page": 1, "perPage": 10, "total": 1, "totalPages": 1 }
  }
}
```

Rules and errors:

- Aggregate status: all obligations `paid` → `paid`; else any `partial` or any `paidAmount > 0` → `partial`; else `unpaid`. A manual override is honored.
- Ordering: `unpaid` → `partial` → `paid`, then `fullName ASC`, then `userId ASC`.
- Jamaah with zero obligations never appear and are excluded from every count.
- Obligations of inactive payment items are still counted (never filter them out).
- `filterOptions.batches` is derived from scoped jamaah rows (natural order, `9` before `10`) and is often `[]` when every kloter is blank.
- Errors: `errors.search`, `errors.zone`, `errors.batch`, `errors.status`, `errors.page`, `errors.perPage`.

---

### 3.4 `get_jamaah_payment_detail`

Design 03 detail modal.

| Field | Type | Required | Default | Accepted | `400` when |
| ----- | ---- | -------- | ------- | -------- | ---------- |
| `userId` | number | yes | — | integer ≥ 1 | Missing, `0`, negative, non-integer, unknown jamaah |
| `transactionLimit` | number | no | `20` | integer 1–50 | Out of bounds, non-integer |

```json
{ "action": "get_jamaah_payment_detail", "userId": 43, "transactionLimit": 20 }
```

`data` keys: `capabilities`, `scope`, `jamaah`, `summary`, `obligations`, `transactions`, `transactionsTotal`.

| Block | Fields |
| ----- | ------ |
| `jamaah` | `userId`, `fullName`, `nomorPorsi`, `zone`, `batch` |
| `summary` | `totalObligation`, `totalPaid`, `totalOutstanding`, `paidPercentage`, `totalItems`, `paidItems`, `partialItems`, `unpaidItems`, `nextDueDate` |
| `obligations` | `Obligation[]`, ordered `id ASC`, inactive items included |
| `transactions` | `AdminTransaction[]`, `paidAt DESC, id DESC`, `transactionLimit` rows |
| `transactionsTotal` | number — **all** rows, independent of `transactionLimit` |

```json
{
  "status": "success",
  "message": "Detail pembayaran jamaah berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canViewAllZones": true, "canViewAuditLog": true, "writeActionsEnabled": false },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "jamaah": { "userId": 43, "fullName": "Gilang Mayong Saputra", "nomorPorsi": "1234567890", "zone": "A", "batch": null },
    "summary": {
      "totalObligation": 58000000,
      "totalPaid": 37000000,
      "totalOutstanding": 21000000,
      "paidPercentage": 63.8,
      "totalItems": 5,
      "paidItems": 1,
      "partialItems": 2,
      "unpaidItems": 2,
      "nextDueDate": "2025-04-14"
    },
    "obligations": [
      {
        "id": 11,
        "paymentItemId": 10,
        "name": "Setoran Awal Porsi Haji",
        "description": "Setoran awal porsi haji",
        "category": "pilgrim_payment",
        "amount": 12500000,
        "paidAmount": 10000000,
        "remainingAmount": 2500000,
        "status": "paid",
        "dueDate": "2025-04-14",
        "lastPaymentAt": "2025-02-10T10:00:00+07:00"
      }
    ],
    "transactions": [
      {
        "id": 18,
        "referenceNo": "SEED-TRX-2025-0018",
        "obligationId": 11,
        "paymentItemName": "Setoran Awal Porsi Haji",
        "category": "pilgrim_payment",
        "amount": 5000000,
        "currency": "IDR",
        "originalCurrency": "SAR",
        "originalAmount": 1020.41,
        "exchangeRate": 4900,
        "exchangeRateDate": "2025-02-10",
        "method": "Transfer Bank",
        "paidAt": "2025-02-10T10:00:00+07:00",
        "status": "posted",
        "notes": null,
        "recordedBy": "Admin SIMAK"
      }
    ],
    "transactionsTotal": 8
  }
}
```

> Seed-asserted in this payload: `jamaah.userId 43`, the whole `summary` block, obligation 11's `amount 12500000` / `paidAmount 10000000` / `remainingAmount 2500000` / `status "paid"`, transaction 18's `originalCurrency "SAR"` / `originalAmount 1020.41` / `exchangeRate 4900` / `exchangeRateDate "2025-02-10"` / `status "posted"`, and `transactionsTotal 8`. The obligation `paymentItemId` / `name` / `description` / `dueDate`, the transaction `amount` / `referenceNo` / `method` / `paidAt`, and `recordedBy` are illustrative.

Rules and errors:

- Unknown or non-jamaah `userId` → `400` with `errors.userId = "Jamaah tidak ditemukan."`.
- Leader cross-zone `userId` → `401` `Anda tidak memiliki akses ke data di luar zona Anda.` — raised **before** any obligation or transaction is read.
- `summary.totalItems = paidItems + partialItems + unpaidItems`; `nextDueDate` is the earliest `dueDate` among non-paid obligations (`null` when none).
- `paidAmount` counts `verified` rows only; a manual override can mark an obligation `paid` while `remainingAmount > 0` (amounts are never rewritten).
- FX fields are the stored snapshot; `exchange_rates` is never queried live. `currency` is always `"IDR"`.
- Errors: `errors.userId`, `errors.transactionLimit`.

---

### 3.5 `get_zone_finance_summary`

Design 04 chart series. Keeps pilgrim and organization money **separate** in every row.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `zone` | string | `"all"` | `all` or `A`–`F` | Anything else (Admin; Leader ignored) |
| `period` | string | `"all"` | `all`, `YYYY-MM`, `YYYY-Q1`–`YYYY-Q4`, year 1900–2100 | Bad shape or out-of-range year |

```json
{ "action": "get_zone_finance_summary", "zone": "all", "period": "all" }
```

`data` keys: `capabilities`, `scope`, `summary`, `totals`, `zones`.

| Block | Fields | Scope behaviour |
| ----- | ------ | --------------- |
| `summary` | `totalIncome`, `totalExpense`, `balance`, `zoneCount` | Organization only, sum of returned rows |
| `totals` | `pilgrim { totalObligation, totalPaid, totalOutstanding, paidPercentage, jamaahCount }` + `organization { totalIncome, totalExpense, balance }` | Both domains, never merged |
| `zones[]` | `zone`, `pilgrim { totalObligation, totalPaid, totalOutstanding, paidPercentage, jamaahCount }`, `organization { totalIncome, totalExpense, balance, transactionCount }`, plus flat `totalIncome`, `totalExpense`, `balance`, `transactionCount` mirror | `pilgrim` is **batch-scoped**; `organization` is **zone + period-scoped** and never batch-filtered |

```json
{
  "status": "success",
  "message": "Ringkasan keuangan zona berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canViewAllZones": true, "canViewAuditLog": true, "writeActionsEnabled": false },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": { "totalIncome": 156000000, "totalExpense": 67150000, "balance": 88850000, "zoneCount": 6 },
    "totals": {
      "pilgrim": { "totalObligation": 58000000, "totalPaid": 37000000, "totalOutstanding": 21000000, "paidPercentage": 63.8, "jamaahCount": 1 },
      "organization": { "totalIncome": 156000000, "totalExpense": 67150000, "balance": 88850000 }
    },
    "zones": [
      {
        "zone": "A",
        "pilgrim": { "totalObligation": 58000000, "totalPaid": 37000000, "totalOutstanding": 21000000, "paidPercentage": 63.8, "jamaahCount": 1 },
        "organization": { "totalIncome": 34000000, "totalExpense": 12150000, "balance": 21850000, "transactionCount": 4 },
        "totalIncome": 34000000,
        "totalExpense": 12150000,
        "balance": 21850000,
        "transactionCount": 4
      },
      {
        "zone": "B",
        "pilgrim": { "totalObligation": 0, "totalPaid": 0, "totalOutstanding": 0, "paidPercentage": 0, "jamaahCount": 0 },
        "organization": { "totalIncome": 26200000, "totalExpense": 15650000, "balance": 10550000, "transactionCount": 4 },
        "totalIncome": 26200000,
        "totalExpense": 15650000,
        "balance": 10550000,
        "transactionCount": 4
      }
    ]
  }
}
```

Rules and errors:

- Admin `zone: "all"` → all six zones `A`–`F`, zero-filled when a zone has no rows; Admin specific zone → exactly one row; Leader → always exactly one row for the session zone, even with `zone: "all"`.
- `summary` is organization money only; read pilgrim money from `totals.pilgrim` / `zones[].pilgrim`. **Never add `pilgrim.totalPaid` to `organization.totalIncome`.**
- `batch` narrows `pilgrim` only. Admin `batch` is validated and echoed in `scope`; a Leader body `batch` is ignored.
- `period` filters organization rows by WIB date; counts of any status, money of `posted` rows only.
- `zones` is the chart series; `zoneCount` is the row count, so an Admin zone filter yields `1`.
- Errors: `errors.zone`, `errors.period`.

---

### 3.6 `get_finance_transaction_history`

Design 05 unified ledger. No batch parameter and no separate detail action — the row carries every modal field.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `search` | string | `""` | trimmed, ≤ 100 chars | Not text or > 100 chars |
| `type` | string | `"all"` | `all` \| `jamaah_payment` \| `organization_income` \| `organization_expense` | Anything else |
| `zone` | string | `"all"` | `all` or `A`–`F` | Anything else (Admin; Leader ignored) |
| `status` | string | `"all"` | `all` \| `posted` \| `pending` \| `corrected` \| `cancelled` (raw `verified` / `rejected` aliases also accepted) | Anything else |
| `startDate` | string | `"all"` | `all` or `YYYY-MM-DD` | Invalid date |
| `endDate` | string | `"all"` | `all` or `YYYY-MM-DD` | Invalid date, or earlier than `startDate` |
| `page` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `perPage` | number | `10` | integer 5–50 | Out of bounds, non-integer |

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

`data` keys: `capabilities`, `scope`, `summary`, `filteredSummary`, `items`, `filterOptions`, `pagination`.

- `summary` / `filteredSummary` — `totalTransactions`, `totalIncome`, `totalExpense`, `totalJamaahPayment`.
- `items` — merged `LedgerRow[]` from both tables, `occurredAt DESC, id DESC`.
- `filterOptions` — `{ zones, types, statuses }` (no `all` sentinel in `types` / `statuses`).

| Counter | Counts |
| ------- | ------ |
| `totalTransactions` | Rows of **any** status, both sources |
| `totalIncome` | `posted` organization income only |
| `totalExpense` | `posted` organization expense only |
| `totalJamaahPayment` | `verified` pilgrim payments only — never added to income/expense |

```json
{
  "status": "success",
  "message": "Riwayat transaksi berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canViewAllZones": true, "canViewAuditLog": true, "writeActionsEnabled": false },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": { "totalTransactions": 35, "totalIncome": 156000000, "totalExpense": 67150000, "totalJamaahPayment": 37000000 },
    "filteredSummary": { "totalTransactions": 35, "totalIncome": 156000000, "totalExpense": 67150000, "totalJamaahPayment": 37000000 },
    "items": [
      {
        "id": "ORG-2026-1204-0112",
        "sourceId": 27,
        "type": "organization_income",
        "occurredAt": "2026-12-04T09:30:00+07:00",
        "date": "2026-12-04",
        "party": "Donatur Operasional",
        "zone": "A",
        "description": "Donasi operasional sekretariat",
        "direction": "in",
        "amount": 6400000,
        "status": "posted",
        "jamaah": null,
        "paymentItemName": null,
        "notes": null,
        "recordedBy": null
      },
      {
        "id": "SEED-TRX-2025-0006",
        "sourceId": 6,
        "type": "jamaah_payment",
        "occurredAt": "2025-02-10T10:00:00+07:00",
        "date": "2025-02-10",
        "party": "Gilang Mayong Saputra",
        "zone": "A",
        "description": "Setoran Awal Porsi Haji",
        "direction": "in",
        "amount": 5000000,
        "status": "posted",
        "jamaah": { "userId": 43, "fullName": "Gilang Mayong Saputra" },
        "paymentItemName": "Setoran Awal Porsi Haji",
        "notes": null,
        "recordedBy": "Admin SIMAK"
      }
    ],
    "filterOptions": {
      "zones": ["A", "B", "C", "D", "E", "F"],
      "types": ["jamaah_payment", "organization_income", "organization_expense"],
      "statuses": ["posted", "pending", "corrected", "cancelled"]
    },
    "pagination": { "page": 1, "perPage": 10, "total": 35, "totalPages": 4 }
  }
}
```

Rules and errors:

- `pagination.total` equals `filteredSummary.totalTransactions`; `totalPages` is `0` when nothing matches.
- `startDate` / `endDate` are inclusive on the WIB date of `occurredAt`; one side may be `"all"`; `startDate > endDate` → `errors.startDate`.
- `status` accepts the raw aliases `verified` → `posted` and `rejected` → `cancelled`; `corrected` is accepted but matches **0** rows in Phase 1.
- A `type` filter that excludes a source contributes `0` from it (no phantom rows, no phantom money).
- `party` falls back to the organization description when `party_name` is blank; `zone` on a pilgrim row is the jamaah's **current** zone.
- Errors: `errors.search`, `errors.type`, `errors.zone`, `errors.status`, `errors.startDate`, `errors.endDate`, `errors.page`, `errors.perPage`.

---

## 4. Deterministic Seed & E2E Test Reference

Use this block when flipping the Frontend from `USE_MOCK = true` to `USE_MOCK = false`. Every number below is recorded in the implementation log against the applied local seed.

### 4.1 Test accounts

| Role | Identity | Scope |
| ---- | -------- | ----- |
| Admin | `users.id = 1` | `capabilities.role: "admin"`, `canManage: true`, `scope.zone: "all"`, both locks `false` |
| Jamaah under test | `users.id = 43`, `nomor_porsi = "1234567890"`, zone `A`, `batch: null` | Appears in the jamaah list; detail target |
| Leader | `users.id = 296`, `users.zona = "F"` | `capabilities.role: "leader"`, `canManage: false`, `scope.zone: "F"`, `zoneLocked: true`, `batch: "all"`, `batchLocked: false` |

A Leader session sees **0** jamaah rows on this seed (no zone-F jamaah with obligations), 4 organization rows, and 4 history rows. `userId: 43` from a Leader session must answer `401` (cross-zone).

### 4.2 Organization seed — 27 `organization_transactions` rows

| Metric | Value |
| ------ | ----- |
| Rows | `27` (24 `posted`, 2 `pending`, 1 `void`) |
| Posted income | `156000000` |
| Posted expense | `67150000` |
| Posted balance | `88850000` |
| Any-status count (`transactionCount` / `pagination.total`) | `27` |

| Zone | Income | Expense | Balance | Rows (any status) |
| ---- | ------ | ------- | ------- | ----------------- |
| A | `34000000` | `12150000` | `21850000` | 4 |
| B | `26200000` | `15650000` | `10550000` | 4 |
| C | `26000000` | `10800000` | `15200000` | 5 |
| D | `28600000` | `12900000` | `15700000` | 5 |
| E | `18900000` | `6500000` | `12400000` | 5 |
| F | `22300000` | `9150000` | `13150000` | 4 |

Expected `get_zone_finance_summary` with `zone: "all"`: `zoneCount: 6`, per-zone `organization` equal to the table above, `totals.pilgrim` = the jamaah totals in §4.3 (zone A only).

### 4.3 Jamaah seed — one jamaah with obligations

| Metric | Value |
| ------ | ----- |
| List rows | `1` (user 43, zone A, status `partial`) |
| `totalObligation` | `58000000` |
| `totalPaid` | `37000000` (4 verified transactions) |
| `totalOutstanding` | `21000000` |
| `paidPercentage` | `63.8` |
| Detail `summary` | `totalItems 5` = `paidItems 1` + `partialItems 2` + `unpaidItems 2`; `nextDueDate "2025-04-14"` |
| `transactionsTotal` | `8` (independent of `transactionLimit`) |

Detail expectations worth asserting:

| Check | Expected |
| ----- | -------- |
| Obligation 11 (manual override) | `status: "paid"`, `amount 12500000`, `paidAmount 10000000`, `remainingAmount 2500000` |
| Obligations 11–15 verified sums | `10000000`, `19500000`, `7500000`, `0`, `0` |
| Inactive payment item | Its obligation is still returned (item `id = 10`) |
| Transaction 18 FX snapshot | `originalCurrency "SAR"`, `originalAmount 1020.41`, `exchangeRate 4900`, `exchangeRateDate "2025-02-10"`, `status "posted"` |
| Not asserted by the log (illustrative in §3.4) | Obligation `paymentItemId` / `name` / `description` / `dueDate`, transaction `amount` / `referenceNo` / `method` / `paidAt`, `recordedBy` |
| `transactionLimit` 1 / 20 / 50 | `1` / `8` / `8` returned rows; `transactionsTotal` stays `8` |
| Status map | `verified → posted`, `pending → pending`, `rejected → cancelled` |

### 4.4 Unified history — 35 rows

| Metric | Value |
| ------ | ----- |
| `summary.totalTransactions` | `35` (8 `payment_transactions` + 27 `organization_transactions`) |
| `summary.totalIncome` | `156000000` |
| `summary.totalExpense` | `67150000` |
| `summary.totalJamaahPayment` | `37000000` |
| `pagination.totalPages` at `perPage 10` | `4` |

| Filter | Expected |
| ------ | -------- |
| `type: "jamaah_payment"` | 8 rows, income `0`, expense `0`, jamaah `37000000` |
| `type: "organization_income"` | 13 rows, income `156000000` |
| `type: "organization_expense"` + `zone: "B"` | 2 rows, expense `15650000` |
| `status: "pending"` | 5 rows (3 pilgrim + 2 organization), all money `0` |
| `status: "cancelled"` | 2 rows (1 rejected payment + 1 void organization), all money `0` |
| `status: "posted"` | 28 rows |
| `status: "corrected"` | 0 rows, `totalPages: 0` |
| `startDate/endDate = 2026-12-01 … 2026-12-03` | 3 organization rows, income `12200000`, expense `2200000` (the 12-04 row is excluded) |
| `search: "manasik"` | 8 rows |
| `search: "%"` | 0 rows (literal, not a wildcard) |

### 4.5 `monthlyActivity` for the 2026-12 baseline

| Month | Income | Expense |
| ----- | ------ | ------- |
| `2026-07` | `0` | `0` |
| `2026-08` | `17200000` | `6300000` |
| `2026-09` | `0` | `0` |
| `2026-10` | `18600000` | `7700000` |
| `2026-11` | `0` | `0` |
| `2026-12` | `12200000` | `4100000` |

The window is date-relative (current WIB month + previous 5). Past May 2027 the seeded 2026 rows fall out of the window and the chart legitimately zero-fills — re-seed (or update the expectation) rather than treating it as a regression.

### 4.6 `USE_MOCK = false` smoke checklist

| # | Call | Must hold |
| - | ---- | --------- |
| 1 | Admin `get_finance_overview` (defaults) | `pilgrimSummary` `58000000/37000000/21000000/63.8`, `organizationSummary` `156000000/67150000/88850000`, 6 `monthlyActivity` points |
| 2 | Admin overview `batch: "15"` | `scope.batch "15"`, `pilgrimSummary.totalJamaah 0`, organization totals unchanged |
| 3 | Admin `get_organization_finance` (defaults) | `summary == filteredSummary` (`27` rows), 10 items, `totalPages 3` |
| 4 | Admin org list `zone: "B"` | `summary.transactionCount 27` while `filteredSummary`/`pagination` report `4` |
| 5 | Admin `get_jamaah_payment_summary` (defaults) | 1 item (user 43), `filteredSummary` has **no** `paidPercentage`, `totalPages 1` |
| 6 | Admin jamaah list `zone: "B"` | `summary.totalJamaah 1`, `filteredSummary.totalJamaah 0`, `items: []`, `totalPages 0` |
| 7 | Admin `get_jamaah_payment_detail` `userId: 43` | 5 obligations, `transactionsTotal 8`, obligation 11 paid with `remainingAmount 2500000` |
| 8 | Admin detail `userId: 999999` | `400` `errors.userId = "Jamaah tidak ditemukan."` |
| 9 | Admin `get_zone_finance_summary` | 6 rows, `zoneCount 6`, zone A `pilgrim.totalPaid 37000000`, organization per §4.2 |
| 10 | Admin `get_finance_transaction_history` | `35` rows, income/expense/jamaah `156000000/67150000/37000000`, `totalPages 4` |
| 11 | Leader session, any action | `scope.zone "F"` locked, `canManage false`, `writeActionsEnabled false`; body `zone` / `batch` ignored |
| 12 | Leader `get_jamaah_payment_detail` `userId: 43` | `401` `Anda tidak memiliki akses ke data di luar zona Anda.` |
| 13 | Leader `get_zone_finance_summary` with `zone: "all"` | exactly one row, `zones[0].zone "F"`, `filterOptions.zones ["F"]` |
| 14 | Any call without a session | `401` `Sesi login tidak valid, silakan login kembali.` with no `data` / `errors` |

### 4.7 Frontend do-nots

- Do not send `batch` to `get_organization_finance` or `get_finance_transaction_history`; it is dropped, so `scope.batch` will always be `"all"`.
- Do not add `pilgrim` money to `organization` money anywhere in the UI, and do not derive a total from `totals.pilgrim` + `totals.organization`.
- Do not read `filteredSummary.paidPercentage` — it does not exist; use `summary.paidPercentage`.
- Do not persist `scope` client-side and reuse it as authority; always send the user's filters and let the server return the effective `scope`.
- Do not format money before it leaves the API layer into `"Rp"` strings inside request bodies or state keys; format only at render time.
- Do not hide the zone/batch controls for a Leader — render them read-only from `scope.zoneLocked` / `scope.batchLocked` so the lock is visible, not mysterious.
