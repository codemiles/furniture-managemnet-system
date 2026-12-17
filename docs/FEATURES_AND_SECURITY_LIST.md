# Rahima Enterprise Furniture ERP — Complete Features, Backup & Security List

**Platform:** Laravel 12 · Filament 3 · PHP 8.2 / 8.3 · MySQL 8+ · Tailwind CSS  
**Display Timezone:** `Asia/Dhaka` (stored in `UTC`)  
**Verified Automated Tests:** `84 passed (1219 assertions)` · Code style: `vendor/bin/pint --test` passed

---

## 1. User Roles & Permissions (`App\Enums\UserRole`)

| Role | Access Scope & Key Responsibilities |
| :--- | :--- |
| **`super_admin` (Super Admin)** | Full system control, exclusively manages Staff Users (`UserResource`) & Append-Only Activity Logs (`ActivityLogResource`), receives mirrored notifications for all ERP events, accesses all analytics, query, reports, catalog, customers, khata, and stock. |
| **`admin` (Admin)** | Operational leadership: KPI Dashboard, `All in Query`, PDF/CSV Reports, Catalog & Categories, Customers, Daily Khata verification, Raw Materials & Showroom Stock viewing, Overdue Orders, and Order Cancellation (blocked from User Management & Activity Logs). |
| **`showroom_manager` (Showroom Manager)** | Advance payment verification, Order Approval / Correction Requests, Direct Showroom Orders (auto-approved), Showroom Stock management, Polish start, Showroom Quality Check, Customer WhatsApp Confirmation (Camera/Gallery), Ready to Deliver → Mark as Delivered, Due collection, Post-delivery Servicing tickets, Expenses & Visitor Leads. |
| **`sales_manager` (Sales Manager)** | Create Orders, edit/delete pre-approval orders, resubmit `Correction Needed` orders, create/view Customers, add Catalog/Categories, view own profile, access `All in Query` (scoped to model stats without full showroom cash balances), receive live notifications on Factory progress (`Understood`, `Production Started`, `Production Done`). |
| **`factory_manager` (Factory Manager)** | Sees ONLY approved `Factory` orders (all customer IDs, billing financials, and PDF invoices hidden); performs `Order Understood`, `Start Production`, `Quality Check & Mark Production Done`, acknowledges post-approval order edits & stop-work alerts, manages Raw Material stock (`Stock In`, `Production Out`, `Return In`). |

---

## 2. Core ERP Features & Functions

### A. Catalog, Categories & Customers
- **Model Categories (`ProductCategoryResource`):** Manage active/archived categories, view count of catalog models inside each category, and inspect models inside category relation manager.
- **Product Catalog (`ProductCatalogResource`):** Model Code, Model Name, Category, Standard Price, Model Image (`thumbnail_url`), and Active toggle. Archived models cannot be ordered on new orders.
- **Customers (`CustomerResource`):** Auto-generated sequential Customer ID (`CUST-XXXX` via atomic `SequenceService`), Name, Bangladesh Phone/WhatsApp (`BangladeshPhoneRule` validation), optional Secondary Phone, optional Email, searchable dropdown inside Create Order.

### B. Order Creation & Pre-Approval Loop
- **Order Entry (`OrderResource`, `CreateOrder`, `EditOrder`):**
  - Supports multi-item orders (`OrderItem` snapshots `model_code`, `model_name`, `unit_price`), `Shegun` / `Meheguni` wood selector, Color/Polish text field + per-item **Color Sample Photos**, per-item & order-level **Reference Design Photos**, `Regular` vs `Custom` size input, Delivery Location, Discount, Delivery Charge, and Advance Payment + Method/TrxID.
  - **Pre-Approval Edit & Delete:** Sales Manager can freely edit/delete orders before Showroom approval; locked immediately once `approved_at` is set.
  - **Correction Loop:** Showroom Manager can `Request Correction` (resets `is_payment_verified` if advance changed) → Sales Manager updates & `Resubmit for Approval` (`OrderRevision` log preserved).
  - **Showroom Manager Direct Order:** Orders created directly by Showroom Manager skip pending queue and auto-approve immediately with stock deduction / factory routing + invoice PDF generation.

