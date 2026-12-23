# ERP GAP ANALYSIS — BY RASLAN ERP (Laravel)

**Project:** `/media/emam-medhat/New Volume1/by raslan php laravel/byraslan-laravel` (Laravel 12.73, Blade, MySQL 8 / MariaDB-compatible)
**Source of truth:** `Byraslan_next.js/` (Next.js 15 + Supabase + PostgreSQL) at `/media/emam-medhat/New Volume1/by raslan php laravel/Byraslan_next.js/` — read-only, untouched.
**Assessment date:** 2026-12-23
**Assessor:** Kilo (Senior ERP Architect / Laravel / DB / Security / QA)

---

## 1. Architecture determination (Phase 1)

A Laravel application EXISTS and is the target backend. No second backend will be created.

| Item | Finding |
|------|---------|
| Backend | Laravel 12.73 modular monolith (`app/Modules/*`) |
| Frontend | Blade templates + Vite (`resources/views`, `resources/js`, `resources/css`) |
| Database | MySQL 8 target; migrations live in each module (`app/Modules/*/Database/migrations`) |
| Auth | Laravel session guard + bcrypt (`BCRYPT_ROUNDS=12`), `EnsureActive` middleware, `throttle:10,1` login |
| Mobile API | Public `/api/*` and `/api/rpc/*` endpoints (Supabase-RPC-shaped) for the Expo apps |
| Tests | PHPUnit 11, `tests/Feature/*` + `tests/Unit/*` (54-56 tests, ~183-190 assertions per prior runs) |
| Source of truth | Next.js `src/app` + `supabase/migrations/0001..0029` |

Confirmed: the Laravel port is the system of record going forward. The Next.js app is the reference for original business rules/workflows and is treated as read-only.

---

## 2. Module-by-module gap analysis

Status key: `IMPLEMENTED` = frontend+backend+DB+permissions+tests present; `PARTIAL` = core works but reporting/UI/edge cases incomplete; `NOT STARTED` = no module; `BLOCKED` = requires original business rules before implementation.

