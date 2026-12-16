# Project Memory — Rahima Enterprise Furniture ERP

**Last Verified:** 2026-12-17 (Asia/Dhaka)  
**Test Baseline:** `84 passed (1219 assertions)` · `vendor/bin/pint --test` passed · Zero `dd()`/`dump()`/`console.log()` leftovers.

---

## 1. User Roles & Permissions (`App\Enums\UserRole`)
1. **`super_admin` (Super Admin):** Full system control, exclusively manages Staff Users (`UserResource`) & Append-Only Activity Logs (`ActivityLogResource`), receives mirrored notifications for all ERP events.
2. **`admin` (Admin):** Daily executive operations, reports (`Reports`), `AllInQuery`, product catalog/categories, customers, daily khata verification, and order cancellations (cannot manage users or view/tamper activity logs).
3. **`showroom_manager` (Showroom Manager):** Verifies advance payments, approves/requests corrections on Sales orders, creates direct auto-approved Showroom orders, manages Showroom Ready Stock, performs Showroom QC, sends WhatsApp Customer Confirmation (Camera/Gallery polished photos), marks `Ready to Deliver` → `Delivered`, collects due payments, handles post-delivery servicing tickets, and exports WhatsApp invoices.
4. **`sales_manager` (Sales Manager):** Creates/edits/deletes pre-approval orders, resubmits Correction Needed orders, manages customers/catalog/categories, accesses `AllInQuery` (scoped without full showroom cash balances), receives notifications on Factory progress (`Order Understood`, `Production Started`, `Production Done`).
5. **`factory_manager` (Factory Manager):** Sees ONLY approved `Factory` fulfillment orders (hiding all customer IDs, billing financials, and invoices); performs `Order Understood` → `Start Production` → `Quality Check & Mark Production Done`, acknowledges post-approval edits & stop-work alerts, manages raw materials inventory.

---

## 2. Complete Order, QC & Delivery Lifecycle
- **Standard Factory Order Flow:**
  `Pending Approval` (or `Correction Needed` ↔ `Resubmitted`) → `Order Approved` → `Order Understood (Factory)` → `Production Started (In Production)` → `Quality Check (Factory)` → `Production Done` *(Badge: `Quality Verified`)* → `Start Polish / Burnish (PolishRunning)` → `Quality Check (Showroom)` *(Badge: `Quality Verified`)* → `Send Confirmation to Customer (WhatsApp + Camera/Gallery)` → `Ready to Deliver` → `Delivered` *(Simple Confirm/Cancel popup)* → Optional post-delivery `ServicingRequired` → `Delivered`.
- **Direct Showroom Stock Flow:**
  Showroom Stock orders verify sufficient `showroom_stock.available_qty`, deduct atomically at approval, and fast-track directly to `ReadyToDelivery` (`markDelivered` appears after `ReadyToDelivery`).
- **Pre-Approval vs Post-Approval Rules:**
  - `SalesManager` can edit/delete only before `approved_at` (`PendingApproval` / `CorrectionNeeded`).
  - `ShowroomManager` post-approval edits create revision snapshots (`RevisedInvoicePdf`) and enforce `grand_total >= total_paid`.
  - Cancellation of approved `ShowroomStock` orders restores stock (`ShowroomIn`); approved `Factory` orders trigger Factory alert / `STOP-WORK ALERT`.
  - On `markProductionDone`: **no raw furniture image upload required** — requires Factory Quality Check tick, sets `factory_qc_verified_at` + `Quality Verified` badge, moves straight to `ProductionDone`.
  - `markReadyToDelivery`: blocked until `showroom_qc_verified_at` is set; **`Mark as Delivered`** stays hidden until status reaches `ReadyToDelivery`, and uses a simple Confirm/Cancel confirmation dialog.

---

## 3. UI, Notifications & Visual Features
- **Bangla Short Summary (`order-short-summary.blade.php` & `Order::shortSummaryVisualPhotos()`):**
  - Displays quick-copy Bangla order text (financials hidden for `FactoryManager`).
  - Displays Color Sample photo cards (`Showroom/Sales/Admin`); for **`FactoryManager` only**, falls back to `ReferenceDesign` if color photo is absent, and falls back to `ProductCatalog` image if both color & reference photos are absent.
- **Polish & Customer Confirmation (`polish-confirmation-panel.blade.php`):**
  - Easy-access panel on `ViewOrder` during `PolishRunning` with Showroom Quality Check button, `Send Confirmation to Customer` (supports both mobile Camera `capture="environment"` and Gallery uploads), `Ready to Deliver`, and WhatsApp link to token-gated `/track-order?t={token}#polished-photos`.
