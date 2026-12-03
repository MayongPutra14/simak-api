

# SIMAK Financial Management Feature
## Product Requirements Document (PRD)

**Document Version:** 2.0  
**Status:** Draft — Updated Requirements  
**Last Updated:** November 30, 2026  
**Product:** SIMAK — Silaturahmi Haji Mandiri Karawang  
**Platform:** Web Application  
**Frontend Stack:** React JS, Vite, Tailwind CSS 4  
**Primary Users:** Admin, Leader, Jamaah

---

## 1. Product Overview

The SIMAK Financial Management feature provides a centralized system for managing pilgrim payment obligations and organizational zone finances.

The feature consists of two separate financial areas:

1. **Pilgrim Payments** — payment obligations assigned to pilgrims, including Pilgrim Payments and Holy Land Payments.
2. **Organizational Zone Finance** — income and expenses recorded for SIMAK’s organizational activities within each zone.

Payments are recorded manually by authorized Admins or Leaders. Pilgrims communicate their payments and provide payment evidence outside SIMAK, such as through WhatsApp or in person. The authorized user records the payment in SIMAK.

The initial release does not include an online payment gateway or payment-proof upload.

For Jamaah, the financial feature consists of three pages: **Financial Dashboard**, **Payment Obligations**, and **Payment History**. The dashboard provides summaries and previews, while the other two pages provide full lists.

Payment obligations are represented as individual items. Each item has its own amount, paid amount, outstanding balance, status, and payment history. Items are not grouped into broader categories such as “Hajj Equipment.”

---

## 2. Business Context

SIMAK is a non-profit community that provides education, training, mentoring, and community support for pilgrims performing Hajj independently.

SIMAK is not a Hajj travel agency and does not sell Hajj travel packages. The financial feature must support transparent administration of pilgrim obligations and organizational funds without combining the two.

The application already has user, role, and zone data. The financial feature must reuse the existing structure rather than creating duplicate user or zone records.

---

## 3. Objectives

- Provide a clear record of each pilgrim’s payment obligations, payments, and outstanding balance.
- Allow Admins to define and manage individual payment items and their amounts.
- Apply newly created payment items to all Jamaah immediately.
- Allow authorized Admins and Leaders to record payments manually.
- Provide financial summaries for each zone and for the organization as a whole.
- Keep pilgrim payments separate from organizational income and expenses.
- Provide a dedicated report for Holy Land Payment items without creating duplicate transactions.
- Preserve transaction and configuration history for accountability.
- Provide Jamaah with a readable, responsive financial interface.

---

## 4. Scope

### 4.1 In Scope

- Individual payment item management.
- Immediate application of newly created items to all Jamaah.
- Payment obligations assigned to Jamaah.
- Full and partial payment recording.
- Automatic calculation of paid amounts and outstanding balances.
- Automatic Paid status when an obligation is fully paid.
- Authorized manual status changes with a required note.
- Payment history for each individual item.
- Organizational zone income and expense records.
- Zone-level and consolidated financial summaries.
- Holy Land Payment reporting.
- SAR-to-IDR and IDR-to-SAR exchange-rate retrieval through Frankfurter API v2.
- Transaction history, audit trail, and preservation of previous values after edits.
- Role-based access and zone restrictions.
- Responsive layouts for desktop and mobile.

### 4.2 Out of Scope for Initial Release

- Online payment gateway.
- Payment-proof upload or verification inside SIMAK.
- USD support.
- Automatic creation of organizational income from pilgrim payments.
- Automatic deduction of pilgrim obligations from organizational donations.
- A separate Holy Land payment engine.
- Fixed categories for organizational income and expenses.
- Individual assignment of newly created payment items to selected Jamaah.

---

## 5. User Roles and Permissions

### 5.1 Admin

Admins have organization-wide access.

Admins can:

- View and manage financial data across all zones.
- View all Jamaah and Leaders.
- Create, update, and deactivate payment items.
- Define payment item names, descriptions, categories, and amounts.
- Apply newly created payment items to all Jamaah immediately.
- Record payments for any Jamaah.
- Record organizational income and expenses for any zone.
- View zone-level and consolidated financial summaries.
- View Holy Land Payment reports.
- Review transaction history and audit logs.

### 5.2 Leader

Leaders have access only to their assigned zone.

Leaders can:

- View Jamaah and financial records within their own zone.
- Record payments for Jamaah in their own zone.
- Record organizational income and expenses for their own zone.
- View financial summaries for their own zone.
- View relevant transaction history.
- View records created by Admins for their zone.

