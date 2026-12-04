# Jamaah Finance API — Frontend Reference

**Status:** live and verified against XAMPP Apache + MariaDB (2026-12-04). Four read-only actions.
**Audience:** the separate Frontend repository. No PHP source reading required.
**Source of truth:** `api-contract.md` §1–§10, cross-checked with `implementation-log.md` Phase 3–6.

---

## 1. Transport & auth

| Item | Value |
| ---- | ----- |
| Method / URL | `POST <VITE_API_BASE_URL>/user.php` |
| Dev base | `http://localhost/simak_api/api` |
| Prod base | `https://simak-api.my.id/api` |
| Query string | **None** — every parameter lives in the JSON body |
| Request header | `Content-Type: application/json` |
| Auth header | **None** — no `Authorization`, no token in body |
| Credentials | `api` axios instance with `withCredentials: true` (`PHPSESSID` cookie) |
| Body dispatch | `body.action` selects the endpoint |
| CORS | Entrypoint reflects the request `Origin` + `Access-Control-Allow-Credentials: true` |

### Session prerequisite

The finance actions resolve identity from the PHP session only. Log in first with the existing flow:

```http
POST /simak_api/api/login.php
{ "nomor_porsi": "1234567890", "password": "<local password>" }
```

Response sets `PHPSESSID`; all four finance calls then ride that cookie.

| Guard | Behaviour |
| ----- | --------- |
| No / expired session | `401` · `"Sesi login tidak valid, silakan login kembali."` |
| Session role ≠ `user` (admin/leader) | `401` · `"Endpoint ini hanya dapat diakses oleh jamaah."` |
| `user_id`, `obligation_id`, reference in body | Silently ignored — only the session user's rows are ever queried |

There is no cross-jamaah read path: tampering cannot widen the result set.

---

## 2. Envelopes, status codes, data types

### Success (`200`)

```json
{ "status": "success", "message": "…", "data": {} }
```

### Failure (`400`)

```json
{
  "status": "failed",
  "message": "Parameter permintaan tidak valid.",
  "errors": { "perPage": "perPage harus bilangan bulat antara 5 dan 50." }
}
```

### Failure (`401`) / error (`500`)

```json
{ "status": "failed", "message": "Sesi login tidak valid, silakan login kembali." }
{ "status": "error",  "message": "Terjadi kesalahan pada server. Silakan coba lagi." }
```

| Code | `status` | `data` | `errors` | When |
| ---- | -------- | ------ | -------- | ---- |
| `200` | `success` | always present, never `null` | omitted | handled |
| `400` | `failed` | omitted | always present, exactly one field | invalid filter / enum / page / `perPage` / year / rate pair |
| `401` | `failed` | omitted | omitted | no session, expired session, role ≠ `user` |
| `500` | `error` | omitted | omitted | DB failure, unexpected exception, rate unavailable |

Rules: `message` is Indonesian and safe to render verbatim. Never `200` + `status: failed`. `500` never leaks SQL, column names, or stack traces. Read errors from `error.response.data.message`; fall back to a generic Indonesian message when the body is not JSON.

### Strict types

| Kind | JSON form | Example |
| ---- | --------- | ------- |
| IDR money | raw integer `number`, no `"Rp"`, no separators | `45000000` |
| Foreign amount | `number`, ≤ 2 decimals | `3529.41` |
| Exchange rate | `number`, ≤ 4 decimals | `4250` |
| Percentage | `number`, 0–100, 1 decimal | `63.8` |
| Date | `YYYY-MM-DD` | `"2025-04-14"` |
| Timestamp | ISO-8601 `+07:00` (WIB) | `"2025-03-10T14:22:00+07:00"` |
| IDs | `number` | `43` |
| Booleans | `true` / `false` | `"isStale": false` |
| Empty list | `[]` | `"items": []` |
| Empty scalar | `null` — never `""`, `"NULL"`, `"-"`, `"00:00"` | `"dueDate": null` |

