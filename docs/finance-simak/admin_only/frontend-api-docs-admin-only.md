# Admin & Leader Finance API — Frontend Integration Reference

English reference for the 14 finance actions mounted on `api/admin.php` and `api/leader.php`.
It is distilled from `api-contract.md` and the verified evidence in `implementation-log.md`.

> **Illustrative values:** every JSON example below is shape-accurate but its ids, names, amounts and dates are illustrative unless the text says they were measured. The field names, types, nullability, ordering and messages are the verified contract.

---

## Contents

1. Endpoint Matrix & Role Access Control
2. Global Envelopes, Data Types, Status Normalization & Error Precedence
3. Detailed Specification for All 14 Actions
4. Frontend Integration Checklist & Deterministic Local Verification Reference

---

## 1. Endpoint Matrix & Role Access Control

### 1.1 Transport rules

| Item | Rule |
| ---- | ---- |
| Method / URL | `POST ${VITE_API_BASE_URL}/admin.php` or `POST ${VITE_API_BASE_URL}/leader.php` |
| Body | Pure JSON object `{ "action": "<snake_case>", ...params }` |
| Header | `Content-Type: application/json` only |
| Credentials | `withCredentials: true` (the existing `PHPSESSID` cookie) |
| Query string | Never |
| `Authorization` header | Never |
| Authority fields | Never send `userId`, `leaderId`, `role` or an unpermitted `zone` as authority. Send the target id and let the server resolve the session scope. |
| Client | Reuse `src/utils/admin/api.js` / `src/utils/leader/api.js`; do not add a third axios client. |

### 1.2 The 14-action routing table

| # | Action | `admin.php` | `leader.php` | Notes |
| - | ------ | ----------- | ------------ | ----- |
| 1 | `get_payment_items` | Yes | No | Leader gets `401 Aksi ini hanya dapat diakses oleh admin.` |
| 2 | `create_payment_item` | Yes | No | Same `401` |
| 3 | `update_payment_item` | Yes | No | Same `401` |
| 4 | `set_payment_item_active` | Yes | No | Same `401` |
| 5 | `get_holy_land_payment_report` | Yes | No | Same `401` |
| 6 | `record_jamaah_payment` | Yes | Yes | Leader: target obligation must belong to the session zone |
| 7 | `update_jamaah_payment` | Yes | Yes | Leader: same zone restriction |
| 8 | `verify_jamaah_payment` | Yes | Yes | Leader: same zone restriction |
| 9 | `reject_jamaah_payment` | Yes | Yes | Leader: same zone restriction |
| 10 | `override_obligation_status` | Yes | Yes | Leader: same zone restriction |
| 11 | `record_organization_transaction` | Yes | Yes | Leader: body `zone` ignored, session zone written |
| 12 | `update_organization_transaction` | Yes | Yes | Leader: row must be in the session zone |
| 13 | `void_organization_transaction` | Yes | Yes | Leader: row must be in the session zone |
| 14 | `get_finance_audit_logs` | Yes | Yes | Admin: all zones + Global. Leader: session zone only, never Global |

### 1.3 Server-resolved `capabilities`

Present on every `200`. All nine keys:

| Key | Admin | Leader |
| --- | ----- | ------ |
| `role` | `"admin"` | `"leader"` |
| `canManage` | `true` | `false` |
| `canManagePaymentItems` | `true` | `false` |
| `canViewAllZones` | `true` | `false` |
| `canViewAuditLog` | `true` | `true` |
| `canRecordPayments` | `true` | `true` |
| `canManageOrganizationFinance` | `true` | `true` |
| `canOverrideObligationStatus` | `true` | `true` |
| `writeActionsEnabled` | `true` | `true` |

`canManagePaymentItems` is the only entitlement that separates the roles. Hidden buttons are not authorization: every mutation re-checks role, zone and target ownership in PHP.

### 1.4 `scope`

Present on every `200`:

```json
{ "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false }
```

```json
{ "zone": "F", "batch": "all", "zoneLocked": true, "batchLocked": false }
```

| Caller | Effective scope |
| ------ | --------------- |
| Admin, payment items / Holy Land / audit | `zone: "all"`, both locks `false` |
| Admin, audit or organization write with `zone: "D"` | `zone: "D"`, both locks `false` |
| Leader, every action | session zone, `zoneLocked: true`; body `zone` ignored |
| Leader, audit filter `zone: "global"` or a foreign zone | `400` (not a scope widen) |

`batch` is always `"all"` on these pages; none of them filter by kloter.

---

## 2. Global Envelopes, Data Types, Status Normalization & Error Precedence

### 2.1 JSON envelopes

| Code | `status` | `data` | `errors` | When |
| ---- | -------- | ------ | -------- | ---- |
| `200` | `success` | present, never `null` | absent | Handled |
| `400` | `failed` | absent | exactly one key | Invalid field, malformed JSON, unknown action, missing rate, overpayment |
| `401` | `failed` | absent | absent | No session, wrong role, leader without zone, cross-zone target, admin-only action |
| `500` | `error` | absent | absent | DB / unexpected exception; never leaks SQL or stack traces |

`200`:

```json
{ "status": "success", "message": "Item pembayaran berhasil diperbarui.", "data": {} }
```

`400`:

```json
{ "status": "failed", "message": "Parameter permintaan tidak valid.", "errors": { "amount": "amount harus bilangan bulat positif." } }
```

`401`:

```json
{ "status": "failed", "message": "Sesi login tidak valid, silakan login kembali." }
```

`500`:

```json
{ "status": "error", "message": "Terjadi kesalahan pada server. Silakan coba lagi." }
```

Rules: `message` is Indonesian and safe to render verbatim; never accept `200` with `status: "failed"`; an unknown `action` returns `400` `errors.action` in this contract (the legacy `default` branch still answers `404` only for paths that do not reach the controller).

### 2.2 Data types

| Kind | JSON form | Example |
| ---- | --------- | ------- |
| IDR money | raw integer `number` | `4250000` |
| SAR amount | `number`, max 2 decimals | `869.12` |
| Exchange rate | `number`, max 4 decimals | `4890` |
| Percentage | `number`, 0–100, 1 decimal | `71.9` |
| Date | `YYYY-MM-DD` string | `"2025-05-18"` |
| Timestamp | ISO-8601 with `+07:00` (WIB) | `"2026-12-10T09:15:00+07:00"` |
| Numeric id | `number` | `41` |
| Reference | `string` | `"TRX-20250518-0001"` |
| Boolean | `true` / `false` | `true` |
| Empty list | `[]` | `"items": []` |
| Empty scalar | `null` (never `""`, `"NULL"`, `"-"`) | `"zone": null` |

