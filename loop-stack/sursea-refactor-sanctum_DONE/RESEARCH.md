# Research Log

## Context & Prior Work

### 1. Existing Architecture & Codebase Ground Truth
- **Framework & Stack**: Laravel 13 (`laravel/framework: ^13.17`, PHP `^8.3`, PHPUnit `^12.5`). `laravel/sanctum` is not yet installed in `composer.json`, `App\Models\User` does not yet use `HasApiTokens`, and `bootstrap/app.php` currently only loads `routes/web.php` with a single custom middleware alias (`'role' => \App\Http\Middleware\RoleMiddleware::class`).
- **Base Controller (`app/Http/Controllers/Controller.php`, 1,086 lines)**:
  - Holds system constants (`PASSENGER_FARE = 150`, `CARGO_FEE = 25`, `PASSENGER_TICKET_PREFIX = '1000'`, `CARGO_TICKET_PREFIX = '2000'`, `CLOSED_TRIP_STATUSES`, `OPERATOR_DOCUMENT_REQUIREMENTS`) and shared `public static` helper methods for authentication, data queries, view-model formatting, notifications, sidebar menus, badges, and CSV streaming.
  - Blade views and controllers call `Controller::...` static methods directly.
- **Test Suite Compatibility Constraint**: `tests/Feature/SurseaSystemTest.php` (27 feature tests, 143 assertions) authenticates test requests via `$this->withSession(['user' => Controller::userToArray($user)])`. Any refactoring toward Laravel Auth / Sanctum must maintain backward compatibility with `session('user')` and `Controller::userToArray()` so all existing feature tests and Blade templates continue to pass.

### 2. Controller & Portal CRUD Audit
- **`AuthController`**:
  - `login()` allows special `admin` account to log in regardless of the selected `role` tab (`passenger` or `operator`), blocks unapproved/rejected/needs-info operators with descriptive errors, regenerates the session, and populates `session('user')`.
  - `register()` should also call `$request->session()->regenerate()` when logging in a new passenger and issue a Sanctum token.
- **`PassengerController` CRUD Fixes Needed**:
  1. `seatCancel()` and `reservationDelete()` must mark `Manifest.status = 'Cancelled'`, update `PassengerTransaction.status = 'Cancelled'`, and decrement `Trip.reserved` / recalculate `Trip.seats_left` & `Trip.op_status`.
  2. `cargoForm()` and `cargoStore()` must check `if ($trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true))` to block cargo bookings on closed/cancelled trips.
  3. `profilePassword()` must require a non-empty new password (`password` or `new_password`).
  4. `profileSave()` must sync `Manifest` and `PassengerTransaction` `username` when the passenger changes their `username`.
  5. `transactionDelete()` must restore `Trip.reserved` or decrement `Trip.cargo_count` when deleting an active reservation or pending cargo transaction.
- **`OperatorController` CRUD Fixes Needed**:
  1. `profileSave()` must cascade vessel name (`lantsa`) updates to `Trip`, `Manifest`, `Cargo`, `RouteRequest`, and `Lantsa` records for that operator.
  2. `routeUpdate()` and `routeDelete()` must support both `RouteRequest` (`RR-...`) and `Lantsa` (`LR-...`) route records.
  3. `checkinVerify()`, `checkinDelete()`, `cargoStatus()`, `cargoUpdate()`, `cargoDelete()`, and `tripStatus()` must sync `PassengerTransaction.status` and `Trip` seat/cargo counters accurately.
- **`AdminController` CRUD Fixes Needed**:
  1. `accountStore()` must return validation errors (`withErrors`) on duplicate username/email and support creating Admin, Operator, and Passenger accounts cleanly.
  2. `accountDelete()` must protect the special Admin account (`admin` / `admin@sursea.example`) and the currently logged-in admin, revoke Sanctum tokens, and clean up operator PDF documents from `Storage::disk('local')`.
  3. `manifestVerify()`, `manifestStatus()`, `manifestDelete()`, `cargoStatus()`, and `cargoDelete()` must sync `PassengerTransaction.status` and `Trip.reserved` / `Trip.cargo_count`.

