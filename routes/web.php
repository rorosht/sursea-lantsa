<?php

use App\Http\Controllers\Admin\AdminAccountController;
use App\Http\Controllers\Admin\AdminApprovalController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminFleetController;
use App\Http\Controllers\Admin\AdminManifestCargoController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Operator\OperatorAccountController;
use App\Http\Controllers\Operator\OperatorBoardingController;
use App\Http\Controllers\Operator\OperatorCargoController;
use App\Http\Controllers\Operator\OperatorDashboardController;
use App\Http\Controllers\Operator\OperatorRouteController;
use App\Http\Controllers\Operator\OperatorTripController;
use App\Http\Controllers\Operator\OperatorController;
use App\Http\Controllers\Passenger\PassengerAccountController;
use App\Http\Controllers\Passenger\PassengerCargoController;
use App\Http\Controllers\Passenger\PassengerSeatController;
use App\Http\Controllers\Passenger\PassengerWaitlistController;
use App\Http\Controllers\Passenger\PublicPortalController;
use Illuminate\Support\Facades\Route;

// 1. PUBLIC PAGES
Route::get('/', [PublicPortalController::class, 'home'])->name('home');
Route::get('/schedules', [PublicPortalController::class, 'schedules'])->name('schedules');
Route::get('/routes', [PublicPortalController::class, 'routeList'])->name('routes');
Route::get('/privacy-policy', [PublicPortalController::class, 'privacyPolicy'])->name('legal.privacy');
Route::get('/terms-of-service', [PublicPortalController::class, 'termsOfService'])->name('legal.terms');

// 2. LOGIN / REGISTER / PASSWORD RECOVERY / LOGOUT
// "throttle:5,1" = max 5 attempts per minute per visitor (stops password guessing).
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1')->name('login.submit');
Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1')->name('register.submit');
Route::get('/operator/resubmit-documents', [AuthController::class, 'showResubmitDocuments'])->name('operator.resubmit');
Route::post('/operator/resubmit-documents', [AuthController::class, 'resubmitDocuments'])->middleware('throttle:5,1')->name('operator.resubmit.submit');
Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('password.request');
Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])->middleware('throttle:5,1')->name('password.email');
Route::get('/reset-password/{token}', [AuthController::class, 'showResetPassword'])->name('password.reset');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1')->name('password.update');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// 3. PASSENGER PAGES
Route::middleware('role:passenger')->group(function () {
    // Waiting List
    Route::get('/waiting-list', [PassengerWaitlistController::class, 'waitingList'])->name('waiting-list');
    Route::get('/waitlist/{trip}', [PassengerWaitlistController::class, 'waitlistForm'])->name('waitlist.form');
    Route::post('/waitlist/{trip}', [PassengerWaitlistController::class, 'waitlistStore'])->name('waitlist.store');
    Route::post('/waitlist-cancel', [PassengerWaitlistController::class, 'waitlistCancel'])->name('waitlist.cancel');

    // Seat Reservations
    Route::get('/reserve/{trip}', [PassengerSeatController::class, 'seatForm'])->name('seat.form');
    Route::post('/reserve/{trip}', [PassengerSeatController::class, 'seatStore'])->name('seat.store');
    Route::post('/reserve-cancel', [PassengerSeatController::class, 'seatCancel'])->name('seat.cancel');
    Route::post('/reservation/delete', [PassengerSeatController::class, 'reservationDelete'])->name('passenger.reservation.delete');

    // Cargo Bookings
    Route::get('/cargo/{trip}', [PassengerCargoController::class, 'cargoForm'])->name('cargo.form');
    Route::post('/cargo/{trip}', [PassengerCargoController::class, 'cargoStore'])->name('cargo.store');
    Route::post('/cargo-cancel', [PassengerCargoController::class, 'cargoCancel'])->name('cargo.cancel');

    // Passenger Notifications
    Route::get('/notifications', [PassengerAccountController::class, 'notifications'])->name('passenger.notifications');
    Route::post('/notifications/read-all', [PassengerAccountController::class, 'notificationsReadAll'])->name('passenger.notifications.read-all');
    Route::post('/notifications/{id}/read', [PassengerAccountController::class, 'notificationRead'])->name('passenger.notifications.read');

    // Passenger Profile & Account Settings
    Route::get('/profile', [PassengerAccountController::class, 'profile'])->name('passenger.profile');
    Route::post('/profile', [PassengerAccountController::class, 'profileSave'])->name('passenger.profile.save');
    Route::post('/profile/password', [PassengerAccountController::class, 'profilePassword'])->name('passenger.password.save');
    Route::post('/profile/settings', [PassengerAccountController::class, 'profileSettings'])->name('passenger.profile.settings');
    Route::post('/profile/transactions/{ref}/delete', [PassengerAccountController::class, 'transactionDelete'])->name('passenger.transaction.delete');
});

