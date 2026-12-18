# API Contract — Admin-Only Finance, Writes & Audit Trail (Phase 2)

**Status:** Phase 2 contract — admin-only pages, role-scoped mutations, and the shared audit log. Updated for Security Update Phase 4: protected actions use the Bearer JWT middleware (401 authentication, 403 authorization); legacy `PHPSESSID` remains a temporary transition fallback only.
**Audience:** PHP backend and React frontend.
**Sources:** `prd-finance-feture-en-v2.md` §5–§8; the three designs in `docs/finance-simak/admin_only/designs/`; `docs/finance-simak/admin-leader/documents/admin-leader-docs-api-v1.md`; `docs/finance-simak/jamaah/api-contract.md` §9.
**Reused finance tables — do not alter:** `payment_items`, `user_payment_obligations`, `payment_transactions`, `exchange_rates`, `organization_transactions`.
**Sole proposed additive table:** `finance_audit_logs` (§14.2). It requires explicit Backend confirmation before any DDL is executed.

Phase 2 is additive to the six Phase 1 read actions. Their names, shapes, envelopes, and scope rules stay valid.

---

## 1. Scope & page map

### 1.1 Admin-only pages

| Page | Design | Actions |
| ---- | ------ | ------- |
| Payment Item Management | `01_payment_item_management_admin.html` | `get_payment_items`, `create_payment_item`, `update_payment_item`, `set_payment_item_active` |
| Holy Land Payment Report | `02_holy_land_payment_report_admin.html` | `get_holy_land_payment_report` |
| Audit Log (Admin) | `03_audit_log_admin_leader.html` | `get_finance_audit_logs` — organization-wide |

### 1.2 Shared Admin & Leader surface

| Flow | Existing page | Actions |
| ---- | ------------- | ------- |
| Pilgrim payments | Pembayaran Jamaah | `record_jamaah_payment`, `update_jamaah_payment`, `verify_jamaah_payment`, `reject_jamaah_payment`, `override_obligation_status` |
| Organization cash | Keuangan Zona Organisasi | `record_organization_transaction`, `update_organization_transaction`, `void_organization_transaction` |
| Audit Log (Leader) | `03_audit_log_admin_leader.html` | `get_finance_audit_logs` — session zone only |

### 1.3 Role matrix

| Action | `admin.php` | `leader.php` | Leader restriction |
| ------ | ----------- | ------------ | ------------------ |
| `get_payment_items` | yes | no | `403` |
| `create_payment_item` | yes | no | `403` |
| `update_payment_item` | yes | no | `403` |
| `set_payment_item_active` | yes | no | `403` |
| `get_holy_land_payment_report` | yes | no | `403` |
| `get_finance_audit_logs` | all zones + Global | session zone | `zone` forced; Global rows excluded |
| `record_jamaah_payment` | any zone | own zone | target obligation must belong to a jamaah in the session zone |
| `update_jamaah_payment` | any zone | own zone | same |
| `verify_jamaah_payment` | any zone | own zone | same |
| `reject_jamaah_payment` | any zone | own zone | same |
| `override_obligation_status` | any zone | own zone | same |
| `record_organization_transaction` | any zone | own zone | body `zone` ignored; session zone inserted |
| `update_organization_transaction` | any zone | own zone | row must be in the session zone |
| `void_organization_transaction` | any zone | own zone | row must be in the session zone |

A Leader calling an admin-only action on `leader.php` receives `403` · `Aksi ini hanya dapat diakses oleh admin.`

---

## 2. Transport, session & request rules

| Item | Rule |
| ---- | ---- |
| Method / URL | `POST <VITE_API_BASE_URL>/admin.php` or `POST <VITE_API_BASE_URL>/leader.php` |
| Body | Pure JSON object: `{ "action": "...", ...params }` |
| Query string | Never |
| Request header | `Content-Type: application/json` only |
| Auth header | `Authorization: Bearer <accessToken>` preferred. Legacy `PHPSESSID` fallback only while `AUTH_LEGACY_SESSION_FALLBACK=true` (Phases 4–7 transition) |
| Credentials | `withCredentials: true` for auth cookies and the temporary `PHPSESSID` fallback |
| Role / zone source | Verified token session + fresh `users` row via centralized middleware. Never trust body `userId`, `leaderId`, `zone`, or `role` for authorization |
| Client | Reuse `src/utils/admin/api.js` / `src/utils/leader/api.js`; no third axios client |

| Guard | Response |
| ----- | -------- |
| No / invalid / expired session | `401` · `Sesi login tidak valid, silakan login kembali.` |
| `admin.php` called by a non-admin | `403` · `Endpoint ini hanya dapat diakses oleh admin.` |
| `leader.php` called by a non-leader | `403` · `Endpoint ini hanya dapat diakses oleh leader.` |
| Leader without a session zone | `403` · `Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.` |
| Leader targets another zone | `403` · `Anda tidak memiliki akses ke data di luar zona Anda.` |
| Leader calls an admin-only action on `leader.php` | `403` · `Aksi ini hanya dapat diakses oleh admin.` |

---

## 3. Capabilities (Phase 2)

`capabilities` is server-resolved and present on every `200`. `canManage` means organization-wide configuration entitlement, not write access.

```json
{
  "role": "admin",
  "canManage": true,
  "canManagePaymentItems": true,
  "canViewAllZones": true,
  "canViewAuditLog": true,
  "canRecordPayments": true,
  "canManageOrganizationFinance": true,
  "canOverrideObligationStatus": true,
  "writeActionsEnabled": true
}
```

```json
{
  "role": "leader",
  "canManage": false,
  "canManagePaymentItems": false,
  "canViewAllZones": false,
  "canViewAuditLog": true,
  "canRecordPayments": true,
  "canManageOrganizationFinance": true,
  "canOverrideObligationStatus": true,
  "writeActionsEnabled": true
}
```

- Hidden buttons are not authorization. Every mutation still re-checks role, zone, and target ownership in PHP.
- A Leader never receives `canManagePaymentItems: true`, even if the body claims `role: "admin"`.
- Response examples below abbreviate `capabilities` for readability; the server must always return the full object.

### 3.1 `scope`

Phase 2 reuses the Phase 1 scope shape. `batch` is always `"all"` on these pages because none of them filter by kloter.

```json
{ "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false }
```

```json
{ "zone": "C", "batch": "all", "zoneLocked": true, "batchLocked": false }
```

| Caller | Effective scope |
| ------ | --------------- |
| Admin, payment items / Holy Land / audit | `zone: "all"`, both locks `false` |
| Admin, audit with `zone: "D"` | `zone: "D"`, both locks `false` |
| Leader, audit | session zone, `zoneLocked: true`; body `zone` ignored |
| Leader, payment / organization mutations | session zone, `zoneLocked: true`; body `zone` ignored |

---

## 4. Envelopes

| Code | `status` | `data` | `errors` | When |
| ---- | -------- | ------ | -------- | ---- |
| `200` | `success` | present, never `null` | absent | Handled |
| `400` | `failed` | absent | exactly one key | Invalid field, malformed JSON, unknown action, missing rate, overpayment |
| `401` | `failed` | absent | absent | No / invalid / expired token session |
| `403` | `failed` | absent | absent | Wrong role, leader without zone, cross-zone target, admin-only action on `leader.php` |
| `500` | `error` | absent | absent | DB / unexpected exception; never leaks SQL or stack traces |

```json
{ "status": "success", "message": "Item pembayaran berhasil diperbarui.", "data": {} }
```

```json
{
  "status": "failed",
  "message": "Parameter permintaan tidak valid.",
  "errors": { "amount": "amount harus bilangan bulat positif." }
}
```

```json
{ "status": "failed", "message": "Sesi login tidak valid, silakan login kembali." }
```

```json
{ "status": "error", "message": "Terjadi kesalahan pada server. Silakan coba lagi." }
```

- `message` is Indonesian and safe to render verbatim.
- Never return `200` + `status: "failed"`.
- Unknown `action` returns `400` with `errors.action` — not the legacy `404` branch.
- Every mutation response also returns a numeric `data.auditId`.