---

## External Knowledge & Resources

### 1. Composer & `laravel/sanctum` Installation
- A complete local package of **`laravel/sanctum` v4.3.3** (supporting `"illuminate/*": "^11.0|^12.0|^13.0"`) exists at `C:\wamp64\www\it315\vendor\laravel\sanctum`.
- It can be installed into `c:\wamp64\www\sursea` by copying `C:\wamp64\www\it315\vendor\laravel\sanctum` to `c:\wamp64\www\sursea\vendor\laravel\sanctum`, adding `"laravel/sanctum": "^4.3"` and PSR-4 / composer autoload entries, registering `Laravel\Sanctum\SanctumServiceProvider::class` in `bootstrap/providers.php`, adding `config/sanctum.php`, and adding the `personal_access_tokens` migration (`database/migrations/0001_01_01_000004_create_personal_access_tokens_table.php`).

### 2. Sanctum Role & Ability Architecture (`passenger`, `operator`, special `admin`)
- **`App\Models\User`**:
  - Use `Laravel\Sanctum\HasApiTokens`.
  - Add `sanctumAbilities(): array` returning role-scoped abilities:
    - Passenger: `['role:passenger', 'passenger']`
    - Operator: `['role:operator', 'operator']`
    - Special Admin: `['role:admin', 'admin', 'role:operator', 'role:passenger']` (or `['role:admin', 'admin']`)
  - Add `isSpecialAdmin(): bool` and role helpers (`isAdmin()`, `isOperator()`, `isPassenger()`).
- **Token Issuance & Verification**:
  - `AuthController::login()` and `AuthController::register()` issue a Sanctum token (`createToken('sursea-'.$user->role, $user->sanctumAbilities())`) and store `sanctum_token` and `sanctum_token_id` in `session('user')`.
  - `AuthController::logout()` revokes the user's Sanctum tokens (`$user?->tokens()->delete()`).
  - `Controller::currentUser()` resolves the user from `session('user.id')` OR `Auth::guard('sanctum')->user()` (or Bearer token via `PersonalAccessToken::findToken(request()->bearerToken())`), attaches the active `PersonalAccessToken` via `$user->withAccessToken($accessToken)`, and verifies Sanctum abilities in `RoleMiddleware`.
  - Register `'abilities' => \Laravel\Sanctum\Http\Middleware\CheckAbilities::class` and `'ability' => \Laravel\Sanctum\Http\Middleware\CheckForAnyAbility::class` in `bootstrap/app.php`.

---

## Requirements & Constraints

### 1. Zero Visual Design Changes
- All CSS custom properties, typography, spacing, colors, border-radii, and responsive breakpoints must remain 100% identical.
- Every DOM ID, class name, and `data-*` attribute across all Blade views must remain intact.

### 2. Frontend CSS & JS Separation (`public/css/` and `public/js/`)
- **CSS Structure (`public/css/`)**:
  - `public/css/base.css` — Shared design tokens, reset, brand logo, buttons, badges, alerts, dropdowns, modal backdrop, footer, and shared responsive rules.
  - `public/css/auth.css` — Shared login & register page styles (`.auth-body`, `.auth-header`, `.auth-wrap`, `.auth-side`, `.auth-card`, `.role-tabs`, `.auth-grid`, `.auth-grid-3`, `.auth-field`, `.demo-box`, and auth responsive rules).
  - `public/css/passenger.css` — Passenger portal styles (header, hero, live booking card, 3-step cards, route board table, schedules, waiting list, reservation forms, cargo rows, ticket modal, passenger notifications, passenger profile, and passenger responsive rules).
  - `public/css/panel.css` — Shared panel shell for Admin & Operator (sidebar, topbar, page headings, stat cards, boxes, toolbars, data tables, two-col dashboard layout, forms, panel ticket modal, QR scanner box, notification dropdown/rows, module tabs, and shared panel responsive rules).
  - `public/css/operator.css` — Operator-specific styles (`.lantsa-select`, `.policy-check`, operator vessel/cargo/schedule adjustments).
  - `public/css/admin.css` — Admin-specific styles (`.back-link`, `.review-title`, `.review-grid`, `.info-grid`, `.doc-list`, `.doc-item`, `.check-line`, `.timeline`, and admin approval responsive rules).
