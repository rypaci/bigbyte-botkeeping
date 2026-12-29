# BigByte Project Requirements and Working Context

Last reviewed: 2026-12-28

This file records the user's persistent project preferences and the requirements established in this workspace. Treat it as living project context and update it when the user changes a requirement.

## Project names and locations

- **Web** always means the Laravel project at `C:\Users\PC\bigbyte-botkeeping`.
- **App** always means the Flutter project at `C:\Users\PC\bigbyte-botkeeping\bigbyte-smart-water-monitoring`.
- Work in the requested project and account for the shared Web/App data contract when changing order, inventory, image, or status behavior.

## Versions and compatibility

- Web uses Laravel Framework `5.2.*` (from `composer.json`). Use Laravel 5.2 compatible APIs and validation rules. In particular, do not use later validation rules such as `nullable`; database query `get()` and `pluck()` results may be arrays rather than Collections.
- App `pubspec.yaml` version currently reads `1.2.2+11`; SDK constraint is `^3.7.2`.
- Branch snapshot on 2026-12-28: Web `fix/web-shop-role-visibility`; App `feature/app-workflow-updates`. Branch names can change; check Git before branch-sensitive work.
- Keep DM Sans as the visual font in both projects unless the user asks otherwise.

## Local development setup

The user's current Windows local test setup is:

```powershell
cd C:\Users\PC\bigbyte-botkeeping\
php artisan serve --host=127.0.0.1 --port=8000

cd C:\Users\PC\bigbyte-botkeeping\bigbyte-smart-water-monitoring\
flutter run -d chrome --dart-define=BOTKEEPING_API_URL=http://127.0.0.1:8000
```

XAMPP Apache and MySQL may be running in the background. MySQL is used by Laravel; `artisan serve` serves the Laravel app. Keep local Flutter-to-Laravel CORS working, including preflight headers `Authorization`, `Cache-Control`, `Content-Type`, and `Pragma`. Binary file responses must receive headers via the Symfony response headers bag, not Laravel's `header()` method.

The developer actively tests against this local setup (the reason for the local serve commands above). After editing Laravel code, restart `php artisan serve` so PHP's opcache picks up the changes; after editing Flutter code, restart (or hot-restart) `flutter run` so the new build is served. Keep local-dev compatibility in mind (`local_dev` auth flags, CORS, and `http://127.0.0.1:8000`).

## App roles, Firebase, and monitoring

- The App is Flutter and serves both smart water monitoring / pond management and Botkeeping shop/order workflows. Keep these domains working together without treating either as the whole app.
- Firebase Authentication identifies users. Firestore `users/{uid}` profiles provide role and profile data; users without a role default to `customer`. Roles include customer, subscriber, farm operator, branch manager, and admin.
- Realtime Database provides ESP32 device and sensor data. Device access must remain scoped to assigned modules where rules support it. Do not assume UI role checks replace database rules. Some global sensor/device paths may remain broadly readable to authenticated clients.
- Subscribers monitor assigned online devices, sensor history/diagnostics, and pump controls. Automatic/manual controls require an assigned online device; manual controls are available in Manual mode. Missing/invalid pH or salinity should display as `N/A`. Ammonia Risk Estimate is a derived indicator from pH, temperature, and species profile, not a direct ammonia sensor.
- Shared water-level thresholds: low/refill below 80%, normal/refill stop at 95%, overflow at 100%. Keep dashboard colors and ESP32 settings aligned with these thresholds.
- Sensor/device work must preserve BLE/WiFi ESP32 compatibility and follow `bigbyte-smart-water-monitoring/docs/ESP32_SETUP.md` before changing firmware or pairing instructions.
- Keep the committed Firebase project configuration. Do not replace it with a new project config for routine work. Profile/module assignment works without Cloud Functions; Auth email changes and account deletion require the optional management Cloud Function and Blaze plan. Unpair/transfer owned modules before deleting an account.

## App and Web integration boundaries

- Laravel SQL is the source of truth for Botkeeping catalog/inventory, order records, POS, and navigation preferences. Flutter accesses these through the Laravel API; never add Flutter-side MySQL access or copy SQL orders into Firestore.
- Firebase Auth plus the Firestore role profile authenticates App API requests. Hosted inventory writes verify the Firebase admin. Local inventory bypass is restricted to loopback when `BOTKEEPING_INVENTORY_ALLOW_LOCAL_DEV=true`; keep it false on hosted servers.
- Order images are stored privately by the Botkeeping server and served through authenticated API access. Firebase Storage is not used for order photos.
- The App's admin POS is for catalog browsing/editing and stock additions; it does not record sales. Subscribers retain their customer-facing Shop and Your Orders flow alongside the Farm Shop and Inventory tabs. Subscriber order views live together under one Orders sidebar tab with four inner tabs: Your Orders, Pending, Ongoing, and Completed.
- Navigation preferences live in Botkeeping SQL, keyed by user and role. Keep role catalogs/defaults aligned with `lib/navigation_catalog.dart`; changing active role must clear stale role-specific preferences.
- Release builds use the hosted Botkeeping HTTPS origin by default; local Chrome uses `127.0.0.1:8000`, Android emulator uses `10.0.2.2:8000`, and physical devices need the PC LAN address. Never put database credentials in Flutter.
- App release version is in `pubspec.yaml`. For tagged Android releases, bump marketing version and monotonically increasing build number first, merge the bump to `main`, then tag that matching version. Merging to `main` alone does not ship; a pushed version tag triggers distribution. Do not push or publish without explicit user instruction.