`isActive` is a JSON boolean, never `0`/`1`. Money is never formatted inside a request, response or audit JSON; format only at render time. `pagination.totalPages` is `0` when `total` is `0`.

### 2.3 Status normalization

Obligation status (`paid` / `partial` / `unpaid`):

- `paidAmount` counts `verified` payment rows only; `pending` and `rejected` never count.
- `remainingAmount = max(amount - paidAmount, 0)`.
- Nothing paid → `unpaid`; below `amount` → `partial`; at/above → `paid`.
- A non-blank `statusNote` is a manual override and wins over recalculation until changed by a later override.

Transaction / cash display status, top-down precedence:

| Order | Condition | Emitted `status` | Counts toward money |
| ----- | --------- | ---------------- | ------------------- |
| 1 | `payment_transactions.status = 'rejected'` or `organization_transactions.status = 'void'` | `cancelled` | No |
| 2 | raw `pending` | `pending` | No |
| 3 | raw `verified` / `posted` + any `correct` audit row | `corrected` | Yes |
| 4 | raw `verified` / `posted` | `posted` | Yes |

`corrected` is derived, never stored in a source enum. A rejected payment or voided organization row is kept forever and never counts.

### 2.4 Error catalogue (verbatim Indonesian)

Every `400` is `{ "status": "failed", "message": "Parameter permintaan tidak valid.", "errors": { "<one key>": "<message>" } }`.

| `errors` key | Exact message |
| ------------ | ------------- |
| `body` | `Body permintaan harus berupa JSON yang valid.` |
| `action` | `action tidak dikenali.` |
| `search` | `search harus berupa teks.` / `search maksimal 100 karakter.` |
| `searchJamaah` | `searchJamaah harus berupa teks.` / `searchJamaah maksimal 100 karakter.` |
| `searchItem` | `searchItem harus berupa teks.` / `searchItem maksimal 100 karakter.` |
| `zone` | `zone harus 'all' atau salah satu dari A, B, C, D, E, F.` |
| `zone` (audit) | `zone harus 'all', 'global', atau salah satu dari A, B, C, D, E, F.` |
| `zone` (Leader audit `global` or foreign) | `zone harus 'all' atau zona Anda sendiri.` |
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

Non-`400` messages:

| Kind | Exact message |
| ---- | ------------- |
| `401` no session | `Sesi login tidak valid, silakan login kembali.` |
| `401` wrong role on `admin.php` | `Endpoint ini hanya dapat diakses oleh admin.` |
| `401` wrong role on `leader.php` | `Endpoint ini hanya dapat diakses oleh leader.` |
| `401` leader without zone | `Akun leader belum memiliki zona yang ditetapkan. Hubungi admin.` |
| `401` cross-zone target | `Anda tidak memiliki akses ke data di luar zona Anda.` |
| `401` admin-only action on `leader.php` | `Aksi ini hanya dapat diakses oleh admin.` |
| `500` generic | `Terjadi kesalahan pada server. Silakan coba lagi.` |

### 2.5 Error precedence (D15)

Exactly one `errors` key is returned. The first offending field wins in this order:

| Stage | Rank | Typical fields |
| ----- | ---- | -------------- |
| Scope | 20 | `zone`, `batch` |
| Target | 30 | `itemId`, `obligationId`, `transactionId` (including not-found and immutable-row errors) |
| Enum | 40 | `category`, `status`, `entityType`, `actionType`, `currency`, `type` |
| Amount | 50 | `amount`, `originalAmount`, `isActive` |
| Rate | 55 | `exchangeRate` |
| Text | 60 | `search`, `searchJamaah`, `searchItem`, `name`, `description`, `note`, `notes`, `method`, `party`, `statusNote` |
| Date | 70 | `startDate`, `endDate`, `paidAt`, `occurredAt` |

A later-stage error never replaces an earlier one. Within one stage, the first field checked wins.

---

## 3. Detailed Specification for All 14 Actions

Common to every action below:

- A `200` always contains `capabilities` (§1.3) and `scope` (§1.4).
- A `400` always contains exactly one `errors` key from §2.4.
- `401` and `500` never contain `data` or `errors`.
- Every mutation returns a numeric `data.auditId` and writes exactly one `finance_audit_logs` row in the same transaction.

---

## Group A — Admin-Only Payment Item Management (`admin.php` only)

### A1. `get_payment_items`

**Mount:** `admin.php`. **Leader:** `401 Aksi ini hanya dapat diakses oleh admin.`

**Purpose:** design 01 list + summary cards + detail modal. One row carries every detail-modal field, so there is no separate detail action.

**Request payload:**

| Field | Type | Default | Accepted | `400` |
| ----- | ---- | ------- | -------- | ----- |
| `search` | string | `""` | trimmed, ≤ 100 chars; matches `name` + `description` literally | `search` |
| `category` | string | `"all"` | `all` \| `pilgrim_payment` \| `holy_land_payment` | `category` |
| `status` | string | `"all"` | `all` \| `active` \| `inactive` | `status` |
| `page` | number | `1` | integer ≥ 1 | `page` |
| `perPage` | number | `8` | integer 5–50 | `perPage` |

```json
{ "action": "get_payment_items", "search": "", "category": "all", "status": "all", "page": 1, "perPage": 8 }
```

**`200` response schema:** `capabilities`, `scope`, `summary { totalItems, activeItems, inactiveItems, categoryCounts { pilgrimPayment, holyLandPayment } }`, `items` (`PaymentItem[]`), `filterOptions { categories, statuses }`, `pagination`.

```json
{
  "status": "success",
  "message": "Daftar item pembayaran berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": { "totalItems": 8, "activeItems": 6, "inactiveItems": 2, "categoryCounts": { "pilgrimPayment": 4, "holyLandPayment": 4 } },
    "items": [
      { "id": 1, "name": "Setoran Awal Porsi Haji", "description": "Setoran awal pendaftaran porsi haji reguler Kemenag.", "category": "pilgrim_payment", "amount": 25000000, "isActive": true, "createdAt": "2025-01-10T00:00:00+07:00", "updatedAt": "2025-01-10T00:00:00+07:00" }
    ],
    "filterOptions": { "categories": ["pilgrim_payment", "holy_land_payment"], "statuses": ["active", "inactive"] },
    "pagination": { "page": 1, "perPage": 8, "total": 8, "totalPages": 1 }
  }
}
```

