# REMAINING_WORK

Date: 2026-12-13

## Blocked (owner / production / external / business decision)

1. **Production `.env` hardening (owner/server access required)**  
   - Set `APP_DEBUG=false`, `APP_ENV=production`, secure session/cache settings as appropriate.  
   - Verify no debug stack traces/SQL/server paths are exposed on 500 pages.  
   - Remove/secure any temporary migration/setup routes/tokens if present on server.

2. **Apply pending migrations on production (explicit owner approval required)**  
   - `2026_12_09_000001_create_customer_auth_tokens_table.php`
   - `2026_12_09_000002_create_customer_otps_table.php`
   - `2026_12_09_000003_add_parity_fields_to_items_and_families.php`
   - `2026_12_13_000001_fix_reservations_schema_columns.php` (new, idempotent)

3. **Production data integrity investigation (read-only, approved snapshot only)**  
   - Negative stock balances: identify source moves/orders/returns/adjustments.  
   - Negative sale record: locate and confirm business-correct handling.  
   - Dashboard KPI mismatches and supplier/purchasing totals.  
   - Why live data appears to stop at 2026-11-28.  
   - Box counts vs stock/transfers reconciliation.  
   - Accounting journal debit/credit consistency.

4. **Mobile API reachability under InfinityFree anti-bot/hosting**  
   - `/api/v1/*` and `/api/rpc/*` must be verified from native-client-compatible environment.  
   - May require hosting change/proxy/CDN bypass policy; cannot be solved safely by code alone.

5. **Mobile anonymous auth dependency decision**  
   - `POST /api/auth/anonymous` is now disabled (404) for security. Confirm both mobile apps use OTP/real auth flow; if guest checkout needs support, define approved secure design.

6. **Browser/manual UI verification**  
   - `/production/routes` Alpine `confirmSave()` on real browser.  
   - `/delivery-areas/*` on deployed build.  
   - POS sale end-to-end on deployed environment (including barcode scanner/device flows).  
   - RTL/responsive checks at 390px and key pages.

## Partially fixed / needs completion

1. **Full 236-route authorization audit**  
   - Complete per-route matrix for every state-changing route (POST/PUT/PATCH/DELETE).  
   - Ensure `perm:*`/policy checks exist where business-sensitive (not only nav access).  
   - Add tests for unauthorized roles on families/crates/branches/delivery areas/overrides/production/trips/cash transfer actions.

2. **Missing nav/functional gaps**  
   - Add sidebar/nav links where product expects: crates, drivers, daily closing report, purchasing receipts (verify current IA before adding).  
   - Global search box: implement real search or remove control.  
   - Review dead links/duplicate routes.

3. **Frontend/UX**  
   - Dashboard horizontal overflow at 390px; responsive KPI cards/filter layouts.  
   - Missing pagination and useful filters for sales/stock/transfers/production/trips.  
   - Translate pagination labels to Arabic.  
   - Boxes empty state.  
   - Pin/remove CDN dependencies where feasible (Vite build).

4. **Performance**  
   - Dashboard query optimization/safe caching.  
   - Pagination for large datasets.  
   - N+1 review.

5. **Audit/logging coverage**  
   - Confirm audit logging for sales, stock, payments, settings, users (all sensitive state changes).

## Missing ERP functionality (requires business decision / scoped implementation)

- HR: employees, attendance, leave, payroll.
- CRM/customer management beyond current customer records.
- Accounting: chart of accounts, journal entries UI, general ledger, trial balance, P&L, balance sheet.
- Tax/VAT reports.
- Sales and inventory reporting expansions.
- Import/export workflows.
- Notification management.

For each: confirm required fields, workflows, permissions, Arabic labels, and report definitions before implementation.

## Tests / evidence gaps

- Full `php artisan test --testsuite=Feature` did not complete within 120s tool window in this run; rerun to completion on `byraslan_test_parity`.
- Add feature tests for: anonymous endpoint 404, test-login endpoint 404 in production env simulation, families/crates/branches unauthorized access, shift edit page render/update.
- No browser/E2E/mobile device/EAS verification performed.