`pagination.totalPages` is `0` when the result set is empty. A `data` object is always returned on `200`, even when every list is empty.

### UI labels

| Field | API value | Label |
| ----- | --------- | ----- |
| `category` | `pilgrim_payment` | Pembayaran Jamaah |
| `category` | `holy_land_payment` | Pembayaran Tanah Suci |
| obligation `status` | `paid` | Lunas |
| obligation `status` | `partial` | Dibayar Sebagian |
| obligation `status` | `unpaid` | Belum Lunas |
| transaction `status` | `verified` | Terverifikasi |
| transaction `status` | `pending` | Menunggu Verifikasi |
| transaction `status` | `rejected` | Ditolak |

---

## 3. Shared payload objects

### 3.1 `Obligation`

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `id` | number | no | React key; unique per jamaah per item |
| `paymentItemId` | number | no | source item |
| `name` | string | no | item name |
| `description` | string | yes | short copy |
| `category` | enum | no | `pilgrim_payment` \| `holy_land_payment` |
| `amount` | number | no | applicable obligation, IDR integer |
| `paidAmount` | number | no | sum of `verified` rows only |
| `remainingAmount` | number | no | `max(amount - paidAmount, 0)` |
| `status` | enum | no | derived server-side, then D2 override |
| `dueDate` | string | yes | `YYYY-MM-DD` |
| `lastPaymentAt` | string | yes | `null` when nothing was paid |

### 3.2 `Transaction`

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `id` | number | no | React key |
| `referenceNo` | string | no | unique human reference |
| `obligationId` | number | no | owning obligation |
| `paymentItemName` | string | no | denormalized item name |
| `category` | enum | no | category of the item, not the payment channel |
| `amount` | number | no | IDR credited amount |
| `currency` | string | no | always `"IDR"` |
| `originalCurrency` | string | yes | `"SAR"` or `null` |
| `originalAmount` | number | yes | `null` when `originalCurrency` is `null` |
| `exchangeRate` | number | yes | historical rate, frozen and never recomputed |
| `exchangeRateDate` | string | yes | `YYYY-MM-DD` |
| `method` | string | yes | free text |
| `paidAt` | string | no | ISO-8601 `+07:00`; drives sort and year filter |
| `status` | enum | no | `verified` \| `pending` \| `rejected` |
| `notes` | string | yes | installment note |
| `recordedBy` | string | yes | `null` when the actor account no longer exists |

### 3.3 `jamaah` (dashboard only)

| Field | Type | Null | Source |
| ----- | ---- | ---- | ------ |
| `userId` | number | no | session user |
| `fullName` | string | no | display name |
| `batch` | string | yes | kloter; `null` when unset |
| `zone` | string | yes | `"A"`–`"F"`; `null` when unset |

### 3.4 `exchangeRate`

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `base` | string | no | `"SAR"` |
| `quote` | string | no | `"IDR"` |
| `rate` | number | no | ≤ 4 decimals |
| `rateDate` | string | no | `YYYY-MM-DD` |
| `source` | string | no | `"frankfurter"` |
| `fetchedAt` | string | no | ISO-8601 `+07:00` |
| `isStale` | boolean | no | `true` when the cached rate could not be refreshed |

### 3.5 `totals` / `summary`

| Field | In dashboard `totals` | In list `summary` | Notes |
| ----- | --------------------- | ----------------- | ----- |
| `totalObligation` | yes | yes | unfiltered sum of `amount` |
| `totalPaid` | yes | yes | unfiltered sum of `verified` transactions |
| `totalOutstanding` | yes | yes | `max(totalObligation - totalPaid, 0)` |
| `paidPercentage` | yes | — | `round(totalPaid / totalObligation * 100, 1)`, `0` when total is `0` |
| `totalItems` | yes | yes | obligation count |
| `paidItems` | yes | yes | `paidItems + partialItems + unpaidItems === totalItems` |
| `partialItems` | yes | yes | |
| `unpaidItems` | yes | yes | |
| `nextDueDate` | yes | — | earliest due date among non-`paid`; `null` when none |

