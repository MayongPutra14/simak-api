# API Contract — Jamaah Finance

**Scope:** Jamaah (`user`) role only, read-only. Three pages: Financial Dashboard, Payment Obligations,
Payment History.
**Source:** `docs/finance-simak/prd-finance-feture-en-v2.md` §5.3, §6.1–§6.4, §7.3–§7.5, §7.8, §8;
mockups in `docs/finance-simak/jamaah/`.
**Out of scope:** Admin/Leader endpoints, payment item CRUD, payment recording, status override,
organizational zone finance, Holy Land report, audit log, payment gateway, proof upload.

---

## 1. Transport

| Item                    | Value                                                               |
| ----------------------- | ------------------------------------------------------------------- |
| Method                  | `POST`                                                              |
| URL                     | `<VITE_API_BASE_URL>/user.php`                                      |
| Dev base                | `http://localhost/simak_api/api` (`.env.development`)               |
| Prod base               | `https://simak-api.my.id/api` (`.env.production`)                   |
| Query string            | **None.** All parameters go in the JSON body.                       |
| Request `Content-Type`  | `application/json`                                                  |
| Response `Content-Type` | `application/json; charset=utf-8`                                   |
| Client                  | `api` axios instance in `src/utils/user/api.js` (`withCredentials`) |

One file, multiplexed by `body.action`. Protected actions use `Authorization: Bearer <accessToken>`; legacy `PHPSESSID` remains a temporary transition fallback only. `get_exchange_rate` is public.

---

## 2. Authentication & authorization

| Rule                | Requirement                                                                                              |
| ------------------- | -------------------------------------------------------------------------------------------------------- |
| Identity            | Resolved from the verified token session + fresh `users` row via centralized middleware, never from the body. Legacy `PHPSESSID` fallback only while `AUTH_LEGACY_SESSION_FALLBACK=true`. |
| Role                | Session role must be `user`. Any other role → `403`.                                                     |
| `user_id` in body   | Must be **ignored or rejected**. Return only the caller's rows.                                          |
| Other jamaah's data | Never returned, even with a manipulated `obligation_id` / reference number.                              |
| Onboarding          | Frontend guards the routes with `RequiredCompletedIdentity`; backend keeps checking session + role only. |

```
POST /simak_api/api/user.php HTTP/1.1
Content-Type: application/json
Authorization: Bearer <accessToken>
```

---

## 3. Status codes & error envelope

Every response is JSON and always includes `status` and `message`.

```json
{ "status": "success", "message": "…", "data": {} }
```

```json
{ "status": "failed", "message": "…", "errors": { "field": "…" } }
```

| Code  | `status`  | When                                                                                | `errors`                      |
| ----- | --------- | ----------------------------------------------------------------------------------- | ----------------------------- |
| `200` | `success` | Request handled. `data` is never `null`; lists use `[]`.                            | omitted                       |
| `400` | `failed`  | Invalid filter, unknown enum, `page < 1`, `perPage` outside `5–50`, malformed JSON. | optional `{ field: message }` |
| `401` | `failed`  | No / invalid / expired session.                                                     | omitted                       |
| `403` | `failed`  | Authenticated but role ≠ `user`.                                                    | omitted                       |
| `500` | `error`   | DB/query failure, unexpected exception, exchange-rate upstream failure.             | omitted                       |

Rules:

- `message` is **Indonesian, user-facing**, and safe to render verbatim.
- `data` contains **only** the payload for `200`. Do not send partial data with an error.
- Never return `200` + `status: "failed"` for these three protected actions. This intentionally differs from the
  legacy attendance handlers; the finance client must map errors from `error.response.data.message`
  (fall back to a generic Indonesian message when the body is not JSON).
- `500` must not leak SQL, stack traces, or column names.

---

## 4. Data conventions

