# IMPLEMENTATION PLAN — BY RASLAN ERP (Laravel)

**Project:** `byraslan-laravel` (Laravel 12.73 modular ERP)
**Approach:** Incremental, stage-gated execution against the existing Laravel modular architecture. No rewrite, no second backend.
**Date:** 2026-12-23

---

## 1. Implementation approach

- Target backend = existing Laravel 12 application (`app/Modules/*`). The Next.js/Supabase app is the read-only source of truth for business rules.
- Preserve all working functionality. Do not create placeholder pages, fake API responses, or hardcoded statistics.
- Business logic stays in module `Services`; controllers handle HTTP only; database transactions + row locking for multi-step financial/inventory operations.
- Authorization enforced server-side via `perm:` middleware + service checks; never trust frontend permission checks.
- Branch isolation enforced in PHP/services (query-level). A DB-level global scope is a planned hardening item.
- No destructive migrations. No deletion of existing business data.

---

## 2. Stage plan (execution order)

| Stage | Focus | Entry criteria | Exit criteria |
|-------|-------|----------------|---------------|
| A — Discovery | Repository inspection, architecture + gap analysis | — | `ERP_GAP_ANALYSIS.md` + `ORIGINAL_SYSTEM_PARITY_REPORT.md` written |
| B — Architecture | Confirm Laravel target, DB changes, security approach | Source of truth identified | `IMPLEMENTATION_PLAN.md` + `DATABASE_CHANGES.md` written |
| C — Critical security | AuthZ fixes, branch isolation hardening, financial integrity | Baseline code reviewed | `SECURITY_REMEDIATION_REPORT.md`; fixes merged & lint-clean |
| D — Core ERP | POS, inventory, purchasing, accounting, expenses | Security fixes in place | Workflow tests pass; financial/inventory consistency verified |
| E — Operational ERP | Production, HR (blocked), CRM, loyalty (blocked), orders, delivery | Core ERP stable | Feature parity per module matrix |
| F — Reporting & integrations | Reports, exports, notifications, webhooks | Operational ERP stable | Real DB calculations; Excel/PDF/CSV where required |
| G — Frontend completion | Connect all interfaces to real backend | Backend APIs stable | No placeholder pages; permission-aware actions |
| H — Testing | Unit/integration/API/auth/branch-isolation/financial/concurrency | All features implemented | `TESTING_REPORT.md`; tests green in MySQL env |
| I — Final review | Completeness, security, data integrity, production readiness | Testing complete | `PRODUCTION_READINESS_REPORT.md`; no critical placeholders |

---

## 3. Work already completed in this session

| Item | File | Status |
|------|------|--------|
| Fix privilege escalation in `grant()` (self-grant + max_amount ceiling) | `app/Modules/Identity/Services/PermissionService.php` | FIXED + lint-clean |
| Block expense self-approval | `app/Modules/Accounting/Services/ExpenseService.php` | FIXED + lint-clean |
| Add over-receiving control in PO receiving | `app/Modules/Purchasing/Services/PurchasingService.php` | FIXED + lint-clean |
| Remove dead code in `PosService::openShift()` | `app/Modules/Sales/Services/PosService.php` | FIXED + lint-clean |
| Gap analysis report | `ERP_GAP_ANALYSIS.md` | WRITTEN |
| Original system parity report | `ORIGINAL_SYSTEM_PARITY_REPORT.md` | WRITTEN |

---

## 4. Remaining implementation work (with status)

### Stage D — Core ERP (mostly complete; hardening only)
- POS receipt printing / barcode device integration — NOT STARTED (device-specific, optional)
- Inventory max-stock limits / expiry automation — NOT STARTED
- Accounting GL/trial-balance/P&L/balance-sheet UI + period closing — PARTIAL (tables + posting exist)
- Reconciliation reports — PARTIAL

### Stage E — Operational ERP
- HR / employees / attendance / leave / payroll — **BLOCKED** (no original payroll rules; must not invent)
- Loyalty / points / wallet — **NOT STARTED** (no program specification)
- CRM groups / statements / duplicate detection — NOT STARTED

### Stage F — Reporting & integrations
- Excel/PDF/CSV exports for all reports — PARTIAL (stock/sales/shifts export exist)
- Email/SMS provider integration — NOT STARTED (no credentials/provider)
- File uploads (signed, virus-scanned) — NOT STARTED (storage target undecided)
- Webhook auth + signature validation + idempotency — NOT STARTED

### Stage G — Frontend completion
- Global search box (implement real search or remove) — NOT STARTED
- Pagination Arabic translation, RTL/responsive fixes — NOT STARTED
- Nav links for crates/drivers/daily-closing/receipts — NOT STARTED

---

## 5. Blocked items (require external input, not code guessing)

| Blocked item | Required input |
|--------------|----------------|
| HR/payroll calculations | Original payroll policy, salary components, allowances, deductions, bonus/advance rules |
| Loyalty/wallet | Points earn/redeem/expire rules |
| Tax/VAT reports | Tax rates, return formats |
| Email/SMS | Provider + API credentials |
| File uploads | Storage target (local vs S3) |
| PostgreSQL→MySQL data import | Sanitized Postgres dump + production access approval |
| Browser/Dusk E2E | Chrome driver / Dusk install |

---

## 6. Verification gates per stage

Before exiting a stage:
- `php -l` on all changed PHP files (syntax)
- Run `php artisan test` against MySQL `byraslan_test_parity` (not possible in current env — no MySQL server; must be run where MySQL is available)
- Confirm no new `NOT STARTED` critical workflow is marked `VERIFIED` without evidence
- Update `IMPLEMENTATION_PROGRESS.md`

---

## 7. Deliverables produced

1. `ERP_GAP_ANALYSIS.md`
2. `ORIGINAL_SYSTEM_PARITY_REPORT.md`
3. `IMPLEMENTATION_PLAN.md` (this file)
4. `DATABASE_CHANGES.md`
5. `SECURITY_REMEDIATION_REPORT.md`
6. `TESTING_REPORT.md`
7. `IMPLEMENTATION_PROGRESS.md`
8. `PRODUCTION_READINESS_REPORT.md`