### C. Production, Quality Check, WhatsApp Confirmation & Delivery Workflow
**Complete Factory Order Pipeline:**
1. **`Pending Approval`** → Showroom verifies advance payment (`verifyPayment`) & approves (`approveOrder`).
2. **`Order Approved`** → Factory Manager clicks **`Order Understood (বুঝে নিলাম)`** (`factory_understood_at` logged; Showroom + Sales + Super Admin notified).
3. **`In Production`** → Factory Manager clicks **`Start Production`** (optional Karigor; notifies Showroom + Sales + Super Admin).
4. **Factory Quality Check → `Production Done`:** Factory Manager ticks Quality Check confirmation (`factory_qc_verified_at`), **`Quality Verified` badge** appears on order list & overview, and order moves straight to **`Production Done`** (no raw furniture photo upload required).
5. **`Polish / Burnish Running`:** Showroom Manager clicks **`Start Polish / Burnish`**.
6. **Showroom Quality Check:** Inside the **`Polish, Quality Check & Customer Confirmation`** panel or header, Showroom Manager verifies finishing (`showroom_qc_verified_at`, **`Quality Verified`** badge). `Ready to Deliver` remains locked until Showroom QC is completed.
7. **Customer Confirmation via WhatsApp (`Send Confirmation to Customer`):**
   - Available inside the Polish panel & header actions during `PolishRunning`.
   - Upload polished product photos supporting **both Camera** (`capture="environment"`) **and Gallery** (`Gallery`).
   - Sends customer a pre-filled WhatsApp message containing a private, token-gated link (`/track-order?t=...#polished-photos`) to inspect polished photos and confirm design & finish via WhatsApp.
8. **`Ready to Deliver`:** Shown first once Showroom QC is done (`OrderStatus::ReadyToDelivery`).
9. **`Delivered` (`Mark as Delivered`):** Appears ONLY after status is `Ready to Deliver`. Opens a simplified **`Confirm / Cancel`** confirmation popup; atomically records any remaining due settlement, generates the **`ALL PAID`** PDF invoice, and updates `delivered_at`.
10. **Cancellations & Post-Approval Edits (`OrderWorkflowService`):**
    - Pre-approval / post-approval cancellations enforce verified vs unverified advance rules (`Forfeit` vs `Not Received`), restore `ShowroomStock` if deducted, and send `STOP-WORK ALERT` to Factory on active factory jobs.
    - Post-approval edits enforce `grand_total >= total_paid`, record `OrderChangeRequest` diff payload, alert Factory (requiring acknowledgment), and generate `RevisedInvoicePdf`.
11. **After-Sales Servicing (`ServicingTicket`):** Open servicing tickets (`Servicing Cost` tracked in expenses, optional Factory alert) on Delivered orders; reverts cleanly to `Delivered` upon resolution.

### D. Visual Summaries & Mobile-First UX
- **Bangla Short Summary (`order-short-summary.blade.php`):** 1-click copy Bangla customer/product/pricing summary (financials masked for Factory Manager) + inline `Verify Payment` & `Approve Order` buttons.
- **Short Summary Visual Cards (`Order::shortSummaryVisualPhotos()`):**
  - Non-Factory roles see Color Sample photo cards (and Reference pics if uploaded).
  - **Factory Manager only:** sees Color Sample cards if present; falls back to `ReferenceDesign` if no color photo was uploaded; falls back to `ProductCatalog` image if neither color nor reference photo exists.
- **Responsive Mobile App Shell (`erp-mobile.css` + `mobile-bottom-nav.blade.php`):** Custom mobile bottom navigation bar per role, touch-friendly targets, wrapped desktop header actions (`ViewOrder`), and PWA Web Manifest (`manifest.webmanifest` + `sw.js`).
- **Profile Self-Service (`EditProfile`):** Every staff role can update their Name, Email, Avatar photo, and Password.

### E. Inventory, Daily Khata, Expenses, Leads & Analytics
- **Raw Materials (`RawMaterialResource` & `InventoryService`):** Stock In, Production Out (blocks negative stock, triggers Low Stock alert when dropping below threshold), and Return In, logged immutably in `StockMovement`.
- **Showroom Ready Stock (`ShowroomStockResource`):** Tracks `available_qty` & `display_qty`, auto-deducts/restores on Showroom Stock orders, supports Showroom replenishment.
- **Daily Khata (`KhataLogResource`):** Upload Daily Khata photos (private storage) + expenses; Admin/SuperAdmin verification locks logs from edits.
- **Petty Cash (`ShowroomExpenseResource`) & Visitor Leads (`VisitorLeadResource`):** Track daily expenses (`expense_date`) and walk-in customer leads (`follow_up_date`).
- **Executive Dashboard (`Dashboard`, `AnalyticsService`, Widgets):** Asia/Dhaka date presets (`Today`, `This Week`, `This Month`, `Custom`, `All Time`), 5 Executive KPIs, Channel Breakdown (Cash/bKash/Nagad/Bank), Order Comparison Chart, Status Distribution, Top Models Chart, Salesperson Performance, plus role-scoped summaries.
- **All in Query (`AllInQuery` & `AllInQueryService`):** Live multi-mode analytics query tool (`Product / Model Query`, `Cash / Payments`, `Customer History`, `Delivery Pipeline`, `Expenses`).
- **Overdue Orders (`OverdueOrders`) & Exportable Reports (`Reports` + `ReportExportController`):** PDF (DomPDF Landscape) & UTF-8 BOM CSV exports across Financial Summary, Orders, Channel Collection, Expenses, Overdue Orders, Stock, and Model-Wise Sales (using `chunkById(250)`).