- **Notifications (`NotificationService`, `erp-notifications.js`, `LiveNotificationController`):**
  - All ERP alerts mirror once to `super_admin` (`mirrorToSuperAdmin` deduped).
  - Factory `Understood`, `Production Started`, and `Production Done` notify both `showroom_manager` and order `sales_manager`.
  - Client polls `/erp/notifications/live` every `15s` active / `30s` background; desktop/mobile Web Notifications + Web Audio chime + sidebar unread badge.

---

## 4. Money, Security, Public Tracking & Performance Architecture
- **Money Invariants:** Every currency calculation uses `bcmath` scale `2`; totals are always recalculated server-side (`OrderCalculationService`). `ALL PAID` invoice PDFs generate automatically via DomPDF + QR SVG when `due_amount == 0.00`.
- **Security:** Single-screen math challenge login (`LoginChallenge`), 5-strike 15-minute lockout (`LoginLockoutService`), role idle timeouts, `EnsurePasswordChanged`, private attachment streaming (`PrivateAttachmentController` & token-gated `PublicTrackingController::showPolishedPhoto`), append-only MySQL triggers on `activity_logs` and `order_status_history`, Tier-1 public search privacy masking (`10 req/min/IP`).
- **Performance Optimizations Completed:**
  - Composite DB indexes in `2026_12_13_120001_add_performance_indexes.php` & `2026_12_13_170001_add_additional_performance_indexes.php`.
  - `CatalogCacheService` (5m TTL) & `AnalyticsService` (`180s` TTL, auto-invalidated via model hooks, raw `DATE` comparisons without SQL function wrappers, SQL `SUM`/`COUNT`/`GROUP BY`).
  - Simple pagination (`25/50`) on `ActivityLogResource` & `ErpNotificationResource`; `25/50` on `OrderResource` & `ProductCatalogResource`; chunked (`250`) report exports (`ReportExportService`).
  - Queueable jobs (`ShouldQueue` in `app/Jobs/`): `GenerateOrderInvoicePdfJob`, `ProcessUploadedImageJob`, `SendOrderNotificationJob`, `ExportReportJob` (with on-demand PDF fallback in `OrderSlipController` & `PublicTrackingController`).
  - Native GD WebP image pipeline (`ImageOptimizationService` + `php artisan erp:optimize-images`): resizes max `1600px`, strips EXIF, generates `300px` `_thumb.webp`, serves `?thumb=1` in lists/cards with `loading="lazy"` + dimensions.
  - Ultra-light `/track-order` CSS (`public/build/assets/app.css` minified to ~14 KB, isolated from Filament assets).

---

## 5. Key Files & Deployment Notes
- **Core Services:** `app/Services/{OrderWorkflowService,OrderCalculationService,AnalyticsService,AllInQueryService,CatalogCacheService,ImageOptimizationService,InventoryService,InvoicePdfService,NotificationService,ReportExportService,SequenceService,ActivityLogger}.php`
- **Core UI:** `app/Filament/Resources/OrderResource.php`, `app/Filament/Resources/OrderResource/Pages/{CreateOrder,EditOrder,ListOrders,ViewOrder}.php`, `app/Filament/Pages/{AllInQuery,Dashboard,OverdueOrders,Reports}.php`
- **Deploy Exclusions:** `.gitignore` and `.deployignore` exclude `node_modules/`, `tests/`, `.env`, `docs/`, `scripts/`, local storage caches/logs/backups, and agent memory files.
- **Pending User Action:** Initialize Git + Private GitHub repo from laptop, sync across devices/accounts, and deploy to cPanel subdomain using `.env.example` & `.cpanel.yml` once ready for production launch.

---

## 6. Recent Change Log
- **2026-12-17:** Created portable cross-device & multi-account Antigravity memory system (`AGENTS.md`, `PROJECT_MEMORY.md`, `.agents/rules/project-memory.md`) and `.cpanel.yml` deployment recipe.
- **2026-12-13:** Implemented Phase 7 (Header wrap/Send WhatsApp fix, visual Color Cards, Short Summary visuals + Factory fallback, Sales+SuperAdmin alerts), Phase 8 (Factory/Showroom QC badges, no-upload Mark Production Done, WhatsApp Camera/Gallery Customer Confirmation, `Ready to Deliver` -> simplified `Mark as Delivered`), and Phase 9 (DB indexes, SQL/cache optimizations, queued PDF/image/export jobs, WebP 1600px + 300px thumbnail pipeline, `erp:optimize-images`, polling 15s/30s, minified CSS, `84 passed` tests).
