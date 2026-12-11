# SURSEA - Lantsa: A Passenger and Cargo Reservation and Monitoring System for Surigao City

**Course:** IT315 – Web Development  
**Group Members:**
1. Zabala, Robert N.
2. Fermillan, Earl Reycard E.

---

## Overview

**SURSEA** is a web-based maritime reservation, cargo monitoring, and port operations platform built for motorized outriggers (*lantsas*) serving Surigao City and surrounding island communities (Dinagat, Nonoc, Cabungaan, Cagdianao, Libjo, Del Carmen, San Jose, and more). It replaces manual port queuing with real-time trip scheduling, digital QR boarding passes, capacity-aware waiting lists, and role-based port administration.

---

## Key Features by Role

### 1. Public & Passenger Portal
- **Live Schedule Search & Route Board:** Filter daily departures by origin, destination, travel date, and passenger count.
- **Seat & Cargo Reservations:** Reserve seats or declare multi-item cargo with automatic fee calculation, single-active-booking enforcement, and instant QR ticket generation.
- **Waiting List Management:** Join waiting lists on full trips and receive real-time notifications when promoted to a confirmed seat.
- **Account & Transaction History:** View tickets, download/inspect QR passes, update profile/password, and manage notifications.

### 2. Operator Portal
- **Vessel & Route Requests:** Submit new island routes for administrator approval and manage approved route statuses and fares.
- **Trip Scheduling & Seat Layouts:** Create/update trip schedules, toggle live boarding statuses, configure custom seat layouts, and assign seat numbers.
- **Live QR Check-in & Waiting List Promotion:** Scan or upload passenger, waitlist, or cargo QR tickets (`jsQR` + `qrcode.js`) with vessel-scoped verification and overbooking protection.
- **Cargo & Reporting:** Register/edit cargo shipments, update delivery statuses, and export manifests and Daily/Weekly/Monthly CSV reports.

### 3. Administrator Portal
- **Operations Dashboard:** Route- and period-filtered overview of pending approvals, active operators, registered vessels, crossings, and report snapshots.
- **Operator Approvals & Document Review:** Inspect uploaded PDF compliance documents (business permit, government ID, vessel registration) and approve, request info, or reject applications.
- **Port-Wide Fleet, Manifest & Cargo Oversight:** Manage all vessels, routes, schedules, passenger manifests, cargo ledgers, system settings, and user accounts.

---

## Architecture & Tech Stack

- **Backend:** PHP 8.3+ / Laravel 13, Eloquent ORM, Laravel Sanctum (role-scoped token abilities), rate-limited authentication (`throttle:5,1`).
- **Frontend:** Blade templates, modular role-based CSS/JS (`public/css/`, `public/js/`), `qrcode.js`, `jsQR.js`.
- **Modular Structure:**
  - `app/Http/Controllers/Passenger/` — Public pages, seat bookings, waitlists, cargo bookings, and passenger account management.
  - `app/Http/Controllers/Operator/` — Operator dashboard, route requests, trip scheduling, QR boarding, cargo, and account management.
  - `app/Http/Controllers/Admin/` — Admin dashboard, approvals, fleet management, port-wide manifest/cargo, and settings.
  - `app/Services/` — Domain services (`TripLifecycleService`, `QrVerificationService`, `PortalDataService`, `NotificationService`, `CargoItemParser`).

---

## Local Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

### Default Seeded Administrator Account
- **Username:** `admin`
- **Password:** `password` *(change after first login via Settings / Profile)*

---

## Running Automated Tests

```bash
php artisan test
```

The automated test suite verifies all public, passenger, operator, and admin workflows, role/vessel security isolation, QR verification, reporting accuracy, and input validation.