Leaders cannot:

- Access other zones’ financial records.
- Manage organization-wide payment items or amounts.
- View consolidated financial summaries for all zones.
- Manage global payment item definitions.

### 5.3 Jamaah

Jamaah can view their own financial information only.

Jamaah can:

- View their personal financial dashboard.
- View their individual payment obligations.
- View amounts paid and outstanding balances.
- View payment status and personal payment history.
- View payment details for each individual item.

Jamaah cannot:

- Create, edit, or delete payment records.
- Change payment status.
- Manage payment items.
- Access other Jamaah’s financial information.
- Access organizational zone finance records.

---

## 6. Core Financial Concepts

### 6.1 Individual Payment Item

A payment item is an obligation defined by an Admin and applied to Jamaah.

Examples may include:

- Syal
- Sajadah
- Tas

These examples are illustrative, not a fixed list. Each item is an independent obligation and must not be grouped under a broader item category for Jamaah’s payment records.

Each payment item has:

- Name.
- Description or notes.
- Payment category.
- Amount.
- Active or inactive status.
- Applicable Jamaah obligations and payment history.

Each item has its own payment status for each Jamaah.

### 6.2 Payment Item Application

When an Admin creates a new payment item, the item is applied to all Jamaah immediately.

The item is not assigned individually to selected Jamaah, and the Admin does not set a future effective date when creating it.

**Open Decision:** The behavior for Jamaah who join after an item has already been created must be confirmed. The current confirmed rule states that newly created items apply to all Jamaah immediately, but it does not yet define whether future Jamaah automatically receive previously created active items.

### 6.3 Payment Categories

Payment items must support at least these categories:

- **Pilgrim Payment**
- **Holy Land Payment**

Holy Land Payment is a category within Pilgrim Payments. It is not a separate payment system.

A payment item’s category is independent of where the payment is made. A Holy Land Payment item remains categorized as a Holy Land Payment even if the Jamaah pays it in Indonesia.

### 6.4 Payment Transactions

A payment transaction records an amount paid toward a Jamaah’s individual obligation.

A Jamaah may pay an item in multiple installments. Each installment must be recorded as a separate transaction.

The system calculates:

- Total amount paid.
- Remaining balance.
- Payment status.

A transaction must appear in the Jamaah’s payment history and in any applicable report using the same underlying record. The Holy Land report must not create duplicate transactions.

### 6.5 Organizational Zone Finance

Organizational Zone Finance records income and expenses related to SIMAK’s organizational activities.

Examples include infaq, sadaqah, operational funds, and other organizational transactions. These are examples only; users may enter a free-text description rather than selecting from a fixed category list.

Each record must identify:

- Zone.
- Transaction type: income or expense.
- Amount.
- Description.
- Transaction date.
- Source or recipient, where applicable.
- Related Jamaah, if the source or recipient is an existing Jamaah.
- Notes, where applicable.

The system calculates the balance for each zone.

Pilgrim payment transactions and organizational finance transactions must remain separate:

- A pilgrim payment does not automatically create organizational income.
- An organizational donation does not reduce a pilgrim’s payment obligation.

---

## 7. Functional Requirements

### 7.1 Payment Item Management

**FR-01:** Admins can create payment items.

**FR-02:** Admins can define an item’s name, description, category, and amount.

**FR-03:** A newly created payment item must be applied to all Jamaah immediately.

**FR-04:** Payment items must be represented as individual obligations. The system must not combine separate items into a broader grouped obligation.

**FR-05:** Admins can update a payment item’s information.

**FR-06:** The system must preserve historical payment records when an item is updated.

**FR-07:** Admins can deactivate a payment item.

**FR-08:** Deactivating an item must not remove its existing obligations or payment history.

**FR-09:** The system must retain the item’s category so that Holy Land Payment reporting can identify applicable items.

**Open Decision:** The effect of changing an existing item’s amount on already assigned obligations and previous payments must be confirmed. The system must not silently overwrite historical obligations or transaction records.

### 7.2 Payment Recording

**FR-10:** Admins can record payments for any Jamaah.

**FR-11:** Leaders can record payments only for Jamaah in their own zone.

**FR-12:** A payment record must be associated with a Jamaah and an individual payment item.

**FR-13:** The system must support partial payments.

**FR-14:** Each partial payment must be stored as a separate transaction.

**FR-15:** The system calculates the total paid amount and outstanding balance for each item.