- **JS Structure (`public/js/`)**:
  - `public/js/common.js` — Shared dropdown controller, modal open/close controller, HTML escaper (`escapeHtml`), and deterministic SVG QR renderer (`drawQr`).
  - `public/js/auth.js` — Login & Register role tab switcher (`[data-role-tab]`, `#roleInput`, `#submitBtn`, `#roleHint`, `#registerSwitch`, `#adminLoginNote`, `#operatorFields`).
  - `public/js/passenger.js` — Passenger portal interactions (ticket modal triggers, dynamic cargo rows on booking forms, home cargo details toggle, passenger notification filters, passenger profile tabs, and transaction ticket modal).
  - `public/js/panel.js` — Shared panel interactions for Admin & Operator (table search & status filter, notifications mark-all-read, collapsible form boxes `[data-toggle-box]`, panel ticket preview modal `[data-preview-ticket]`, panel dynamic cargo rows, QR ticket scanner, clickable notification rows, panel module switcher tabs, and mobile sidebar drawer).
  - `public/js/operator.js` — Operator-specific interactions (`[data-edit-op-route]`, `[data-edit-op-trip]`, `[data-set-cargo-amount]`, `[data-edit-op-cargo]`).
  - `public/js/admin.js` — Admin-specific interactions (operator approval 3-checkbox verification guard `input[name="checks[]"]` + `#approveBtn`, and document preview handler `[data-doc-preview]`).
- **Layout Inclusion**:
  - `resources/views/layouts/auth.blade.php` loads `base.css`, `passenger.css`, `auth.css` and `common.js`, `auth.js` (plus `passenger.js` if needed).
  - `resources/views/layouts/passenger.blade.php` loads `base.css`, `passenger.css` and `common.js`, `passenger.js`.
  - `resources/views/layouts/panel.blade.php` loads `base.css`, `panel.css`, and conditionally `admin.css` (when `$isAdmin`) or `operator.css` (when `!$isAdmin`), and loads `common.js`, `panel.js`, and conditionally `admin.js` or `operator.js`.

---

## Verification Criteria
1. All existing and new automated tests in `tests/Feature/SurseaSystemTest.php` pass (`100%` pass rate).
2. Laravel Sanctum is active (`Laravel\Sanctum\HasApiTokens` on `User`, `personal_access_tokens` table migrated, role abilities enforced for `passenger`, `operator`, and special `admin` account via both session + Sanctum token and Bearer token authentication).
3. All CRUD operations across Passenger, Operator, and Admin controllers work without bugs and properly sync related models (`Trip`, `Manifest`, `Cargo`, `PassengerTransaction`, `RouteRequest`, `Lantsa`, `User`, `OperatorDocument`).
4. CSS and JS files are cleanly separated into shared (`base.css`, `panel.css`, `auth.css`, `common.js`, `panel.js`, `auth.js`) and role-specific (`passenger.css`, `operator.css`, `admin.css`, `passenger.js`, `operator.js`, `admin.js`) assets with zero visual design changes.

---

## Task-Specific Research — [G1] Task 1: Sanctum & Auth Role Setup

