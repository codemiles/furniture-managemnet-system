> **CRITICAL PRODUCTION RULES**
> The ERP is LIVE with REAL data. Never run or suggest `migrate:fresh`, `migrate:reset`, `db:wipe`, `truncate` or any data-deleting command for production. Every migration must be safe for existing data (new columns nullable or with a default; never drop/rename columns or tables or change types without asking me first). The repo is PUBLIC: never commit `.env`, passwords, keys or customer data. Run all tests before pushing to `main`. Work on `'dev'`; `'main'` is what goes live.

# Rahima Enterprise Furniture ERP — Workspace Guide

This repository is the **Rahima Enterprise Furniture ERP** (Laravel 12 + Filament 3 + MySQL 8 + PHP 8.2/8.3 + Tailwind).
**Memory Sync Protocol:** Read `PROJECT_MEMORY.md` before planning non-trivial changes, and update its Recent Changes & Status sections whenever features, schema, rules, or workflows change so any Antigravity device or account stays completely in sync via Git.

## Core Architecture & Stack
- **Backend:** Laravel 12 (`PHP ^8.2`), Filament 3 (`/erp` panel), Spatie Permission (`web` guard), `barryvdh/laravel-dompdf`, `bacon/bacon-qr-code`.
- **Frontend:** Filament 3 assets (`public/css/erp-mobile.css`, `public/js/erp-notifications.js`) + ultra-light Vite/PostCSS bundle (`npm run build` via `scripts/build-assets.mjs` -> `public/build/assets/app.css` & `app.js`, used by public `/track-order` and welcome/error pages).
- **Timezone:** App DB/storage runs in `UTC`; user-facing UI dates, analytics filters, and PDFs convert to `Asia/Dhaka` via `App\Support\ErpDate`.
- **Language Context:** The owner often writes in **Banglish** (Bengali in Latin script) or English; respond in clear Bangla/Banglish/English matching the user's request.

## Strict Coding & Safety Rules
1. **Do Not Break Business Logic:** Keep money precision strictly in `bcmath` (`decimal:2` columns, `OrderCalculationService`), wrap state/stock/money transitions in `DB::transaction` with `lockForUpdate()`, and enforce server-side recalculation.
2. **Prevent N+1 / Lazy Loading:** `Model::preventLazyLoading(! app()->isProduction())` is active in `AppServiceProvider`. Always eager-load relations or `loadMissing(...)` safely.
3. **Security First:** Never remove Policies/Gates, private disk storage (`local` disk via `PrivateAttachmentController`), SVG XSS sanitization, `EnforceRoleIdleTimeout`, `EnsureUserIsActive`, `EnsurePasswordChanged`, `LoginChallenge` math auth, or Tier-1 vs Tier-2 public `/track-order` privacy masking.
4. **Testing & Style Verification:** After editing PHP/Blade/JS/CSS, always run:
   - `php vendor/bin/pint --test` (or `php vendor/bin/pint` to format)
   - `php artisan test` (must pass all feature & unit tests cleanly — currently 84 tests).
5. **No Dev Artifacts in Production:** Do not install Debugbar/Telescope permanently (`Phase6GoLiveReadinessTest` checks they are absent). Keep `.env` out of Git (`.gitignore` / `.deployignore`).

## Local Windows & Preview Commands
- On Windows dev machines with PHP 8.2 installed at `D:\tools\php82\php.exe` and MySQL at `D:\tools\mysql\bin\mysqld.exe` (or standard `php`/`mysql` in PATH on other machines):
  - Tests: `php artisan test`
  - Assets: `npm run build` (on PowerShell with restricted `ps1` execution policy, use `npm.cmd run build`)
  - Image optimization: `php artisan erp:optimize-images`
  - Local server: `php artisan serve --host=127.0.0.1 --port=8000`
