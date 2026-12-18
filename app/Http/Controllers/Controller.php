<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\PortalDataService;
use App\Services\TripLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

abstract class Controller
{
    public const PASSENGER_FARE = 150;
    public const CARGO_FEE = 25;

    public const PASSENGER_TICKET_PREFIX = '1000';
    public const CARGO_TICKET_PREFIX = '2000';

    public const CLOSED_TRIP_STATUSES = Trip::CLOSED_STATUSES;

    public const PH_PHONE_REGEX = '/^(?:\+63|63|0)9\d{9}$/';

    public const OPERATOR_DOCUMENT_REQUIREMENTS = [
        'business_permit' => 'Business permit',
        'government_id' => 'Government-issued ID',
        'vessel_registration' => 'Vessel registration',
    ];

    public static function normalizePhoneNumber(?string $value): string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? '' : (string) preg_replace('/[\s-]+/', '', $trimmed);
    }

    /**
     * @param  array<int, string>  $fields
     * @return array<string, string>
     */
    public static function phPhoneMessages(array $fields = ['contact']): array
    {
        $messages = [];
        foreach ($fields as $field) {
            $messages[$field.'.regex'] = 'Please enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567).';
        }

        return $messages;
    }

    public static function canonicalizePhoneNumber(?string $value): string
    {
        return User::canonicalizeContact($value);
    }

    public static function contactExists(?string $contact, ?int $ignoreUserId = null): bool
    {
        $canonical = self::canonicalizePhoneNumber($contact);
        if ($canonical === '') {
            return false;
        }

        $query = User::whereNotNull('contact')->where('contact', '!=', '');
        if ($ignoreUserId !== null) {
            $query->where('id', '!=', $ignoreUserId);
        }

        foreach ($query->pluck('contact') as $existingContact) {
            if (self::canonicalizePhoneNumber((string) $existingContact) === $canonical) {
                return true;
            }
        }

        return false;
    }

    public static function currentUser(): ?User
    {
        $sessionUser = session('user');
        $userId = is_array($sessionUser) && isset($sessionUser['id'])
            ? $sessionUser['id']
            : session('user.id');

        $bearerToken = (function_exists('request') && request() !== null)
            ? request()->bearerToken()
            : null;

        if ($userId) {
            $user = User::find($userId);
            if (! $user) {
                return null;
            }

            if (is_string($bearerToken) && $bearerToken !== '') {
                $matchedToken = PersonalAccessToken::findToken($bearerToken);
                if ($matchedToken && (int) $matchedToken->tokenable_id === (int) $user->id) {
                    $user->withAccessToken($matchedToken);
                }
            } elseif (is_array($sessionUser) && ! empty($sessionUser['sanctum_token']) && is_string($sessionUser['sanctum_token'])) {
                $matchedToken = PersonalAccessToken::findToken($sessionUser['sanctum_token']);
                if ($matchedToken && (int) $matchedToken->tokenable_id === (int) $user->id) {
                    $user->withAccessToken($matchedToken);
                }
            } elseif (is_array($sessionUser) && ! empty($sessionUser['sanctum_token_id'])) {
                $matchedToken = $user->tokens()->find($sessionUser['sanctum_token_id']);
                if ($matchedToken) {
                    $user->withAccessToken($matchedToken);
                }
            }

            return $user;
        }

        if (is_string($bearerToken) && $bearerToken !== '') {
            $matchedToken = PersonalAccessToken::findToken($bearerToken);
            if ($matchedToken && $matchedToken->tokenable instanceof User) {
                /** @var User $tokenUser */
                $tokenUser = $matchedToken->tokenable;
                $tokenUser->withAccessToken($matchedToken);

                return $tokenUser;
            }
        }

        if (Auth::guard('sanctum')->check()) {
            $guardUser = Auth::guard('sanctum')->user();
            if ($guardUser instanceof User) {
                return $guardUser;
            }
        }

        return null;
    }

    public static function generateReferenceCode(string $modelClass, string $prefix): string
    {
        $nextNumber = max(
            (int) $modelClass::max('id'),
            (int) PassengerTransaction::max('id'),
            $modelClass::count(),
            PassengerTransaction::count()
        ) + 1;
        do {
            $referenceCode = sprintf('%s-%05d', $prefix, $nextNumber++);
        } while (
            $modelClass::where('ref', $referenceCode)->exists()
            || PassengerTransaction::where('ref', $referenceCode)->exists()
        );

        return $referenceCode;
    }

    public static function clearPortalSession(Request $request): void
    {
        $userId = $request->session()->get('user.id');
        $keys = [
            'user', 'operator_profile', 'operator_prefs', 'admin_profile', 'passenger_prefs',
            'reservation', 'waitlist', 'cargo',
            'admin_notif_read', 'admin_notif_all_read', 'admin_audit_log',
            'operator_notif_read', 'operator_notif_all_read', 'operator_activity_log',
            'passenger_notif_read', 'passenger_notif_all_read',
        ];
        if ($userId) {
            $keys[] = 'admin_notif_read_u'.$userId;
            $keys[] = 'operator_notif_read_u'.$userId;
            $keys[] = 'passenger_notif_read_u'.$userId;
        }
        $request->session()->forget($keys);
    }

    /**
     * Stream an aesthetic, UTF-8 BOM CSV file formatted for clean visual records in Excel / Sheets.
     *
     * @param  array<int, array<int, mixed>>  $csvRows
     * @param  array<string, string>  $meta
     */
    public static function csvDownload(string $fileName, array $csvRows, array $meta = [])
    {
        return response()->streamDownload(function () use ($csvRows, $meta) {
            $outputStream = fopen('php://output', 'w');
            // UTF-8 BOM ensures Excel renders arrows (→), currency (₱), and dividers (─) cleanly.
            fwrite($outputStream, "\xEF\xBB\xBF");

            $writeSafeRow = static function (array $row) use ($outputStream): void {
                $safeRow = array_map(static function ($cell) {
                    if (is_string($cell) && $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                        return "'".$cell;
                    }

                    return $cell;
                }, $row);
                fputcsv($outputStream, $safeRow);
            };

            $colCount = 1;
            foreach ($csvRows as $row) {
                $colCount = max($colCount, count($row));
            }
            $ruleRow = array_fill(0, min($colCount, 10), '────────────');

            if (! empty($meta)) {
                $writeSafeRow(['SURSEA LANTSA HUB · OFFICIAL RECORD']);
                $writeSafeRow(['════════════════════════════════════════']);
                foreach ($meta as $label => $value) {
                    $writeSafeRow([strtoupper($label), $value]);
                }
                $writeSafeRow($ruleRow);
                fputcsv($outputStream, []);
            }

            foreach ($csvRows as $index => $row) {
                if (empty($row)) {
                    fputcsv($outputStream, []);
                    continue;
                }

                $firstCell = is_string($row[0] ?? null) ? trim($row[0]) : '';
                $isTotalRow = strtoupper($firstCell) === 'TOTAL';
                $isSectionBanner = count($row) === 1 && $firstCell !== '' && strtoupper($firstCell) === $firstCell;

                if ($isTotalRow) {
                    $writeSafeRow($ruleRow);
                }

                $writeSafeRow($row);

                if ($isSectionBanner) {
                    $writeSafeRow(['────────────────────────────']);
                } elseif ($index === 0 && ! $isSectionBanner) {
                    $writeSafeRow($ruleRow);
                }
            }

            if (! empty($meta)) {
                fputcsv($outputStream, []);
                $writeSafeRow($ruleRow);
                $writeSafeRow(['End of Report · SURSEA Maritime Operations', 'Generated '.date('M d, Y h:i A')]);
            }

            fclose($outputStream);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    protected static function appendSessionLog(string $sessionKey, array $entry, int $limit = 50): void
    {
        $logs = session($sessionKey, []);
        array_unshift($logs, $entry);
        session([$sessionKey => array_slice($logs, 0, $limit)]);
    }

    protected static function recordActivityLog(
        string $role,
        string $module,
        string $action,
        string $detail = '',
        string $status = 'Completed',
        ?int $userId = null,
        ?string $vessel = null
    ): void {
        $resolvedUserId = $userId ?? self::currentUser()?->id;
        $resolvedVessel = $vessel !== null && trim($vessel) !== ''
            ? trim($vessel)
            : (trim((string) session('user.lantsa', '')) ?: null);

        ActivityLog::create([
            'user_id' => $resolvedUserId,
            'role' => strtolower(trim($role)),
            'lantsa' => $resolvedVessel,
            'module' => mb_substr(trim($module), 0, 60),
            'action' => mb_substr(trim($action), 0, 160),
            'detail' => $detail !== '' ? mb_substr(trim($detail), 0, 255) : null,
            'status' => mb_substr(trim($status) ?: 'Completed', 0, 40),
        ]);
    }

    protected static function deleteUserDocuments(User $user): void
    {
        foreach ($user->documents as $document) {
            if (\Illuminate\Support\Facades\Storage::disk('local')->exists($document->path)) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($document->path);
            }
            $legacyFilePath = storage_path('app/'.$document->path);
            if (is_file($legacyFilePath)) {
                @unlink($legacyFilePath);
            }
        }
    }

    /**
     * Parse a currency/numeric string (e.g. "₱160.00") to a positive integer, or fallback.
     */
    public static function parseCurrencyInt(string $text, int $fallback): int
    {
        $numeric = preg_replace('/[^0-9.]/', '', $text) ?? '';
        $dotPos = strpos($numeric, '.');
        if ($dotPos !== false) {
            $numeric = substr($numeric, 0, $dotPos + 1).str_replace('.', '', substr($numeric, $dotPos + 1));
        }

        if ($numeric !== '' && is_numeric($numeric)) {
            $val = (int) round((float) $numeric);
            if ($val > 0) {
                return $val;
            }
        }

        return $fallback;
    }

    /**
     * Generate the next unique prefixed code for a model column.
     */
    protected static function nextSequentialCode(string $modelClass, string $column, string $prefix, int $startNumber, ?int $padWidth = null): string
    {
        $n = $startNumber;
        do {
            $suffix = $padWidth ? str_pad((string) $n, $padWidth, '0', STR_PAD_LEFT) : (string) $n;
            $code = $prefix.$suffix;
            $n++;
        } while ($modelClass::where($column, $code)->exists());

        return $code;
    }

    /**
     * Release any occupied seats, delete a manifest record, and mark its passenger transaction Cancelled.
     */
    protected static function deleteManifestRecord(Manifest $manifest): void
    {
        if (self::manifestOccupiesSeats($manifest)) {
            $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
            self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
        }
        $ref = $manifest->ref;
        $manifest->delete();

        PassengerTransaction::where('ref', $ref)->update(['status' => 'Cancelled']);
    }

    /**
     * Update a cargo record's status, sync trip cargo_count, and mirror to passenger transactions.
     */
    protected static function updateCargoStatusRecord(Cargo $cargo, string $newStatus): void
    {
        $oldActive = ! in_array($cargo->status, ['Cancelled', 'Failed'], true);
        $newActive = ! in_array($newStatus, ['Cancelled', 'Failed'], true);

        $cargo->status = $newStatus;
        $cargo->save();

        if ($oldActive !== $newActive) {
            $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
            self::adjustTripCargoCount($trip, $newActive ? (int) $cargo->qty : -((int) $cargo->qty));
        }

        PassengerTransaction::where('ref', $cargo->ref)->update(['status' => $newStatus]);
    }

    /**
     * Release trip cargo count if active, delete cargo record, and mark its passenger transaction Cancelled.
     */
    protected static function deleteCargoRecord(Cargo $cargo): void
    {
        if (! in_array($cargo->status, ['Cancelled', 'Failed'], true)) {
            $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
            self::adjustTripCargoCount($trip, -((int) $cargo->qty));
        }
        $ref = $cargo->ref;
        $cargo->delete();

        PassengerTransaction::where('ref', $ref)->update(['status' => 'Cancelled']);
    }

    public static function userToArray(User $user): array
    {
        $existingSessionUser = session('user');
        $sameSessionUser = is_array($existingSessionUser)
            && isset($existingSessionUser['id'])
            && (int) $existingSessionUser['id'] === (int) $user->id;

        $activeTokenId = $user->currentAccessToken()?->id
            ?? ($sameSessionUser ? ($existingSessionUser['sanctum_token_id'] ?? null) : null);

        $plainTextToken = $sameSessionUser ? ($existingSessionUser['sanctum_token'] ?? null) : null;
        $applicationStatus = $user->application_status ?? ($user->approved ? 'Approved' : 'Pending');

        return [
            'id' => $user->id,
            'username' => $user->username,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'is_special_admin' => $user->isSpecialAdmin(),
            'contact' => $user->contact ?? '',
            'address' => $user->address ?? 'Surigao City, Surigao del Norte',
            'emergency_contact' => $user->emergency_contact ?? '',
            'title' => $user->title ?? 'Port Operations & Maritime System Administrator',
            'department' => $user->department ?? 'SURSEA Maritime Development Office',
            'office' => $user->office ?? 'Surigao City Port Authority Terminal, Surigao del Norte',
            'business' => $user->business,
            'lantsa' => $user->lantsa,
            'service' => $user->service ?? 'Passenger & Cargo',
            'seats' => $user->seats ?? 40,
            'route' => $user->route ?? 'Pending route assignment',
            'app_id' => $user->app_id,
            'approved' => (bool) $user->approved && $applicationStatus === 'Approved',
            'application_status' => $applicationStatus,
            'decision_note' => $user->decision_note,
            'preferences' => $user->preferences ?? [],
            'sanctum_token' => $plainTextToken,
            'sanctum_token_id' => $activeTokenId,
            'sanctum_abilities' => $user->sanctumAbilities(),
        ];
    }

    public static function findAccount(string $loginInput, string $passwordInput): ?array
    {
        $normalizedLogin = strtolower(trim($loginInput));

        $user = User::whereRaw('LOWER(username) = ?', [$normalizedLogin])
            ->orWhereRaw('LOWER(email) = ?', [$normalizedLogin])
            ->first();

        return ($user && Hash::check($passwordInput, $user->password)) ? self::userToArray($user) : null;
    }

    public static function accountExists(string $username, string $email, ?int $ignoreUserId = null): bool
    {
        $query = User::where(function ($subQuery) use ($username, $email) {
            $subQuery->whereRaw('LOWER(username) = ?', [strtolower(trim($username))])
                ->orWhereRaw('LOWER(email) = ?', [strtolower(trim($email))]);
        });

        if ($ignoreUserId !== null) {
            $query->where('id', '!=', $ignoreUserId);
        }

        return $query->exists();
    }

    public static function homeFor(string $role): string
    {
        return match ($role) {
            'admin' => '/admin/dashboard',
            'operator' => '/operator/dashboard',
            default => '/',
        };
    }

    public static function badge(string $statusLabel): string
    {
        $badgeColors = [
            'Available' => 'green', 'Active' => 'green', 'Arrived' => 'green', 'Completed' => 'green', 'Checked in' => 'green',
            'Approved' => 'green', 'Delivered' => 'green', 'Verified' => 'green', 'Moved to seat' => 'green',
            'Passenger & Cargo' => 'teal', 'On Time' => 'teal',
            'Almost Full' => 'amber', 'Pending' => 'amber', 'Pending approval' => 'amber', 'Reserved' => 'amber',
            'Unread' => 'amber', 'Requested' => 'amber', 'Cargo Only' => 'amber',
            'On Going' => 'blue', 'Needs info' => 'blue', 'Boarding' => 'blue', 'Departed' => 'blue',
            'Waiting' => 'blue', 'In transit' => 'blue', 'Passenger Only' => 'blue',
            'Full' => 'red', 'Suspended' => 'red', 'Rejected' => 'red', 'Cancelled' => 'red',
            'Not Available' => 'red', 'Failed' => 'red',
            'Waitlist Only' => 'orange',
            'Scheduled' => 'grey', 'Read' => 'grey',
        ];

        return $badgeColors[$statusLabel] ?? 'grey';
    }

    public static function menu(string $role): array
    {
        if ($role === 'admin') {
            $pendingApprovals = self::pendingCount() ?: null;
            $pendingRoutes = self::pendingRouteRequestsCount() ?: null;
            $unreadAdmin = count(array_filter(self::adminNotifications(), fn ($n) => ($n['status'] ?? '') === 'Unread'));

            return [[
                'label' => 'MANAGEMENT',
                'items' => [
                    self::menuItem('Dashboard', 'admin/dashboard', 'dashboard'),
                    self::menuItem('Operator Approvals', 'admin/approvals', 'shield', $pendingApprovals),
                    self::menuItem('Operators', 'admin/operators', 'users'),
                    self::menuItem('Lantsa & Routes', 'admin/lantsa-routes', 'ship', $pendingRoutes),
                    self::menuItem('Trip Schedule', 'admin/trip-schedule', 'calendar'),
                    self::menuItem('Passenger Manifest', 'admin/passenger-manifest', 'clipboard'),
                    self::menuItem('Cargo', 'admin/cargo', 'box'),
                    self::menuItem('Reports', 'admin/reports', 'chart'),
                    self::menuItem('Notifications', 'admin/notifications', 'bell', $unreadAdmin > 0 ? $unreadAdmin : null),
                    self::menuItem('Settings', 'admin/settings', 'gear'),
                    self::menuItem('Profile', 'admin/profile', 'user'),
                ],
            ]];
        }

        $unreadOperator = count(array_filter(self::operatorNotifications(), fn ($n) => ($n['status'] ?? '') === 'Unread'));

        return [
            [
                'label' => 'OPERATIONS',
                'items' => [
                    self::menuItem('Dashboard', 'operator/dashboard', 'dashboard'),
                    self::menuItem('My Vessel & Routes', 'operator/vessel-routes', 'ship'),
                    self::menuItem('Trip Schedule', 'operator/trip-schedule', 'calendar'),
                    self::menuItem('Waiting List', 'operator/waiting-list', 'waiting'),
                    self::menuItem('Check-in', 'operator/check-in', 'check-square'),
                    self::menuItem('Passenger Manifest', 'operator/manifest', 'clipboard'),
                    self::menuItem('Cargo', 'operator/cargo', 'box'),
                    self::menuItem('Operations Reports & Revenue', 'operator/reports', 'chart'),
                ],
            ],
            [
                'label' => 'ACCOUNT',
                'items' => [
                    self::menuItem('Notifications', 'operator/notifications', 'bell', $unreadOperator > 0 ? $unreadOperator : null),
                    self::menuItem('Profile', 'operator/profile', 'user'),
                ],
            ],
        ];
    }

    private static function menuItem(string $label, string $path, string $icon, $badge = null): array
    {
        return ['label' => $label, 'path' => $path, 'icon' => $icon, 'badge' => $badge];
    }

    // ===============================================================
    // BACKWARD-COMPATIBLE STATIC FACADE DELEGATORS
    // ===============================================================

    public static function scopePassengerRecords($query, ?int $userId, string $username): void
    {
        if ($query->getModel() instanceof PassengerTransaction) {
            PassengerTransaction::make()->scopeForPassenger($query, $userId, $username);

            return;
        }
        Manifest::make()->scopeForPassenger($query, $userId, $username);
    }

    /** @param array<int, string> $cargoRefs */
    public static function scopePassengerCargoRecords($query, ?int $userId, array $cargoRefs): void
    {
        Cargo::make()->scopeForPassenger($query, $userId, $cargoRefs);
    }

    public static function manifestOccupiesSeats(Manifest $manifest): bool
    {
        return $manifest->occupiesSeats();
    }

    public static function findTripForRecord(?string $tripCode, ?string $lantsa = null, ?string $route = null, ?string $departure = null): ?Trip
    {
        return TripLifecycleService::findTripForRecord($tripCode, $lantsa, $route, $departure);
    }

    public static function estimateArrivalTime(string $departureTime): string
    {
        return TripLifecycleService::estimateArrivalTime($departureTime);
    }

    public static function releaseManifestsForClosedTrip(Trip $trip, bool $forceCancel = false): void
    {
        TripLifecycleService::releaseManifestsForClosedTrip($trip, $forceCancel);
    }

    public static function adjustTripReservedSeats(?Trip $trip, int $passengerDelta): void
    {
        TripLifecycleService::adjustTripReservedSeats($trip, $passengerDelta);
    }

    public static function adjustTripCargoCount(?Trip $trip, int $cargoDelta): void
    {
        TripLifecycleService::adjustTripCargoCount($trip, $cargoDelta);
    }

    /** @return array{0: string, 1: string} */
    public static function parseRouteEndpoints(?string $route, ?string $fallbackPort = null): array
    {
        return TripLifecycleService::parseRouteEndpoints($route, $fallbackPort);
    }

    public static function places(): array { return TripLifecycleService::places(); }
    public static function trips(): array { return TripLifecycleService::trips(); }
    public static function waitingListTrips(): array { return TripLifecycleService::waitingListTrips(); }
    public static function routeBoard(): array { return TripLifecycleService::routeBoard(); }
    public static function tripScheduleRecords(?string $vesselFilter = null): array { return TripLifecycleService::tripScheduleRecords($vesselFilter); }

    /** @return array<int, string> */
    public static function readNotificationIds(string $sessionKey): array { return NotificationService::readNotificationIds($sessionKey); }
    /** @param array<int, string> $ids */
    public static function markNotificationsRead(string $sessionKey, array $ids): void { NotificationService::markNotificationsRead($sessionKey, $ids); }
    public static function passengerNotifications(): array { return NotificationService::passengerNotifications(); }
    public static function adminNotifications(): array { return NotificationService::adminNotifications(); }
    public static function operatorNotifications(): array { return NotificationService::operatorNotifications(); }

    protected static function safeNotificationRedirect(Request $request, string $fallbackRoute, array $fallbackParams = [], string $fallbackMessage = 'Notification marked as read.')
    {
        return NotificationService::safeRedirect($request, $fallbackRoute, $fallbackParams, $fallbackMessage);
    }

    public static function managedAccounts(): array { return PortalDataService::managedAccounts(); }
    public static function activePassengerTicket(string $ticketType): ?array { return PortalDataService::activePassengerTicket($ticketType); }
    public static function activeCargoTicket(): ?array { return PortalDataService::activeCargoTicket(); }
    public static function hasActiveCargoReservation(): bool { return PortalDataService::hasActiveCargoReservation(); }
    public static function hasActivePassengerOrCargoReservation(): bool { return PortalDataService::hasActivePassengerOrCargoReservation(); }
    public static function activeBookingConflictMessage(): ?string { return PortalDataService::activeBookingConflictMessage(); }
    public static function passengerTransactions(): array { return PortalDataService::passengerTransactions(); }
    public static function passengerActivityLog(): array { return PortalDataService::passengerActivityLog(); }
    public static function operatorStats(): array { return PortalDataService::operatorStats(); }
    public static function operatorLiveTrips(): array { return PortalDataService::operatorLiveTrips(); }
    public static function operatorRoutes(bool $onlyActive = false): array { return PortalDataService::operatorRoutes($onlyActive); }
    public static function routeRequests(): array { return PortalDataService::routeRequests(); }
    public static function pendingRouteRequests(?string $vesselName = null, ?string $businessName = null): array { return PortalDataService::pendingRouteRequests($vesselName, $businessName); }
    public static function promoteApprovedRouteRequest(\App\Models\RouteRequest $routeRequest): void { PortalDataService::promoteApprovedRouteRequest($routeRequest); }
    public static function pendingRouteRequestsCount(): int { return PortalDataService::pendingRouteRequestsCount(); }
    public static function pendingCount(): int { return PortalDataService::pendingCount(); }
    public static function applications(): array { return PortalDataService::applications(); }
    public static function documents(?string $applicationId = null): array { return PortalDataService::documents($applicationId); }
    public static function operatorRecords(): array { return PortalDataService::operatorRecords(); }
    public static function lantsaPreview(): array { return PortalDataService::lantsaPreview(); }
    public static function dailyReport(): array { return PortalDataService::dailyReport(); }
    public static function routeActivity(): array { return PortalDataService::routeActivity(); }
    public static function defaultSettings(): array { return PortalDataService::defaultSettings(); }
    public static function lantsaRecords(): array { return PortalDataService::lantsaRecords(); }
    public static function manifestRecords(?string $vesselFilter = null, ?string $tripCodeFilter = null): array { return PortalDataService::manifestRecords($vesselFilter, $tripCodeFilter); }
    public static function waitlistRecords(?string $vesselFilter = null, ?string $tripCodeFilter = null): array { return PortalDataService::waitlistRecords($vesselFilter, $tripCodeFilter); }
    public static function cargoRecords(?string $vesselFilter = null, ?string $tripCodeFilter = null): array { return PortalDataService::cargoRecords($vesselFilter, $tripCodeFilter); }
    public static function tripSeatMap(?Trip $trip): ?array { return PortalDataService::tripSeatMap($trip); }
    public static function normalizeReportPeriod(?string $period): string { return PortalDataService::normalizeReportPeriod($period); }
    public static function emptyRevenueBreakdown(?string $period = null, ?string $anchorDate = null): array { return PortalDataService::emptyRevenueBreakdown($period, $anchorDate); }
    public static function operatorTripRevenueBreakdown(?string $vesselName = null, ?string $period = null, ?string $tripCodeFilter = null, ?string $anchorDate = null): array { return PortalDataService::operatorTripRevenueBreakdown($vesselName, $period, $tripCodeFilter, $anchorDate); }
    public static function adminOperationsReport(string $period = 'daily', ?string $vesselFilter = null, ?string $tripFilter = null, ?string $anchorDate = null): array { return PortalDataService::adminOperationsReport($period, $vesselFilter, $tripFilter, $anchorDate); }
    public static function operatorActivityLogs(?int $userId = null, ?string $vesselName = null, int $limit = 100): array { return PortalDataService::operatorActivityLogs($userId, $vesselName, $limit); }
    public static function adminAuditLogs(int $limit = 100): array { return PortalDataService::adminAuditLogs($limit); }
}