### F. Live Multi-Channel Notifications (`NotificationService`, `LiveNotificationController`, `erp-notifications.js`)
- Unread badge counter in sidebar/mobile menu + color-coded Read/New rows (`ErpNotificationResource`) + 1-click deep links to orders/records + auto-mark-read when opening an order.
- Factory progress (`Understood`, `Started`, `Done`) notifies both Showroom Manager and the order's Sales Manager.
- All ERP alerts mirror once cleanly to `SuperAdmin` without duplication.
- Browser Web Push / desktop & mobile notification popups + Web Audio chime + background polling (`15s` active / `30s` background).

### G. Public Order Tracking (`PublicTrackingController`, `/track-order`)
- **Tier-1 Search (`/track-order?q=...`):** Searches by Invoice No, Customer ID, or Phone (`10 req/min/IP` rate limit); strictly masks customer name, phone, address, internal statuses (`PendingApproval`/`CorrectionNeeded` → `Production Processing`), prices, and invoice links.
- **Tier-2 Private Token (`/track-order?t=...`):** Cryptographic token (`>=32` chars, `30 req/min/IP` rate limit) showing 4-step stepper, billing summary, latest invoice PDF download, WhatsApp showroom chat, and token-gated Polished Product Confirmation photos (`/track-order/polished-photo/{attachment}?t=...`).

---

## 3. Backup & Data Integrity Systems