## Courses account handoff

- Courses is available in the customer and subscriber roles. Flutter must open the course site in the external browser; do not embed it in a WebView.
- Show a working Courses tab and SSO launch for customer and subscriber roles. Do not expose Courses tabs to admin, branch manager, or farm operator roles.
- Flutter sends the current Firebase ID token to Laravel over HTTPS. Laravel verifies the customer or subscriber role and verified email, then issues a random, short-lived, one-use ticket. Store only the ticket hash and encrypt the Google provider ID token at rest; do not put Firebase tokens or identity details in the browser URL.
- The `/courses/app-login` route redeems that ticket server-to-server using a shared secret, verifies that the Google ID token is valid and has the same verified email, and signs in through the existing Better Auth Google ID-token flow. Link an existing verified course account by matching email only; never change course roles. New app users become `student` learners.
- Creating/signing into a learner account does not enroll the user in paid courses.
- Verified BigByte Courses email/password accounts can also sign in to the App. The App sends credentials only to the Laravel API over HTTPS. Laravel verifies them server-to-server with Courses using the shared secret, checks the Firebase account and App role, and returns a short-lived Firebase custom token. Never store or log the Courses password in the App, Firebase profile, or server logs.
- Laravel signs Firebase custom tokens locally using a Firebase service-account key file. Keep the file outside the repository and web root, and make it available only to the Laravel server. The key is highly sensitive because it can sign tokens for any Firebase UID; never put it in Flutter or commit it.
- A Courses account signing in to the App receives only the App `customer` role. Never copy Courses `instructor` or `admin` roles into App roles. Existing App staff accounts cannot be signed in through the Courses credential bridge.
- Courses credential verification requires a verified Courses email and uses the existing Courses login rate limit. Password resets for these accounts remain managed by Courses.
- The App-to-Courses handoff for customer and subscriber accounts still requires a Google provider linked to the Firebase account so the App can supply a Google ID token; this reverse Courses-password sign-in does not change that requirement.
- Keep SSO secrets server-only, require HTTPS outside loopback local development, and reject expired/replayed tickets or any app role other than `customer` or `subscriber` for this App-to-Courses handoff.

## Orders and authorization

- Staff order dashboards in App and Web play the supplied `new order ding.mp3` once for each pending order on first load in a signed-in session, and once when a newly submitted order is detected while the session remains active. Browser autoplay restrictions should queue the sound until the next user interaction rather than dropping it.
- On Android, the App also posts a system notification for each pending (`submitted`) order detected by signed-in admin, branch manager, farm operator, and subscriber accounts, including pending orders on initial load and newly detected orders during the active session. This uses the App's order polling; delivery is not guaranteed while the app is fully closed or force-stopped.
- Orders are shared between App and Web through Botkeeping's SQL order records and the App order API. An override saved on either side must be visible in both.
- Order conversations are scoped to one order and are text-only. The customer and assigned farm operator or subscriber can send messages while the order is active. Admins and branch managers can read conversations for pending, ongoing, and delivered orders, and can send text messages while an order is pending or ongoing. Supervisor messages identify the verified admin or branch manager role and target the assigned approver. If a pending order has no approver yet, supervisor messages remain unassigned and become assigned to the approver when an operator claims the order. Sending a supervisor message never claims or reassigns the order or sets the customer as its recipient. Supervisors do not mark participant messages as read; delivered-order conversations remain read-only for supervisors. Previously participating farm operators and subscribers retain read-only access to their conversation archives after an order closes. Status changes appear in the conversation and count as unread messages.
- Admin, branch manager, farm operator, and subscriber can override orders according to the user's stated role permissions. Subscribers can override pending and ongoing orders and perform the requested delivery/Maxim payment workflow; subscriber status changes must follow the permitted order workflow. Admin and branch manager can confirm customer and delivery payment proofs. Farm operators and subscribers handle order approvals and farm steps. Preserve role-specific actions and server-side authorization; a UI-only permission is insufficient.
- Admin and branch manager have full-detail/status override capability as allowed by existing workflow rules. Farm operator and subscriber can edit order details, items, and price within their allowed pending/ongoing states. Do not let invalid transitions or closed orders be reopened accidentally.
- Full override includes customer name/contact, fulfillment, payment method, delivery address, customer note, item quantities, adding/removing items, total, and (for roles permitted) status.
- The App override item picker uses current active Shop inventory, shows available stock and variants, prevents over-adding, uses a trash icon to remove items, and closes after Add; tap `+` to reopen it. Keep its controls within the mobile dialog without horizontal overflow.
- Changing items/pricing/fulfillment/payment after payment workflow has begun must invalidate stale proof/quote data and restart the order at the correct approval/payment step. App should progress according to saved status, not merely because a photo exists.
- While payment proof is pending review, the customer-facing App should show a waiting-for-approval state instead of revealing a photo prematurely. Once proof is submitted and review is authorized, display it to the reviewers. If there is no uploaded image, show the agreed no-image placeholder clearly in both App and Web.
- Keep completed/delivered and rejected/cancelled orders distinguishable. Web Bigbyte App Orders and Sales should provide separate completed and cancelled views. Cancelled/rejected orders must not deduct stock.
- App order payment/status actions and their Web views must be consistent. Keep modal dialogs centered, theme-aligned, readable, and resistant to text overflow.