| Type               | Rule                                                                                                                                              |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------- |
| Money (`IDR`)      | Raw `number` integer. **No** `"Rp"`, no thousand separators, no decimals, no string. Example: `45000000`. Max safe value `9_007_199_254_740_991`. |
| Foreign amount     | Raw `number`, max 2 decimals (`3529.41`).                                                                                                         |
| Exchange rate      | Raw `number`, max 4 decimals (`4250.0000` can be sent as `4250`).                                                                                 |
| Percentage         | `number`, `0–100`, 1 decimal (`71.8`). Never a string with `%`.                                                                                   |
| Date               | `YYYY-MM-DD` (no timezone).                                                                                                                       |
| Timestamp          | ISO-8601 with offset, always `+07:00` (WIB). `2025-03-10T14:22:00+07:00`.                                                                         |
| `null`             | Use JSON `null`. Never `""`, `"NULL"`, `"-"`, or `"00:00"`.                                                                                       |
| Enums              | Lowercase snake_case, exactly as listed below.                                                                                                    |
| IDs                | Numeric. Returned as JSON numbers.                                                                                                                |
| Booleans           | JSON `true`/`false`.                                                                                                                              |
| Server-side totals | Always recomputed by the backend; never trust or echo client-supplied totals.                                                                     |

### 4.1 Enums and display labels

| Field                | API value           | UI label (Indonesian) |
| -------------------- | ------------------- | --------------------- |
| `category`           | `pilgrim_payment`   | Pembayaran Jamaah     |
| `category`           | `holy_land_payment` | Pembayaran Tanah Suci |
| obligation `status`  | `paid`              | Lunas                 |
| obligation `status`  | `partial`           | Dibayar Sebagian      |
| obligation `status`  | `unpaid`            | Belum Lunas           |
| transaction `status` | `verified`          | Terverifikasi         |
| transaction `status` | `pending`           | Menunggu Verifikasi   |
| transaction `status` | `rejected`          | Ditolak               |

Legacy labels from the mockups (`Perlengkapan`, `Pembinaan`) must be migrated to `pilgrim_payment`
— only two categories exist (PRD BR-10). Do not add a third value.

---

## 5. Endpoints

| #   | Action                       | Method | Path       | Auth                 | Page                |
| --- | ---------------------------- | ------ | ---------- | -------------------- | ------------------- |
| 1   | `get_my_finance_summary`     | POST   | `user.php` | Bearer, role `user`  | Financial Dashboard |
| 2   | `get_my_payment_obligations` | POST   | `user.php` | Bearer, role `user`  | Payment Obligations |
| 3   | `get_my_payment_history`     | POST   | `user.php` | Bearer, role `user`  | Payment History     |
| 4   | `get_exchange_rate`          | POST   | `user.php` | Public (no auth)     | Dashboard rate card |

There is **no** obligation-detail endpoint. The detail modal reads the row already returned by
endpoint 2 (PRD §10.4: no separate Payment Component Detail page).

---

### 5.1 `get_my_finance_summary`

Dashboard aggregate: totals, status breakdown, obligations preview, recent transactions, SAR rate.

**Request**

```json
{
  "action": "get_my_finance_summary",
  "previewLimit": 5,
  "recentLimit": 5
}
```

| Field          | Type     | Required | Default | Rules                                 |
| -------------- | -------- | -------- | ------- | ------------------------------------- |
| `action`       | `string` | yes      | —       | Literal `"get_my_finance_summary"`.   |
| `previewLimit` | `number` | no       | `5`     | `1–20`. Rows in `previewObligations`. |
| `recentLimit`  | `number` | no       | `5`     | `1–20`. Rows in `recentTransactions`. |
| `user_id`      | —        | **no**   | —       | Must not be sent.                     |

**Response `200`**

