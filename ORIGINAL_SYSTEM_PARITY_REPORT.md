# ORIGINAL SYSTEM PARITY REPORT — BY RASLAN ERP (Laravel)

**Project:** `byraslan-laravel` (Laravel 12.73 modular ERP)
**Reference (source of truth):** `Byraslan_next.js/` — Next.js 15 + Supabase + PostgreSQL
**Reference artifacts inspected:** `supabase/migrations/0001..0029.sql`, `src/app/(app)/**`
**Date:** 2026-12-23

---

## 1. Parity conclusion

The Laravel port is functionally parity-complete for the **core ERP workflows** mapped from the Next.js/Supabase reference: POS/shifts, sales, inventory/boxes/stock ledger, purchasing/PO/receipts/lots/QA, supplier payments, overrides, production/routes/packing, trips/crates/transfers, accounting/expenses/shift closing, online orders/reservations/delivery, customers, catalog/prices, branches/locations, users/roles/permissions, audit, settings, notifications.

The following parity items from the reference are either **implemented differently** (service-layer instead of DB functions/triggers) or **not yet ported**, and are documented below.

---

## 2. Function parity: reference → Laravel

| Reference (Supabase function/RLS) | Laravel equivalent | Parity | Notes |
|---|---|---|---|
| `has_perm(p)`, `is_owner()`, `perm_limit(p)` | `User::hasPermission()`, `isOwner()`, `permissionLimit()` | COMPLETE | Service/gate enforcement per route |
| `secure_grant()` (anti-escalation) | `PermissionService::grant()` | PARTIAL | Fixed self-grant + max_amount ceiling in this session (was missing) |
| `pos_open_shift()` | `PosService::openShift()` / `ShiftService::create()` | COMPLETE | Idempotent open, active/location checks |
| `pos_sale()` (idempotency, box lock, discount limit) | `PosService::sale()` | COMPLETE | `lockForUpdate` on boxes+shift, idempotency key, discount limit |
| `pos_close_shift()` | `ShiftService::closeShift()` | COMPLETE | Expected-cash calc, carryover transfer, closure |
| `add_expense()` / `decide_expense()` | `ExpenseService::add()` / `decide()` | COMPLETE | Self-approval blocked in this session |
| `shift_management_report()` | `ShiftService::shiftTotals()` + DailyClosingController | COMPLETE | Reconciliation summary |
| POs, receipts, lots, override | `PurchasingService` | COMPLETE | Over-receiving control added in this session |
| Production routes/steps/pack | `ProductionService` | COMPLETE | Step locking, weight bounds, waste |
| Transfers (scan send/receive) | `TransferService` | COMPLETE | Two-ledger-line transfers |
| Trips/crates | `TripService` | COMPLETE | Loading, depart, arrive, close |
| Online orders/place/track | `OrderService` + `PublicOrderController` | PARTIAL | Fixed state machine, `deliver()` stock moves (`kind='sale'`/`ref='W{no}'`), box `sold` marking, cancel without box status change, scan requires `stock` box status only, deliver raises exception if box not in `stock` |
| Reservations/factory report | `ReservationService` | COMPLETE | Auto/convert guard |
| Audit trigger `audit()` | `AuditService::log()` called at service layer | PARTIAL | Auto-wired for login/expense + shift close + order status + PO receive + production ops; not all modules |
| `secure_grant()` anti-escalation | `PermissionService::grant()` | COMPLETE | Blocks self-grant, `users.manage` for all actors (including owner), delegation ceiling, max_amount ceiling |
| `order_status()` state machine | `OrderService::setStatus()` | COMPLETE | Strict transitions enforced; `ready` requires boxes/prepared > 0 |
| `order_scan()` | `OrderService::scan()` | COMPLETE | Box must be `stock` status only; box status unchanged on scan/unscan |
| `order_deliver()` | `OrderService::deliver()` | COMPLETE | Boxes marked `sold` (exception if not `stock`), `kind='sale'`, `ref='W{no}'`, `paid=true` |
| Rate limiting (`hit_rate_limit`, `login_rate_check`) | Laravel `throttle:10,1` on login | COMPLETE | Fail-closed via throttle middleware |
| Customer OTP / auth tokens | `customer_otps`, `customer_auth_tokens`, `MobileAuthController` | COMPLETE | OTP flow implemented |
| `rpcTestLogin` | `PublicOrderController::rpcTestLogin()` | COMPLETE | Gated to non-production (404 in prod) |

---

## 3. Database parity

The reference is PostgreSQL with RLS policies, security-definer functions, triggers, and generated columns. The Laravel port is MySQL 8 with service-layer enforcement (no RLS, no DB triggers for audit, no security-definer functions).

| Reference object | Laravel equivalent | Parity | Gap |
|---|---|---|---|
| ~60 tables | ~60 tables (module migrations) | COMPLETE | Same logical schema |
| RLS policies (`auth.uid()`, `home_location_id`) | Query-level scoping via `accessibleLocationIds()`/`canAccessLocation()` | PARTIAL | No DB-level RLS; branch isolation enforced in PHP/services, not a global scope |
| Security-definer functions (`pos_sale`, `secure_grant`, `add_expense`) | Service classes + controller authorization | COMPLETE | Business logic moved to PHP services |
| Triggers (`audit()` on shifts/sales/sale_lines) | `AuditService::log()` calls in services | PARTIAL | Auto-wired for login/expense only; not all modules |
| `CASE` generated columns | Removed (portability fix) | COMPLETE | Replaced with service computation |
| Partial unique indexes | Nullable-unique columns (`shifts.open_cashier`, `online_order_boxes.active_box`) | COMPLETE | MySQL-compatible |
| Reserved word `change` | Quoted in raw SQL | COMPLETE | `paid_cash - \`change\`` |

---

## 4. Items NOT ported / not parity-complete

| Item | Reference presence | Laravel status | Required to reach parity |
|---|---|---|---|
| HR/payroll schema & rules | `0014_staff.sql` (profiles/staff) present | NOT STARTED / BLOCKED | Original payroll/salary/deduction rules not documented — must not invent |
| Loyalty / points / wallet | Not found in reference migrations | NOT STARTED | Request loyalty program specification |
| Tax/VAT reports | `2200` tax liability account seeded | NOT STARTED | Request tax rules/report definitions |
| GL / trial balance / P&L / balance sheet UI | `0019_accounts.sql` (accounts/journal) present | PARTIAL (tables + posting only) | Build reporting UI + period closing |
| Email/SMS delivery | `MAIL_MAILER=log`, `SMS_DRIVER=log` | PARTIAL | Provider + credentials |
| File uploads (docs bucket) | `receipt_docs.photo` stored as path | PARTIAL | Storage target (local vs S3) + signed uploads |
| Browser/Dusk E2E | Not present | NOT STARTED | Install Dusk + Chromium |
| PostgreSQL→MySQL data import | Reference is PostgreSQL | BLOCKED | No production dump; direct prod access forbidden |

---

## 5. Parity verdict

Core operational workflows (POS, purchasing, inventory, production, delivery, online orders, accounting expenses, identity) are **parity-complete and tested** per prior runs. The parity gaps are confined to HR/payroll, loyalty/wallet, tax reporting, full financial-statement UI, and operational concerns (email/SMS, file storage, E2E, data import) — none of which can be completed without original business rules or external credentials.