---

## 5. Data types

| Kind | JSON form | Example |
| ---- | --------- | ------- |
| IDR money | raw integer `number`; no `"Rp"`, separators, or decimals | `4250000` |
| SAR amount | `number`, max 2 decimals | `869.12` |
| Exchange rate | `number`, max 4 decimals | `4890` |
| Percentage | `number`, 0–100, 1 decimal | `71.9` |
| Date | `YYYY-MM-DD` | `"2025-05-18"` |
| Timestamp | ISO-8601 with `+07:00` (WIB) | `"2026-12-10T09:15:00+07:00"` |
| Numeric ID | `number` | `41` |
| Reference | `string` | `"TRX-20250518-0001"` |
| Boolean | `true` / `false` | `true` |
| Empty list | `[]` | `"items": []` |
| Empty scalar | `null` — never `""`, `"NULL"`, `"-"` | `"zone": null` |

- `isActive` is a JSON boolean, never `0` / `1`.
- Money is never formatted inside a request, response, or audit JSON. Format only at render time.
- `pagination.totalPages` is `0` when the result set is empty.

---

## 6. Enums & labels

| Field | API value | UI label (Indonesian) |
| ----- | --------- | --------------------- |
| `category` | `pilgrim_payment` | Pilgrim Payment |
| `category` | `holy_land_payment` | Holy Land Payment |
| obligation `status` | `paid` | Lunas / Paid |
| obligation `status` | `partial` | Dibayar Sebagian / Partially Paid |
| obligation `status` | `unpaid` | Belum Lunas / Unpaid |
| payment item `status` | `active` | Aktif |
| payment item `status` | `inactive` | Tidak Aktif |
| transaction `status` | `posted` | Berhasil |
| transaction `status` | `pending` | Menunggu |
| transaction `status` | `corrected` | Dikoreksi |
| transaction `status` | `cancelled` | Dibatalkan |
| organization `type` | `income` | Pemasukan |
| organization `type` | `expense` | Pengeluaran |
| `direction` | `in` | Masuk |
| `direction` | `out` | Keluar |

### 6.1 Audit `actionType`

| `actionType` | UI label | Used by |
| ------------ | -------- | ------- |
| `create` | Pembuatan | item, payment, organization |
| `update` | Pembaruan | payment item definition |
| `correct` | Koreksi | payment / organization correction |
| `manual_override` | Manual Override | obligation status override |
| `deactivate` | Penonaktifan | payment item |
| `reactivate` | Pengaktifan | payment item |
| `verify` | Verifikasi | payment verification (design 03 “Perubahan Status”) |
| `reject` | Penolakan | payment rejection |
| `void` | Pembatalan Transaksi | organization void |

### 6.2 Audit `entityType`

| `entityType` | UI label |
| ------------ | -------- |
| `payment_item` | Pos Tagihan |
| `jamaah_payment` | Pembayaran Jamaah |
| `jamaah_obligation` | Kewajiban Jamaah |
| `organization_transaction` | Kas Organisasi |

### 6.3 Transaction status precedence

Reads derive the badge from the raw row plus the audit trail. Precedence is top-down:

| Order | Condition | Emitted `status` | Counts toward money |
| ----- | --------- | ---------------- | ------------------- |
| 1 | `payment_transactions.status = 'rejected'` or `organization_transactions.status = 'void'` | `cancelled` | no |
| 2 | raw `pending` | `pending` | no |
| 3 | raw `verified` / `posted` + any `correct` audit row for the entity | `corrected` | yes |
| 4 | raw `verified` / `posted` | `posted` | yes |

- `corrected` is derived, never stored in the source-table enum.
- A correction stays visible as `corrected` on later reads; amounts are still counted.
- On write, `record_jamaah_payment` inserts `pending`; `verify_jamaah_payment` sets `verified`; `reject_jamaah_payment` sets `rejected`.

---

## 7. Shared response objects

### 7.1 `PaymentItem`

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `id` | number | no | `payment_items.id`; React key |
| `name` | string | no | 1–150 chars |
| `description` | string | yes | ≤ 255 chars |
| `category` | enum | no | `pilgrim_payment` \| `holy_land_payment` |
| `amount` | number | no | IDR integer; current item definition |
| `isActive` | boolean | no | `true` / `false` |
| `createdAt` | string | no | ISO-8601 `+07:00` |
| `updatedAt` | string | no | ISO-8601 `+07:00` |

### 7.2 `ObligationSummary`

Returned after a payment mutation so the UI can refresh the row without a second call.

`id`, `paymentItemId`, `paymentItemName`, `category`, `amount`, `paidAmount`, `remainingAmount`, `status`, `dueDate`, `lastPaymentAt`.

- `paidAmount` counts `verified` rows only.
- `remainingAmount = max(amount - paidAmount, 0)`.
- A manual override may report `status: "paid"` while `remainingAmount > 0`; amounts are never rewritten.

### 7.3 `HolyLandTransaction`

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `id` | number | no | `payment_transactions.id`; same row as Jamaah history |
| `referenceNo` | string | no | `payment_transactions.reference_no` |
| `obligationId` | number | no | Owning obligation |
| `paidAt` | string | no | ISO-8601 `+07:00` |
| `date` | string | no | WIB `YYYY-MM-DD` |
| `jamaah` | object | no | `{ userId, fullName }` |
| `zone` | string | yes | Current jamaah zone `A`–`F` |
| `paymentItemId` | number | no | `payment_items.id` |
| `paymentItemName` | string | no | Ready to render |
| `category` | string | no | Always `holy_land_payment` |
| `amount` | number | no | Credited IDR integer |
| `currency` | string | no | Always `IDR` (normalized credit) |
| `originalCurrency` | string | yes | `SAR` or `null` |
| `originalAmount` | number | yes | SAR amount, max 2 decimals |
| `exchangeRate` | number | yes | Frozen historical rate |
| `exchangeRateDate` | string | yes | `YYYY-MM-DD` of the frozen rate |
| `method` | string | yes | Free text |
| `status` | enum | no | Status of the owning obligation: `paid` \| `partial` \| `unpaid` — drives the design 02 badge and filter |
| `paymentStatus` | enum | no | `posted` \| `pending` \| `corrected` \| `cancelled` |
| `notes` | string | yes | Transaction note |
| `recordedBy` | string | yes | Actor display name |

### 7.4 `HolyLandObligation`

`obligationId`, `jamaah { userId, fullName }`, `zone`, `batch`, `paymentItemId`, `paymentItemName`, `amount`, `paidAmount`, `remainingAmount`, `status` (`paid` \| `partial` \| `unpaid`), `dueDate`, `lastPaymentAt`.

Inactive payment items are included (BR-09). Obligations are never filtered out because their item was deactivated.

### 7.5 `FinanceAuditLogRow`

| Field | Type | Null | Notes |
| ----- | ---- | ---- | ----- |
| `id` | number | no | `finance_audit_logs.id`; React key |
| `occurredAt` | string | no | ISO-8601 `+07:00` |
| `date` | string | no | WIB `YYYY-MM-DD` |
| `actor` | object | no | `{ userId, fullName, role }` |
| `actionType` | enum | no | §6.1 |
| `actionLabel` | string | no | Indonesian, ready to render |
| `entityType` | enum | no | §6.2 |
| `entityLabel` | string | no | Indonesian, ready to render |
| `entityId` | number | no | Source primary key |
| `referenceNo` | string | yes | Human reference; see §14.4 |
| `zone` | string | yes | `A`–`F`; `null` for Global payment items |
| `zoneLabel` | string | no | `"Global"` or `"Zona X"` |
| `beforeValues` | object | yes | Canonical snapshot; `null` on create |
| `afterValues` | object | yes | Canonical snapshot; never `null` |
| `changedKeys` | array | no | Derived canonical keys; `[]` on create |
| `note` | string | yes | Reason / override note |