```json
{
  "status": "success",
  "message": "Ringkasan keuangan berhasil diambil.",
  "data": {
    "jamaah": {
      "userId": 42,
      "fullName": "H. Ahmad Dahlan",
      "batch": "14",
      "zone": "F"
    },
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
        "paymentItemName": "Akomodasi & Tenda Mina-Arafah",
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

| Field                                               | Type                 | Nullable | Rules                                                                                                                        |
| --------------------------------------------------- | -------------------- | -------- | ---------------------------------------------------------------------------------------------------------------------------- |
| `jamaah.userId`                                     | `number`             | no       | Session user.                                                                                                                |
| `jamaah.fullName`                                   | `string`             | no       | Display name.                                                                                                                |
| `jamaah.batch`                                      | `string`             | yes      | Kloter. `null` when unset.                                                                                                   |
| `jamaah.zone`                                       | `string`             | yes      | Zone label. `null` when unset.                                                                                               |
| `totals`                                            | `object`             | no       | Unfiltered, all-active-obligation totals.                                                                                    |
| `totals.totalObligation`                            | `number`             | no       | Sum of `amount` for all obligations.                                                                                         |
| `totals.totalPaid`                                  | `number`             | no       | Sum of verified transactions.                                                                                                |
| `totals.totalOutstanding`                           | `number`             | no       | `max(totalObligation - totalPaid, 0)`.                                                                                       |
| `totals.paidPercentage`                             | `number`             | no       | `round(totalPaid / totalObligation * 100, 1)`; `0` when total is `0`.                                                        |
| `totals.totalItems`                                 | `number`             | no       | Obligation count.                                                                                                            |
| `totals.paidItems` / `partialItems` / `unpaidItems` | `number`             | no       | Status counts; `paidItems + partialItems + unpaidItems === totalItems`.                                                      |
| `totals.nextDueDate`                                | `string`             | yes      | Earliest `dueDate` among `status != 'paid'`; `null` if none.                                                                 |
| `previewObligations`                                | `array<Obligation>`  | no       | `[]` allowed. See §6.1. Dashboard order: `unpaid` → `partial` → `paid`, then `dueDate`, then `id`.                           |
| `recentTransactions`                                | `array<Transaction>` | no       | `[]` allowed. `paidAt DESC`, then `id DESC`.                                                                                 |
| `exchangeRate`                                      | `object` \| `null`   | yes      | `null` when the rate is unavailable. **Never** fabricate a rate, and never fail the whole summary because of it (PRD FR-56). |

---

### 5.2 `get_my_payment_obligations`

Full obligation list with search, category/status filters, and pagination.

**Request**

```json
{
  "action": "get_my_payment_obligations",
  "search": "",
  "category": "all",
  "status": "all",
  "page": 1,
  "perPage": 10
}
```

| Field      | Type     | Required | Default | Rules                                                                                                 |
| ---------- | -------- | -------- | ------- | ----------------------------------------------------------------------------------------------------- |
| `action`   | `string` | yes      | —       | Literal `"get_my_payment_obligations"`.                                                               |
| `search`   | `string` | no       | `""`    | Trimmed, max 100 chars, case-insensitive `LIKE` on item name + description. `""`/omitted = no filter. |
| `category` | `string` | no       | `"all"` | `all` \| `pilgrim_payment` \| `holy_land_payment`.                                                    |
| `status`   | `string` | no       | `"all"` | `all` \| `paid` \| `partial` \| `unpaid`.                                                             |
| `page`     | `number` | no       | `1`     | `>= 1`.                                                                                               |
| `perPage`  | `number` | no       | `10`    | `5–50`.                                                                                               |

**Response `200`**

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

| Field                   | Type                | Rules                                                                                                                                                         |
| ----------------------- | ------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `summary`               | `object`            | **Unfiltered** totals for the three stat cards. Same fields as §5.1 `totals` minus `paidPercentage` and `nextDueDate`. Must not change when a filter changes. |
| `filteredSummary`       | `object`            | Sum of the rows matching `search`/`category`/`status` (all pages), for the table footer "Total Keseluruhan". `itemCount` is the matching row count.           |
| `items`                 | `array<Obligation>` | Current page only. `[]` is valid and renders the empty state.                                                                                                 |
| `pagination.total`      | `number`            | Matching row count (equals `filteredSummary.itemCount`).                                                                                                      |
| `pagination.totalPages` | `number`            | `ceil(total / perPage)`; `0` when `total === 0`.                                                                                                              |

Ordering: `status` priority `unpaid` → `partial` → `paid`, then `dueDate` (nulls last) `ASC`, then `id ASC`.

---

### 5.3 `get_my_payment_history`

Full personal transaction list with search, category/year filters, and pagination.

**Request**

```json
{
  "action": "get_my_payment_history",
  "search": "",
  "category": "all",
  "year": "all",
  "page": 1,
  "perPage": 10
}
```

| Field      | Type                 | Required | Default | Rules                                                                          |
| ---------- | -------------------- | -------- | ------- | ------------------------------------------------------------------------------ |
| `action`   | `string`             | yes      | —       | Literal `"get_my_payment_history"`.                                            |
| `search`   | `string`             | no       | `""`    | Trimmed, max 100 chars. Matches payment item name, `referenceNo`, and `notes`. |
| `category` | `string`             | no       | `"all"` | `all` \| `pilgrim_payment` \| `holy_land_payment`.                             |
| `year`     | `string` \| `number` | no       | `"all"` | `all` or a 4-digit year (`2025`). Filters on `paidAt` year (WIB).              |
| `page`     | `number`             | no       | `1`     | `>= 1`.                                                                        |
| `perPage`  | `number`             | no       | `10`    | `5–50`.                                                                        |

**Response `200`**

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
        "paymentItemName": "Akomodasi & Tenda Mina-Arafah",
        "paidAt": "2025-03-10T14:22:00+07:00"
      }
    },
    "items": [
      {
        "id": 9001,
        "referenceNo": "TRX-20250310-0042",
        "obligationId": 501,
        "paymentItemName": "Akomodasi & Tenda Mina-Arafah",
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

| Field                      | Type                 | Rules                                                                                                                 |
| -------------------------- | -------------------- | --------------------------------------------------------------------------------------------------------------------- |
| `summary.totalPaid`        | `number`             | Sum of `status: "verified"` only, unfiltered, for the header card.                                                    |
| `summary.transactionCount` | `number`             | Verified transaction count, unfiltered.                                                                               |
| `summary.lastPayment`      | `object` \| `null`   | Latest verified transaction; `null` when none.                                                                        |
| `items`                    | `array<Transaction>` | Current page, any status. `[]` allowed. `paidAt DESC`, then `id DESC`.                                                |
| `filterOptions.years`      | `array<number>`      | Distinct years from the caller's verified + pending transactions, `DESC`. Powers the "Tahun" select; do not hardcode. |
| `pagination`               | `object`             | Same shape as §5.2.                                                                                                   |

---

### 5.4 `get_exchange_rate`

SAR → IDR reference rate for the dashboard card. Read-only, cached server-side, public (no authentication required).

**Request**

```json
{ "action": "get_exchange_rate", "base": "SAR", "quote": "IDR" }
```

| Field    | Type     | Required | Default | Rules                             |
| -------- | -------- | -------- | ------- | --------------------------------- |
| `action` | `string` | yes      | —       | Literal `"get_exchange_rate"`.    |
| `base`   | `string` | no       | `"SAR"` | Only `SAR` (FR-49; USD excluded). |
| `quote`  | `string` | no       | `"IDR"` | Only `IDR`.                       |

**Response `200`**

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

- `isStale` is `true` when the cached rate is older than the agreed TTL and upstream refresh failed.
  The UI keeps showing the value with a "kurs terakhir" note.
- `400` for an unsupported pair. `500` when no cached rate exists at all and upstream is unreachable —
  never return a fabricated or hardcoded rate (FR-56). A missing rate must not block §5.1.

---

## 6. Payload objects

### 6.1 `Obligation`

| Field             | Type     | Nullable | Rules                                                                                          |
| ----------------- | -------- | -------- | ---------------------------------------------------------------------------------------------- |
| `id`              | `number` | no       | Obligation id (unique per jamaah per item). React list key.                                    |
| `paymentItemId`   | `number` | no       | Source item.                                                                                   |
| `name`            | `string` | no       | Item name, ready to render.                                                                    |
| `description`     | `string` | yes      | Short copy (mock: "Tenda ber-AC dan fasilitas maktab Armuzna").                                |
| `category`        | `enum`   | no       | `pilgrim_payment` \| `holy_land_payment`.                                                      |
| `amount`          | `number` | no       | Applicable obligation amount in IDR. Integer.                                                  |
| `paidAmount`      | `number` | no       | Sum of verified transactions for this obligation. `<= amount` unless a manual override exists. |
| `remainingAmount` | `number` | no       | `max(amount - paidAmount, 0)`.                                                                 |
| `status`          | `enum`   | no       | `paid` \| `partial` \| `unpaid`. Derived (§7).                                                 |
| `dueDate`         | `string` | yes      | `YYYY-MM-DD`. `null` when the item has no deadline.                                            |
| `lastPaymentAt`   | `string` | yes      | ISO-8601 `+07:00`; `null` when `paidAmount === 0`.                                             |

### 6.2 `Transaction`

| Field              | Type     | Nullable | Rules                                                                              |
| ------------------ | -------- | -------- | ---------------------------------------------------------------------------------- |
| `id`               | `number` | no       | Transaction id. React list key.                                                    |
| `referenceNo`      | `string` | no       | Human reference (`TRX-20250310-0042`). Unique.                                     |
| `obligationId`     | `number` | no       | Owning obligation.                                                                 |
| `paymentItemName`  | `string` | no       | Denormalized item name, ready to render.                                           |
| `category`         | `enum`   | no       | Category of the owning item, not the payment location (BR-11).                     |
| `amount`           | `number` | no       | IDR credited amount. Integer. Displayed as `+Rp …`.                                |
| `currency`         | `string` | no       | Always `"IDR"` (all credits are normalised to IDR).                                |
| `originalCurrency` | `string` | yes      | `"SAR"` when the original payment was foreign; `null` for plain IDR transactions.  |
| `originalAmount`   | `number` | yes      | Original foreign amount, max 2 decimals. `null` when `originalCurrency` is `null`. |
| `exchangeRate`     | `number` | yes      | Historical rate used. `null` for IDR transactions. Never recomputed.               |
| `exchangeRateDate` | `string` | yes      | `YYYY-MM-DD` of the rate. `null` for IDR transactions.                             |
| `method`           | `string` | yes      | Free text channel (`Transfer Bank BSI`, `Setoran Tunai Sekretariat`).              |
| `paidAt`           | `string` | no       | ISO-8601 `+07:00`. Drives the date chip, year filter, and sorting.                 |
| `status`           | `enum`   | no       | `verified` \| `pending` \| `rejected`. Only `verified` counts toward `paidAmount`. |
| `notes`            | `string` | yes      | Installment note (`Angsuran 2 (Tahap Pelunasan)`).                                 |
| `recordedBy`       | `string` | yes      | Actor display name. `null` when the account no longer exists.                      |

---

## 7. Computed rules (backend)

1. `paidAmount(obligation) = SUM(amount_idr) WHERE status = 'verified'` — pending/rejected excluded.
2. `remainingAmount = max(amount_idr - paidAmount, 0)`.
3. `status`: `0` paid → `unpaid`; `0 < paid < amount` → `partial`; `paid >= amount` → `paid`.
   A manual override with a note may set `paid` while `remainingAmount > 0`; the sum is still returned
   unchanged (BR-08).
4. `paidPercentage = round(totalPaid / totalObligation * 100, 1)`, `0` when `totalObligation = 0`.
5. Filters paginate and narrow `items` only. `summary` (and the dashboard `totals`) stay unfiltered.
6. Inactive payment items keep their existing obligations and history (BR-09) — do not filter them out.
7. One obligation per `(user_id, payment_item_id)`; one transaction per `reference_no`.
8. Every query is scoped by the session `user_id`. There is no cross-jamaah read path.

---

## 8. Page → endpoint map

| Page                | Calls                                                             | Renders                                                                                                                                                                |
| ------------------- | ----------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Financial Dashboard | `get_my_finance_summary` (+ optional `get_exchange_rate` refresh) | 4 metric cards (outstanding / obligation / paid / rate), status breakdown, obligations preview, recent transactions, links to the two list pages                       |
| Payment Obligations | `get_my_payment_obligations`                                      | 3 stat cards (`summary`), search + category + status filters, table (`md+`) / cards (`< md`), footer totals (`filteredSummary`), pagination, detail modal from the row |
| Payment History     | `get_my_payment_history`                                          | 3 stat cards (`summary`), search + category + year filters, transaction table / cards, pagination                                                                      |

Filters are sent to the API (server-side), not applied client-side. Reset sets `search: ""`,
`category: "all"`, `status|year: "all"`, `page: 1`.

---

## 9. Database schema draft (MySQL 8, utf8mb4)

Reference only, for the separate PHP backend. Reuses the existing `users` table — no new user or zone
tables (PRD §12). Adjust the `users` PK name to the real schema.

```sql
CREATE TABLE payment_items (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(150) NOT NULL,
  description   VARCHAR(255) NULL,
  category      ENUM('pilgrim_payment','holy_land_payment') NOT NULL,
  amount_idr    BIGINT UNSIGNED NOT NULL,
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_category_active (category, is_active),
  KEY idx_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE user_payment_obligations (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id         INT UNSIGNED NOT NULL,
  payment_item_id INT UNSIGNED NOT NULL,
  amount_idr      BIGINT UNSIGNED NOT NULL,          -- snapshot of the applicable amount
  status          ENUM('unpaid','partial','paid') NOT NULL DEFAULT 'unpaid',
  status_note     VARCHAR(255) NULL,                 -- required for manual overrides (BR-08)
  due_date        DATE NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_user_item (user_id, payment_item_id),
  KEY idx_user_status (user_id, status),
  KEY idx_user_due (user_id, due_date),
  CONSTRAINT fk_obl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_obl_item FOREIGN KEY (payment_item_id) REFERENCES payment_items(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE payment_transactions (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  obligation_id       INT UNSIGNED NOT NULL,
  user_id             INT UNSIGNED NOT NULL,         -- denormalized for scoped queries
  reference_no        VARCHAR(30) NOT NULL,
  amount_idr          BIGINT UNSIGNED NOT NULL,
  currency            CHAR(3) NOT NULL DEFAULT 'IDR',
  original_currency   CHAR(3) NULL,
  original_amount     DECIMAL(15,2) NULL,
  exchange_rate       DECIMAL(15,4) NULL,
  exchange_rate_date  DATE NULL,
  method              VARCHAR(60) NULL,
  paid_at             DATETIME NOT NULL,
  status              ENUM('verified','pending','rejected') NOT NULL DEFAULT 'pending',
  notes               VARCHAR(255) NULL,
  recorded_by         INT UNSIGNED NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_reference (reference_no),
  KEY idx_user_paid (user_id, paid_at),
  KEY idx_obligation_status (obligation_id, status),
  CONSTRAINT fk_tx_obl FOREIGN KEY (obligation_id) REFERENCES user_payment_obligations(id),
  CONSTRAINT fk_tx_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE exchange_rates (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  base_currency  CHAR(3) NOT NULL,
  quote_currency CHAR(3) NOT NULL,
  rate           DECIMAL(15,4) NOT NULL,
  rate_date      DATE NOT NULL,
  source         VARCHAR(30) NOT NULL DEFAULT 'frankfurter',
  fetched_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pair_date (base_currency, quote_currency, rate_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

Notes:

- `amount_idr` is `BIGINT UNSIGNED`; never `FLOAT`/`DOUBLE` for money.
- `paid_at` and all timestamps are stored as server-local `DATETIME`; convert to `+07:00` on output.
- `status_note`, `recorded_by`, and audit history belong to the Admin/Leader write flow; these read
  endpoints only expose the derived values.
- Holy Land reporting reads `payment_transactions` joined to `payment_items.category` — no duplicate
  transaction table (FR-45, FR-46).

---

## 10. Backend acceptance checklist

- [ ] The three protected actions are `POST user.php`, JSON body, no query string, `Authorization: Bearer <accessToken>` (or temporary legacy session fallback); `get_exchange_rate` is public.
- [ ] Missing/invalid/expired session → `401`; non-`user` role → `403` + Indonesian `message`.
- [ ] Body `user_id`, `obligation_id`, or reference tampering cannot read another jamaah's rows.
- [ ] Money fields are JSON numbers (`45000000`), never formatted strings.
- [ ] `data` is never `null`; list arrays are `[]` when empty; `pagination.totalPages` is `0` when empty.
- [ ] Dashboard `totals` and list `summary` ignore filters; `filteredSummary` follows filters.
- [ ] Only `verified` transactions increase `paidAmount`/`totalPaid`.
- [ ] `status` and `remainingAmount` are derived server-side and agree across all endpoints.
- [ ] `paidAt` renders in WIB; `exchangeRate`/`exchangeRateDate` are frozen per transaction.
- [ ] SAR rate failure returns `null` in §5.1 and never a hardcoded value.
- [ ] `400` responses list the offending field; `500` never leaks SQL or stack traces.