### Context & Prior Work (Inspected Files)
1. **`composer.json`, `vendor/composer/autoload_psr4.php`, `vendor/composer/autoload_static.php`**:
   - Local pre-downloaded package exists at `C:\wamp64\www\it315\vendor\laravel\sanctum` (Sanctum v4.3.3, compatible with Laravel 13) and is copied to `c:\wamp64\www\sursea\vendor\laravel\sanctum`.
   - Adding `"Laravel\\Sanctum\\": "vendor/laravel/sanctum/src/"` to `composer.json` under `autoload.psr-4` (plus `"laravel/sanctum": "^4.3"` under `require`) and updating `vendor/composer/autoload_psr4.php` and `vendor/composer/autoload_static.php` (or running `composer dump-autoload --no-scripts`) registers the `Laravel\Sanctum\` namespace cleanly without network access.
2. **`bootstrap/providers.php` & `bootstrap/app.php`**:
   - Register `Laravel\Sanctum\SanctumServiceProvider::class` in `bootstrap/providers.php`.
   - In `bootstrap/app.php`, alias:
     - `'role' => \App\Http\Middleware\RoleMiddleware::class`
     - `'abilities' => \Laravel\Sanctum\Http\Middleware\CheckAbilities::class`
     - `'ability' => \Laravel\Sanctum\Http\Middleware\CheckForAnyAbility::class`
3. **`config/sanctum.php` & `database/migrations/0001_01_01_000004_create_personal_access_tokens_table.php`**:
   - Create `config/sanctum.php` and `database/migrations/0001_01_01_000004_create_personal_access_tokens_table.php`.
4. **`app/Models/User.php`**:
   - Add `use Laravel\Sanctum\HasApiTokens;` and role/ability helpers:
     - `ROLE_ADMIN = 'admin'`, `ROLE_OPERATOR = 'operator'`, `ROLE_PASSENGER = 'passenger'`
     - `SPECIAL_ADMIN_USERNAME = 'admin'`, `SPECIAL_ADMIN_EMAIL = 'admin@sursea.example'`
     - `isAdmin(): bool`, `isOperator(): bool`, `isPassenger(): bool`, `isSpecialAdmin(): bool`
     - `sanctumAbilities(): array`:
       - Admin (`role === 'admin'`): `$this->isSpecialAdmin() ? ['role:admin', 'admin', 'special:admin'] : ['role:admin', 'admin']`
       - Operator (`role === 'operator'`): `['role:operator', 'operator']`
       - Passenger (`role === 'passenger'`): `['role:passenger', 'passenger']`
     - `hasRoleAbility(string $role): bool`
5. **`app/Http/Controllers/AuthController.php` & `app/Http/Middleware/RoleMiddleware.php`**:
   - `AuthController::login()` and `register()` issue a role-scoped Sanctum token (`$user->createToken('sursea-'.$user->role, $user->sanctumAbilities())`) and store `'sanctum_token'` and `'sanctum_token_id'` in `session('user')`.
   - `AuthController::logout()` revokes the user's Sanctum tokens (`$user?->tokens()->delete()`).
   - `RoleMiddleware` checks operator approval, role match (`$loggedInUser->role === $requiredRole`), and Sanctum token abilities (`$loggedInUser->hasRoleAbility($requiredRole)`), while remaining 100% compatible with session-based tests (`$this->withSession(['user' => Controller::userToArray($user)])`).

---

## Task-Specific Research — [G1] Task 2: Frontend CSS & JS Separation

### Exact Separation Plan
1. **CSS (`public/css/`)**:
   - `public/css/base.css`: Keep shared design tokens, reset, brand logo, buttons, badges, alerts, dropdowns, modal backdrop, footer, and shared responsive rules.
   - `public/css/auth.css`: Extract `/* ---------- login / register ---------- */` block (`L861–1042` of `passenger.css`) plus auth responsive rules at `900px` and `640px`.
   - `public/css/passenger.css`: Keep all passenger portal styles (`L1–860`, `L1044–1662` minus auth-only blocks).
   - `public/css/panel.css`: Keep shared Admin/Operator panel layout, sidebar, topbar, stat cards, boxes, tables, `.two-col`, `.settings-grid`, `.form-field`, `.ticket`, `.panel-cargo-rows`, `.qr-scanner-grid`, `.notif-dropdown-menu`, `.panel-module-tabs`, and shared responsive rules.
   - `public/css/operator.css`: Extract operator-specific rules (`.lantsa-select`, `.policy-check`, and `560px` `.lantsa-select` media query).
   - `public/css/admin.css`: Extract admin operator-review & document-viewer rules (`/* ---------- review operator ---------- */` `L519–665` of `panel.css` plus `.review-grid`, `.review-title h1`, `.info-grid` responsive rules at `1000px`, `768px`, `560px`).
2. **JS (`public/js/`)**:
   - `public/js/common.js`: Keep dropdown controller and add shared modal close logic (`[data-close-modal]`, backdrop click, `Escape`), `escapeHtml` / `escapeHtmlText`, and `drawQr` / `drawPanelQr`.
   - `public/js/auth.js`: Extract login/register role-tab switcher (`[data-role-tab]`, `#roleInput`, `#submitBtn`, `#roleHint`, `#registerSwitch`, `#adminLoginNote`, `#operatorFields`).
   - `public/js/passenger.js`: Keep passenger ticket modal open trigger, `.qr` init, dynamic cargo rows, home cargo toggle, notification filters, profile tabs, and transaction ticket modal.
   - `public/js/panel.js`: Keep table search/status filter, mark-all-read button, collapsible form boxes (`[data-toggle-box]`), panel ticket preview modal (`[data-preview-ticket]`), panel dynamic cargo rows, QR ticket scanner, clickable notification rows, panel module switcher tabs, and mobile sidebar drawer.
   - `public/js/operator.js`: Extract operator inline edit handlers (`[data-edit-op-route]`, `[data-edit-op-trip]`, `[data-set-cargo-amount]`, `[data-edit-op-cargo]`).
   - `public/js/admin.js`: Extract admin operator-approval 3-checkbox guard (`input[name="checks[]"]`, `#approveBtn`) and document preview handler (`[data-doc-preview]`).
