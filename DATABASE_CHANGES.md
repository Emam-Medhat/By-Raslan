# DATABASE CHANGES — BY RASLAN ERP (Laravel)

**Project:** `byraslan-laravel`
**Database target:** MySQL 8 / MariaDB-compatible
**Date:** 2026-12-23

---

## 1. Current schema state

The schema consists of:
- Laravel default migrations (`database/migrations/`): users, cache, jobs
- 20 module migrations under `app/Modules/*/Database/migrations/` (numbered `2024_01_01_000001` .. `2024_01_01_000027`)
- 6 root-level compatibility migrations (`database/migrations/`, `2026_11_23` .. `2026_12_13`)

Approx. 60 tables including: users, roles, permissions, role_user, role_permission, permission_user, locations, location_user, families, items, item_barcodes, prices, price_log, boxes, stock_moves, transfers, transfer_boxes, crates, trips, trip_crates, trip_boxes, shifts, sales, sale_lines, shift_expenses, cash_transfers, shift_collections, accounts, journal_entries, journal_entry_lines, expense_categories, expenses, suppliers, purchase_orders, po_lines, receipts, receipt_lines, lots, supplier_payments, override_requests, item_specs, item_spec_versions, receipt_checks, receipt_docs, item_routes, prod_orders, prod_steps, settings, customers, online_orders, online_order_lines, online_order_boxes, drivers, customer_addresses, delivery_areas, notifications, push_tokens, audit_log, sales_returns, sales_return_lines, purchase_returns, purchase_return_lines, reservations, reservation_lines, factory_reports, stock_counts, stock_count_items, customer_auth_tokens, customer_otps.

No schema changes are required to close the security fixes made in this session — all fixes are service-layer (PHP) and operate on existing tables.

---

## 2. Changes made in this session

None at the database level. All remediation was implemented in PHP service/controller code:

| Change | Tables affected | Migration required? |
|--------|----------------|---------------------|
| PermissionService::grant() anti-escalation | roles, permissions, role_user, role_permission, permission_user (existing) | NO |
| ExpenseService::decide() self-approval block | expenses (existing) | NO |
| PurchasingService::receivePo() over-receiving control | purchase_orders, po_lines, receipts, receipt_lines, lots, stock_moves, override_requests (existing) | NO |
| PosService::openShift() dead-code removal | shifts (existing) | NO |

---

## 3. Planned database changes (not yet executed)

| # | Change | Reason | Migration | Status |
|---|--------|--------|-----------|--------|
| 1 | Add `BelongsToBranch` global scope on location-owned models | DB-level branch isolation (currently query-level) | New migration adding `location_id` where missing + scopes | NOT STARTED |
| 2 | Add `ON DELETE` behavior audit / RESTRICT on key financial FKs | Referential integrity for posted accounting | Review existing FKs; most already use cascade/nullOnDelete | NOT STARTED |
| 3 | Add check constraints for non-negative monetary columns | Prevent negative balances at DB layer | MySQL 8 check constraints | NOT STARTED |
| 4 | HR/payroll tables (employees, attendance, leave, payroll, salary_components) | HR module | New module migration | BLOCKED (no business rules) |
| 5 | Loyalty/wallet ledger tables | Loyalty module | New module migration | NOT STARTED |

---

## 4. Migration safety rules (applied)

- No destructive migrations.
- No deletion of existing business data.
- All additive migrations use `if (!Schema::hasTable/hasColumn)` guards for idempotency (pattern already established in the codebase).
- Rollback paths are non-destructive where additive columns are involved (production safety).
- Pending migrations awaiting production approval: `2026_12_09_000001_create_customer_auth_tokens_table`, `2026_12_09_000002_create_customer_otps_table`, `2026_12_09_000003_add_parity_fields_to_items_and_families`, `2026_12_13_000001_fix_reservations_schema_columns`.

---

## 5. Integrity notes

- `users.id` is `char(36)` UUID; `permission_user.role_user` reference users via `char(36)` FK.
- Monetary columns use `decimal(12,2)` / `decimal(15,2)`.
- Append-only ledgers: `stock_moves`, `audit_log`, `journal_entry_lines` (never mutated after post).
- Soft deletes are NOT used on transactional tables (shifts, sales, stock_moves, receipts, etc.) — matches append-only design.
- Branch ownership via `location_id` on most transactional tables.