- `beforeValues` / `afterValues` use canonical camelCase keys and raw JSON values. The UI maps keys to Indonesian labels.
- Money inside the JSON is a number (`150000`), never `"Rp150.000"`.
- A correction with no observable field change still appears with `changedKeys: []`.

### 7.6 `pagination`

```json
{ "page": 1, "perPage": 8, "total": 8, "totalPages": 1 }
```

`totalPages = ceil(total / perPage)`, `0` when `total = 0`. A page past the last row returns `items: []` with unchanged `total` / `totalPages`.

---

## 8. Admin-only actions

### 8.1 `get_payment_items`

Design 01 list + summary cards + detail modal. The list row carries every detail-modal field, so there is no separate detail action.

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `search` | string | `""` | trimmed, ≤ 100 chars; matches `name` + `description` | Not text or > 100 chars |
| `category` | string | `"all"` | `all` \| `pilgrim_payment` \| `holy_land_payment` | Anything else |
| `status` | string | `"all"` | `all` \| `active` \| `inactive` | Anything else |
| `page` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `perPage` | number | `8` | integer 5–50 | Out of bounds, non-integer |

```json
{ "action": "get_payment_items", "search": "", "category": "all", "status": "all", "page": 1, "perPage": 8 }
```

`data`: `capabilities`, `scope`, `summary`, `items`, `filterOptions`, `pagination`.

| Block | Fields |
| ----- | ------ |
| `summary` | `totalItems`, `activeItems`, `inactiveItems`, `categoryCounts { pilgrimPayment, holyLandPayment }` — counts all items, not only the current page |
| `items` | `PaymentItem[]`, ordered `isActive DESC, createdAt DESC, id DESC` |
| `filterOptions` | `categories: ["pilgrim_payment","holy_land_payment"]`, `statuses: ["active","inactive"]` (no `all` sentinel) |

```json
{
  "status": "success",
  "message": "Daftar item pembayaran berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canManagePaymentItems": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": {
      "totalItems": 8,
      "activeItems": 6,
      "inactiveItems": 2,
      "categoryCounts": { "pilgrimPayment": 4, "holyLandPayment": 4 }
    },
    "items": [
      {
        "id": 1,
        "name": "Setoran Awal Porsi Haji",
        "description": "Setoran awal pendaftaran porsi haji reguler Kemenag.",
        "category": "pilgrim_payment",
        "amount": 25000000,
        "isActive": true,
        "createdAt": "2025-01-10T00:00:00+07:00",
        "updatedAt": "2025-01-10T00:00:00+07:00"
      }
    ],
    "filterOptions": {
      "categories": ["pilgrim_payment", "holy_land_payment"],
      "statuses": ["active", "inactive"]
    },
    "pagination": { "page": 1, "perPage": 8, "total": 8, "totalPages": 1 }
  }
}
```

Rules:

