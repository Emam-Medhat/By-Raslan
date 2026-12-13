# PRODUCTION_DEPLOYMENT_CHECKLIST

Date: 2026-12-13  
Target app: Laravel `byraslan-laravel` (active). Do not deploy Next.js as backend.

## 1) Pre-deploy (owner approval required)

- [ ] Confirm deployment window and rollback owner.
- [ ] Backup production database (full dump) and store off-server.
- [ ] Backup deployed code/config/uploads.
- [ ] Confirm `.env` production values (do not use local dev values):
  - [ ] `APP_ENV=production`
  - [ ] `APP_DEBUG=false`
  - [ ] `APP_URL=https://<real-domain>`
  - [ ] Correct `DB_*` for production MySQL
  - [ ] `SESSION_DRIVER=database` (or approved secure driver)
  - [ ] `CACHE_STORE=database` (or approved)
  - [ ] `QUEUE_CONNECTION` as approved
  - [ ] Mail/SMS/push credentials set as required
- [ ] Ensure no debug/test routes/tokens are exposed (`/_setup-migrate`, `MIGRATE_TOKEN`, test-login behavior).
- [ ] Verify `php artisan about`/config on server shows debug off.

## 2) Code to deploy

Includes security/runtime fixes from this session:
- Strict nav access enforcement (legacy bypass removed) + AccessRegistry route mapping for families/crates/branches.
- Test-login hard gate; anonymous mobile token minting disabled.
- Reservation schema fix migration (idempotent).
- Receipt line `item()` relation.
- Shift edit view.
- Prior pushed fixes: POS sale meta/customer/driver handling; order create line filtering; order status transitions; purchasing receive QA/override flow.

## 3) Migrations (run only with explicit approval, after backup)

Pending/required (review on server before running):
- [ ] `2026_12_09_000001_create_customer_auth_tokens_table.php`
- [ ] `2026_12_09_000002_create_customer_otps_table.php`
- [ ] `2026_12_09_000003_add_parity_fields_to_items_and_families.php`
- [ ] `2026_12_13_000001_fix_reservations_schema_columns.php`

Commands (maintenance window):
```bash
php artisan down --render="errors::503"
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan up
```

## 4) Post-deploy verification

- [ ] `/login` works; invalid login rate-limited.
- [ ] No stack traces/SQL/path leaks on error pages.
- [ ] `/returns`, `/returns/create` load.
- [ ] `/reservations`, `/reservations/create`, `/reports/factory-reservations` load.
- [ ] `/branches/{location}` loads.
- [ ] `/purchasing/receipts/{receipt}` loads.
- [ ] `/shifts/{shift}/edit` loads (authorized user).
- [ ] POS sale completes (creates sale, decrements stock) on staging/prod-approved test.
- [ ] Admin order create works with >40 catalog items (only selected qty lines submitted).
- [ ] Mobile API endpoints reachable from real mobile client (`/api/rpc/*`, `/api/auth/*`).
- [ ] Test-login endpoint NOT available in production.

## 5) Rollback plan

- [ ] `php artisan down`
- [ ] Restore previous code release.
- [ ] Restore DB backup only if migration caused data issue (owner decision).
- [ ] `php artisan optimize:clear` + recache.
- [ ] `php artisan up`
- [ ] Re-run smoke checks.

## 6) Explicit owner approvals needed

- Any production migration execution.
- Any production `.env`/server config change.
- Any data correction for negative stock/sales/journals.
- Any hosting/CDN change for mobile anti-bot issue.