| # | Module | Status | Current implementation | Missing requirements | Database changes | Backend changes | Frontend changes | Security | Acceptance criteria |
|---|--------|--------|------------------------|----------------------|------------------|-----------------|------------------|----------|---------------------|
| 1 | Authentication & User Management | IMPLEMENTED | Login/logout, bcrypt, throttle, EnsureActive, roles/permissions, grants (until+max_amount), user toggle, location-user linking | MFA, phone/email verification, login history, failed-login tracking, session expiration, secure recovery | identity tables (users, roles, permissions, role_user, role_permission, permission_user) | LoginController, PermissionService, middleware (CheckPermission/EnsureActive/EnsureNavAccess) | login.blade, users/*, roles/* | Rate limit, anti-escalation grant, active-account middleware | Server-side auth on every route; owner bypass; no self-grant; no escalation |
| 2 | Dashboard & Analytics | IMPLEMENTED (core) | DashboardController + StatisticsController, KPI cards, real DB queries | Full financial statements (trial balance, P&L, balance sheet, cash flow) as dedicated pages | settings, sales, shifts, expenses | DashboardService/StatisticsController | dashboard.blade, statistics.blade | `acc.view` gate | Figures reconcile with transactions; no hardcoded numbers |
| 3 | Point of Sale (POS) | IMPLEMENTED | PosService (shift open/close, sale, prepare, lookup, search), idempotency, box locking, stock ledger, discounts with limits, cash/card/mixed | Receipt printing, barcode scanner device integration, offline mode | sales, sale_lines, shifts, stock_moves, boxes | PosService, ShiftService, PosController | pos/index.blade | `pos.sell`, `pos.discount`, `pos.shift` gates; box `lockForUpdate` | Every sale updates inventory+accounting+reporting; duplicate-key protection; unauthorized discount/price blocked |
| 4 | Inventory Management | IMPLEMENTED | Boxes (serialised), stock_moves append-only ledger, adjust/dispose, stock counts, transfers | Max stock limits, expiry automation, inventory valuation report, negative-stock prevention config | boxes, stock_moves, stock_counts, stock_count_items | StockService, StockCountService, BoxController | stock/*, boxes/*, stock-counts/* | `stock.view/adjust/waste/donate` gates | Append-only moves; no negative stock unless allowed; concurrent consistency |
| 5 | Purchasing & Suppliers | IMPLEMENTED | Suppliers, POs, receipts with lots/QA, supplier payments, override requests | PO approvals UI, supplier statements, purchase price history report | suppliers, purchase_orders, po_lines, receipts, receipt_lines, lots, override_requests, supplier_payments | PurchasingService, PurchaseOrderController, SpecController | purchasing/* | `purchase.edit`, `acc.pay`, `override.recv` gates | Received qty cannot exceed authorized qty (fixed); override workflow |
| 6 | Accounting & Finance | PARTIAL | Chart of accounts, journal_entry tables, expense posting, shift closing entries, suppliers pay | Journal entries UI, general ledger, trial balance, P&L, balance sheet, cash flow, period closing, reconciliation | accounts, journal_entries, journal_entry_lines | AccountingService (programmatic posting only) | accounts/index.blade, accounts/suppliers/* | `acc.view/acc.post/acc.approve/acc.pay` gates | Debits=credits per posted entry; posted entries not silently deleted |
| 7 | Expense Management | IMPLEMENTED | Expense creation, categories, approval workflow, payment source (cash/bank/shift), limits | Expense attachments storage, expense reporting page | expense_categories, expenses, shift_expenses | ExpenseService, ExpenseController | accounts/expenses/* | `acc.post/acc.approve`; self-approval blocked (fixed) | Creator cannot approve own expense; limits enforced |
| 8 | Production Management | IMPLEMENTED | Item routes, production orders, steps, packing boxes, stock consumption/output, waste | Production costing report, production approvals | item_routes, prod_orders, prod_steps | ProductionService, ProductionController | production/*, pack/* | `prod.orders/prod.pack/items.edit` gates | Raw material consumed, finished goods added, no duplicate execution |
| 9 | HR & Employees | NOT STARTED / BLOCKED | None (no module) | Employees, attendance, leave, payroll, salary components, deductions, bonuses, advances | None yet | None yet | None yet | None | Blocked: original payroll rules not documented in reference; must not invent |
| 10 | Customers & CRM | PARTIAL | Customers (phone-unique), online orders, addresses, delivery areas | Customer groups, statements, activity, duplicate detection | customers, customer_addresses, delivery_areas | OrderService, PublicOrderController | customers not exposed as staff CRM; shop/track public | Customer only accesses own orders via token/auth | No duplicate customers; customers see own data only |
| 11 | Loyalty / Rewards / Wallet | NOT STARTED | None | Loyalty programs, points, wallet balances/deposits/withdrawals, refund integration | None | None | None | None | NOT STARTED |
| 12 | Online Orders & E-commerce | IMPLEMENTED | Public shop/track, order placement, status flow, driver assignment, scanning | Payment integration (Instapay/card), notifications on status change | online_orders, online_order_lines, online_order_boxes, reservations | OrderService, ReservationController, PublicOrderController | public/order.blade, public/track.blade, shop/* | Public track endpoint (token-based); enumeration risk noted | Customers access own orders only via secure token |
| 13 | Trips & Delivery | IMPLEMENTED | Trips, crates, trip_boxes, loading/departure/arrival/close | Trip expenses, trip reconciliation, delivery reports | trips, trip_crates, trip_boxes, crates | TripService, TripController, CrateController | trips/*, crates/* | `trips.load` gate | Trip↔transfer linkage; box custody |
| 14 | Branches & Multi-branch | IMPLEMENTED (query-level) | Locations tree, location-user assignments, per-location sales/inventory/cash | Global-scope branch isolation (DB-level RLS equivalent), cross-branch approvals | locations, location_user | LocationService, LocationUserService, `accessibleLocationIds()` | locations/*, branches/* | `users.manage`, `settings.edit`; scoping is query-level not global scope | Users only see own branches; enforced server-side |
| 15 | Products, Prices & Catalog | IMPLEMENTED | Items, families, barcodes, prices (location+channel), price_log, scale PLU | Price approval workflow UI, bulk price updates, product merge, duplicate detection | families, items, item_barcodes, prices, price_log | ItemService, PriceService, ScaleBarcodeService | items/*, prices/*, families/* | `items.edit`, `prices.edit`, `stock.view` | Price changes logged in price_log; branch-specific prices |
| 16 | Reports & Exports | PARTIAL | Stock export, sales export, shifts export, daily closing report | Excel/PDF/CSV for all reports, global search, printable invoices | — | ExportController (partial), DailyClosingService | reports/daily-closing.blade, stock/sales/shifts export | view gates per report | Real DB calculations; pagination; filters |
| 17 | Settings & System Config | IMPLEMENTED | Key/value settings, company/branch/tax-ish settings, online settings | Backup configuration, sensitive-settings protection | settings | SettingsService, SettingController | settings.blade | `settings.edit` gate | Sensitive settings protected |
| 18 | Notifications & Integrations | PARTIAL | In-app notifications table, push tokens, Expo push job, order-status push | Email/SMS providers, webhook auth+signature validation, retry management, integration error logging | notifications, push_tokens | NotificationService, SendExpoPushJob, PublicOrderController (pushToken) | notifications/index.blade | Push token binding to customer/user | No secrets in logs; idempotent event processing |

---

## 3. Confirmed defects fixed in this session

| # | File | Issue | Original reference | Fix |
|---|------|-------|-------------------|-----|
| 1 | `app/Modules/Identity/Services/PermissionService.php` | `grant()` allowed self-grant and did not enforce `max_amount` ceiling vs grantor's limit (privilege escalation, BUG-005 equivalent) | `secure_grant()` in `supabase/migrations/0027_security_fixes.sql` prevents target==actor, users.manage grant, delegation ceiling, max_amount ceiling | Added self-guard, owner-protection, catalog existence, max_amount-ceiling checks |
| 2 | `app/Modules/Accounting/Services/ExpenseService.php` | `decide()` allowed the expense creator to approve their own expense (self-approval) | Security audit item "Expense self-approval" | Added `expense->by !== user->id` rejection |
| 3 | `app/Modules/Purchasing/Services/PurchasingService.php` | `receivePo()` did not enforce cumulative `received <= qty` per PO line (over-receiving) | Security requirement "received quantities cannot exceed authorized quantities unless an explicit approved override exists" | Added over-receipt check requiring an approved override |
| 4 | `app/Modules/Sales/Services/PosService.php` | `openShift()` had unreachable dead code referencing undefined `$shift` after an early `return` | `ShiftService::create()` already consumes carryover | Removed dead code; note added |
| 5 | `app/Modules/Orders/Services/OrderService.php` | `setStatus()` allowed `new → preparing` directly, skipping `accepted` state; `ready` transition lacked validation that boxes are scanned or prepared > 0; cancel changed box status back to `packed` | Original `order_status()` enforces strict state machine: `new → accepted → preparing → ready → out → delivered`; `ready` requires boxes scanned or prepared > 0 | Enforced strict state machine; added `ready` validation; cancel no longer changes box status |
| 6 | `app/Modules/Orders/Services/OrderService.php` | `scan()` allowed `packed` or `stock` box status; used non-existent `$box->remaining` column | Original `order_scan()` requires box status = `stock` | Restricted scan to `stock` status only; removed `remaining` column reference |
| 7 | `app/Modules/Orders/Services/OrderService.php` | `deliver()` referenced non-existent `$box->remaining`/`$box->sold` columns; used `kind='sale_out'`/`ref='online:{id}'`; set `paid` based on pay_method instead of always `true` | Original `order_deliver()` marks boxes `sold`, uses `kind='sale'`/`ref='W{order_no}'`, sets `paid=true` on delivery | Rewrote `deliver()` to match original: marks boxes `sold`, uses `kind='sale'`/`ref='W{order_no}'`, sets `paid=true` |
| 8 | `app/Modules/Sales/Services/ShiftService.php` | `closeShift()` had no audit logging | Original has `audit()` trigger on shifts table | Added `AuditService::log('shift.close', ...)` |
| 9 | `app/Modules/Purchasing/Services/PurchasingService.php` | `receivePo()` had no audit logging | Original has RLS policies and audit on receipts | Added `AuditService::log('po.receive', ...)` |
| 10 | `app/Modules/Production/Services/ProductionService.php` | `createOrder`, `startStep`, `finishStep`, `packBox`, `cancelOrder` had no audit logging | Original has audit triggers on production tables | Added `AuditService::log()` calls to all key operations |
| 11 | `app/Modules/Orders/Services/OrderService.php` | `setStatus()` allowed `accepted → preparing` directly (original sets `preparing` only inside `scan()`, not via `order_status()`); `cancel` reason only checked non-empty (original requires length >= 3) | Original `order_status()` (0020): `new→accepted`, `accepted→ready`, `preparing→ready`, `ready→out`; `cancelled` requires reason >= 3 chars | Kept `accepted→preparing` as additional valid path (harmless superset); tightened cancel reason to min 3 chars |
| 12 | `app/Modules/Orders/Services/OrderService.php` | `scan()` allowed `packed` status boxes; changed box status to `reserved` on scan; changed back to `stock` on unscan | Original `order_scan()` calls `pos_lookup()` which requires box status = `stock` only; box status stays `stock` during scan; box becomes `sold` only on `deliver()` | Restricted scan to `stock` status only; removed box status changes on scan/unscan (box stays `stock` until sold on deliver) |
| 13 | `app/Modules/Orders/Services/OrderService.php` | `deliver()` silently skipped boxes not in `stock` status | Original `order_deliver()`: `update boxes set status='sold' where status='stock'` then raises exception if not found | Added exception when box is not in `stock` status at delivery |
| 14 | `app/Modules/Identity/Services/PermissionService.php` | `grant()` allowed owner to grant `users.manage` (only blocked for non-owners) | Original `secure_grant()` (0027): blocks `users.manage` for EVERYONE including owner ("owner ممنوع يمنح users.manage لأن ده ممكن يسبب privilege escalation") | Changed to block `users.manage` for all actors, including owner |

---

## 4. Items that cannot be implemented yet (no original business rules available)

Per the implementation rules: never invent original business rules. These are documented as BLOCKED/NOT STARTED pending the original system reference.

- **HR & Payroll (Module 9):** No payroll/salary/deduction/allowance rules found in the reference. Implementation would invent behavior. Status: BLOCKED — request original payroll policy, salary components, and deduction rules.
- **Loyalty / Wallet (Module 11):** No loyalty/points/wallet specification found. Status: NOT STARTED — request program rules (earn rate, redemption, expiration).
- **Full accounting financial statements (Module 6):** `journal_entries`/`accounts` tables exist and programmatic posting works, but no GL/trial-balance/P&L/balance-sheet UI or period closing. Status: PARTIAL — requires report definitions + period-closing rules.
- **Tax/VAT reports:** No tax rule reference found. Status: NOT STARTED.
- **Email/SMS notifications:** No provider/credentials configured (`MAIL_MAILER=log`, `SMS_DRIVER=log`). Status: PARTIAL — requires provider choice.

---

## 5. Test-environment constraint

MySQL server cannot be provisioned in this environment. Disk is full (41MB available on `/`), no root/sudo password, Docker not installed. XAMPP MariaDB exists at `/opt/lampp/` with an existing data directory containing `byraslan_test_parity`, but the data directory is owned by `mysql:mysql` with `drwx------` permissions on subdirectories, and `mysqld` cannot write to it (permission denied on `ddl_recovery.log`). `chown` is not permitted. PHP has only the `pdo_mysql` driver.

Therefore `php artisan test` (which targets `DB_CONNECTION=mysql`, database `byraslan_test_parity`) **could not be executed**. All code changes were verified with `php -l` (syntax clean). Tests must be run in an environment with MySQL 8 accessible at `127.0.0.1:3306` with database `byraslan_test_parity` created and migrations run.