1. **Automated Daily Local Backup (`App\Console\Commands\BackupErpCommand`, `php artisan erp:backup-local`):**
   - Scheduled daily at **`02:00` (`Asia/Dhaka`)** in [`routes/console.php`](file:///D:/furniture-erp/routes/console.php).
   - Pure-PHP `ZipArchive` + JSON export (requires no `mysqldump` shell `exec`, cPanel shared-hosting compatible).
   - Dumps **27 tables** into `database-snapshot.json`: `users`, `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions`, `customers`, `product_categories`, `products_catalog`, `showroom_stock`, `raw_materials`, `stock_movements`, `khata_logs`, `orders`, `order_items`, `order_attachments`, `order_status_history`, `order_revisions`, `order_change_requests`, `payment_transactions`, `delivery_records`, `servicing_tickets`, `showroom_expenses`, `visitor_leads`, `notifications`, `activity_logs`, `id_sequences`.
   - Archives all uploaded files under `storage/app/private/{order-attachments,invoices,khata-photos}` and `storage/app/public/{avatars,catalog-thumbnails}` into `storage/app/private/backups/erp-backup-YYYY-MM-DD_His.zip`.
   - **Retention Policy:** Automatically keeps the **last 14 backup archives** and deletes older archives.
2. **Append-Only MySQL Audit Triggers (`Step21SchemaAndTriggersTest`):**
   - MySQL database triggers prevent `UPDATE` or `DELETE` on **`activity_logs`** and **`order_status_history`** even at SQL level—ensuring tamper-proof financial & operational audit trails.
3. **Database Transactions & Row Locks:**
   - All money, stock, sequence code generation (`IdSequence`), and order status transitions run inside `DB::transaction(...)` with `lockForUpdate()`.
   - Money arithmetic uses `bcmath` scale `2` exclusively (`OrderCalculationService`), preventing floating-point rounding drift.

---

## 4. Security Architecture

| Layer | Implemented Protections |
| :--- | :--- |
| **Authentication & Brute-Force Protection** | Single-screen Login (`Login.php`) with server-stored, single-use, IP-bound, 2-minute expiring arithmetic **`LoginChallenge`** (`MathChallengeService`). **5 failed attempts within 10 minutes lock the account for 15 minutes** and alert `SuperAdmin` (`LoginLockoutService`). |
| **Password Policy & First-Login Rotation** | Role-aware minimum lengths (`10` chars for Staff, `12` chars for Super Admin) + complexity rules (`StrongPasswordRule`). Admin-created users must change temporary passwords before accessing any ERP route/export (`EnsurePasswordChanged`). |
| **Session & Idle Timeout Security** | Encrypted session cookies (`SESSION_ENCRYPT=true`, `HttpOnly`, `SameSite=strict`, `Secure` in prod). **`EnforceRoleIdleTimeout`** enforces inactivity limits (`30 min` for SuperAdmin/Admin/Showroom; `60 min` for Sales/Factory) without extending timeout on background `/erp/notifications/live` polling. **`EnsureUserIsActive`** immediately blocks deactivated users via `SessionRevocationService`. |
| **Authorization (RBAC & Resource Policies)** | Spatie `roles` + 12 dedicated Policies (`OrderPolicy`, `UserPolicy`, `ActivityLogPolicy`, `CustomerPolicy`, `ErpNotificationPolicy`, `KhataLogPolicy`, `ProductCatalogPolicy`, `ProductCategoryPolicy`, `RawMaterialPolicy`, `ShowroomExpensePolicy`, `ShowroomStockPolicy`, `VisitorLeadPolicy`). Tested against URL ID enumeration across all 5 roles (`Phase3SecurityTest`). |
| **Server-Side Recalculation & Mass Assignment** | Order sub-totals, discounts, delivery charges, grand total, paid totals, and due amounts are always recalculated server-side (`OrderCalculationService`). Sensitive `User` fields (`role`, `status`, `is_active`) and critical models are guarded against mass assignment. |
| **Private File Storage & XSS / Path Traversal Defense** | Sensitive uploads (`order-attachments`, `invoices`, `khata-photos`) live on the private **`local` disk** outside `public/`. **`PrivateAttachmentController`** enforces Policy `Gate::authorize('view', ...)` (blocking `FactoryManager` from all invoices), validates path prefixes, rejects `..` traversal, serves `X-Content-Type-Options: nosniff`, `Cache-Control: private`, and forces `Content-Security-Policy: sandbox` download on non-whitelisted MIME types (blocking inline SVG XSS). |
| **HTTP Security Headers (`SecurityHeaders`)** | Appends `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy: camera=(), microphone=(), geolocation=()`, `X-Permitted-Cross-Domain-Policies: none`, `Cross-Origin-Opener-Policy: same-origin`, and `Strict-Transport-Security` over HTTPS. |
| **Public Tracking Privacy & Rate Limits** | Tier-1 search rate-limited (`10/min/IP`), returns zero PII/money/tokens. Tier-2 token endpoints (`>=32` char token, `hash_equals`, `30/min/IP`) serve ONLY `PolishedConfirmationPhoto` images on `/track-order/polished-photo/{attachment}`. |
| **Production Error Handling & Hardening** | Custom error pages (`403`, `404`, `419`, `429`, `500`, `503`) leak zero stack traces or SQL states; `APP_DEBUG=false`, `LOG_LEVEL=error`, and Debugbar/Telescope are never installed (`Phase6GoLiveReadinessTest`). |

---

## 5. Performance & Infrastructure Optimizations

- **SQL & Indexing:** Composite indexes on `orders`, `order_attachments`, `payment_transactions`, `notifications`, `products_catalog`, `customers`, `order_change_requests`, `activity_logs`; raw `DATE` comparisons (no `DATE()` column wrappers); indexed `JOIN` & pre-lookup queries replacing heavy `OR EXISTS` scans; `latestInvoiceAttachment()` reads loaded relation first.
- **Caching & Pagination:** `AnalyticsService` (`180s` TTL) & `CatalogCacheService` (`300s` TTL) with automatic mutation invalidation; `once()` request memoization on unread notification counts; `25/50` pagination + `simplePaginate` on `ActivityLogResource` & `ErpNotificationResource`; `chunkById(250)` on exports; `Model::preventLazyLoading(! app()->isProduction())` enforced.
- **Queue-Ready Background Jobs (`app/Jobs/`):** `GenerateOrderInvoicePdfJob`, `ProcessUploadedImageJob`, `SendOrderNotificationJob`, and `ExportReportJob` (with synchronous on-demand invoice PDF fallback in `OrderSlipController` & `PublicTrackingController`).
- **WebP Image Pipeline (`ImageOptimizationService` + `php artisan erp:optimize-images`):** Native GD resizing (max `1600px`), EXIF stripping, WebP compression, `300px` `_thumb.webp` thumbnail generation, `?thumb=1` thumbnail streaming on preview cards, `loading="lazy"` + explicit `width`/`height` attributes on images.
- **Lightweight Frontend & Portable Setup:** Minified `/track-order` public CSS (`~14 KB`), reduced polling (`15s` active / `30s` background), `.env.example` Redis production config, `.deployignore` & `.cpanel.yml`, plus portable Antigravity memory (`AGENTS.md`, `PROJECT_MEMORY.md`, `.agents/rules/project-memory.md`) synced via Git.
