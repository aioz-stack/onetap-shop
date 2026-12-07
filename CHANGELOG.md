# Changelog

## [Unreleased]

### 2026-12-09 — Floating chat: customer ↔ seller and seller ↔ admin support

**Added**
- Floating chat buttons fixed at the bottom-right: **Chat with Seller** (customers, on every storefront and account page), **Chat with Customer** and **Customer Service** (Seller Center), **Seller Support** (Admin Panel). Each has its own icon, label and unread badge, and opens its own chat window (a panel on desktop and tablet, full screen on phones). Guests get a Chat with Seller button that leads to log in. A button hides on the full-page inbox it duplicates, and panel pages get extra bottom room so the buttons never cover content.
- Two separate channels on the existing `conversations` tables: `customer_shop` (one thread per customer per shop) and the new `seller_support` (one thread per support request, with a subject and an Open / Resolved status). Neither channel's list, badge or endpoints ever show the other.
- Messages: text, a photo or both (JPG, PNG, WEBP, GIF up to 5 MB, kept on the private disk and served only to the conversation's sides), timestamps with day separators, sender names, and **Sent / Delivered / Read** receipts.
- Live updates without a refresh: an open thread checks for new messages every 3 seconds, the lists every 8 seconds and the badges every 8 seconds. A "New message" pop-up appears for new messages in a closed window, and the sidebar and header badges update.
- "Chat with seller" on product pages, shop pages and the order page opens the floating chat about that product or order. Sellers see the product or order on the thread, plus the customer's latest orders with the shop.
- Sellers: **Customer Service** → New request (topic shortcuts, subject, message, optional screenshot), follow-ups on earlier requests, Mark resolved / Reopen. Writing on a resolved request reopens it.
- Admins: **Seller Support** page and floating button. Every admin sees every request, with search, Open / Resolved / Unread filters and per-admin unread tracking. Sellers see admin replies from "Onetap Support". Admins are notified of new and reopened requests (`support.requested`), and sellers of admin replies (`support.replied`).
- API: `/api/v1/messaging/*` exposes the same inboxes for the apps; `/api/v1/chats` messages accept and return photos.

**Changed**
- Read state now uses message-id watermarks (`last_read_message_id`, `last_delivered_message_id`) instead of second-precision timestamps, so a message sent in the same second as a read is never lost. Existing read state was carried over by the migration.
- My Account → Chat and Seller Center → Customer Chats now use the same chat client, with photos and receipts.
- Chat endpoints have their own rate limits (`chat-sync` 300/min, `chat-send` 40/min, `chat-start` 15/min). Plain `throttle:N,1` limits share one counter per user, so polling was using up the allowance for sending.

**Database** — migration `2026_12_09_100000_extend_chat_for_support_and_receipts` (additive only).

**Tests**
- `tests/Feature/Phase9/ChatWidgetTest.php`: two-way text and photo chat with unread counts, delivered and read receipts; product and order context; support requests reaching admins and staying apart from customer chats; resolve and reopen; outsider and cross-channel 404s; upload validation; history after logging out; the admin page and the mobile API. Full suite: 409 passed.

### 2026-12-08 — Waybill QR: camera scan or image upload

**Added**
- The Scan Waybill page has two options: **Scan QR Code** (live camera) and **Upload QR Code** (JPG, JPEG, PNG or WEBP up to 10 MB from the gallery or files). An upload shows a "Reading the QR code…" indicator, and an image with no readable code gets a clear error and a retry option. Typing the code stays as a fallback.
- Uploaded images are decoded in the browser by the same library as the camera. The decoded code then goes to the same server endpoints (`/rider/scan/preview` and `/rider/scan`), so screenshots and uploads get exactly the same order, stage, assignment and duplicate checks. The image is never trusted or stored.
- Pickup confirmation screen: order ID, tracking number, seller name and phone, full pickup address, parcel contents and COD, then a **Confirm Parcel Pickup** button. A success card shows the time and capture method.
- The capture method (`scan` camera, `upload` image, `manual` typed) is saved on the custody transfer and in the `parcel.pickup_confirmed` and `parcel.scan_rejected` log entries. Any other value is rejected.
- Waybills of cancelled or refunded orders are rejected as no longer valid.
- Logistics dashboard: "Picked up today" shows each confirmed pickup with rider, rider ID, time and capture method. The shipment page names the capture method.

**Tests**
- Camera and upload run through the same test as a dataset: refusals, preview contents, confirmation records, duplicate refusal and the dashboard update. Also covered: unknown methods and cancelled-order waybills. Full suite: 403 passed.

### 2026-12-08 — Pickup requests assigned only by the Logistics Admin

**Changed**
- When a seller marks an order Ready for Pickup (sorting-facility flow), a pickup request is created and routed to the logistics partner covering the seller's pickup barangay (`shipments.pickup_partner_id`). It stays Pending until a rider is assigned. If no partner covers the area, admins are alerted and route it from Admin → Logistics → Shipments.
- Only that partner's logistics admin (the `/logistics` owner) can assign, reassign or remove the pickup rider, from Pickup monitoring or the shipment page (web and API), and only to one of its own active riders. Sorting facility staff no longer assign pickup riders (`/hub/parcels/{id}/pickup-rider` was removed); they still dispatch delivery riders. After pickup the partner can only view the parcel.
- Riders cannot claim or drop a pickup. "Decline" on a hub pickup became "Can't make it": the job stays assigned and the logistics admin is told to reassign it.
- The waybill scan confirms a pickup only for the currently assigned rider, whose account must be active and belong to the request's partner. Wrong-rider, unassigned, duplicate and unknown-code scans are refused.

**Added**
- Assignment notification to the rider: order ID, tracking number, seller name and phone, full pickup address, parcel items, COD and pickup instructions (also as structured data for the apps).
- Activity log entries:
  - `parcel.pickup_requested`
  - `parcel.pickup_rider_assigned`, `parcel.pickup_rider_reassigned`, `parcel.pickup_rider_unassigned`
  - `parcel.pickup_assignment_denied`, `parcel.pickup_rider_unavailable`
  - `parcel.pickup_confirmed` (rider, assignment, picked-up time)
  - `parcel.scan_rejected` (reason; the waybill token is never logged)
- Logistics dashboard "Pickup monitoring" (pending first, assigned rider, Assign / Reassign). The shipment page shows who confirmed the pickup and when.

**Tests**
- `PickupAssignmentTest` (8 tests), plus updated custody and end-to-end tests. Full suite: 400 passed.

### 2026-12-08 — Order tracking stages: To Ship → Sorting Facility → Out for Delivery → Successfully Delivered

**Added**
- `App\Support\OrderTracking`: the one mapping from order status and parcel status to a tracking stage. It has no stored column, so it always matches the QR custody scans:
  - **To Ship**: until the pickup rider scans the waybill.
  - **Sorting Facility**: from the pickup scan through the facility scan-in, sorting and delivery-rider assignment. The detail line says whether the parcel is on its way or received; it counts as received only after the facility scans it in.
  - **Out for Delivery**: from the delivery rider's scan-out, including failed attempts.
  - **Successfully Delivered**: after delivery with proof and COD.
  - Direct-flow parcels skip the Sorting Facility stage.
- Every order and parcel payload has a `tracking` field: customer orders (web and API), seller and admin order lists and details, seller API, rider jobs (web and API), logistics shipments, and hub parcels.
- Order tabs (customer, seller, admin; web and API): Sorting Facility, Out for Delivery and Delivered replace Shipping. `?tab=shipping` still works for older links and apps.
- Stage count cards on the admin, seller, logistics, sorting facility and rider dashboards. The customer order page shows a four-step tracker with the current scan detail. The customer history adds the facility steps (arrived at, left, back at the sorting facility).
- Sorting facility "Incoming parcels" tab: parcels picked up and scanned by the rider that the facility has not yet scanned in.
- Logistics shipment tabs cover hub statuses, including a Sorting Facility tab. A partner also sees the hub parcels its riders picked up, read-only, because the facility dispatches them.

**Tests**
- `HubEndToEndTest`: the stage is checked on the customer, seller, admin, facility, rider and logistics pages after each scan. Full suite: 392 passed.

### 2026-12-08 — Parcel custody workflow: QR waybills, sorting facility, COD settlement to Onetap

**Added**
- **Sorting facility (hub) role and panel** (`/hub`, role `hub`, label "Sorting Facility"). `sorting_facilities` + staff pivot. Demo: `hub@onetap.test` at "Onetap Tuguegarao Sorting Facility" (TUG-HUB).
- **QR waybill per parcel**: a unique, unguessable token on every shipment (`ONETAP-WB:{tracking}:{token}`). Printable A6 waybill for sellers (`/seller/orders/{id}/waybill`) and the hub.
- **Custody chain** (`CustodyService`, append-only `parcel_custody_transfers`): seller → pickup rider (rider scan) → facility (staff scan) → delivery rider (rider scan) → customer (delivery proof). Each scan checks the token, the scanner's assignment, and the stage, so no stage can be skipped. A duplicate scan is refused with a clear message. Row locks keep it idempotent. Camera scan (`qr-scanner`) with a typed-code fallback.
- **Hub dispatch** (`HubDispatchService`): the hub assigns pickup riders from any active partner, and delivery riders with partners covering the customer's barangay listed first. It can reassign or unassign, take back parcels returned from failed deliveries, and return parcels to the seller (restocks).
- New shipment statuses: Pickup Assigned, Received at Sorting Facility, Assigned to Delivery Rider, With Delivery Rider, Delivery Attempted, Refused by Customer, Returned to Sorting Facility. Transitions are enforced per flow (`direct` legacy and `hub`).
- **Partner → Onetap COD settlement** (`partner_remittances`, `PartnerRemittanceService`): partners remit what their riders have remitted and the partner has confirmed. Admins count and confirm it (a mismatch marks it disputed), then collections become "Remitted to Admin" and a `cod_settlement` ledger entry is booked (never counted as revenue).
- References and printable receipts for rider remittances (`RR-…`) and partner remittances (`PR-…`). Riders can pick which collections to remit.
- **Admin finance**: COD monitoring (collected, collected today, with riders, with partners, remitted to admin, outstanding, overdue, discrepancies) on Finance and the Dashboard. "COD Remittances" confirm page. "Order Records" per-order table (product price, rider fee, COD, admin fee, seller net, partner, pickup/delivery riders, remittance status) with filters by date, order, seller, rider, partner, status and remittance.
- Rider COD page: total collected, successful deliveries, total remitted, remaining balance.
- Notifications for every handover (seller, facility, riders, customer, partner, admins) and audit log `parcel.custody_transferred`.

**Changed**
- When an active sorting facility exists, new shipments use the hub flow. Otherwise the existing direct partner flow is unchanged.
- Seller earnings for COD orders are released only after the cash reaches Onetap (collection status `remitted_to_admin`).

**Fixed**
- Rider job details did not show the customer's order notes (the seller order was loaded without `order_id`).

**Tests**
- `tests/Feature/Custody/*`: waybill and hub, custody scans (duplicates, wrong scanner, skipped stages), last mile and returns, COD settlement, and `HubEndToEndTest`. That last test runs the full spec example through HTTP: ₱1,000 + ₱100 rider fee = ₱1,100 COD, admin fee ₱56.10, seller net ₱943.90 released after admin settlement. Full suite: 391 passed.

### 2026-12-07 — Seller-paid admin fee: lifecycle, ledger and dashboards

**Changed**
- Completion posting (`EarningsService::postCompletion`) runs once per seller order: the order row is locked and the unique commission row guards repeats. It records the gross sale (credit) and the admin fee (debit), both linked to the order and the shop; only the net is credited to the pending balance. Nothing is posted for pending, processing, shipped, delivered or cancelled orders.
- Refund approval reverses the admin fee with a matching credit, once per refund.
- Seller order settlement carries a fee `state`: pending (expected), deducted (completed), waived (cancelled), reversed (refunded/returned).
- Seller dashboard: gross product sales, admin fees deducted, net earnings, pending earnings, available balance, completed, cancelled and pending orders.
- Admin dashboard: total admin revenue, gross product sales, admin fees collected, seller earnings, alongside completed/cancelled orders and recent transactions.

**Tests**
- `SellerAdminFeeLifecycleTest`: single posting on repeated completion, no postings before completion, cancel restores stock and charges nothing, dashboard figures. Full suite: 367 passed.

### 2026-12-07 — Addresses limited to Tuguegarao City

**Added**
- `App\Support\ServiceLocation`: the one source for the service area — Region II (Cagayan Valley), province Cagayan Valley, Tuguegarao City and its 49 barangays. Shared with every page (`serviceLocation`) and the API (`/config.service_location`).
- Registration asks for a delivery address (house no./street/purok, barangay dropdown with "Select Barangay", optional postal code) and saves it as the default address. Mobile number is now required at sign-up (it is the address's contact number).
- `LocationFields` component (barangay dropdown + read-only city, province, region) used by sign-up, the address book, the seller application and shop settings.

**Changed**
- Customer addresses (web and API) and shop pickup addresses only accept a listed barangay; region, province and city are always set by the server, whatever the client sends.
- Addresses are shown in one format: street, barangay, city, province, region.
- Existing addresses outside Tuguegarao are kept as they are; editing one requires picking a Tuguegarao barangay.

### 2026-12-07 — Admin fee charged to sellers

**Changed**
- The 5.61% admin fee is now deducted from the seller's earning and is no longer added to the customer's total. Customers pay products + rider fee − voucher; COD amounts and payments follow.
- Customer pages and API responses no longer show the admin fee. Seller and admin order pages show "Customer pays" and the seller settlement (product total − admin fee − shop voucher = earning) side by side. Seller dashboard, income statement and the seller API show admin fees deducted.
- Refunds return the products only; the seller's earning is clawed back and the full admin fee reversed.
- Finance reports count admin fees from completed orders (like commission). The setting is now "Seller admin fee" and is not public.

### 2026-12-07 — Standard pricing: 5.61% admin fee (first version, customer-paid; superseded above)

**Added**
- `OrderPricingService`: the one pricing rule for the whole system — `total = products + products × 5.61% + rider fee − voucher`, admin fee rounded half-up to the centavo, per seller order (order = sum of shops).
- Setting `finance.admin_fee_rate` (default 5.61, public). Placed orders keep their rate.
- Migration `2026_12_07_100000_add_admin_fee_to_orders` (applied to MySQL, additive): `orders.admin_fee_total`, `seller_orders.admin_fee_rate` + `admin_fee`, `refunds.items_amount` + `admin_fee`. Older orders keep a 0 admin fee, which is what those customers paid.
- `transactions.type = admin_fee`: credit on completion, debit when a refund returns it.
- `pricing` breakdown (products, admin fee, rider fee, voucher, total) in the cart, checkout, order placed, customer/seller/admin order pages, rider delivery and logistics shipment pages, and the API. Shared `PriceBreakdown` component.
- Finance reports and CSV: product sales, admin fees, rider fees; net revenue = commission + admin fees − platform vouchers. The admin dashboard revenue card uses the same report.
- `tests/Feature/OrderPricingTest.php`.

**Changed**
- Sellers no longer pay commission on new orders (`commission_rate`/`commission_amount` = 0); the `finance.commission_rate` setting was removed from the schema. Seller earning = product subtotal − shop-funded voucher.
- Shipment COD amounts, payment rows and grand totals include the admin fee.
- Refunds return products + their admin fee (not the rider fee).

### 2026-11-16 — API ready for the customer, seller and rider mobile apps

**Added**
- Per-app sign-in (`app: customer|seller|rider`, 403 `app_not_allowed` for accounts that can't use that app); tokens named `<app>:<device>`; richer `/auth/me` (`apps[]`, seller shop and rider summaries).
- Sign out of all devices; forgot/reset password with a 6-digit emailed code (15 minutes, 5 tries, no account discovery); password change that keeps the current phone signed in.
- Per-token password confirmation (`POST /auth/confirm-password`, `api.password.confirmed` middleware, 423 `password_confirmation_required`) guarding seller finance, like the web "confirm password" step.
- In-app account deletion with blockers (open orders, shop money/payouts, rider jobs/cash; staff excluded) that anonymizes personal details and revokes all access.
- Push-notification groundwork: `device_tokens` table, `POST/DELETE /devices`, a `PushChannel` that sends every in-app alert to the right app (log driver until Firebase credentials are added).
- Public `/config` and `/home` endpoints.
- Customer app: chat with shops (shared with the seller inbox, polling with `after_id`), pending and written reviews, identity verification upload, "Sell on Onetap" application.
- Seller app: shop profile, branding and vacation; inventory; review replies; automated replies (incl. off-work hours and on/off); finance overview, statement, transactions, bank accounts and withdrawals; vouchers, promotions and referrals.
- Rider app: profile, phone update, shift log, and the web app's delivery tabs (`?tab=`, per-tab counts, search).
- Migration `2026_11_16_140000_create_device_tokens_and_token_confirmation` (applied to MySQL).
- 27 tests in `tests/Feature/MobileApi`; API_DOCUMENTATION.md rewritten as a per-app guide for the mobile team.

**Changed**
- Seller shop settings and finance logic moved into `ShopProfileService` and `SellerFinanceService`, shared by the Seller Center and the API.
- Chat "unread" now counts messages from the other side since the chat was last opened, so an automated shop reply no longer hides an unread customer message (web seller inbox too).

**Fixed**
- Creating a voucher or promotion without `is_active` returned a 500 from the API (the new record wasn't reloaded).

### 2026-11-16 — Phase 9 (Testing and Finalization)

**Added**
- Permission sweep, end-to-end workflow and security tests (26 tests in `tests/Feature/Phase9`).
- `SecurityHeaders` middleware (frame, content-type, referrer and permissions policies; HSTS over HTTPS).
- Rate limits on refund requests, reviews, starting a chat, identity uploads and seller applications.
- Audit entries for promotion edits and deletions.

**Fixed**
- The admin order page crashed for delivered orders with a proof photo (wrong route name).
- The customer order history skipped the delivery steps, so it didn't match the "Out for delivery" tracking status; it now includes them (web and API).

**Changed**
- Seller automated replies: a new **off-work message** below the greeting, with working days and opening/closing times (overnight hours supported, read in the marketplace timezone). Customers who message outside those hours get it instead of the greeting, at most once every 12 hours per chat; vacation mode's away message still takes priority. Migration `2026_11_16_130000_add_schedule_to_shop_auto_replies` adds a nullable `schedule` column (applied to MySQL). 6 tests in `OffWorkMessageTest.php`.
- Automated replies: **On/Off switches** in the top-right of the Greeting and Off-work message cards (new `Switch` component; `PATCH /seller/auto-replies/{reply}/active` changes only on/off). With nothing saved yet, switching the greeting on opens its form and switching the off-work message on saves it. Saving the off-work hours no longer changes its on/off state.
- Product pages show the seller's shop above the product details: logo, name, city, products, rating, completed orders and join date, with **Chat seller** (guests are sent to sign in; hidden for staff) and **View shop** buttons. A seller viewing their own product gets a Seller Center link instead of a chat button.
- The starter user screen (`/crud`) now follows Admin → Users rules: audited, strong passwords, roles replaced instead of added, no self-demotion, administrators cannot be deleted.

### 2026-11-16 — Phase 8 (System Integration)

**Added**
- `Communication\Notifier` and a generic `Alert` notification: cross-panel alerts for admins, sellers, customers, logistics partners and riders, sent after commit.
- Settings: "Shipments no logistics partner covers" and "Also email users" toggles; the admin team email now receives the enabled admin alerts.
- Notification bell (unread badge, latest alerts, mark all read) for the admin, seller and logistics panels and the rider app; `/notifications/*` web routes and `/api/v1/notifications`.
- Seller API (dashboard, products with photos, stock, orders), logistics API (dashboard, shipments, assign/unassign, riders) and customer refund/review endpoints.
- Admin Platform Vouchers screen; Onetap-funded vouchers with a `platform_voucher` ledger entry and net revenue in Finance (overview, monthly report, CSV).
- 20 tests in `tests/Feature/Phase8`.

**Changed**
- Price sort and price filters use promotion prices.
- Platform vouchers can be used once per order and no longer reduce the seller's earning.
- The rider assignment alert links to the job; the generic "order refunded" alert was replaced by the refund decision alert.
- The voucher manager is shared by the Seller Center and the admin panel.
- The checkout voucher box mentions Onetap codes.

**Fixed**
- The login-throttle test no longer fails when the countdown ticks from 60 to 59 seconds.

### 2026-11-16 — Phase 7 (Rider Panel)

**Added**
- Migration `2026_11_16_120000_create_rider_shifts_and_rider_pay`: a `rider_shifts` log and `logistics_partners.rider_fee_per_delivery`.
- **`RiderShiftService`:** sign in/out of shifts, available/unavailable, and an on-shift check before any delivery update.
- **`DeliveryService`:** rider-side delivery flow (decline, accept, step by step to out for delivery, failed attempts, try again, return to shop). `complete()` saves the private proof photo, recipient, GPS and COD collection (discrepancies flagged), then marks the parcel Delivered and the order paid when the cash covers it. Also computes daily earnings.
- Rider app (mobile-first): Home with shift controls and today's numbers, Deliveries (tabs, search, job page with next-step buttons, call/maps links, camera proof form), COD (remit, collections, 7-day earnings, history) and Profile (contact number, password, shifts). Tab badges show new jobs and cash in hand.
- Rider REST API: dashboard, availability, assignments, delivery detail, status, proof upload, proof photo, COD and remittances.
- Private proof-photo routes for the rider, the owning logistics partner (shown on the shipment page with a GPS map link) and admins (linked from the admin order page).
- Rider pay per delivery: editable by admins on the partner form and by operators on the Coverage page.
- 30 tests in `tests/Feature/Phase7`.

**Changed**
- `StatCard` has a `compact` mode for two-up phone layouts.
- The demo seeder gives Onetap Express a ₱35 rider fee.

### 2026-11-16 — Phase 6 (Logistics Panel)

**Added**
- **`ShipmentStatusService`:** the full delivery flow, with seller-order sync (picked up → Shipping, delivered → Delivered, returned → Returned), history with GPS, attempt counting and closing rider jobs.
- **`DispatchService`:** assign, reassign and unassign riders, redelivery jobs, and admin routing of uncovered shipments. Riders get a `DeliveryAssigned` notification.
- **`RemittanceService`:** rider remittance submission, and confirmation (ledger entry) or dispute on mismatch.
- **`RiderService`:** create, update, approve and suspend riders (suspension requeues uncollected pickups), plus rider performance.
- **`CoverageService`:** shared by the admin and logistics screens, with case-insensitive duplicates.
- **Logistics Panel:** dashboard, shipments (tabs, detail, assign, reschedule, return), riders (list, add, edit, approve, suspend, performance), coverage, daily COD, remittances (count and confirm), earnings with a 12-month report and CSV.
- **Admin:** "Route to partner" on shipment monitoring, with a "No partner yet" filter and banner.
- `logistics.partner` middleware and sidebar badges.
- 26 feature tests (241 total).

**Changed**
- Cancelling a packed order closes its waiting shipment and rider job.
- Admin rider suspension now uses `RiderService`, so it also requeues pickups.
- `ShipmentStatus` gained a transition map and tab groups.

**Fixed**
- A flaky admin user-search test (a Faker name could contain the search term).

### 2026-11-16 — Phase 5 (Seller Center)

**Added**
- **Seller Center:**
  - Dashboard with a 30-day sales chart, orders to ship and low stock.
  - Products with photo uploads, variations, the review workflow and an inventory page.
  - Orders: accept, ready for pickup (creates a routed COD shipment) and cancel.
  - Shop settings (profile, logo and banner, template, accent color, announcement, vacation mode), chat inbox, automated replies (greeting, away, keyword) and review replies.
  - Password-confirmed finance: balance, withdrawals, encrypted payout accounts, income statement, transactions.
  - Marketing: vouchers, promotions, referrals.
- **Services:** `SellerProductService`, `SellerOrderService`, `ShipmentService`, `PricingService`, `VoucherService`.
- **Middleware:** `seller.shop`, plus the `/confirm-password` page for `password.confirm`.
- **Storefront, cart, checkout and API now apply promotions and per-shop vouchers.** Commission is charged on the discounted items; the shop funds its own vouchers.
- **Migration:** `seller_orders.voucher_id`.
- **Shop pages** use the seller's template, accent color and announcement. `/register?ref=CODE` prefills the referral code.
- 43 feature tests (213 total).

**Changed**
- Seller role tests now require an approved shop.
- The `NewSellerOrder` notification links to the seller's order page.

### 2026-11-16 — Phase 4 (Customer Panel)

**Added**
- **Storefront:** home sections from live data, search with filters and sorts, product pages (gallery, variations, stock, reviews, related), shop pages.
- **Cart and checkout:** cart grouped by seller with per-shop delivery quotes from partner coverage, and a COD checkout that splits orders per shop, reserves stock and fixes commission in one transaction.
- **My Account:** purchases with tracking, cancel, order received, returns, reviews, notifications, chat with shops (auto-greeting), profile and photo, addresses, security (password, sessions), verification upload, and the seller application.
- **Services:** `CartService`, `ShippingFeeService`, `CheckoutService`, `CustomerOrderService`, `EarningsService` (completion postings and hold release), `ReviewService`, `ChatService`, `AccountService`, `Storefront`.
- **Notifications:** `OrderPlaced`, `NewSellerOrder`, and `OrderStatusUpdated` (sent after commit).
- **`onetap:release-earnings`** command, scheduled hourly.
- **Migration:** `seller_orders.earnings_released_at`.
- **API:** catalog and customer endpoints (profile, addresses, cart, orders).
- **`DemoCatalogSeeder`** (local only): 3 shops, 18 products, images, banners.
- 43 feature tests (169 total).

**Fixed**
- Login no longer returns users to a page their role can't open.
- An N+1 lazy load in checkout.
- A stale relation in the seller application.
- A chat page crash caused by the Promise from `scrollIntoView()`.

### 2026-11-15 — Phase 3 (Admin Panel)

**Added**
- The complete admin panel: 61 routes and 25 pages.
  - Dashboard with KPIs and a sales chart.
  - Users, verification, sellers, products, categories, orders, returns and refunds.
  - Logistics partners and coverage, riders, shipment and COD monitoring.
  - Finance overview, transactions with CSV export, seller settlements, and monthly reports with CSV export.
  - Settings (9 groups) and the audit log viewer.
- Shared domain services: order status machine, inventory ledger, refunds, money ledger and seller balances, withdrawals, finance reports, seller approval, product moderation, account management, logistics partners, and a settings schema.
- Settings are wired into the login lockout, the API rate limit, API token expiry and the frontend's public settings.
- Sidebar work-queue badges.
- Admin components: `ActionButton` (confirm + reason + submit), filter selects, date range, status tabs, detail list.
- 14 model factories and 71 feature tests (126 total, all passing).

**Changed**
- The starter CRUD validates roles and syncs them through `user_roles`. It is no longer in the nav.
- Money totals are normalized to two-decimal strings (`App\Support\Money`).
- `Card` has `min-w-0` so tables scroll inside it on phones.

**Removed**
- The unused starter demo page `Pages/Dashboard.jsx`.

**Fixed**
- Saving a setting now also clears the cached public settings.

### 2026-11-15 — Security dependency update
- Updated Composer packages within the existing ranges (Laravel 13.42.0, inertia-laravel 3.7.0, league/commonmark 2.10.7, Symfony patches; transitive guzzle 8 and symfony/yaml 8). This cleared all 12 `composer audit` advisories.
- `npm audit fix` updated axios to 1.21.1 and follow-redirects to 1.16.3, clearing 2 high-severity advisories.
- The test suite (55) and the production build pass on the new versions.

### 2026-11-15 — Phase 2 (core foundation)

**Added**
- Laravel Sanctum, with a versioned `/api/v1` API: `auth/register`, `auth/login`, `auth/logout`, `auth/me`, `categories`.
- 11 domain migrations creating every ERD table (identity, RBAC, logistics, catalog, marketing, ordering, shipments, finance, communication, administration). They are applied to `onetap-shop`.
- 48 Eloquent models and 23 status enums.
- Roles and permissions: `role` and `active` middleware, plus seeders for roles, permissions, settings, categories and demo accounts.
- Registration with a customer profile, referral code and cart; login by email or username with throttling; audit logging.
- Onetap branding, a UI component kit, and Admin, Seller, Logistics, Rider (mobile) and Customer (storefront) layouts with dashboards that read live data.
- Inertia error page for 403, 404, 429, 500 and 503.
- 47 new feature tests (55 total, all passing).

**Changed**
- Moved the starter from `frontend/` to the repo root. Its `AGENTS.md` is now `LARAVEL_GUIDELINES.md`.
- `/` is the public storefront, the login page moved to `/login`, and `/dashboard` redirects to the user's own panel.
- Users are soft-deleted.
- The starter CRUD now requires the admin role.
- The starter Header and Sidebar now take per-panel navigation.
- Pages are code-split.
- Starter tests were updated for the new routes, the `login` field and admin-only CRUD.

**Fixed**
- Starter Header: `IconUsers` was used without being imported, and the avatar pointed at a personal photo.

### 2026-11-15 — Phase 1 (planning)
- Cloned the Baseplate React starter (Laravel 13 + Inertia + React 19).
- Added ARCHITECTURE.md, DATABASE.md (ERD), API_DOCUMENTATION.md, MODULES.md, DEVELOPMENT.md.