3. **Layouts (`resources/views/layouts/`)**:
   - `layouts/auth.blade.php`: Load `css/base.css`, `css/auth.css`, `js/common.js`, `js/auth.js`.
   - `layouts/passenger.blade.php`: Load `css/base.css`, `css/passenger.css`, `js/common.js`, `js/passenger.js`.
   - `layouts/panel.blade.php`: Load `css/base.css`, `css/panel.css`, and `@if($isAdmin)` `css/admin.css` `@else` `css/operator.css` `@endif`; load `js/common.js`, `js/panel.js`, and `@if($isAdmin)` `js/admin.js` `@else` `js/operator.js` `@endif`.

---

## Task-Specific Research — [G2] Task 3: Controller Organization & All CRUD Fixes

### Part 1: `Controller.php` & `PassengerController.php`
1. **`app/Http/Controllers/Controller.php`**:
   - **`currentUser(): ?User`**: Resolve user from `session('user.id')` first, attach active Sanctum `PersonalAccessToken` from Bearer token or `session('user.sanctum_token')` / `session('user.sanctum_token_id')` via `$user->withAccessToken($matchedToken)`, or fall back to Bearer token (`PersonalAccessToken::findToken($bearerToken)`) and `Auth::guard('sanctum')->user()`.
   - **`userToArray(User $user): array`**: Preserve `is_special_admin`, `sanctum_token`, `sanctum_token_id`, and `sanctum_abilities` when converting a `User` to a session array.
   - **`activePassengerTicket()`, `hasActivePassengerOrCargoReservation()`, `passengerTransactions()`**: Match by `user_id` OR `LOWER(username)` so username updates never orphan passenger tickets/transactions.
   - **`passengerActivityLog()`**: Return both numeric indices `0..3` (used by `passenger/profile.blade.php`) and associative keys `time/action/detail/status`.
   - **`operatorRoutes()`**: Include `Lantsa::where('lantsa', $vesselName)->whereIn('status', ['Active', 'Not Available'])` so routes toggled to `'Not Available'` remain editable in the operator table.
   - **Shared Trip Seat & Cargo Helpers**: Add `findTripForRecord(?string $tripCode, ?string $lantsa = null, ?string $route = null, ?string $departure = null): ?Trip`, `manifestOccupiesSeats(Manifest $manifest): bool`, `adjustTripReservedSeats(?Trip $trip, int $passengerDelta): void`, and `adjustTripCargoCount(?Trip $trip, int $cargoDelta): void`.