**FR-16:** When the amount paid reaches the applicable obligation amount, the system automatically marks the obligation as **Paid**.

**FR-17:** Admins and Leaders may manually change a payment status when necessary. A note explaining the change is required.

**FR-18:** Manual status changes must not erase the calculated payment amount or transaction history.

**FR-19:** Payment records must support notes or descriptions, including explanations of amount changes or special circumstances.

**FR-20:** The application does not process payments or verify payment evidence in the initial release. Admins and Leaders record payments based on information and evidence received outside SIMAK.

### 7.3 Jamaah Financial Dashboard

**FR-21:** Jamaah can view a personal financial dashboard.

**FR-22:** The dashboard must show, at minimum:

- Total payment obligations.
- Total amount paid.
- Total outstanding balance.
- Payment status overview.
- A preview of payment obligations.
- A preview of recent payment transactions.
- SAR–IDR exchange-rate information.

**FR-23:** The dashboard must provide access to the full Payment Obligations page and full Payment History page.

**FR-24:** Jamaah can access only their own financial data.

**FR-25:** The dashboard must present financial summaries clearly and make the remaining obligation easy to identify.

### 7.4 Jamaah Payment Obligations Page

**FR-26:** Jamaah can open a dedicated page showing all their payment obligations.

**FR-27:** Each obligation must be displayed as an individual item, with its own:

- Item name.
- Amount.
- Amount paid.
- Remaining balance.
- Payment status.

**FR-28:** Items must not be grouped under broader categories such as “Hajj Equipment.”

**FR-29:** The page must provide a clear way to return to the Financial Dashboard.

**FR-30:** The page is read-only for Jamaah.

### 7.5 Jamaah Payment History Page

**FR-31:** Jamaah can open a dedicated page showing their full personal payment history.

**FR-32:** Each transaction must clearly identify the related individual payment item.

**FR-33:** Each transaction must show relevant transaction information, including amount, date, and status where applicable.

**FR-34:** The page must provide a clear way to return to the Financial Dashboard.

**FR-35:** The page is read-only for Jamaah.

### 7.6 Organizational Zone Finance

**FR-36:** Admins can record organizational income and expenses for any zone.

**FR-37:** Leaders can record organizational income and expenses only for their own zone.

**FR-38:** Admins and Leaders can record transactions for the same zone. Records created by an Admin for a zone must be visible to that zone’s Leader.

**FR-39:** Organizational income and expense records must support a free-text description rather than requiring a fixed category.

**FR-40:** When a transaction’s source or recipient is an existing Jamaah, the record can be linked to that Jamaah.

**FR-41:** The system calculates the balance for each zone from its recorded income and expenses.

**FR-42:** Admins can view financial summaries for each zone and a consolidated organization-wide summary.

**FR-43:** Leaders can view summaries only for their own zone.

### 7.7 Holy Land Payment Reporting

**FR-44:** Admins can view a dedicated report for payment items categorized as Holy Land Payments.

**FR-45:** The Holy Land report must use the same payment transactions shown in each Jamaah’s payment history.

**FR-46:** The report must not create a second transaction or duplicate financial entry.

**FR-47:** The payment location, such as Indonesia or the Holy Land, is separate from the payment category.

**FR-48:** A Holy Land Payment remains in the Holy Land category regardless of where the payment is made.

### 7.8 Foreign Currency and Exchange Rates

**FR-49:** The initial release supports **IDR and SAR only**.

**FR-50:** USD is excluded from the initial release.

**FR-51:** Frankfurter API v2 is the planned external exchange-rate source.

**FR-52:** The system must support SAR-to-IDR and IDR-to-SAR conversion.

**FR-53:** For a foreign-currency payment, the record must preserve:

- Original amount.
- Original currency.
- Converted IDR amount.
- Exchange rate used.
- Exchange-rate date.

**FR-54:** The exchange rate and converted amount used for a recorded transaction must remain historically stable when newer exchange rates become available.

**FR-55:** The interface should display the original amount and its IDR equivalent, for example: `SAR 20.45 ≈ IDR 100,000`.

**FR-56:** If the exchange-rate service is unavailable, the system must not silently substitute an unverified rate. The transaction should remain incomplete until an authorized and defined fallback process is used.

### 7.9 Transaction Editing and Audit Trail

**FR-57:** Authorized users can correct transaction records according to their role permissions.

**FR-58:** Editing a transaction must preserve the previous values and the updated values in the transaction history or audit log.