## Inventory, Shop, and POS

- Shop cards and order pickers must use accurate available stock. Show parent products and each sellable variant (for example `Crabs - XL`) with its own price and available stock.
- Admins can group separate shop products into one customer-facing display card from the app and web editors, with editable display title, description, optional display-only price, and a display photo selected from any product's shop photo. The card shows combined available stock and opens one product detail view with the source products and their size variants separately selectable and directly addable to cart. Checkout, order items, inventory deductions, POS records, and actual prices remain tied to the selected original product and variant. Apply the group through the SQL API and a manual migration; never merge inventory records.
- After a farm operator sends the item photo for an order, they can replace it while the order remains in `item_photo_sent`; the replacement updates the existing order photo without advancing or resetting order status.
- Inventory availability must account for received stock, POS sales, delivered order deductions, and active reservations. Reserve stock for ongoing orders to prevent concurrent orders from exceeding stock; release reservations for cancellation/rejection and finalize/deduct when orders complete. Keep App and Web stock views aligned.
- POS variants must preserve both `product_id` and `variant_id` through search, selection, save, edit, reports, and stock deduction. POS sales are stored in `p_o_s_sales` and line items in `p_o_s_soldstocks`; variant IDs belong on the sold-stock rows. A POS sale is not an App order.
- Web POS autocomplete must search parent and variant entries with corresponding stock/price. Enter must add the selected item or show a clear error; never silently ignore failed lookup or invalid quantity.
- `BigbyteAppController::shop()` computes `stock_remaining` from `inventories`, `p_o_s_soldstocks`, `inventory_order_deductions`, and `inventory_order_reservations`. The last two come from migrations dated 2026-12-15 and 2026-12-23 and may not be applied on every environment. Any query referencing them must be guarded with `Schema::hasTable(...)` (defaulting to 0) so a missing migration cannot 500 the shop page; the deductions/reservations subqueries in `stock_remaining` are guarded accordingly. Migrations are not auto-run on deploy — the `Migrate` workflow is manual and defaults to `pretend=true`, so run it with `pretend=false` after shipping migration files.

## Images

- Product images should load in Shop cards, detail dialogs, order views, and Web admin editing. Image URLs from the local API must be reachable from the browser and support CORS.
- Allow product/card photos to be edited in Web and App admin flows using a transport supported by each platform; do not pass unsupported `MultipartFile` objects through Dart IO when running Flutter Web.
- Use the user's supplied `no image.jpg` placeholder for missing-image states, including order/payment/transaction views, with appropriate fit and bounds.
- Do not show pending customer payment-proof photos before the order status allows review.

## UI preferences

- Keep existing Bigbyte theme colors. Override buttons use the requested light brown treatment.
- In mobile Shop cards/details, center and size product photos deliberately; keep wording away from dialog edges and place close controls where requested. Preserve the top-right X close button and any requested separate Close action.
- Avoid clipped/overflowing text and controls in order dialogs and tables.
- Account tabs should load on first visit and preserve their state when users switch tabs. Keep inactive tabs from doing unnecessary work where their existing live data flow allows it.

## Collaboration and delivery preferences

- Do not push or publish changes unless the user explicitly asks to push those updates. User has asked to keep some work local for review; honor the latest push instruction for each task.
- Do not run tests unless the user asks. For a requested fix, inspect the relevant code and perform only appropriate non-test checks (such as syntax/diff checks) unless told otherwise.
- Preserve unrelated existing changes; do not reset/revert user work. Report what changed and what checks were run.
- When the user asks about a project, apply these requirements before editing and check existing local project guidance first.