2. **`app/Http/Controllers/PassengerController.php`**:
   - **`seatCancel()` & `reservationDelete()`**: Decrement `Trip.reserved` via `self::adjustTripReservedSeats($trip, -((int) $manifest->passengers))`, set `Manifest.status = 'Cancelled'`, sync `PassengerTransaction.status = 'Cancelled'`, and set `active_for_user = false`. For `target === 'waitlist'`, share `waitlistCancel()` logic.
   - **`cargoForm()` & `cargoStore()`**: Block closed/departed trips (`$trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)`) with redirect to `schedules` and error message.
   - **`profilePassword()`**: Require at least one of `password` or `new_password` (`required_without`).
   - **`profileSave()`**: Cascade username update and `user_id` to `Manifest` and `PassengerTransaction`.
   - **`transactionDelete()`**: Restore `Trip.reserved` when deleting an active seat reservation and decrement `Trip.cargo_count` when deleting a non-cancelled cargo record before removing the transaction.

### Part 2: `OperatorController.php` & `AdminController.php`
1. **`app/Http/Controllers/OperatorController.php`**:
   - **`currentVessel()`**: Fall back to `self::currentUser()?->lantsa`.
   - **`routeUpdate()` & `routeDelete()`**: Support both `RouteRequest` (`RR-...`) and `Lantsa` (`LR-...`) route codes (stripping non-digits when updating integer `lantsas.fare`).
   - **`tripStatus()`**: Recalculate `seats_left` when changing trip status.
   - **`checkinVerify()` & `checkinDelete()`**: Sync `PassengerTransaction.status` (`'In transit'` for cargo, `'Checked in'` or `'Cancelled'` for manifest) and adjust `Trip.reserved` via `self::adjustTripReservedSeats(...)`.
   - **`cargoStore()`, `cargoAmount()`, `cargoUpdate()`, `cargoStatus()`, `cargoDelete()`**: Sync `PassengerTransaction` fields/status and adjust `Trip.cargo_count` via `self::adjustTripCargoCount(...)`.
   - **`profileSave()`**: Cascade vessel rename (`lantsa`) and `business` updates across `Trip`, `Manifest`, `Cargo`, `PassengerTransaction`, `RouteRequest`, and `Lantsa`.
   - **`profilePassword()`**: Require non-empty new password (`new_password` or `password`).
2. **`app/Http/Controllers/AdminController.php`**:
   - **`approvalDecide()` & `approvalDelete()`**: Revoke operator Sanctum tokens (`$operatorUser->tokens()->delete()`) when rejected/needs-info or deleted.
   - **`accountStore()`**: Return validation errors (`withErrors`) when username or email already exists.
   - **`accountDelete()`**: Protect special Admin (`$user->isSpecialAdmin()`) and currently logged-in admin (`withErrors`), clean up operator PDF documents from `Storage::disk('local')`, and revoke Sanctum tokens (`$user->tokens()->delete()`) before deleting.
   - **`tripStatus()`**: Recalculate `seats_left`.
   - **`manifestStore()`, `manifestVerify()`, `manifestStatus()`, `manifestDelete()`**: Sync `PassengerTransaction.status` and adjust `Trip.reserved` via `self::adjustTripReservedSeats(...)`.
   - **`cargoStore()`, `cargoStatus()`, `cargoDelete()`**: Sync `PassengerTransaction.status` and adjust `Trip.cargo_count` via `self::adjustTripCargoCount(...)`.
