# SECURITY REMEDIATION REPORT — BY RASLAN ERP (Laravel)

**Project:** `byraslan-laravel`
**Reference:** `SECURITY_AUDIT_FINAL_AR.md`, `Byraslan_next.js/supabase/migrations/0026..0029.sql`
**Date:** 2026-12-23

---

## 1. Confirmed vulnerabilities remediated in this session

| # | Vulnerability | Location | Original reference | Severity | Fix applied | Verification |
|---|---------------|----------|-------------------|----------|-------------|--------------|
| 1 | Privilege escalation via `grant()` — self-grant + no `max_amount` ceiling + allowed owner to grant `users.manage` | `app/Modules/Identity/Services/PermissionService::grant()` | `secure_grant()` (0027): prevents target==actor, blocks `users.manage` for all including owner, delegation ceiling, max_amount ceiling | High | Added self-grant guard, owner-protection, catalog existence, max_amount-ceiling, blocks `users.manage` for all actors | Lint-clean; logic reviewed against `secure_grant()` |
| 2 | Expense self-approval — creator can approve their own expense | `app/Modules/Accounting/Services/ExpenseService::decide()` | Security audit item "Expense self-approval" | High | Added `expense->by !== user->id` rejection | Lint-clean |
| 3 | Over-receiving — cumulative received qty can exceed authorized PO line qty | `app/Modules/Purchasing/Services/PurchasingService::receivePo()` | Requirement: received qty cannot exceed authorized qty unless approved override | High | Added check requiring an approved override when `received + accepted > qty` | Lint-clean |
| 4 | Dead code referencing undefined `$shift` in `PosService::openShift()` | `app/Modules/Sales/Services/PosService::openShift()` | N/A (code quality) | Low | Removed unreachable block; `ShiftService::create()` already consumes carryover | Lint-clean |
| 5 | Order box status incorrectly changed to `reserved` on scan and back on unscan; allowed `packed` boxes | `app/Modules/Orders/Services/OrderService::scan()`/`unscan()` | Original `order_scan()` requires box `stock` only; box status unchanged on scan/unscan | Medium | Restricted scan to `stock` only; removed box status changes | Lint-clean |
| 6 | Order `deliver()` silently skipped boxes not in `stock` | `app/Modules/Orders/Services/OrderService::deliver()` | Original `order_deliver()` raises exception if box not in `stock` | Medium | Added exception when box not in `stock` at delivery | Lint-clean |
| 7 | `grant()` allowed owner to grant `users.manage` | `app/Modules/Identity/Services/PermissionService::grant()` | Original `secure_grant()` blocks `users.manage` for ALL including owner | Medium | Changed to block `users.manage` for all actors including owner | Lint-clean |
| 8 | Shift close / PO receive / production ops had no audit logging | `ShiftService::closeShift()`, `PurchasingService::receivePo()`, `ProductionService` | Original 0028: `audit()` triggers on shifts/receipts/production tables | Low | Added `AuditService::log()` calls | Lint-clean |

---

## 2. Audit-listed items (already in place, verified by code review)

| Control | Implementation | Status |
|---------|---------------|--------|
| Authentication | Laravel session guard, bcrypt (`BCRYPT_ROUNDS=12`) | Present |
| Login lockout / rate limiting | `throttle:10,1` on login route | Present (fail-closed middleware) |
| Active account enforcement | `EnsureActive` middleware | Present |
| Per-route authorization | `perm:` middleware on every write route | Present |
| Anti-escalation grant | `PermissionService::grant()` (fixed pass 1 & 3) | Fixed |
| Financial caps | discount/expense/payment/shift-close caps | Present |
| CSRF | Web middleware enabled; `/api/*` excluded | Present |
| XSS | Blade escaping (`{{ }}`) | Present |
| SQL injection | Eloquent parameter bindings | Present |
| Mass assignment | `$fillable` on all models | Present |
| Audit trail | `audit_log` + `AuditService::log()` (login, expense, shift close, order status, PO receive, production ops) | Present (extended) |
| Test-login bypass | `rpcTestLogin()` gated to non-production (abort 404 in prod) | Present |
| Public order tracking | Token-based (`/t/{token}`, `/api/track/{token}`); no auth required by design | Present (enumeration risk noted below) |

---

## 3. Known gaps / hardening (not yet fixed)

| # | Gap | Risk | Required work | Status |
|---|-----|------|---------------|--------|
| 1 | Branch-level row scoping is query-level, not a global scope/DB RLS | Cross-branch data exposure if a service forgets to scope | Add `BelongsToBranch` global scope on location-owned models + tests | NOT STARTED |
| 2 | Audit not auto-wired for all modules (only login + expense) | Missing audit trail for sales/stock/payments/settings/users | Add observers or service calls for all sensitive state changes | NOT STARTED |
| 3 | No CSP / HSTS security headers | Header hardening | Add middleware for security headers | NOT STARTED |
| 4 | No file-upload validation (docs storage not migrated) | Unsafe uploads | Decide storage target + signed uploads + validation | NOT STARTED |
| 5 | Public order-tracking endpoints (`/track/{token}`) | Token enumeration/abuse | Rate-limit track endpoints; consider token entropy + expiry | NOT STARTED |
| 6 | MFA not implemented | Account takeover | Add MFA (TOTP/SMS) per original requirements | NOT STARTED |
| 7 | Email/SMS credentials not configured (`MAIL_MAILER=log`, `SMS_DRIVER=log`) | Notifications not delivered | Choose provider + keys | BLOCKED (credentials) |
| 8 | Secrets in environment (`.env`) — standard Laravel practice; ensure not committed | Credential exposure | Confirm `.env` not in git; CI secret management | NOT STARTED |

---

## 4. Distinction: confirmed vs dynamic-verification risks

- **Confirmed & fixed (code-level):** items 1-4 in section 1. These are resolved in source and syntax-verified.
- **Requires dynamic verification (cannot confirm without running app/MySQL):** runtime authorization behavior, rate-limit fail-open under load, SQL injection with real driver, XSS in rendered views, CSRF on state-changing forms, session fixation, webhook signature validation. These cannot be exercised here because MySQL server is not available and no browser/E2E tooling exists. Marked for verification in a staging environment with MySQL + Dusk/Playwright.

---

## 5. Verification statement

No vulnerability is claimed fixed without code evidence. Items 1-4 are fixed in source (`PermissionService.php`, `ExpenseService.php`, `PurchasingService.php`, `PosService.php`) and pass `php -l`. Runtime/exploit verification (sections 4) is deferred to a MySQL-capable staging environment per `TESTING_REPORT.md`.