**Business rules & edge cases:**

- `summary` is unfiltered within the caller scope; `items` and `pagination` follow every filter.
- Inactive items are included under `status: "all"` so an Admin can reactivate them.
- `%`, `_`, `\` in `search` are literal, not SQL wildcards.
- Ordering is `is_active DESC, created_at DESC, id DESC`.
- `filterOptions` has no `all` sentinel.
- A page past the end returns `items: []` with unchanged `total` / `totalPages`.

---

### A2. `create_payment_item`

**Mount:** `admin.php`. **Leader:** `401`.

**Purpose:** design 01 “Tambah Item Pembayaran”. The item is applied to every active Jamaah in the same DB transaction.

**Request payload:**

| Field | Type | Required | Rules | `400` |
| ----- | ---- | -------- | ----- | ----- |
| `name` | string | Yes | trimmed, 1–150 chars | `name` |
| `description` | string | No | ≤ 255 chars; `null` when blank | `description` |
| `category` | enum | Yes | `pilgrim_payment` \| `holy_land_payment` | `category` |
| `amount` | number | Yes | integer ≥ 1 (IDR) | `amount` |

```json
{ "action": "create_payment_item", "name": "Syal SIMAK", "description": "Syal seragam jamaah SIMAK.", "category": "pilgrim_payment", "amount": 150000 }
```

**`200` response schema:** `capabilities`, `scope`, `item` (`PaymentItem`), `assignment { assignedCount, skippedCount }`, `auditId`.

```json
{
  "status": "success",
  "message": "Item pembayaran berhasil dibuat dan diterapkan kepada seluruh jamaah.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "item": { "id": 9, "name": "Syal SIMAK", "description": "Syal seragam jamaah SIMAK.", "category": "pilgrim_payment", "amount": 150000, "isActive": true, "createdAt": "2026-12-10T10:00:00+07:00", "updatedAt": "2026-12-10T10:00:00+07:00" },
    "assignment": { "assignedCount": 148, "skippedCount": 0 },
    "auditId": 201
  }
}
```

**Business rules & edge cases:**

- One transaction: insert item → bulk insert obligations → insert audit → commit. Any failure rolls back all three (verified by fault injection).
- The item is always created active; there is no status toggle on the create form.
- Target set is every `users` row with `role = 'user'`. `amount_idr` is the snapshot, `status = 'unpaid'`, `due_date = null`.
- `ON DUPLICATE KEY UPDATE` protects `uq_user_item`; `skippedCount` reports already-existing rows.
- Jamaah who register after creation are not auto-assigned in Phase 2.

---

### A3. `update_payment_item`

**Mount:** `admin.php`. **Leader:** `401`.

**Purpose:** design 01 edit modal. Only the item definition changes; historical obligations and transactions are preserved.

**Request payload:**

| Field | Type | Required | Rules | `400` |
| ----- | ---- | -------- | ----- | ----- |
| `itemId` | number | Yes | integer ≥ 1; must exist | `itemId`, `itemId` (not found) |
| `name` | string | Yes | trimmed, 1–150 chars | `name` |
| `description` | string | No | ≤ 255 chars | `description` |
| `category` | enum | Yes | `pilgrim_payment` \| `holy_land_payment` | `category` |
| `amount` | number | Yes | integer ≥ 1 | `amount` |

```json
{ "action": "update_payment_item", "itemId": 4, "name": "Syal SIMAK", "description": "Syal seragam jamaah SIMAK.", "category": "pilgrim_payment", "amount": 175000 }
```

**`200` response schema:** `capabilities`, `scope`, `item`, `obligationImpact { updatedCount, preservedCount }`, `auditId`.

```json
{
  "status": "success",
  "message": "Item pembayaran berhasil diperbarui.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "item": { "id": 4, "name": "Syal SIMAK", "description": "Syal seragam jamaah SIMAK.", "category": "pilgrim_payment", "amount": 175000, "isActive": true, "createdAt": "2025-01-10T00:00:00+07:00", "updatedAt": "2026-12-13T09:00:00+07:00" },
    "obligationImpact": { "updatedCount": 0, "preservedCount": 3 },
    "auditId": 205
  }
}
```

**Business rules & edge cases:**

- Writes only `payment_items`. It never rewrites `user_payment_obligations.amount_idr` or `payment_transactions`.
- `updatedCount` is always `0`; `preservedCount` is the number of existing obligations for the item.
- Category changes are allowed; existing transactions resolve their category through the owning item, and the audit keeps before/after.
- The audit `actionType` is `update`, with full before/after snapshots including `amount`.

---

### A4. `set_payment_item_active`

**Mount:** `admin.php`. **Leader:** `401`.

**Purpose:** design 01 deactivate confirmation. Changes `is_active` only.

**Request payload:**

| Field | Type | Required | Rules | `400` |
| ----- | ---- | -------- | ----- | ----- |
| `itemId` | number | Yes | integer ≥ 1 | `itemId`, `itemId` (not found) |
| `isActive` | boolean | Yes | `true` = reactivate, `false` = deactivate | `isActive` |
| `note` | string | No | ≤ 255 chars; audit reason | `note` |

```json
{ "action": "set_payment_item_active", "itemId": 7, "isActive": false, "note": "Item tidak lagi digunakan." }
```

**`200` response schema:** `capabilities`, `scope`, `item`, `auditId`.

```json
{
  "status": "success",
  "message": "Item pembayaran berhasil dinonaktifkan.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "item": { "id": 7, "name": "Akomodasi Tenda Maktab", "description": null, "category": "holy_land_payment", "amount": 3000000, "isActive": false, "createdAt": "2025-03-01T00:00:00+07:00", "updatedAt": "2026-12-13T09:10:00+07:00" },
    "auditId": 207
  }
}
```

**Business rules & edge cases:**

- Deactivate only sets `is_active = 0`; obligations stay payable and visible everywhere.
- Reactivate sets `is_active = 1` and does not backfill obligations for Jamaah who joined while inactive.
- Idempotent (D4): repeating the same state returns `200`, no duplicate audit row, and the existing `auditId`.
- Success message is `Item pembayaran berhasil diaktifkan.` or `Item pembayaran berhasil dinonaktifkan.`
- Audit `actionType` is `deactivate` / `reactivate`; snapshots contain `isActive`.

---

## Group B — Admin-Only Holy Land Payment Report (`admin.php` only)

### B1. `get_holy_land_payment_report`

**Mount:** `admin.php`. **Leader:** `401`.

**Purpose:** design 02. One action returns five summary cards, the obligation-status distribution, the transaction history and the obligation detail table. It reads the same `payment_transactions` / `user_payment_obligations` / `payment_items` rows as Jamaah history; it never creates a report table or a duplicate entry.

**Request payload:**

| Field | Type | Default | Accepted | `400` |
| ----- | ---- | ------- | -------- | ----- |
| `searchJamaah` | string | `""` | trimmed, ≤ 100 chars | `searchJamaah` |
| `searchItem` | string | `""` | trimmed, ≤ 100 chars | `searchItem` |
| `zone` | string | `"all"` | `all` or `A`–`F` | `zone` |
| `status` | string | `"all"` | `all` \| `paid` \| `partial` \| `unpaid` | `status` |
| `startDate` | string | `"all"` | `all` or `YYYY-MM-DD` | `startDate`, `startDate` (range) |
| `endDate` | string | `"all"` | `all` or `YYYY-MM-DD` | `endDate`, `startDate` (range) |
| `page` | number | `1` | integer ≥ 1 | `page` |
| `perPage` | number | `8` | integer 5–50 | `perPage` |
| `obligationPage` | number | `1` | integer ≥ 1 | `obligationPage` |
| `obligationPerPage` | number | `10` | integer 5–50 | `obligationPerPage` |

```json
{ "action": "get_holy_land_payment_report", "searchJamaah": "", "searchItem": "", "zone": "all", "status": "all", "startDate": "all", "endDate": "all", "page": 1, "perPage": 8, "obligationPage": 1, "obligationPerPage": 10 }
```

**`200` response schema:** `capabilities`, `scope`, `summary`, `statusBreakdown`, `transactions`, `obligations`, `pagination`, `obligationPagination`.

| Block | Fields | Filter scope |
| ----- | ------ | ------------ |
| `summary` | `totalObligation`, `totalPaid`, `totalOutstanding`, `paidPercentage`, `jamaahCount`, `transactionCount` | Unfiltered within caller scope |
| `statusBreakdown` | `totalObligations` + `paid`, `partial`, `unpaid`, each `{ count, percentage }` | Same as `summary` |
| `transactions` | `HolyLandTransaction[]`, `paidAt DESC, id DESC` | Follows every filter; dates apply here |
| `obligations` | `HolyLandObligation[]`, `jamaah.fullName ASC, obligationId ASC` | Follows all filters except dates |
| `pagination` | Transaction pagination | — |
| `obligationPagination` | Obligation pagination | — |

```json
{
  "status": "success",
  "message": "Laporan Holy Land Payment berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": { "totalObligation": 685200000, "totalPaid": 492450000, "totalOutstanding": 192750000, "paidPercentage": 71.9, "jamaahCount": 148, "transactionCount": 214 },
    "statusBreakdown": { "totalObligations": 340, "paid": { "count": 198, "percentage": 58.2 }, "partial": { "count": 86, "percentage": 25.3 }, "unpaid": { "count": 56, "percentage": 16.5 } },
    "transactions": [
      { "id": 9001, "referenceNo": "TRX-20250518-0001", "obligationId": 501, "paidAt": "2025-05-18T00:00:00+07:00", "date": "2025-05-18", "jamaah": { "userId": 42, "fullName": "H. Ahmad Fauzi" }, "zone": "A", "paymentItemId": 12, "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah", "category": "holy_land_payment", "amount": 4250000, "currency": "IDR", "originalCurrency": "SAR", "originalAmount": 869.12, "exchangeRate": 4890, "exchangeRateDate": "2025-05-18", "method": "Transfer Bank", "status": "partial", "paymentStatus": "posted", "notes": "Cicilan ke-1 dibayarkan saat peninjauan maktab.", "recordedBy": "Admin SIMAK" }
    ],
    "obligations": [
      { "obligationId": 501, "jamaah": { "userId": 42, "fullName": "H. Ahmad Fauzi" }, "zone": "A", "batch": "14", "paymentItemId": 12, "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah", "amount": 8500000, "paidAmount": 4250000, "remainingAmount": 4250000, "status": "partial", "dueDate": "2025-04-14", "lastPaymentAt": "2025-05-18T00:00:00+07:00" }
    ],
    "pagination": { "page": 1, "perPage": 8, "total": 214, "totalPages": 27 },
    "obligationPagination": { "page": 1, "perPage": 10, "total": 340, "totalPages": 34 }
  }
}
```

**Business rules & edge cases:**

- Base query joins the three existing tables with `pi.category = 'holy_land_payment'`; one row per `pt.id`, never duplicated per obligation or per section.
- `totalPaid` counts `verified` rows only; `totalObligation` sums `upo.amount_idr`; `totalOutstanding = max(total - paid, 0)`.
- `transactionCount` counts rows of any status; `jamaahCount` counts distinct Jamaah with at least one Holy Land obligation.
- `statusBreakdown` is over obligations; percentages are `round(count / totalObligations * 100, 1)`, `0` when empty.
- Inactive items are included; category is the current `payment_items.category`.
- On a transaction row, `status` is the owning obligation status (badge/filter) and `paymentStatus` is the ledger state.
- The “Periode” select maps to `startDate` / `endDate` client-side.
- No batch filter: the report is zone-scoped only.

---

## Group C — Shared Pilgrim Payment & Obligation Mutations (`admin.php` & `leader.php`)

Leader rule for C1–C5: the owning jamaah must be in the session zone, otherwise `401 Anda tidak memiliki akses ke data di luar zona Anda.`

### C1. `record_jamaah_payment`

**Mount:** `admin.php`, `leader.php`.

**Purpose:** record a full or partial pilgrim payment. New rows are `pending`; use C3 to make them count.

**Request payload:**

| Field | Type | Required | Rules | `400` |
| ----- | ---- | -------- | ----- | ----- |
| `obligationId` | number | Yes | integer ≥ 1; must exist | `obligationId`, `obligationId` (not found) |
| `currency` | enum | Yes | `IDR` \| `SAR` | `currency` |
| `amount` | number | Conditional | IDR: required, integer ≥ 1 and ≤ `remainingAmount`. SAR: must be omitted | `amount`, `amount` (overpayment), `amount` (SAR) |
| `originalAmount` | number | Conditional | SAR: required, > 0, max 2 decimals. IDR: must be omitted | `originalAmount` |
| `paidAt` | string | Yes | `YYYY-MM-DD` or ISO-8601; default time `00:00:00+07:00` | `paidAt` |
| `method` | string | No | ≤ 60 chars | `method` |
| `notes` | string | No | ≤ 255 chars | `notes` |
| `note` | string | No | ≤ 255 chars; audit note | `note` |

```json
{ "action": "record_jamaah_payment", "obligationId": 501, "currency": "SAR", "originalAmount": 869.12, "paidAt": "2025-05-18", "method": "Transfer Bank", "notes": "Cicilan ke-1 dibayarkan saat peninjauan maktab." }
```

**`200` response schema:** `capabilities`, `scope`, `transaction`, `obligation` (`ObligationSummary`), `auditId`.

```json
{
  "status": "success",
  "message": "Pembayaran jamaah berhasil dicatat.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "transaction": { "id": 9001, "referenceNo": "TRX-20250518-0001", "obligationId": 501, "userId": 42, "paymentItemId": 12, "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah", "category": "holy_land_payment", "amount": 4250000, "currency": "IDR", "originalCurrency": "SAR", "originalAmount": 869.12, "exchangeRate": 4890, "exchangeRateDate": "2025-05-18", "method": "Transfer Bank", "paidAt": "2025-05-18T00:00:00+07:00", "status": "pending", "notes": "Cicilan ke-1 dibayarkan saat peninjauan maktab.", "recordedBy": "Admin SIMAK" },
    "obligation": { "id": 501, "paymentItemId": 12, "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah", "category": "holy_land_payment", "amount": 8500000, "paidAmount": 0, "remainingAmount": 8500000, "status": "unpaid", "dueDate": "2025-04-14", "lastPaymentAt": null },
    "auditId": 202
  }
}
```

**Business rules & edge cases:**

- IDR: FX fields are `null` and `amount` is the stored IDR credit.
- SAR: `ExchangeRateService` resolves SAR→IDR for the WIB date of `paidAt`; the credit is `round(originalAmount * rate)`. `original_currency`, `original_amount`, `exchange_rate`, `exchange_rate_date` and `amount_idr` are frozen on the transaction; reads never query `exchange_rates` live.
- If no rate snapshot is available, nothing is inserted and the response is `400 errors.exchangeRate`.
- Sending `amount` together with SAR → `400 errors.amount` (`amount harus dikosongkan untuk pembayaran SAR.`).
- `reference_no` is server-generated `TRX-YYYYMMDD-NNNN`.
- The obligation row is locked during the check, so concurrent payments cannot both spend the same verified remaining balance.
- A new `pending` row does not change `paidAmount`, so the returned `obligation` may still show the previous values.
- Pilgrim money never becomes organization income.

---

### C2. `update_jamaah_payment`

**Mount:** `admin.php`, `leader.php`.

**Purpose:** correct an existing payment; the previous and new values are preserved in the audit trail.

**Request payload:**

| Field | Type | Required | Rules | `400` |
| ----- | ---- | -------- | ----- | ----- |
| `transactionId` | number | Yes | integer ≥ 1; must exist | `transactionId`, `transactionId` (not found / rejected) |
| `amount` | number | Conditional | IDR: integer ≥ 1. SAR: omit | `amount` |
| `currency` | enum | No | Defaults to stored; `IDR` \| `SAR` | `currency` |
| `originalAmount` | number | Conditional | Required when resulting currency is SAR | `originalAmount`, `exchangeRate` |
| `paidAt` | string | No | Defaults to stored | `paidAt` |
| `method` | string | No | ≤ 60 chars | `method` |
| `notes` | string | No | ≤ 255 chars | `notes` |
| `note` | string | Yes | Correction reason; ≤ 255 chars | `note` |

```json
{ "action": "update_jamaah_payment", "transactionId": 9001, "amount": 4000000, "paidAt": "2025-05-19", "method": "Transfer Bank", "notes": "Koreksi nominal cicilan.", "note": "Nominal sebelumnya salah input." }
```

**`200` response schema:** `capabilities`, `scope`, `transaction`, `obligation`, `auditId`.

```json
{
  "status": "success",
  "message": "Pembayaran jamaah berhasil diperbarui.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "transaction": { "id": 9001, "referenceNo": "TRX-20250518-0001", "obligationId": 501, "userId": 42, "paymentItemId": 12, "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah", "category": "holy_land_payment", "amount": 4000000, "currency": "IDR", "originalCurrency": null, "originalAmount": null, "exchangeRate": null, "exchangeRateDate": null, "method": "Transfer Bank", "paidAt": "2025-05-19T00:00:00+07:00", "status": "posted", "notes": "Koreksi nominal cicilan.", "recordedBy": "Admin SIMAK" },
    "obligation": { "id": 501, "paymentItemId": 12, "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah", "category": "holy_land_payment", "amount": 8500000, "paidAmount": 4000000, "remainingAmount": 4500000, "status": "partial", "dueDate": "2025-04-14", "lastPaymentAt": "2025-05-19T00:00:00+07:00" },
    "auditId": 203
  }
}
```

**Business rules & edge cases:**

- A `rejected` row is immutable → `400 errors.transactionId` (`Transaksi yang ditolak tidak dapat diubah.`).
- A verified row stays effective; reads emit `corrected` from the `correct` audit row.
- `SAR → SAR` keeps the frozen `exchangeRate` / `exchangeRateDate` and recomputes `amount`.
- `IDR → SAR` needs a fresh snapshot; if unavailable, `400 errors.exchangeRate` and nothing changes.
- `SAR → IDR` requires `amount` and clears the four FX fields.
- The obligation is re-locked and re-derived; a manual override keeps its status while amounts recalculate.
- Audit `actionType` is `correct` with full before/after snapshots.

---

### C3. `verify_jamaah_payment`

**Mount:** `admin.php`, `leader.php`.

**Purpose:** the only action that makes a pending payment count.

**Request payload:**

| Field | Type | Required | Rules | `400` |
| ----- | ---- | -------- | ----- | ----- |
| `transactionId` | number | Yes | integer ≥ 1; must exist | `transactionId`, `transactionId` (not found / rejected verify) |
| `note` | string | No | ≤ 255 chars | `note` |

```json
{ "action": "verify_jamaah_payment", "transactionId": 9001, "note": "Kwitansi fisik diterima." }
```

**`200` response schema:** `capabilities`, `scope`, `transaction`, `obligation`, `auditId`.

```json
{
  "status": "success",
  "message": "Pembayaran jamaah berhasil diverifikasi.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "transaction": { "id": 9001, "referenceNo": "TRX-20250518-0001", "obligationId": 501, "userId": 42, "paymentItemId": 12, "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah", "category": "holy_land_payment", "amount": 4250000, "currency": "IDR", "originalCurrency": "SAR", "originalAmount": 869.12, "exchangeRate": 4890, "exchangeRateDate": "2025-05-18", "method": "Transfer Bank", "paidAt": "2025-05-18T00:00:00+07:00", "status": "posted", "notes": "Cicilan ke-1 dibayarkan saat peninjauan maktab.", "recordedBy": "Admin SIMAK" },
    "obligation": { "id": 501, "paymentItemId": 12, "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah", "category": "holy_land_payment", "amount": 8500000, "paidAmount": 4250000, "remainingAmount": 4250000, "status": "partial", "dueDate": "2025-04-14", "lastPaymentAt": "2025-05-18T00:00:00+07:00" },
    "auditId": 204
  }
}
```

**Business rules & edge cases:**

- Allowed from `pending` only. Verifying `verified` is idempotent (D4): `200`, no new audit row, same `auditId`.
- Verifying `rejected` → `400 errors.transactionId` (`Transaksi yang ditolak tidak dapat diverifikasi.`).
- Sets `payment_transactions.status = 'verified'` and re-derives the obligation (a manual override stays in force).
- Audit `actionType` is `verify`; `beforeValues.status = "pending"`, `afterValues.status = "posted"`.
- Leader zone check applies to the owning obligation.

---

### C4. `reject_jamaah_payment`

**Mount:** `admin.php`, `leader.php`.

**Purpose:** reject a payment without deleting it.

**Request payload:**

| Field | Type | Required | Rules | `400` |
| ----- | ---- | -------- | ----- | ----- |
| `transactionId` | number | Yes | integer ≥ 1 | `transactionId`, `transactionId` (not found) |
| `note` | string | Yes | Reason; ≤ 255 chars | `note` |

```json
{ "action": "reject_jamaah_payment", "transactionId": 9002, "note": "Bukti transfer tidak sesuai." }
```

**`200` response schema:** `capabilities`, `scope`, `transaction`, `obligation`, `auditId`.

```json
{
  "status": "success",
  "message": "Pembayaran jamaah berhasil ditolak.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "transaction": { "id": 9002, "referenceNo": "TRX-20250518-0002", "obligationId": 501, "userId": 42, "paymentItemId": 12, "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah", "category": "holy_land_payment", "amount": 1000000, "currency": "IDR", "originalCurrency": null, "originalAmount": null, "exchangeRate": null, "exchangeRateDate": null, "method": null, "paidAt": "2025-05-18T00:00:00+07:00", "status": "cancelled", "notes": null, "recordedBy": "Admin SIMAK" },
    "obligation": { "id": 501, "paymentItemId": 12, "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah", "category": "holy_land_payment", "amount": 8500000, "paidAmount": 4250000, "remainingAmount": 4250000, "status": "partial", "dueDate": "2025-04-14", "lastPaymentAt": "2025-05-18T00:00:00+07:00" },
    "auditId": 206
  }
}
```

**Business rules & edge cases:**

- Allowed from `pending` or `verified`; rejecting an already rejected row is idempotent.
- Sets `status = 'rejected'`; reads emit `cancelled`. The row stays in history and reports forever.
- The obligation is recalculated from remaining verified rows; a manual override stays in force.
- The required `note` is copied into `finance_audit_logs.note`; audit `actionType` is `reject`.

---

### C5. `override_obligation_status`

**Mount:** `admin.php`, `leader.php`.

**Purpose:** manual status change with a mandatory note.

**Request payload:**

| Field | Type | Required | Rules | `400` |
| ----- | ---- | -------- | ----- | ----- |
| `obligationId` | number | Yes | integer ≥ 1 | `obligationId`, `obligationId` (not found) |
| `status` | enum | Yes | `paid` \| `partial` \| `unpaid` | `status` |
| `statusNote` | string | Yes | trimmed, 1–255 chars | `statusNote` |

```json
{ "action": "override_obligation_status", "obligationId": 501, "status": "paid", "statusNote": "Pelunasan diverifikasi bendahara pusat melalui kwitansi fisik #KW-089" }
```

**`200` response schema:** `capabilities`, `scope`, `obligation`, `auditId`.

```json
{
  "status": "success",
  "message": "Status kewajiban pembayaran berhasil diubah.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "obligation": { "id": 501, "paymentItemId": 12, "paymentItemName": "Akomodasi Tenda Maktab Mina-Arafah", "category": "holy_land_payment", "amount": 8500000, "paidAmount": 4250000, "remainingAmount": 4250000, "status": "paid", "dueDate": "2025-04-14", "lastPaymentAt": "2025-05-18T00:00:00+07:00" },
    "auditId": 208
  }
}
```

**Business rules & edge cases:**

- Writes only `user_payment_obligations.status` and `status_note`; never `amount_idr` or any payment row.
- `paid` with `remainingAmount > 0` is allowed and intentional.
- A non-null `status_note` makes the override authoritative until a later override changes it; recalculation never silently clears it.
- `statusNote` is copied to `finance_audit_logs.note`; audit `actionType` is `manual_override`; snapshots contain `status` + `statusNote`.
- Admin: any zone. Leader: own zone.

---

## Group D — Shared Organization Cash Mutations (`admin.php` & `leader.php`)

### D1. `record_organization_transaction`

**Mount:** `admin.php`, `leader.php`.

**Purpose:** record organizational income/expense. Pilgrim money is never mixed in.

**Request payload:**

| Field | Type | Required | Rules | `400` |
| ----- | ---- | -------- | ----- | ----- |
| `zone` | string | Admin yes; Leader ignored | `A`–`F`; Leader always writes the session zone | `zone` |
| `type` | enum | Yes | `income` \| `expense` | `type` |
| `amount` | number | Yes | integer ≥ 1 (IDR) | `amount` |
| `description` | string | Yes | trimmed, 1–255 chars | `description` |
| `party` | string | No | ≤ 150 chars | `party` |
| `relatedUserId` | number | No | Existing Jamaah in the allowed zone | `relatedUserId`, `relatedUserId` (not found) |
| `occurredAt` | string | Yes | `YYYY-MM-DD` or ISO-8601 | `occurredAt` |
| `notes` | string | No | ≤ 255 chars | `notes` |

```json
{ "action": "record_organization_transaction", "zone": "A", "type": "income", "amount": 6400000, "description": "Donasi operasional sekretariat", "party": "Donatur Operasional", "occurredAt": "2026-12-04", "relatedUserId": null, "notes": null }
```

**`200` response schema:** `capabilities`, `scope`, `transaction` (`OrganizationTransaction`), `auditId`.

```json
{
  "status": "success",
  "message": "Transaksi keuangan organisasi berhasil dicatat.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "A", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "transaction": { "id": 28, "referenceNo": "ORG-20261204-0028", "occurredAt": "2026-12-04T00:00:00+07:00", "date": "2026-12-04", "type": "income", "description": "Donasi operasional sekretariat", "party": "Donatur Operasional", "amount": 6400000, "direction": "in", "relatedJamaah": null, "zone": "A", "status": "posted", "notes": null, "recordedBy": "Admin SIMAK" },
    "auditId": 209
  }
}
```

**Business rules & edge cases:**

- `reference_no` is server-generated `ORG-YYYYMMDD-NNNN`.
- `status` starts as `posted`; there is no pending organization state in Phase 2.
- `direction` is derived: `income → in`, `expense → out`.
- `relatedUserId` may be `null`; when present it must reference a `role = 'user'` row. A Leader may link only a Jamaah in the session zone.
- Leader body `zone` is ignored and the session zone is stored; Admin must name a concrete zone.
- Audit `actionType` is `create`; audit `zone` is the transaction zone (never `null`).
- The mutation and audit insert share one transaction; no balance is stored or cached.

---

### D2. `update_organization_transaction`

**Mount:** `admin.php`, `leader.php`.

**Purpose:** correct an organization record. The row keeps its reference number.

**Request payload:**

| Field | Type | Required | Rules | `400` |
| ----- | ---- | -------- | ----- | ----- |
| `transactionId` | number | Yes | integer ≥ 1; must exist | `transactionId`, `transactionId` (not found / void) |
| `zone` | string | No | Admin may move a row; Leader forced to session zone | `zone` |
| `type` | enum | No | Defaults to stored | `type` |
| `amount` | number | No | Defaults to stored; integer ≥ 1 | `amount` |
| `description` | string | No | 1–255 chars | `description` |
| `party` | string | No | ≤ 150 chars | `party` |
| `relatedUserId` | number \| null | No | `null` clears the link | `relatedUserId`, `relatedUserId` (not found) |
| `occurredAt` | string | No | Defaults to stored | `occurredAt` |
| `notes` | string | No | ≤ 255 chars | `notes` |
| `note` | string | Yes | Correction reason; ≤ 255 chars | `note` |

```json
{ "action": "update_organization_transaction", "transactionId": 24, "amount": 750000, "description": "Konsumsi kegiatan", "note": "Nominal dan keterangan dikoreksi sesuai kwitansi." }
```

**`200` response schema:** `capabilities`, `scope`, `transaction`, `auditId`.

```json
{
  "status": "success",
  "message": "Transaksi keuangan organisasi berhasil diperbarui.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "transaction": { "id": 24, "referenceNo": "ORG-20261201-0024", "occurredAt": "2026-12-01T00:00:00+07:00", "date": "2026-12-01", "type": "expense", "description": "Konsumsi kegiatan", "party": "Katering", "amount": 750000, "direction": "out", "relatedJamaah": null, "zone": "B", "status": "corrected", "notes": null, "recordedBy": "Admin SIMAK" },
    "auditId": 210
  }
}
```

**Business rules & edge cases:**

- `void` rows are immutable → `400 errors.transactionId` (`Transaksi yang dibatalkan tidak dapat diubah.`).
- The source row stays `posted`; reads emit `corrected` and it still counts toward the balance.
- Admin may move a row between zones; a Leader body `zone` cannot move it.
- Audit `actionType` is `correct`; the full snapshot is stored with `afterValues.status = "corrected"`.

---

### D3. `void_organization_transaction`

**Mount:** `admin.php`, `leader.php`.

**Purpose:** cancel an organization record without deleting it.

**Request payload:**

| Field | Type | Required | Rules | `400` |
| ----- | ---- | -------- | ----- | ----- |
| `transactionId` | number | Yes | integer ≥ 1 | `transactionId`, `transactionId` (not found) |
| `note` | string | Yes | Reason; ≤ 255 chars | `note` |

```json
{ "action": "void_organization_transaction", "transactionId": 19, "note": "Transaksi ganda." }
```

**`200` response schema:** `capabilities`, `scope`, `transaction`, `auditId`.

```json
{
  "status": "success",
  "message": "Transaksi keuangan organisasi berhasil dibatalkan.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "transaction": { "id": 19, "referenceNo": "ORG-20261120-0019", "occurredAt": "2026-11-20T00:00:00+07:00", "date": "2026-11-20", "type": "income", "description": "Donasi ganda", "party": null, "amount": 1000000, "direction": "in", "relatedJamaah": null, "zone": "C", "status": "cancelled", "notes": null, "recordedBy": "Admin SIMAK" },
    "auditId": 211
  }
}
```

**Business rules & edge cases:**

- Sets `organization_transactions.status = 'void'`; reads emit `cancelled`. The row stays in history and audit forever.
- Idempotent (D4): voiding an already void row returns `200`, no duplicate audit row, same `auditId`.
- Voided rows are excluded from income, expense, balance and zone summaries.
- Leader zone check applies.
- Audit `actionType` is `void`; `beforeValues.status` is the previous canonical status, `afterValues.status = "cancelled"`.

---

## Group E — Shared Audit Log Read (`admin.php` & `leader.php`)

### E1. `get_finance_audit_logs`

**Mount:** `admin.php` (all zones + Global), `leader.php` (session zone only, never Global).

**Purpose:** design 03 audit log page.

**Request payload:**

| Field | Type | Default | Accepted | `400` |
| ----- | ---- | ------- | -------- | ----- |
| `search` | string | `""` | trimmed, ≤ 100 chars; matches actor name, `reference_no`, entity label, `entity_id` | `search` |
| `zone` | string | `"all"` | Admin: `all` \| `global` \| `A`–`F`. Leader: `all` or own zone | `zone` (audit / leader) |
| `entityType` | string | `"all"` | `all` + the four entity values | `entityType` |
| `actionType` | string | `"all"` | `all` + the nine action values | `actionType` |
| `startDate` | string | `"all"` | `all` or `YYYY-MM-DD` | `startDate`, `startDate` (range) |
| `endDate` | string | `"all"` | `all` or `YYYY-MM-DD` | `endDate`, `startDate` (range) |
| `page` | number | `1` | integer ≥ 1 | `page` |
| `perPage` | number | `10` | integer 5–50 | `perPage` |

```json
{ "action": "get_finance_audit_logs", "search": "", "zone": "all", "entityType": "all", "actionType": "all", "startDate": "all", "endDate": "all", "page": 1, "perPage": 10 }
```

**`200` response schema:** `capabilities`, `scope`, `summary { totalActivities, todayActivities, changeActivities, entityTypeCount }`, `items` (`FinanceAuditLogRow[]`), `filterOptions { zones, entityTypes, actionTypes }`, `pagination`.

```json
{
  "status": "success",
  "message": "Log audit keuangan berhasil diambil.",
  "data": {
    "capabilities": { "role": "admin", "canManage": true, "canManagePaymentItems": true, "canViewAllZones": true, "canViewAuditLog": true, "canRecordPayments": true, "canManageOrganizationFinance": true, "canOverrideObligationStatus": true, "writeActionsEnabled": true },
    "scope": { "zone": "all", "batch": "all", "zoneLocked": false, "batchLocked": false },
    "summary": { "totalActivities": 12, "todayActivities": 3, "changeActivities": 6, "entityTypeCount": 4 },
    "items": [
      { "id": 112, "occurredAt": "2026-12-10T09:15:00+07:00", "date": "2026-12-10", "actor": { "userId": 1, "fullName": "Ahmad Fauzi", "role": "admin" }, "actionType": "update", "actionLabel": "Pembaruan", "entityType": "payment_item", "entityLabel": "Pos Tagihan", "entityId": 4, "referenceNo": "ITM-0004", "zone": null, "zoneLabel": "Global", "beforeValues": { "name": "Syal SIMAK", "amount": 150000, "isActive": true }, "afterValues": { "name": "Syal SIMAK", "amount": 175000, "isActive": true }, "changedKeys": ["amount"], "note": null }
    ],
    "filterOptions": { "zones": ["global", "A", "B", "C", "D", "E", "F"], "entityTypes": ["payment_item", "jamaah_payment", "jamaah_obligation", "organization_transaction"], "actionTypes": ["create", "update", "correct", "manual_override", "deactivate", "reactivate", "verify", "reject", "void"] },
    "pagination": { "page": 1, "perPage": 10, "total": 12, "totalPages": 2 }
  }
}
```

**Business rules & edge cases:**

- Admin sees `A`–`F` plus Global rows (`zone: null`, `zoneLabel: "Global"`). Leader sees only `zone = session zone`, zero Global rows, and `filterOptions.zones` is a single-element array (e.g. `["F"]`).
- Leader `zone: "global"` or a foreign zone → `400 errors.zone` (`zone harus 'all' atau zona Anda sendiri.`). `zone: "all"` is accepted and resolves to the session zone.
- `summary` follows every filter. `todayActivities` counts filtered rows whose WIB date equals the current WIB date. `changeActivities` counts `update`, `correct`, `verify`, `reject`, `manual_override`. `entityTypeCount` is the distinct entity types in the filtered set.
- Ordering is `occurredAt DESC, id DESC`.
- `beforeValues` is `null` only on `create`; every other row has full `beforeValues` and `afterValues` objects, and `changedKeys` is derived (canonical order; `[]` on create or when nothing observable changed).
- Snapshot keys are canonical camelCase (§14.3): `payment_item` (`name`, `description`, `category`, `amount`, `isActive`), `jamaah_payment` (`obligationId`, `userId`, `amount`, `currency`, `originalCurrency`, `originalAmount`, `exchangeRate`, `exchangeRateDate`, `method`, `paidAt`, `status`, `notes`), `jamaah_obligation` (`status`, `statusNote`), `organization_transaction` (`zone`, `type`, `amount`, `description`, `party`, `relatedUserId`, `occurredAt`, `status`, `notes`).
- `referenceNo`: `payment_transactions.reference_no`, `organization_transactions.reference_no`, `ITM-%04d` or `OPB-<year>-%04d`.
- Search is a literal, case-insensitive substring; `%`, `_`, `\` are not wildcards.
- The date range is inclusive on the WIB date.

---

## 4. Frontend Integration Checklist & Deterministic Local Verification Reference

### 4.1 Frontend rules

- Never compute balances, `remainingAmount`, obligation status or badges client-side; render the server values.
- Gate every write button on `capabilities` (and, for payment items, `canManagePaymentItems`), not on a client role.
- Do not cache the audit log as mutable state; it is append-only.
- Send target ids only; never send `userId`, `leaderId`, `role` or an unpermitted `zone` as authority.
- Keep money numeric end-to-end; format only at render time.
- Render `message` verbatim; read `errors` for a `400` and show the single key's message.
- Do not send `batch` to these actions; it is not one of their filters.
- Reuse the existing per-role axios instances with `withCredentials: true`.

### 4.2 Local test accounts and baseline

| Item | Value |
| ---- | ----- |
| Admin account | `users.id = 1`, `role = 'admin'` |
| Leader account | `users.id = 296`, `role = 'leader'`, `zona = 'F'` |
| Jamaah accounts | `users.role = 'user'` (178 rows in the local baseline) |
| Database | `simak_db` on `localhost:3306`, user `root`, empty password |
| Baseline shape | 11 protected tables at their Phase 0.1 checksums; `finance_audit_logs` empty (`0` rows, `AUTO_INCREMENT = 1`) |
| Entrypoints | `http://localhost/simak_api/api/admin.php`, `http://localhost/simak_api/api/leader.php` |

### 4.3 Deterministic verification reference

- `admin.php`: all 14 actions reachable; the 5 admin-only ones also reachable on `leader.php` but answer `401`.
- `leader.php`: 8 shared mutations + audit read resolve the session zone (id 296 → `F`).
- A successful mutation always returns `data.auditId`; a repeated idempotent action returns the same `auditId` and adds no audit row.
- Every `400` has exactly one `errors` key; every `401`/`500` has neither `data` nor `errors`.
- All fenced JSON blocks in this document are validated as JSON.