Both are **unfiltered** and identical across filter combinations.

---

## 4. Actions

All request bodies accept optional fields only; omitted, `null`, or `""` means the default. `"all"` means no filter. Validation failures return `400` with the first offending field; defaults are never silently substituted into an invalid request.

> Response examples in this section are **illustrative shapes** using the contract sample dataset. The verified local seed values are in §7.

### 4.1 `get_my_finance_summary`

Financial Dashboard.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `previewLimit` | number | `5` | integer 1–20 | outside bounds, fraction, boolean, array |
| `recentLimit` | number | `5` | integer 1–20 | outside bounds, fraction, boolean, array |

```json
{
  "status": "success",
  "message": "Ringkasan keuangan berhasil diambil.",
  "data": {
    "jamaah": { "userId": 42, "fullName": "H. Ahmad Dahlan", "batch": "14", "zone": "F" },
    "totals": {
      "totalObligation": 58500000,
      "totalPaid": 42000000,
      "totalOutstanding": 16500000,
      "paidPercentage": 71.8,
      "totalItems": 5,
      "paidItems": 3,
      "partialItems": 1,
      "unpaidItems": 1,
      "nextDueDate": "2025-04-14"
    },
    "previewObligations": [
      {
        "id": 501,
        "paymentItemId": 12,
        "name": "Akomodasi Maktab Mina-Arafah",
        "description": "Tenda ber-AC dan fasilitas maktab Armuzna",
        "category": "holy_land_payment",
        "amount": 45000000,
        "paidAmount": 34500000,
        "remainingAmount": 10500000,
        "status": "partial",
        "dueDate": "2025-04-14",
        "lastPaymentAt": "2025-03-10T14:22:00+07:00"
      }
    ],
    "recentTransactions": [
      {
        "id": 9001,
        "referenceNo": "TRX-20250310-0042",
        "obligationId": 501,
        "paymentItemName": "Akomodasi Maktab Mina-Arafah",
        "category": "holy_land_payment",
        "amount": 15000000,
        "currency": "IDR",
        "originalCurrency": "SAR",
        "originalAmount": 3529.41,
        "exchangeRate": 4250,
        "exchangeRateDate": "2025-03-10",
        "method": "Transfer Bank BSI",
        "paidAt": "2025-03-10T14:22:00+07:00",
        "status": "verified",
        "notes": "Angsuran 2 (Tahap Pelunasan)",
        "recordedBy": "Ust. H. Ridwan"
      }
    ],
    "exchangeRate": {
      "base": "SAR",
      "quote": "IDR",
      "rate": 4250,
      "rateDate": "2025-03-10",
      "source": "frankfurter",
      "fetchedAt": "2025-03-10T06:00:00+07:00",
      "isStale": false
    }
  }
}
```

- `previewObligations`: `unpaid` → `partial` → `paid`, then `dueDate` ASC (nulls last), then `id` ASC, sliced to `previewLimit`.
- `recentTransactions`: any status, `paidAt` DESC then `id` DESC, sliced to `recentLimit`.
- `exchangeRate` is `object | null`. A rate outage returns `200` with `"exchangeRate": null` and intact totals — never a fabricated rate, never a failed dashboard.
- Empty lists encode as `[]`.

### 4.2 `get_my_payment_obligations`

Payment Obligations list.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `search` | string | `""` | trimmed, ≤ 100 chars | not text, > 100 chars |
| `category` | string | `"all"` | `all` \| `pilgrim_payment` \| `holy_land_payment` | anything else (case-sensitive) |
| `status` | string | `"all"` | `all` \| `paid` \| `partial` \| `unpaid` | anything else |
| `page` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `perPage` | number | `10` | integer **5–50** | `2`, `51`, non-integer |