**FR-59:** Historical records must not be silently overwritten or deleted.

**FR-60:** The audit log must record relevant actions, including transaction creation, edits, status changes, and payment item changes.

**FR-61:** Audit records must identify the actor, action, affected record, timestamp, and relevant before-and-after values.

**FR-62:** Audit log access must follow role permissions. Admins can review organization-wide audit records; Leaders can review records relevant to their zone.

---

## 8. Business Rules

**BR-01:** Pilgrim payment obligations and organizational zone finance are separate financial records.

**BR-02:** Each individual payment item has an independent status for each applicable Jamaah.

**BR-03:** Newly created payment items apply to all Jamaah immediately.

**BR-04:** Payment items are individual obligations and must not be grouped into broader payment items.

**BR-05:** Partial payments are allowed and are recorded as separate transactions.

**BR-06:** The system calculates the outstanding balance from the applicable obligation amount and recorded payments.

**BR-07:** An obligation becomes Paid automatically when the full applicable amount has been paid.

**BR-08:** A manual status change requires a note and must not erase the calculated payment amount or transaction history.

**BR-09:** Deactivating a payment item must not remove existing obligations or payment history.

**BR-10:** A Holy Land Payment is a category of Pilgrim Payment, not a separate payment system.

**BR-11:** Payment location does not determine payment category.

**BR-12:** A payment transaction appears once in the underlying data, even if it is displayed in multiple reports.

**BR-13:** Organizational donations do not reduce pilgrim payment obligations unless a separate, explicitly defined business process is introduced.

**BR-14:** Pilgrim payments do not automatically create organizational income.

**BR-15:** Exchange-rate values used by a transaction must be retained as historical transaction data.

**BR-16:** Transaction corrections must preserve the before-and-after values.

**BR-17:** Backend authorization must enforce role and zone restrictions.

---

## 9. User Flows

### 9.1 Admin Creates a Payment Item

1. Admin opens Payment Item Management.
2. Admin enters the item name, description, category, and amount.
3. Admin saves the item.
4. The system applies the item to all Jamaah immediately.
5. The item appears as an individual obligation in each Jamaah’s financial information.

### 9.2 Admin Updates a Payment Item

1. Admin opens an existing payment item.
2. Admin updates the item information.
3. The system saves the change.
4. The system preserves previous payment records and relevant history.

**Open Decision:** The exact effect of an amount change on existing obligations and payment balances must be confirmed before implementation.

### 9.3 Admin or Leader Records a Jamaah Payment

1. The authorized user selects a Jamaah.
2. The user selects an individual payment item.
3. The user enters the amount, date, and relevant notes.
4. If applicable, the user enters or confirms the foreign-currency amount and exchange-rate information.
5. The system records the transaction.
6. The system recalculates the paid amount, remaining balance, and status.
7. The transaction appears in the Jamaah’s payment history and any applicable report.

### 9.4 Leader Records Organizational Income or Expense

1. Leader opens the finance page for their zone.
2. Leader selects income or expense.
3. Leader enters the amount, date, description, and source or recipient.
4. Leader optionally links an existing Jamaah.
5. The system saves the record and recalculates the zone balance.
6. The record is visible to authorized users for that zone.

### 9.5 Jamaah Views Financial Information

1. Jamaah opens the Keuangan menu.
2. The sidebar expands to show the financial submenu.
3. Jamaah selects Financial Dashboard.
4. The system displays the Jamaah’s financial summaries, obligation preview, recent payment history, and SAR–IDR exchange-rate information.
5. Jamaah selects Payment Obligations to view all individual obligations, or Payment History to view all personal transactions.
6. Jamaah cannot edit or record financial data.

---

## 10. Information Architecture

### 10.1 Navigation Behavior

The financial feature uses the existing SIMAK sidebar navigation.

- **Keuangan** is a main sidebar menu item.
- Clicking Keuangan expands a dropdown submenu within the sidebar.
- The submenu is not a popover.
- Selecting a submenu item navigates to the selected page and closes the sidebar.
- The navigation behavior should be consistent with the existing Doa menu pattern.
- The submenu must show only pages authorized for the current role.
- Backend authorization remains mandatory; hiding a menu item is not sufficient access control.

### 10.2 Admin

- Financial Overview
- Pilgrim Payments
- Payment Item Management
- Organizational Zone Finance
- Zone Financial Summary
- Consolidated Financial Summary
- Holy Land Payment Report
- Transaction History
- Audit Log

### 10.3 Leader