// 4. OPERATOR PORTAL
Route::middleware('role:operator')->prefix('operator')->name('operator.')->group(function () {
    Route::get('/', fn () => redirect()->route('operator.dashboard'));
    Route::get('/dashboard', [OperatorDashboardController::class, 'dashboard'])->name('dashboard');

    // Vessel & Routes actions
    Route::post('/vessel-routes/request', [OperatorRouteController::class, 'routeRequestStore'])->name('routes.request');
    Route::post('/vessel-routes/update', [OperatorRouteController::class, 'routeUpdate'])->name('routes.update');
    Route::post('/vessel-routes/{id}/delete', [OperatorRouteController::class, 'routeDelete'])->name('routes.delete');

    // Trip Schedule & Seat Map actions
    Route::post('/trip-schedule', [OperatorTripController::class, 'tripStore'])->name('trips.store');
    Route::post('/trip-schedule/update', [OperatorTripController::class, 'tripUpdate'])->name('trips.update');
    Route::post('/trip-schedule/{id}/status', [OperatorTripController::class, 'tripStatus'])->name('trips.status');
    Route::post('/trip-schedule/{id}/seat-layout', [OperatorTripController::class, 'tripSeatLayout'])->name('trips.seat-layout');
    Route::post('/trip-schedule/{id}/delete', [OperatorTripController::class, 'tripDelete'])->name('trips.delete');
    Route::post('/seat-assign', [OperatorTripController::class, 'seatAssign'])->name('seats.assign');

    // Waiting List, Check-in & Manifest actions
    Route::post('/waiting-list/{ref}/promote', [OperatorBoardingController::class, 'waitlistPromote'])->name('waitlist.promote');
    Route::post('/waiting-list/{ref}/delete', [OperatorBoardingController::class, 'waitlistDelete'])->name('waitlist.delete');
    Route::get('/check-in/lookup', [OperatorBoardingController::class, 'checkinLookup'])->name('checkin.lookup');
    Route::post('/check-in/verify', [OperatorBoardingController::class, 'checkinVerify'])->name('checkin.verify');
    Route::post('/check-in/{ref}/delete', [OperatorBoardingController::class, 'checkinDelete'])->name('checkin.delete');
    Route::get('/manifest/export', [OperatorBoardingController::class, 'manifestExport'])->name('manifest.export');

    // Cargo actions
    Route::post('/cargo', [OperatorCargoController::class, 'cargoStore'])->name('cargo.store');
    Route::post('/cargo/amount', [OperatorCargoController::class, 'cargoAmount'])->name('cargo.amount');
    Route::post('/cargo/update', [OperatorCargoController::class, 'cargoUpdate'])->name('cargo.update');
    Route::post('/cargo/{ref}/status', [OperatorCargoController::class, 'cargoStatus'])->name('cargo.status');
    Route::post('/cargo/{ref}/delete', [OperatorCargoController::class, 'cargoDelete'])->name('cargo.delete');

    // Reports, Notifications & Profile actions
    Route::get('/reports/export', [OperatorDashboardController::class, 'reportsExport'])->name('reports.export');
    Route::post('/notifications/read-all', [OperatorAccountController::class, 'notificationsReadAll'])->name('notifications.readAll');
    Route::post('/notifications/{id}/read', [OperatorAccountController::class, 'notificationRead'])->name('notifications.read');
    Route::post('/profile', [OperatorAccountController::class, 'profileSave'])->name('profile.save');
    Route::post('/profile/password', [OperatorAccountController::class, 'profilePassword'])->name('profile.password');
    Route::post('/profile/preferences', [OperatorAccountController::class, 'profilePreferences'])->name('profile.preferences');

    Route::get('/{module}', [OperatorDashboardController::class, 'module'])
        ->name('module')
        ->whereIn('module', [
            'vessel-routes', 'trip-schedule', 'waiting-list', 'check-in',
            'manifest', 'cargo', 'reports', 'notifications', 'profile',
        ]);
});