```json
{
  "status": "success",
  "message": "Daftar kewajiban pembayaran berhasil diambil.",
  "data": {
    "summary": {
      "totalObligation": 58500000,
      "totalPaid": 42000000,
      "totalOutstanding": 16500000,
      "totalItems": 5,
      "paidItems": 3,
      "partialItems": 1,
      "unpaidItems": 1
    },
    "filteredSummary": {
      "totalObligation": 51000000,
      "totalPaid": 34500000,
      "totalOutstanding": 16500000,
      "itemCount": 2
    },
    "items": [
      {
        "id": 501,
        "paymentItemId": 12,
        "name": "Akomodasi Maktab Mina-Arafah",
        "description": "Tenda ber-AC dan fasilitas maktab Armuzna",
        "category": "holy_land_payment",
        "amount": 45000000,
        "paidAmount": 34500000,
        "remainingAmount": 10500000,
        "status": "partial",
        "dueDate": "2025-04-14",
        "lastPaymentAt": "2025-03-10T14:22:00+07:00"
      }
    ],
    "pagination": { "page": 1, "perPage": 10, "total": 5, "totalPages": 1 }
  }
}
```

- `summary`: unfiltered, 7 keys exactly (dashboard `totals` minus `paidPercentage` / `nextDueDate`). Must not change when a filter changes.
- `filteredSummary`: `totalPaid` is the sum of the **matching rows' `paidAmount`**; `itemCount` = matching row count.
- `pagination.total` = `filteredSummary.itemCount` = matching rows across all pages; `totalPages = ceil(total / perPage)`, `0` when `total = 0`.
- A page past the last row returns `"items": []` with unchanged `total` / `totalPages`.
- Search is a literal, case-insensitive substring over `name` + `description`; `%`, `_`, `\` are not wildcards.
- Ordering: `unpaid` → `partial` → `paid`, `dueDate` ASC nulls last, `id` ASC.
- **Inactive payment items keep their obligations** (BR-09) and remain in the list.

### 4.3 `get_my_payment_history`

Payment History list.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `search` | string | `""` | trimmed, ≤ 100 chars | not text, > 100 chars |
| `category` | string | `"all"` | `all` \| `pilgrim_payment` \| `holy_land_payment` | anything else |
| `year` | string \| number | `"all"` | `"all"` or 4-digit 1900–2100 | `"20xx"`, `"2024-01"`, out of range |
| `page` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `perPage` | number | `10` | integer **5–50** | outside bounds |

```json
{
  "status": "success",
  "message": "Riwayat pembayaran berhasil diambil.",
  "data": {
    "summary": {
      "totalPaid": 42000000,
      "transactionCount": 4,
      "lastPayment": {
        "amount": 15000000,
        "paymentItemName": "Akomodasi Maktab Mina-Arafah",
        "paidAt": "2025-03-10T14:22:00+07:00"
      }
    },
    "items": [
      {
        "id": 9001,
        "referenceNo": "TRX-20250310-0042",
        "obligationId": 501,
        "paymentItemName": "Akomodasi Maktab Mina-Arafah",
        "category": "holy_land_payment",
        "amount": 15000000,
        "currency": "IDR",
        "originalCurrency": "SAR",
        "originalAmount": 3529.41,
        "exchangeRate": 4250,
        "exchangeRateDate": "2025-03-10",
        "method": "Transfer Bank BSI",
        "paidAt": "2025-03-10T14:22:00+07:00",
        "status": "verified",
        "notes": "Angsuran 2 (Tahap Pelunasan)",
        "recordedBy": "Ust. H. Ridwan"
      }
    ],
    "filterOptions": { "years": [2025, 2024] },
    "pagination": { "page": 1, "perPage": 10, "total": 4, "totalPages": 1 }
  }
}
```

- `summary` ignores filters: `totalPaid` / `transactionCount` count **`verified` only**; `lastPayment` is the newest verified row or `null`.
- `items` contains **any status** (`verified`, `pending`, `rejected`), `paidAt` DESC then `id` DESC.
- `filterOptions.years` is computed from the caller's `verified` + `pending` transactions (rejected excluded), descending, and ignores request filters. Do not hardcode years; use it to build the "Tahun" select.
- Search covers `paymentItemName`, `referenceNo`, `notes` — literal, case-insensitive.
- `year` filters on the WIB year of `paidAt`.
- Rejected/pending rows appear in `items` but never in `summary` or `totalPaid`.

### 4.4 `get_exchange_rate`

Dashboard rate card / manual refresh.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `base` | string | `"SAR"` | exact `SAR` | `USD`, lowercase `sar`, non-string → `errors.base` |
| `quote` | string | `"IDR"` | exact `IDR` | anything else → `errors.quote` |

```json
{
  "status": "success",
  "message": "Kurs referensi berhasil diambil.",
  "data": {
    "base": "SAR",
    "quote": "IDR",
    "rate": 4250,
    "rateDate": "2025-03-10",
    "source": "frankfurter",
    "fetchedAt": "2025-03-10T06:00:00+07:00",
    "isStale": false
  }
}
```

- Fresh or stale cache → `200`. `isStale: true` means the cached value is shown because the upstream refresh failed; keep rendering it with a "kurs terakhir" note.
- No cached row **and** upstream unavailable → `500 error` · `"Kurs referensi sedang tidak tersedia. Silakan coba lagi nanti."`, no `data`. Never expect a hardcoded rate.
- Only `SAR`/`IDR` is supported (FR-49: no USD).

---

## 5. Verified edge behaviours

| Scenario | Verified response |
| -------- | ----------------- |
| Dashboard rate outage (upstream down, no cache) | `200`, `"exchangeRate": null`, `totals` intact |
| `get_exchange_rate`, no cache + upstream down | `500 error`, no `data`, safe Indonesian message |
| `get_exchange_rate`, stale cache + refresh failed | `200`, `isStale: true`, cached `rate` / `rateDate` unchanged |
| D2 manual override | `status: "paid"` while `remainingAmount > 0` (e.g. `2 500 000`); amounts are never rewritten |
| BR-09 inactive item | obligations/history for deactivated `payment_items` still returned |
| Empty obligations / history | `"items": []`, `"pagination.total": 0`, `"totalPages": 0`; history also `"years": []`, `"lastPayment": null` |
| Filter mismatch | `summary` unchanged, `filteredSummary` zeroed, `items: []`, `totalPages: 0` |
| Page beyond last row | `200`, `items: []`, `total` / `totalPages` unchanged |
| Unknown action | `404` (legacy router branch) |
| `perPage: 2` | `400 errors.perPage` — valid range is 5–50 (the older smoke-matrix row expecting 2 rows is superseded) |

Only `verified` transactions increase `paidAmount` / `totalPaid` / `filteredSummary.totalPaid`. `status` and `remainingAmount` are derived server-side once, so all four endpoints agree.

---

## 6. Exact error catalogue

`400` always uses `"message": "Parameter permintaan tidak valid."` and one `errors` key (first offending field wins).

| `errors` key | Exact message |
| ------------ | ------------- |
| `previewLimit` | `previewLimit harus bilangan bulat antara 1 dan 20.` |
| `recentLimit` | `recentLimit harus bilangan bulat antara 1 dan 20.` |
| `search` | `search harus berupa teks.` / `search maksimal 100 karakter.` |
| `category` | `category harus salah satu dari all, pilgrim_payment, holy_land_payment.` |
| `status` | `status harus salah satu dari all, paid, partial, unpaid.` |
| `year` | `year harus 'all' atau tahun 4 digit antara 1900 dan 2100.` |
| `page` | `page harus bilangan bulat minimal 1.` |
| `perPage` | `perPage harus bilangan bulat antara 5 dan 50.` |
| `base` | `base hanya mendukung SAR.` |
| `quote` | `quote hanya mendukung IDR.` |

| Kind | Exact message |
| ---- | ------------- |
| `401` no session | `Sesi login tidak valid, silakan login kembali.` |
| `401` wrong role | `Endpoint ini hanya dapat diakses oleh jamaah.` |
| `500` generic | `Terjadi kesalahan pada server. Silakan coba lagi.` |
| `500` rate | `Kurs referensi sedang tidak tersedia. Silakan coba lagi nanti.` |

---

## 7. Local E2E test data (deterministic seed)

`database/seeds/finance_jamaah.sql` binds to one existing jamaah at runtime (`nomor_porsi = '1234567890' AND role = 'user'`). Locally that resolves to `users.id = 43`.

| Item | Value |
| ---- | ----- |
| Login body | `{ "nomor_porsi": "1234567890", "password": "<existing local password>" }` |
| Local `users.id` | `43` — Gilang Mayong Saputra |
| `zone` / `batch` | `"A"` / `null` |
| Obligations / transactions | 5 / 8 (4 `verified`, 3 `pending`, 1 `rejected`) |
| Payment items | 5 (4 active, 1 inactive for BR-09) |
| Rate row | `SAR`/`IDR` `4901.5200`, `rate_date 2026-12-03` |

### Expected numbers

| Check | Expected |
| ----- | -------- |
| `totalObligation` | `58000000` |
| `totalPaid` | `37000000` |
| `totalOutstanding` | `21000000` |
| `paidPercentage` | `63.8` |
| `totalItems` / paid / partial / unpaid | `5` / `1` / `2` / `2` |
| `nextDueDate` | `"2025-04-14"` |
| History `transactionCount` | `4` |
| History `lastPayment` | `19500000`, `2025-03-15T14:22:00+07:00` |
| `filterOptions.years` | `[2025, 2024]` |
| Pending + rejected (never counted) | `9000000` |

### Obligation rows (local ids)

| id | amount | paidAmount | remainingAmount | status | Notes |
| -- | ------ | ---------- | --------------- | ------ | ----- |
| 11 | 12500000 | 10000000 | 2500000 | `paid` | D2 override with `status_note`; remaining > 0 is expected |
| 12 | 25000000 | 19500000 | 5500000 | `partial` | |
| 13 | 10000000 | 7500000 | 2500000 | `partial` | `dueDate: null` |
| 14 | 5000000 | 0 | 5000000 | `unpaid` | |
| 15 | 5500000 | 0 | 5500000 | `unpaid` | inactive item `Pembinaan Karu & Safari Wukuf` (BR-09) |

### Verified request/response spot checks

| Request | Expected |
| ------- | -------- |
| `get_my_payment_obligations`, defaults | `summary` = dashboard totals minus 2 keys; `pagination` `1 / 10 / 5 / 1` |
| `get_my_payment_obligations`, `status: "paid"` | `summary` unchanged; `filteredSummary` `12500000 / 10000000 / 2500000 / 1`; one row (id 11) |
| `get_my_payment_obligations`, `category: "holy_land_payment"` | ids `[12, 13]`; filtered `35000000 / 27000000 / 8000000 / 2` |
| `get_my_payment_history`, `search: "seed-trx-2025-0003"` | 1 row (id 19), `total 1` |
| `get_my_payment_history`, `year: "2024"` | 1 archived `pending` row; `summary` and `years` unchanged |
| `get_my_payment_history`, `perPage: 5, page: 2` | 3 rows, `total 8`, `totalPages 2` |
| `get_my_finance_summary`, `previewLimit: 50` | `400`, `errors.previewLimit` |
| `get_exchange_rate`, `base: "USD"` | `400`, `errors.base` |

Local notes: MySQL-generated IDs differ per environment — assert on totals/status/counts, not on absolute ids, in reusable tests. The seed is local-only; run its teardown block and re-seed to reset the fixture. §4 examples use contract sample data for shape; §7 carries the verified local numbers.