- `summary` is unfiltered within the caller scope; `items` / `pagination` follow all filters.
- Inactive items are included when `status: "all"` so Admin can reactivate them.
- `%`, `_`, `\` in `search` are literal, not wildcards.

### 8.2 `create_payment_item`

Design 01 “Tambah Item Pembayaran”. The item is applied to every active Jamaah in the same DB transaction (FR-03 / BR-03).

| Field | Type | Required | Rules |
| ----- | ---- | -------- | ----- |
| `name` | string | yes | trimmed, 1–150 chars |
| `description` | string | no | ≤ 255 chars; `null` when blank |
| `category` | enum | yes | `pilgrim_payment` \| `holy_land_payment` |
| `amount` | number | yes | integer ≥ 1 (IDR) |

The item is always created active; the design create form has no status toggle.

```json
{
  "action": "create_payment_item",
  "name": "Syal SIMAK",
  "description": "Syal seragam jamaah SIMAK.",
  "category": "pilgrim_payment",
  "amount": 150000
}
```

`data`: `capabilities`, `scope`, `item`, `assignment { assignedCount, skippedCount }`, `auditId`.

```json
{
  "status": "success",
  "message": "Item pembayaran berhasil dibuat dan diterapkan kepada seluruh jamaah.",
  "data": {
    "item": {
      "id": 9,
      "name": "Syal SIMAK",
      "description": "Syal seragam jamaah SIMAK.",
      "category": "pilgrim_payment",
      "amount": 150000,
      "isActive": true,
      "createdAt": "2026-12-10T10:00:00+07:00",
      "updatedAt": "2026-12-10T10:00:00+07:00"
    },
    "assignment": { "assignedCount": 148, "skippedCount": 0 },
    "auditId": 201
  }
}
```

Rules:

- One transaction: `INSERT payment_items` → bulk `INSERT user_payment_obligations` → `INSERT finance_audit_logs` → `COMMIT`. Any failure rolls back all three.
- Target set: every `users` row with `role = 'user'` (active Jamaah). This legacy table has no financial active flag; do not invent or add one. `amount_idr` is the item amount snapshot; `status = 'unpaid'`; `due_date = NULL` (the create form has no due-date field).
- `ON DUPLICATE KEY UPDATE` protects `uq_user_item`; `skippedCount` reports existing rows.
- If the bulk assignment fails, the item is not created.
- Newly joining Jamaah after creation are out of scope (PRD §16.2 open decision). Do not auto-assign on registration in Phase 2.

### 8.3 `update_payment_item`

Design 01 edit modal. Item definition changes; historical obligations and transactions are preserved (FR-06).

| Field | Type | Required | Rules |
| ----- | ---- | -------- | ----- |
| `itemId` | number | yes | integer ≥ 1; item must exist |
| `name` | string | yes | trimmed, 1–150 chars |
| `description` | string | no | ≤ 255 chars |
| `category` | enum | yes | `pilgrim_payment` \| `holy_land_payment` |
| `amount` | number | yes | integer ≥ 1 |

```json
{
  "action": "update_payment_item",
  "itemId": 4,
  "name": "Syal SIMAK",
  "description": "Syal seragam jamaah SIMAK.",
  "category": "pilgrim_payment",
  "amount": 175000
}
```

`data`: `capabilities`, `scope`, `item`, `obligationImpact { updatedCount, preservedCount }`, `auditId`.

Rules:

- `update_payment_item` writes only `payment_items`. It never rewrites `user_payment_obligations.amount_idr` or `payment_transactions`.
- Obligations keep the amount snapshot captured at assignment time. This is the conservative resolution of PRD §16.1; changing it requires a new contract version.
- `obligationImpact.updatedCount` is `0`; `preservedCount` is the number of existing obligations for the item.
- Category changes are allowed because Holy Land reporting reads the current category. Existing transactions still resolve their category through the owning item; the audit log keeps the before/after category.
- An amount change is visible in the audit log with `beforeValues.amount` and `afterValues.amount`. The UI shows the design 01 warning note before saving.

### 8.4 `set_payment_item_active`

Design 01 deactivate confirmation. Deactivation/reactivation changes `is_active`; it never deletes obligations, transactions, or audit rows (FR-08 / BR-09).

| Field | Type | Required | Rules |
| ----- | ---- | -------- | ----- |
| `itemId` | number | yes | integer ≥ 1 |
| `isActive` | boolean | yes | `true` = reactivate, `false` = deactivate |
| `note` | string | no | ≤ 255 chars; audit reason |

```json
{ "action": "set_payment_item_active", "itemId": 7, "isActive": false, "note": "Item tidak lagi digunakan." }
```

`data`: `capabilities`, `scope`, `item`, `auditId`.

Rules:

- Deactivate only sets `payment_items.is_active = 0`. Existing obligations stay payable and remain visible in all lists.
- Reactivate sets `is_active = 1`. It does **not** backfill obligations for Jamaah who joined while the item was inactive.
- Deactivating an already inactive item, or reactivating an already active item, is idempotent: `200`, no duplicate audit row.
- Audit `actionType` is `deactivate` or `reactivate`; `beforeValues` / `afterValues` contain `isActive`.

---

## 9. Holy Land Payment Report

### 9.1 `get_holy_land_payment_report`

Design 02. Dedicated Holy Land Payment report for the `holy_land_payment` category, separate from the general pilgrim ledger (FR-44). One action returns the five summary cards, the obligation-status distribution, the transaction history, and the obligation detail table. It reads the **same** `payment_transactions` and `user_payment_obligations` rows as Jamaah history; it never creates a report table or duplicate entry (FR-45, FR-46, BR-12).

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `searchJamaah` | string | `""` | trimmed, ≤ 100 chars | Not text or > 100 chars |
| `searchItem` | string | `""` | trimmed, ≤ 100 chars | Not text or > 100 chars |
| `zone` | string | `"all"` | `all` or `A`–`F` | Anything else |
| `status` | string | `"all"` | `all` \| `paid` \| `partial` \| `unpaid` | Anything else |
| `startDate` | string | `"all"` | `all` or `YYYY-MM-DD` | Invalid date |
| `endDate` | string | `"all"` | `all` or `YYYY-MM-DD` | Invalid date, or earlier than `startDate` |
| `page` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `perPage` | number | `8` | integer 5–50 | Out of bounds, non-integer |
| `obligationPage` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `obligationPerPage` | number | `10` | integer 5–50 | Out of bounds, non-integer |

```json
{
  "action": "get_holy_land_payment_report",
  "searchJamaah": "",
  "searchItem": "",
  "zone": "all",
  "status": "all",
  "startDate": "all",
  "endDate": "all",
  "page": 1,
  "perPage": 8,
  "obligationPage": 1,
  "obligationPerPage": 10
}
```

`data`: `capabilities`, `scope`, `summary`, `statusBreakdown`, `transactions`, `obligations`, `pagination`, `obligationPagination`.

| Block | Fields | Filter scope |
| ----- | ------ | ------------ |
| `summary` | `totalObligation`, `totalPaid`, `totalOutstanding`, `paidPercentage`, `jamaahCount`, `transactionCount` | Unfiltered within caller scope (design cards are global) |
| `statusBreakdown` | `totalObligations` + `paid`, `partial`, `unpaid`, each `{ count, percentage }` | Same as `summary` |
| `transactions` | `HolyLandTransaction[]`, `paidAt DESC, id DESC` | Follows every filter; `startDate` / `endDate` apply here |
| `obligations` | `HolyLandObligation[]`, `jamaah.fullName ASC, obligationId ASC` | Follows `searchJamaah`, `searchItem`, `zone`, `status`; dates do not apply |
| `pagination` | Transaction pagination | — |
| `obligationPagination` | Obligation pagination | — |

```json
{
  "status": "success",
  "message": "Laporan Holy Land Payment berhasil diambil.",
  "data": {
    "summary": {
      "totalObligation": 685200000,
      "totalPaid": 492450000,
      "totalOutstanding": 192750000,
      "paidPercentage": 71.9,
      "jamaahCount": 148,
      "transactionCount": 214
    },
    "statusBreakdown": {
      "totalObligations": 340,
      "paid": { "count": 198, "percentage": 58.2 },
      "partial": { "count": 86, "percentage": 25.3 },
      "unpaid": { "count": 56, "percentage": 16.5 }
    },
    "transactions": [
      {
        "id": 9001,
        "referenceNo": "TRX-20250518-0001",
        "obligationId": 501,
        "paidAt": "2025-05-18T00:00:00+07:00",
        "date": "2025-05-18",
        "jamaah": { "userId": 42, "fullName": "H. Ahmad Fauzi" },
        "zone": "A",
        "paymentItemId": 12,
        "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah",
        "category": "holy_land_payment",
        "amount": 4250000,
        "currency": "IDR",
        "originalCurrency": "SAR",
        "originalAmount": 869.12,
        "exchangeRate": 4890,
        "exchangeRateDate": "2025-05-18",
        "method": "Transfer Bank",
        "status": "partial",
        "paymentStatus": "posted",
        "notes": "Cicilan ke-1 dibayarkan saat peninjauan maktab.",
        "recordedBy": "Admin SIMAK"
      }
    ],
    "obligations": [
      {
        "obligationId": 501,
        "jamaah": { "userId": 42, "fullName": "H. Ahmad Fauzi" },
        "zone": "A",
        "batch": "14",
        "paymentItemId": 12,
        "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah",
        "amount": 8500000,
        "paidAmount": 4250000,
        "remainingAmount": 4250000,
        "status": "partial",
        "dueDate": "2025-04-14",
        "lastPaymentAt": "2025-05-18T00:00:00+07:00"
      }
    ],
    "pagination": { "page": 1, "perPage": 8, "total": 214, "totalPages": 27 },
    "obligationPagination": { "page": 1, "perPage": 10, "total": 340, "totalPages": 34 }
  }
}
```

Rules:

- Base query: `payment_transactions pt` → `user_payment_obligations upo` → `payment_items pi`, with `pi.category = 'holy_land_payment'`. One row per `pt.id`; never duplicate a transaction per obligation or per report section.
- `summary.totalPaid` counts `verified` rows only. `summary.totalObligation` sums `upo.amount_idr`. `totalOutstanding = max(total - paid, 0)`.
- `transactionCount` counts rows of any status; `jamaahCount` counts distinct jamaah with at least one Holy Land obligation.
- `statusBreakdown` is computed over obligations, not transactions. Percentages are `round(count / totalObligations * 100, 1)`; `0` when empty.
- Inactive items are included. Category is the current `payment_items.category`; payment location is irrelevant (FR-47, FR-48).
- `status` on a transaction row is the owning obligation status (design 02 badge/filter). Use `paymentStatus` for the ledger state.
- The design 02 “Periode” select maps to `startDate` / `endDate` client-side; there is no separate date table.
- No batch filter: the report is zone-scoped only.

---

## 10. Mutation actions

Every mutation:

1. Resolves role and zone from the verified auth middleware context.
2. Locks the affected row (`SELECT ... FOR UPDATE`) before calculating.
3. Writes the source table.
4. Inserts exactly one `finance_audit_logs` row in the **same** DB transaction.
5. Commits both, or rolls both back.

`data.auditId` is the inserted audit row id. A mutation without an audit row is invalid.

### 10.1 `record_jamaah_payment`

Records a full or partial pilgrim payment (FR-10–FR-15, FR-19). New rows are inserted as `pending`; use §10.3 to make them count.

| Field | Type | Required | Rules |
| ----- | ---- | -------- | ----- |
| `obligationId` | number | yes | integer ≥ 1; obligation must exist |
| `currency` | enum | yes | `IDR` \| `SAR` |
| `amount` | number | conditional | Required for `IDR`; integer ≥ 1 and ≤ `remainingAmount`. Must be omitted for `SAR` |
| `originalAmount` | number | conditional | Required for `SAR`; > 0, max 2 decimals. Must be omitted for `IDR` |
| `paidAt` | string | yes | `YYYY-MM-DD` or ISO-8601; default time `00:00:00+07:00` |
| `method` | string | no | ≤ 60 chars |
| `notes` | string | no | ≤ 255 chars |
| `note` | string | no | ≤ 255 chars; audit note |

```json
{
  "action": "record_jamaah_payment",
  "obligationId": 501,
  "currency": "SAR",
  "originalAmount": 869.12,
  "paidAt": "2025-05-18",
  "method": "Transfer Bank",
  "notes": "Cicilan ke-1 dibayarkan saat peninjauan maktab."
}
```

`data`: `capabilities`, `scope`, `transaction`, `obligation` (`ObligationSummary`), `auditId`.

```json
{
  "status": "success",
  "message": "Pembayaran jamaah berhasil dicatat.",
  "data": {
    "transaction": {
      "id": 9001,
      "referenceNo": "TRX-20250518-0001",
      "obligationId": 501,
      "userId": 42,
      "paymentItemId": 12,
      "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah",
      "category": "holy_land_payment",
      "amount": 4250000,
      "currency": "IDR",
      "originalCurrency": "SAR",
      "originalAmount": 869.12,
      "exchangeRate": 4890,
      "exchangeRateDate": "2025-05-18",
      "method": "Transfer Bank",
      "paidAt": "2025-05-18T00:00:00+07:00",
      "status": "pending",
      "notes": "Cicilan ke-1 dibayarkan saat peninjauan maktab.",
      "recordedBy": "Admin SIMAK"
    },
    "obligation": {
      "id": 501,
      "paymentItemId": 12,
      "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah",
      "category": "holy_land_payment",
      "amount": 8500000,
      "paidAmount": 0,
      "remainingAmount": 8500000,
      "status": "unpaid",
      "dueDate": "2025-04-14",
      "lastPaymentAt": null
    },
    "auditId": 202
  }
}
```

SAR / FX rules:

- `ExchangeRateService.php` resolves `SAR → IDR` for the WIB date of `paidAt` and returns `rate` + `rateDate`.
- `amount = round(originalAmount * exchangeRate)` as an integer IDR value. Example: `869.12 × 4890 = 4249996.8 → 4250000`.
- Persist `original_currency`, `original_amount`, `exchange_rate`, `exchange_rate_date`, and `amount_idr` **on the transaction**. Reads never query `exchange_rates` live (FR-53–FR-55, BR-15).
- If no rate is available (cache empty and Frankfurter unreachable), insert nothing and return `400` `errors.exchangeRate` — never substitute an unverified rate (FR-56, PRD §16.5).
- For `currency: "IDR"`, FX fields are `null` and `amount` is the stored IDR credit.
- Sending both `amount` and `originalAmount` for SAR → `400` `errors.amount` (`amount harus dikosongkan untuk pembayaran SAR.`).

Other rules:

- `reference_no` is generated server-side as `TRX-YYYYMMDD-NNNN`, unique.
- Leader: the obligation’s jamaah must be in the session zone; otherwise `403`.
- `amount` may not exceed `remainingAmount` → `400` `errors.amount` (`Nominal pembayaran melebihi sisa kewajiban.`).
- The obligation row is locked so two concurrent payments cannot both pass the remaining-balance check.
- `paidAmount` recalculates from `verified` rows only. A new `pending` row does not change money until verified, so the returned `obligation` may still show the previous `paidAmount` / `remainingAmount` / `status` (as in the example above). `verify_jamaah_payment` returns the recalculated obligation.
- Pilgrim money never becomes organization income (BR-14).

### 10.2 `update_jamaah_payment`

Corrects an existing payment. The previous and new values are preserved in the audit trail (FR-57–FR-59, BR-16).

| Field | Type | Required | Rules |
| ----- | ---- | -------- | ----- |
| `transactionId` | number | yes | integer ≥ 1; must exist |
| `amount` | number | conditional | IDR: integer ≥ 1. SAR: omit |
| `currency` | enum | no | Defaults to the stored currency; `IDR` \| `SAR` |
| `originalAmount` | number | conditional | Required when the resulting currency is `SAR` |
| `paidAt` | string | no | Defaults to the stored value |
| `method` | string | no | ≤ 60 chars |
| `notes` | string | no | ≤ 255 chars |
| `note` | string | yes | Reason for the correction; ≤ 255 chars |

```json
{
  "action": "update_jamaah_payment",
  "transactionId": 9001,
  "amount": 4000000,
  "paidAt": "2025-05-19",
  "method": "Transfer Bank",
  "notes": "Koreksi nominal cicilan.",
  "note": "Nominal sebelumnya salah input."
}
```

`data`: `capabilities`, `scope`, `transaction`, `obligation`, `auditId`.

Rules:

- Updating a `rejected` row is forbidden → `400` `errors.transactionId` (`Transaksi yang ditolak tidak dapat diubah.`).
- A verified row can be corrected. It remains money-effective and is emitted as `corrected` (§6.3).
- SAR correction keeps the original frozen `exchangeRate` / `exchangeRateDate` and recomputes `amount` from the corrected `originalAmount`. It does **not** fetch a new rate.
- Changing currency `IDR → SAR` requires a fresh rate from `ExchangeRateService.php`; if unavailable, reject with `errors.exchangeRate` and change nothing. Changing `SAR → IDR` requires `amount` and clears the FX fields.
- The obligation is re-locked and its `paidAmount`, `remainingAmount`, and calculated status are derived again. A manual override (`status_note` non-null) keeps its overridden status; amounts still recalculate (FR-18).
- `audit.actionType = "correct"`; `beforeValues` / `afterValues` carry the full transaction snapshot.

### 10.3 `verify_jamaah_payment`

Marks a pending payment as `verified`; this is the only action that makes money count (FR-15, FR-16).

| Field | Type | Required | Rules |
| ----- | ---- | -------- | ----- |
| `transactionId` | number | yes | integer ≥ 1; must exist |
| `note` | string | no | ≤ 255 chars |

```json
{ "action": "verify_jamaah_payment", "transactionId": 9001, "note": "Kwitansi fisik diterima." }
```

`data`: `capabilities`, `scope`, `transaction`, `obligation`, `auditId`.

Rules:

- Allowed from `pending` only. Verifying `verified` is idempotent (`200`, no new audit row). Verifying `rejected` → `400` `errors.transactionId` (`Transaksi yang ditolak tidak dapat diverifikasi.`).
- Sets `payment_transactions.status = 'verified'`.
- The obligation becomes `paid` automatically when `paidAmount >= amount` (FR-16 / BR-07), unless a manual override is active.
- `audit.actionType = "verify"`; `beforeValues.status = "pending"`, `afterValues.status = "posted"`.
- Leader zone check applies to the owning obligation.

### 10.4 `reject_jamaah_payment`

Rejects a pending payment; it never counts toward paid amounts and is never deleted.

| Field | Type | Required | Rules |
| ----- | ---- | -------- | ----- |
| `transactionId` | number | yes | integer ≥ 1 |
| `note` | string | yes | Reason; ≤ 255 chars |

```json
{ "action": "reject_jamaah_payment", "transactionId": 9002, "note": "Bukti transfer tidak sesuai." }
```

`data`: `capabilities`, `scope`, `transaction`, `obligation`, `auditId`.

Rules:

- Allowed from `pending` or `verified`. Rejecting an already `rejected` row is idempotent.
- Sets `status = 'rejected'`; reads emit `cancelled`. The row remains visible in history and reports.
- The obligation is recalculated from remaining `verified` rows. A manual override stays in force.
- `audit.actionType = "reject"`; the required `note` is stored in `finance_audit_logs.note`.

### 10.5 `override_obligation_status`

Manual status change with a mandatory note (FR-17, FR-18, BR-08).

| Field | Type | Required | Rules |
| ----- | ---- | -------- | ----- |
| `obligationId` | number | yes | integer ≥ 1 |
| `status` | enum | yes | `paid` \| `partial` \| `unpaid` |
| `statusNote` | string | yes | trimmed, 1–255 chars |

```json
{
  "action": "override_obligation_status",
  "obligationId": 501,
  "status": "paid",
  "statusNote": "Pelunasan diverifikasi bendahara pusat melalui kwitansi fisik #KW-089"
}
```

`data`: `capabilities`, `scope`, `obligation`, `auditId`.

Rules:

- Writes `user_payment_obligations.status` and `status_note`. It never changes `amount_idr` or any `payment_transactions` row.
- A manual override may produce `status: "paid"` while `remainingAmount > 0`; this is allowed and intentional.
- While `status_note` is non-null, automatic recalculation does not replace the overridden status. A later override can change it again; there is no silent clearing.
- `statusNote` is copied to `finance_audit_logs.note`.
- `audit.actionType = "manual_override"`; `beforeValues` / `afterValues` contain `status` + `statusNote`.
- Admin any zone; Leader own zone.

### 10.6 `record_organization_transaction`

Records organizational income/expense. Pilgrim payments are never mixed in (FR-36–FR-41, BR-01, BR-13).

| Field | Type | Required | Rules |
| ----- | ---- | -------- | ----- |
| `zone` | string | Admin yes; Leader ignored | `A`–`F`. Leader always writes the session zone |
| `type` | enum | yes | `income` \| `expense` |
| `amount` | number | yes | integer ≥ 1 (IDR) |
| `description` | string | yes | trimmed, 1–255 chars; free text, no category list |
| `party` | string | no | Source/recipient; ≤ 150 chars |
| `relatedUserId` | number | no | Existing Jamaah; must be in the allowed zone |
| `occurredAt` | string | yes | `YYYY-MM-DD` or ISO-8601 |
| `notes` | string | no | ≤ 255 chars |

```json
{
  "action": "record_organization_transaction",
  "zone": "A",
  "type": "income",
  "amount": 6400000,
  "description": "Donasi operasional sekretariat",
  "party": "Donatur Operasional",
  "occurredAt": "2026-12-04",
  "relatedUserId": null,
  "notes": null
}
```

`data`: `capabilities`, `scope`, `transaction` (`OrganizationTransaction`), `auditId`.

```json
{
  "status": "success",
  "message": "Transaksi keuangan organisasi berhasil dicatat.",
  "data": {
    "transaction": {
      "id": 28,
      "referenceNo": "ORG-20261204-0028",
      "occurredAt": "2026-12-04T00:00:00+07:00",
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
      "recordedBy": "Admin SIMAK"
    },
    "auditId": 203
  }
}
```

Rules:

- `reference_no` is generated server-side as `ORG-YYYYMMDD-NNNN`.
- `status` starts as `posted`; there is no pending state for organization cash in Phase 2.
- `direction` is derived: `income → in`, `expense → out`.
- `relatedUserId` may be `null`; when present it must reference a `role = 'user'` row. A Leader may link only a jamaah in the session zone.
- `audit.actionType = "create"`; `zone` is the transaction zone (never `null`).
- The mutation and audit insert share one transaction; the zone balance is never stored or cached.

### 10.7 `update_organization_transaction`

Corrects an organization record. The row keeps its reference number; the audit trail holds before/after values (FR-57–FR-59, BR-16).

| Field | Type | Required | Rules |
| ----- | ---- | -------- | ----- |
| `transactionId` | number | yes | integer ≥ 1; must exist |
| `zone` | string | no | Admin may move a row between zones; Leader ignored/forced |
| `type` | enum | no | Defaults to stored |
| `amount` | number | no | Defaults to stored; integer ≥ 1 |
| `description` | string | no | 1–255 chars |
| `party` | string | no | ≤ 150 chars |
| `relatedUserId` | number \| null | no | `null` clears the link |
| `occurredAt` | string | no | Defaults to stored |
| `notes` | string | no | ≤ 255 chars |
| `note` | string | yes | Correction reason; ≤ 255 chars |

```json
{
  "action": "update_organization_transaction",
  "transactionId": 24,
  "amount": 750000,
  "description": "Konsumsi kegiatan",
  "note": "Nominal dan keterangan dikoreksi sesuai kwitansi."
}
```

`data`: `capabilities`, `scope`, `transaction`, `auditId`.

Rules:

- `void` rows are immutable → `400` `errors.transactionId` (`Transaksi yang dibatalkan tidak dapat diubah.`).
- A corrected row stays `posted` in the source table; reads emit `corrected` and it still counts toward the balance.
- `audit.actionType = "correct"`; the full snapshot is stored, with `afterValues.status = "corrected"` as the canonical post-mutation badge.
- Leader: row must be in the session zone; a body `zone` cannot move it.

### 10.8 `void_organization_transaction`

Cancels an organization record without deleting it.

| Field | Type | Required | Rules |
| ----- | ---- | -------- | ----- |
| `transactionId` | number | yes | integer ≥ 1 |
| `note` | string | yes | Reason; ≤ 255 chars |

```json
{ "action": "void_organization_transaction", "transactionId": 19, "note": "Transaksi ganda." }
```

`data`: `capabilities`, `scope`, `transaction`, `auditId`.

Rules:

- Sets `organization_transactions.status = 'void'`; reads emit `cancelled`. The row remains in history and audit.
- Voiding an already `void` row is idempotent; no duplicate audit row.
- Voided rows are excluded from income, expense, balance, and zone summaries.
- `audit.actionType = "void"`; `beforeValues.status` is the previous canonical status and `afterValues.status = "cancelled"`.
- Leader zone check applies.

---

## 11. Audit Log read

### 11.1 `get_finance_audit_logs`

Design 03. Mounted on both entrypoints with different visibility.

| Caller | Visibility |
| ------ | ---------- |
| Admin (`admin.php`) | Every row: all zones `A`–`F` **and** Global `payment_items` rows (`zone = null`) |
| Leader (`leader.php`) | Only rows whose `zone` equals the session zone. Global payment-item rows are never returned |

| Field | Type | Default | Accepted | `400` when |
| ----- | ---- | ------- | -------- | ---------- |
| `search` | string | `""` | trimmed, ≤ 100 chars; matches actor name, `reference_no`, entity label, `entity_id` | Not text or > 100 chars |
| `zone` | string | `"all"` | `all` \| `global` \| `A`–`F` (Admin; Leader ignored) | Anything else |
| `entityType` | string | `"all"` | `all` + §6.2 values | Anything else |
| `actionType` | string | `"all"` | `all` + §6.1 values | Anything else |
| `startDate` | string | `"all"` | `all` or `YYYY-MM-DD` | Invalid date |
| `endDate` | string | `"all"` | `all` or `YYYY-MM-DD` | Invalid date, or earlier than `startDate` |
| `page` | number | `1` | integer ≥ 1 | `0`, negative, non-integer |
| `perPage` | number | `10` | integer 5–50 | Out of bounds, non-integer |

```json
{
  "action": "get_finance_audit_logs",
  "search": "",
  "zone": "all",
  "entityType": "all",
  "actionType": "all",
  "startDate": "all",
  "endDate": "all",
  "page": 1,
  "perPage": 10
}
```

`data`: `capabilities`, `scope`, `summary`, `items`, `filterOptions`, `pagination`.

| Block | Fields | Filter scope |
| ----- | ------ | ------------ |
| `summary` | `totalActivities`, `todayActivities`, `changeActivities`, `entityTypeCount` | Follows every filter, matching design 03 cards |
| `items` | `FinanceAuditLogRow[]`, `occurredAt DESC, id DESC` | Follows every filter |
| `filterOptions` | `zones`, `entityTypes`, `actionTypes` | Server-scoped; never hardcode |

```json
{
  "status": "success",
  "message": "Log audit keuangan berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canViewAuditLog": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": {
      "totalActivities": 12,
      "todayActivities": 3,
      "changeActivities": 6,
      "entityTypeCount": 4
    },
    "items": [
      {
        "id": 112,
        "occurredAt": "2026-12-10T09:15:00+07:00",
        "date": "2026-12-10",
        "actor": { "userId": 1, "fullName": "Ahmad Fauzi", "role": "admin" },
        "actionType": "update",
        "actionLabel": "Pembaruan",
        "entityType": "payment_item",
        "entityLabel": "Pos Tagihan",
        "entityId": 4,
        "referenceNo": "ITM-0004",
        "zone": null,
        "zoneLabel": "Global",
        "beforeValues": { "name": "Syal SIMAK", "amount": 150000, "isActive": true },
        "afterValues": { "name": "Syal SIMAK", "amount": 175000, "isActive": true },
        "changedKeys": ["amount"],
        "note": null
      }
    ],
    "filterOptions": {
      "zones": ["global", "A", "B", "C", "D", "E", "F"],
      "entityTypes": ["payment_item", "jamaah_payment", "jamaah_obligation", "organization_transaction"],
      "actionTypes": ["create", "update", "correct", "manual_override", "deactivate", "reactivate", "verify", "reject", "void"]
    },
    "pagination": { "page": 1, "perPage": 10, "total": 12, "totalPages": 2 }
  }
}
```

Rules:

- `summary` follows filters (design 03 recalculates cards on every filter change). It is not an unfiltered role-scope summary.
- `todayActivities` counts filtered rows whose WIB `date` equals the current WIB date.
- `changeActivities` counts `update`, `correct`, `verify`, `reject`, `manual_override`.
- `entityTypeCount` is the number of distinct entity types in the filtered set.
- `referenceNo` / `entityId` / `zone` / `beforeValues` / `afterValues` are exactly the stored audit values. The endpoint is read-only.
- Leader `filterOptions.zones` is `[ "<session zone>" ]`; `zone: "all"` is accepted but resolves to the session zone. `global` is rejected for a Leader (`errors.zone`).
- Search is a literal, case-insensitive substring; `%`, `_`, `\` are not wildcards.
- Date range is inclusive on the WIB date of `occurredAt`.

---

## 12. Computed rules & invariants

1. `paidAmount(obligation) = SUM(payment_transactions.amount_idr) WHERE status = 'verified'`. Pending and rejected are excluded.
2. `remainingAmount = max(amount_idr - paidAmount, 0)`.
3. Calculated obligation status: `0` paid → `unpaid`; `0 < paid < amount` → `partial`; `paid >= amount` → `paid`. A manual override may report `paid` with `remainingAmount > 0`.
4. Jamaah aggregate status: all obligations `paid` → `paid`; else any `partial` or any `paidAmount > 0` → `partial`; else `unpaid`. Manual overrides are honored.
5. `paidPercentage = round(totalPaid / totalObligation * 100, 1)`, `0` when `totalObligation = 0`.
6. Organization `balance = totalIncome - totalExpense`, effective rows only (`posted` / `corrected`). It may be negative.
7. Creating an item and assigning obligations is one transaction. Assignment targets every active Jamaah (`users.role = 'user'`).
8. Updating an item never rewrites an obligation snapshot or a transaction. Historical amounts stay frozen.
9. Deactivating an item never deletes obligations, transactions, or audit rows. Reactivating never backfills obligations.
10. One transaction appears once in the underlying data and in every view/report (BR-12). The Holy Land report is a filtered read, not a copy.
11. Pilgrim payments and organization cash never combine in totals (BR-01, BR-13, BR-14).
12. Only `posted` / `corrected` transactions count toward money. `pending` and `cancelled` do not.
13. `corrected` is derived from an audit correction and never stored in the source-table enum.
14. Zone scope is enforced in SQL before `LIMIT`, so pagination totals are already scoped.
15. Inactive payment items keep their obligations and history; never filter them out of obligation lists.

---

## 13. Error catalogue

All `400` responses use `"message": "Parameter permintaan tidak valid."` plus exactly one `errors` key. The first offending field wins.

| `errors` key | Exact message |
| ------------ | ------------- |
| `body` | `Body permintaan harus berupa JSON yang valid.` |
| `action` | `action tidak dikenali.` |
| `search` | `search harus berupa teks.` / `search maksimal 100 karakter.` |
| `searchJamaah` | `searchJamaah harus berupa teks.` / `searchJamaah maksimal 100 karakter.` |
| `searchItem` | `searchItem harus berupa teks.` / `searchItem maksimal 100 karakter.` |
| `zone` | `zone harus 'all' atau salah satu dari A, B, C, D, E, F.` |
| `zone` (audit) | `zone harus 'all', 'global', atau salah satu dari A, B, C, D, E, F.` |
| `zone` (Leader audit `global`) | `zone harus 'all' atau zona Anda sendiri.` |
| `category` | `category harus salah satu dari all, pilgrim_payment, holy_land_payment.` |
| `status` (items) | `status harus salah satu dari all, active, inactive.` |
| `status` (Holy Land) | `status harus salah satu dari all, paid, partial, unpaid.` |
| `status` (override) | `status harus salah satu dari paid, partial, unpaid.` |
| `entityType` | `entityType harus salah satu dari all, payment_item, jamaah_payment, jamaah_obligation, organization_transaction.` |
| `actionType` | `actionType tidak valid.` |
| `startDate` | `startDate harus 'all' atau tanggal berformat YYYY-MM-DD.` |
| `endDate` | `endDate harus 'all' atau tanggal berformat YYYY-MM-DD.` |
| `startDate` (range) | `startDate tidak boleh melebihi endDate.` |
| `page` | `page harus bilangan bulat minimal 1.` |
| `perPage` | `perPage harus bilangan bulat antara 5 dan 50.` |
| `obligationPage` | `obligationPage harus bilangan bulat minimal 1.` |
| `obligationPerPage` | `obligationPerPage harus bilangan bulat antara 5 dan 50.` |
| `itemId` | `itemId harus bilangan bulat positif.` |
| `itemId` (not found) | `Item pembayaran tidak ditemukan.` |
| `name` | `Nama item pembayaran wajib diisi.` / `name maksimal 150 karakter.` |
| `description` (item) | `description maksimal 255 karakter.` |
| `amount` | `amount harus bilangan bulat positif.` |
| `amount` (overpayment) | `Nominal pembayaran melebihi sisa kewajiban.` |
| `amount` (SAR) | `amount harus dikosongkan untuk pembayaran SAR.` |
| `isActive` | `isActive harus berupa boolean.` |
| `note` | `note wajib diisi untuk aksi ini.` / `note maksimal 255 karakter.` |
| `obligationId` | `obligationId harus bilangan bulat positif.` |
| `obligationId` (not found) | `Kewajiban pembayaran tidak ditemukan.` |
| `transactionId` | `transactionId harus bilangan bulat positif.` |
| `transactionId` (not found) | `Transaksi tidak ditemukan.` |
| `transactionId` (rejected edit) | `Transaksi yang ditolak tidak dapat diubah.` |
| `transactionId` (rejected verify) | `Transaksi yang ditolak tidak dapat diverifikasi.` |
| `transactionId` (void edit) | `Transaksi yang dibatalkan tidak dapat diubah.` |
| `currency` | `currency harus salah satu dari IDR, SAR.` |
| `originalAmount` | `originalAmount harus berupa angka lebih dari 0.` |
| `exchangeRate` | `Kurs SAR–IDR tidak tersedia. Transaksi belum dapat dicatat.` |
| `paidAt` | `paidAt harus berupa tanggal berformat YYYY-MM-DD atau timestamp ISO-8601.` |
| `method` | `method maksimal 60 karakter.` |
| `notes` | `notes maksimal 255 karakter.` |
| `statusNote` | `statusNote wajib diisi untuk perubahan status manual.` / `statusNote maksimal 255 karakter.` |
| `type` | `type harus salah satu dari income, expense.` |
| `description` (organization) | `description wajib diisi.` / `description maksimal 255 karakter.` |
| `party` | `party maksimal 150 karakter.` |
| `relatedUserId` | `relatedUserId harus bilangan bulat positif.` |
| `relatedUserId` (not found) | `Jamaah tidak ditemukan.` |
| `occurredAt` | `occurredAt harus berupa tanggal berformat YYYY-MM-DD atau timestamp ISO-8601.` |

| Kind | Exact message |
| ---- | ------------- |
| `401` no / invalid session | `Sesi login tidak valid, silakan login kembali.` |
| `403` wrong role on `admin.php` | `Endpoint ini hanya dapat diakses oleh admin.` |
| `403` wrong role on `leader.php` | `Endpoint ini hanya dapat diakses oleh leader.` |
| `403` leader without zone | `Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.` |
| `403` cross-zone target | `Anda tidak memiliki akses ke data di luar zona Anda.` |
| `403` admin-only action on `leader.php` | `Aksi ini hanya dapat diakses oleh admin.` |
| `500` generic | `Terjadi kesalahan pada server. Silakan coba lagi.` |

---

## 14. Database contract

### 14.1 Untouched tables

**Legacy SIMAK tables — no DDL, no new columns, read-only joins:**

`app_settings`, `attendances`, `events`, `keberangkatan`, `landing_sections`, `users`.

**Existing finance tables — no DDL, no enum changes, no column additions:**

| Table | Phase 2 use |
| ----- | ----------- |
| `payment_items` | Item CRUD + `is_active` toggle |
| `user_payment_obligations` | Assignment, amount snapshot, `status`, `status_note` |
| `payment_transactions` | Record / correct / verify / reject, frozen FX snapshot |
| `exchange_rates` | Read-only rate lookup by `ExchangeRateService.php` |
| `organization_transactions` | Record / correct / void |

Use `users` read-only for `fullName`, `nomorPorsi`, `zona`, `kloter`, `role`. Do not add FKs to legacy tables.

### 14.2 Sole proposed additive table — `finance_audit_logs`

> **DDL gate:** do not run this `CREATE TABLE` until the Backend owner explicitly confirms it. No other table is added or altered in Phase 2.

```sql
CREATE TABLE finance_audit_logs (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  actor_id      INT UNSIGNED NOT NULL,
  actor_role    ENUM('admin','leader') NOT NULL,
  action_type   ENUM('create','update','correct','manual_override','deactivate','reactivate','verify','reject','void') NOT NULL,
  entity_type   ENUM('payment_item','jamaah_payment','jamaah_obligation','organization_transaction') NOT NULL,
  entity_id     BIGINT UNSIGNED NOT NULL,
  reference_no  VARCHAR(40) NULL,
  zone          CHAR(1) NULL,
  before_values JSON NULL,
  after_values  JSON NOT NULL,
  note          VARCHAR(255) NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_zone_created (zone, created_at),
  KEY idx_entity (entity_type, entity_id),
  KEY idx_actor (actor_id),
  KEY idx_action_created (action_type, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

- `zone` is `A`–`F`; `NULL` means Global. Only `payment_item` rows may use `NULL`.
- `actor_id` has no FK on purpose: deleting a user must not delete or block audit history. Write `actor_id` + `actor_role` snapshots at mutation time.
- `created_at` is persisted in WIB (`Asia/Jakarta`) and emitted as `+07:00`.
- `before_values` is `NULL` only for `create`. `after_values` is always present.
- `changed_keys` is not stored; derive it at read time from the two JSON objects.
- No `updated_at`: audit rows are append-only.

### 14.3 Atomic audit write

```text
BEGIN;
  <lock + mutate source row(s)>
  INSERT INTO finance_audit_logs (actor_id, actor_role, action_type, entity_type,
    entity_id, reference_no, zone, before_values, after_values, note, created_at)
  VALUES (...);
COMMIT;
```

- One mutation = exactly one audit row. A failed audit insert rolls back the mutation.
- `before_values` / `after_values` are full snapshots of the mutable canonical fields, not only the changed ones.

| `entityType` | Snapshot keys |
| ------------ | ------------- |
| `payment_item` | `name`, `description`, `category`, `amount`, `isActive` |
| `jamaah_payment` | `obligationId`, `userId`, `amount`, `currency`, `originalCurrency`, `originalAmount`, `exchangeRate`, `exchangeRateDate`, `method`, `paidAt`, `status`, `notes` |
| `jamaah_obligation` | `status`, `statusNote` |
| `organization_transaction` | `zone`, `type`, `amount`, `description`, `party`, `relatedUserId`, `occurredAt`, `status`, `notes` |

- Store raw JSON values (`150000`, `"2026-12-10T09:15:00+07:00"`), never formatted strings.
- `status` inside a snapshot uses the canonical API enum (§6), i.e. `posted` / `pending` / `corrected` / `cancelled`, not the raw DB enum. A correction therefore snapshots `corrected`, matching the design 03 after-panel.
- `note` is copied from the request when present; `statusNote` is copied for overrides.
- Audit `zone` snapshot: jamaah entities use the jamaah’s current zone; organization entities use the transaction zone; payment items use `NULL`.

### 14.4 `reference_no` values

| `entityType` | `reference_no` |
| ------------ | -------------- |
| `jamaah_payment` | `payment_transactions.reference_no` |
| `organization_transaction` | `organization_transactions.reference_no` |
| `payment_item` | `ITM-` + zero-padded 4-digit item id (`ITM-0004`) |
| `jamaah_obligation` | `OPB-` + obligation created year + `-` + zero-padded 4-digit id (`OPB-2026-0031`) |

These values are snapshots written at audit time; they are display references, not new source-table columns.

### 14.5 Retention & visibility

- Audit rows are immutable: no update/delete endpoint, no cascade delete from source tables.
- Deactivating an item or voiding a transaction never removes its audit history.
- Admin reads all rows. Leader reads `WHERE zone = :session_zone`; Global rows are invisible to Leaders (FR-62).
- Default sort `created_at DESC, id DESC`. Read pagination is capped at `perPage 50`.
- Do not expose `finance_audit_logs` through any other endpoint.

---

## 15. Backend acceptance checklist

- [ ] All Phase 2 actions are `POST` to `admin.php` / `leader.php`, JSON body, no query string, `Authorization: Bearer <accessToken>` (or temporary legacy session fallback), `withCredentials: true`.
- [ ] Role and zone come from the verified auth middleware context; body cannot widen either.
- [ ] Admin-only actions on `leader.php` return `403`; Leader cross-zone targets return `403`.
- [ ] Every `200` includes `capabilities`; `scope` reflects the effective server scope.
- [ ] `writeActionsEnabled` is `true` for both roles; `canManagePaymentItems` is `true` for Admin only.
- [ ] Every mutation returns `auditId` and inserts exactly one `finance_audit_logs` row in the same transaction.
- [ ] `create_payment_item` assigns an obligation to every active Jamaah atomically; a failed bulk insert rolls back the item.
- [ ] `update_payment_item` never rewrites existing obligation amounts or transactions.
- [ ] `set_payment_item_active` never deletes obligations, transactions, or audit rows; reactivation does not backfill.
- [ ] Holy Land report joins the existing `payment_transactions` / `user_payment_obligations` / `payment_items` rows; no duplicate table and no duplicated row.
- [ ] Holy Land `summary` / `statusBreakdown` are unfiltered within role scope; tables follow filters; dates apply to transactions only.
- [ ] `record_jamaah_payment` inserts `pending`; `verify` makes it count; `reject` never deletes it.
- [ ] SAR payments use `ExchangeRateService.php`; `amount`, `exchangeRate`, `exchangeRateDate`, `originalCurrency`, `originalAmount` are frozen on the transaction.
- [ ] Missing rate returns `400` `errors.exchangeRate`; no fabricated or hardcoded rate is used.
- [ ] Overpayment is rejected; the obligation row is locked during calculation.
- [ ] `override_obligation_status` requires `statusNote` and never changes amounts or transactions.
- [ ] Organization record/correct/void keep pilgrim and organization money separate; void never deletes.
- [ ] Corrected rows emit `corrected`; rejected/void rows emit `cancelled`; only `posted` / `corrected` count toward money.
- [ ] Audit `before_values` / `after_values` contain raw JSON values and canonical camelCase keys; `changedKeys` is derived.
- [ ] Audit Admin sees all zones + Global; Leader sees only the session zone, never Global.
- [ ] Money fields are JSON integers; timestamps are `+07:00`; dates are `YYYY-MM-DD`; empty scalars are `null`.
- [ ] `400` uses `errors` with exactly one key and the exact Indonesian message; `500` never leaks SQL or stack traces.
- [ ] No DDL ran on the six legacy tables or the five existing finance tables.
- [ ] `finance_audit_logs` was created only after explicit Backend confirmation.

---

## 16. Frontend do-nots

- Do not send `userId`, `role`, `leaderId`, or an unpermitted `zone` as authority. Send the target id; let the server resolve scope.
- Do not format money before it leaves the API layer. Request/response/audit values stay numeric.
- Do not compute obligation status or remaining balance client-side; render the server values.
- Do not show “verify” / “reject” / “correct” / “void” controls from the stored client role alone; gate on `capabilities` and the row’s `scope`.
- Do not call a Holy Land endpoint that returns a second transaction list per item; the report reads the same transaction rows.
- Do not cache audit rows as mutable state; the log is append-only.
- Do not send `batch` to these Phase 2 actions; it is not part of their filters.