// 5. ADMIN PORTAL
Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', fn () => redirect()->route('admin.dashboard'));
    Route::get('/dashboard', [AdminDashboardController::class, 'dashboard'])->name('dashboard');

    // Operator Approvals, PDF File View & Route Requests
    Route::get('/approvals', [AdminApprovalController::class, 'approvals'])->name('approvals');
    Route::get('/approvals/{id}', [AdminApprovalController::class, 'approvalShow'])->name('approvals.show');
    Route::get('/approvals/{id}/files/{fileIndex?}', [AdminApprovalController::class, 'approvalFiles'])
        ->whereNumber('fileIndex')
        ->name('approvals.files');
    Route::get('/approvals/{id}/file-stream/{fileIndex}', [AdminApprovalController::class, 'approvalFileStream'])
        ->whereNumber('fileIndex')
        ->name('approvals.file-stream');
    Route::post('/approvals/{id}', [AdminApprovalController::class, 'approvalDecide'])->name('approvals.decide');
    Route::post('/approvals/{id}/delete', [AdminApprovalController::class, 'approvalDelete'])->name('approvals.delete');
    Route::post('/route-requests/{id}/decide', [AdminApprovalController::class, 'routeRequestDecide'])->name('route-requests.decide');
    Route::post('/route-requests/{id}/delete', [AdminApprovalController::class, 'routeRequestDelete'])->name('route-requests.delete');

    // Operator Directory & System Reports
    Route::get('/operators', [AdminDashboardController::class, 'operators'])->name('operators');
    Route::get('/operators/export', [AdminDashboardController::class, 'operatorsExport'])->name('operators.export');
    Route::get('/reports', [AdminDashboardController::class, 'reports'])->name('reports');
    Route::get('/reports/export', [AdminDashboardController::class, 'reportsExport'])->name('reports.export');

    // Workspace Settings, Accounts, Profile & Notifications
    Route::get('/settings', [AdminAccountController::class, 'settings'])->name('settings');
    Route::post('/settings', [AdminAccountController::class, 'settingsSave'])->name('settings.save');
    Route::post('/settings/account', [AdminAccountController::class, 'accountStore'])->name('settings.account.store');
    Route::post('/settings/account/{id}/reset-password', [AdminAccountController::class, 'accountResetPassword'])->name('settings.account.reset-password');
    Route::post('/settings/account/{id}/delete', [AdminAccountController::class, 'accountDelete'])->name('settings.account.delete');
    Route::post('/settings/password', [AdminAccountController::class, 'passwordUpdate'])->name('settings.password');
    Route::get('/profile', [AdminAccountController::class, 'profile'])->name('profile');
    Route::post('/profile', [AdminAccountController::class, 'profileSave'])->name('profile.save');
    Route::post('/notifications/read-all', [AdminAccountController::class, 'notificationsReadAll'])->name('notifications.readAll');
    Route::post('/notifications/{id}/read', [AdminAccountController::class, 'notificationRead'])->name('notifications.read');

    // Lantsa & Trip Schedule actions
    Route::post('/lantsa-routes', [AdminFleetController::class, 'lantsaStore'])->name('lantsa.store');
    Route::post('/lantsa-routes/{id}/status', [AdminFleetController::class, 'lantsaStatus'])->name('lantsa.status');
    Route::post('/lantsa-routes/{id}/delete', [AdminFleetController::class, 'lantsaDelete'])->name('lantsa.delete');
    Route::get('/trip-schedule/export', [AdminFleetController::class, 'tripsExport'])->name('trips.export');
    Route::post('/trip-schedule', [AdminFleetController::class, 'tripStore'])->name('trips.store');
    Route::post('/trip-schedule/{id}/status', [AdminFleetController::class, 'tripStatus'])->name('trips.status');

    // Passenger Manifest & Cargo actions
    Route::get('/passenger-manifest/export', [AdminManifestCargoController::class, 'manifestExport'])->name('manifest.export');
    Route::post('/passenger-manifest', [AdminManifestCargoController::class, 'manifestStore'])->name('manifest.store');
    Route::get('/passenger-manifest/lookup', [AdminManifestCargoController::class, 'manifestLookup'])->name('manifest.lookup');
    Route::post('/passenger-manifest/verify', [AdminManifestCargoController::class, 'manifestVerify'])->name('manifest.verify');
    Route::post('/passenger-manifest/{ref}/status', [AdminManifestCargoController::class, 'manifestStatus'])->name('manifest.status');
    Route::post('/passenger-manifest/{ref}/delete', [AdminManifestCargoController::class, 'manifestDelete'])->name('manifest.delete');
    Route::get('/cargo/export', [AdminManifestCargoController::class, 'cargoExport'])->name('cargo.export');
    Route::post('/cargo', [AdminManifestCargoController::class, 'cargoStore'])->name('cargo.store');
    Route::post('/cargo/{ref}/status', [AdminManifestCargoController::class, 'cargoStatus'])->name('cargo.status');
    Route::post('/cargo/{ref}/delete', [AdminManifestCargoController::class, 'cargoDelete'])->name('cargo.delete');

    Route::get('/{module}', [AdminDashboardController::class, 'module'])
        ->name('module')
        ->whereIn('module', [
            'lantsa-routes', 'trip-schedule', 'passenger-manifest', 'cargo', 'notifications',
        ]);
});