- Zone Financial Overview
- Pilgrim Payments
- Organizational Zone Finance
- Zone Financial Summary
- Relevant Transaction History

### 10.4 Jamaah

The Jamaah financial section contains exactly three pages:

1. **Financial Dashboard** — the default page when Jamaah opens Keuangan.
2. **Payment Obligations** — the full list of individual payment obligations.
3. **Payment History** — the full personal payment transaction history.

The Payment Obligations and Payment History pages are accessible from the Financial Dashboard through clear “View Details” links or equivalent navigation controls.

There is no separate Payment Component Detail page.

---

## 11. UI/UX Requirements

### 11.1 General

- Use a clear, professional, and approachable financial dashboard.
- Retain the existing SIMAK visual identity and sea-green palette.
- Use a comfortable light interface; dark mode is not required.
- Avoid excessive white space or overly bright surfaces.
- Prioritize readability for Jamaah of varied ages and levels of digital familiarity.
- Use clear labels, readable typography, and recognizable controls.
- Provide responsive layouts for desktop and mobile.
- Visually distinguish pilgrim obligations from organizational zone finance.
- Show paid, outstanding, and total amounts clearly.
- Use payment status labels that combine color, icon, and text.
- Provide clear confirmation and validation messages for financial actions.

### 11.2 Jamaah Financial Dashboard

- Make **Remaining Balance / Outstanding Obligations** the most prominent financial summary.
- Show Total Obligations and Total Paid as supporting summaries.
- Include a preview of individual obligations.
- Include a preview of recent payment transactions.
- Provide clear links to the full Payment Obligations and Payment History pages.
- Display a SAR–IDR exchange-rate summary.
- Do not provide payment recording or editing controls to Jamaah.

### 11.3 Payment Obligations

- Use a table layout on desktop.
- Use readable cards on mobile.
- Show each item independently, including its amount, paid amount, remaining balance, and status.
- Do not group individual items into broader categories.
- Make the payment status understandable through text, icon, and color.

### 11.4 Payment History

- Use a simple, responsive, informative transaction list.
- Ensure each transaction clearly identifies the related individual item.
- Present transaction details in a format that remains readable on mobile.
- Do not duplicate transactions when displaying Holy Land Payment records in a report.

### 11.5 Admin and Leader Financial Interfaces

- Provide clear distinctions between pilgrim payments and organizational zone finance.
- Make the selected zone visible where relevant.
- Provide appropriate transaction history and correction details to authorized users.
- Prevent users from accessing actions or records outside their role and zone permissions.

---

## 12. Data Requirements

The implementation must reuse the existing SIMAK user and zone structure.

Existing relevant tables include:

- `users`
- `keberangkatan`
- `events`
- `attendances`
- `app_settings`
- `landing_sections`

The `users` table already contains user identity, role, and zone information. The financial feature must reference existing users and zones rather than creating duplicate records.

The financial data model must support, at minimum:

- Payment item definitions.
- Individual Jamaah payment obligations.
- Pilgrim payment transactions.
- Organizational zone income and expense transactions.
- Exchange-rate data used by foreign-currency transactions.
- Transaction change history and audit records.

Exact table names, columns, relationships, constraints, and migration strategy are implementation details to be finalized during technical design.

The data model must support individual payment items without requiring broader category grouping. It must also preserve the relationship between each Jamaah, each obligation, and its payment transactions.

---

## 13. Technical Context

- Frontend: React JS.
- Build tool: Vite.
- Styling: Tailwind CSS 4.
- Existing user roles: `admin`, `user`, `leader`.
- Existing zones: A–F.
- Reuse the existing authentication and authorization model.
- Enforce role and zone restrictions in the backend, not only in the UI.
- Use Frankfurter API v2 as the planned exchange-rate source for SAR and IDR.
- Do not include USD in the initial release.

---

## 14. Acceptance Criteria

The feature is acceptable when:

1. Admins can create and manage individual payment items.
2. Newly created payment items are applied to all Jamaah immediately.
3. Payment items appear as individual obligations and are not grouped into broader items.
4. Updating an item preserves relevant historical payment records.
5. Deactivating an item does not remove existing obligations or payment history.
6. Admins and Leaders can record full and partial payments within their permissions.
7. The system calculates paid amounts and outstanding balances correctly for each item.
8. An obligation becomes Paid automatically when fully paid.
9. Manual status changes require a note and preserve calculated amounts and transaction history.
10. Jamaah can view only their own obligations and payment history.
11. Jamaah have exactly three financial pages: Financial Dashboard, Payment Obligations, and Payment History.
12. The Financial Dashboard is the default page when Jamaah opens Keuangan.
13. Payment Obligations and Payment History provide full details accessible from the dashboard.
14. Admins and Leaders can record organizational income and expenses for permitted zones.
15. Zone balances and consolidated summaries are calculated correctly.
16. Pilgrim payments and organizational finance remain separate.
17. Holy Land reporting uses the same underlying payment transactions without duplication.
18. SAR and IDR transactions preserve the original amount, exchange rate, rate date, and IDR equivalent.
19. USD is not available in the initial release.
20. Transaction edits preserve before-and-after values.
21. Relevant financial actions are recorded in an audit log.
22. Backend authorization prevents access outside the user’s permitted role and zone.
23. The Keuangan sidebar submenu follows the agreed dropdown behavior and displays only role-authorized pages.
24. The Jamaah interface is responsive and readable on desktop and mobile.

---

## 15. Confirmed Decisions

The following decisions have been confirmed:

- A payment becomes Paid automatically when the full applicable obligation has been paid.
- Newly created payment items apply to all Jamaah immediately.
- Payment items are individual obligations, not grouped under broader categories.
- The Jamaah financial area contains three pages: Financial Dashboard, Payment Obligations, and Payment History.
- The Financial Dashboard is the default Jamaah page when opening Keuangan.
- Payment Obligations and Payment History are detailed pages accessible from the dashboard.
- There is no separate Payment Component Detail page.
- The Keuangan menu uses a dropdown submenu within the existing sidebar, not a popover.
- Selecting a submenu item navigates to the selected page and closes the sidebar.
- The dashboard highlights the remaining obligation and includes total obligations and total paid.
- Obligations use a desktop table and mobile cards.
- Payment status uses color, icon, and text.
- The dashboard includes a SAR–IDR exchange-rate summary.
- Jamaah financial pages are read-only.
- Frankfurter API v2 is the planned exchange-rate source.
- The initial supported currencies are IDR and SAR. USD is excluded.
- Transaction edits preserve historical values rather than silently overwriting them.
- Manual payment-status changes require a note.
- Holy Land Payments are a category within Pilgrim Payments.
- Payment location is independent of payment category.
- A single transaction may appear in relevant views and reports without being duplicated.
- Organizational finance and pilgrim payments remain separate.
- Backend authorization enforces role and zone restrictions.

---

## 16. Open Decisions

The following decisions remain unresolved and must be confirmed before the affected behavior is implemented.

### 16.1 Updating an Existing Payment Item’s Amount

When an Admin changes the amount of an existing item:

- Does the new amount apply to all Jamaah, including Jamaah who already have an obligation for that item?
- Does it apply only to future obligations?
- How should the system handle Jamaah who have already paid the previous amount?
- Should the previous amount and obligation remain visible as historical records?

The system must not silently overwrite historical obligations or payment records.

### 16.2 Jamaah Who Join After an Item Is Created

The confirmed rule is that a newly created item applies to all Jamaah immediately.

It remains to be confirmed whether a Jamaah who joins after an item has been created automatically receives all currently active items.

### 16.3 Deactivating or Removing an Item

The previous PRD specifies deactivation rather than deletion, preserving existing obligations and history. This remains the intended behavior unless changed.

The exact UI behavior for inactive items and whether Admins may permanently delete an item with no obligations must be finalized during technical design.

### 16.4 Manual Status Override

The system supports manual status changes with a required note. The detailed behavior when a manual status conflicts with the calculated outstanding balance remains to be specified.

### 16.5 Exchange-Rate Fallback

The system must not silently use an unverified rate if Frankfurter is unavailable. The authorized fallback process remains to be defined.

### 16.6 Technical Design Details

The following are implementation details rather than confirmed business requirements:

- Exact database schema and migration plan.
- Exact exchange-rate refresh and caching strategy.
- Transaction correction permissions and whether approval is required for particular changes.
- Audit-log retention and detailed visibility rules.
- Exact page layouts and component-level UI specifications.

---

## 17. Document Usage

This PRD defines the updated business requirements for the SIMAK Financial Management feature.

It can be used as the source document for generating Google Stitch design prompts and for planning implementation with OpenCode.

UI design and implementation must not introduce behavior that conflicts with the confirmed business rules in this document. Requirements marked as Open Decisions must not be treated as finalized until confirmed.

