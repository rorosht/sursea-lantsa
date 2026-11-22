<?php

namespace App\Http\Controllers;

use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\OperatorDocument;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use App\Models\Setting;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

abstract class Controller
{
    // Prices used everywhere in the system (PHP pesos).
    public const PASSENGER_FARE = 150;
    public const CARGO_FEE = 25;

    // Each ticket type has its own prefix so a cargo code can never match a passenger code.
    public const PASSENGER_TICKET_PREFIX = '1000';
    public const CARGO_TICKET_PREFIX = '2000';

    // Trips in these states can no longer be booked.
    public const CLOSED_TRIP_STATUSES = ['On Going', 'Completed', 'Cancelled', 'Not Available'];

    // The 3 required operator verification documents from the Figma design.
    public const OPERATOR_DOCUMENT_REQUIREMENTS = [
        'business_permit' => 'Business permit',
        'government_id' => 'Government-issued ID',
        'vessel_registration' => 'Vessel registration',
    ];

    // ===============================================================
    // ACCOUNTS & AUTHENTICATION HELPERS
    // ===============================================================

    /**
     * The logged-in user loaded fresh from the database (null for guests),
     * resolved via session('user.id') or Laravel Sanctum Bearer token / guard.
     */
    public static function currentUser(): ?User
    {
        $sessionUser = session('user');
        $userId = is_array($sessionUser) ? ($sessionUser['id'] ?? null) : session('user.id');

        if ($userId) {
            $user = User::find($userId);
            if (! $user) {
                return null;
            }

            $bearerToken = function_exists('request') && request() ? request()->bearerToken() : null;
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

        $bearerToken = function_exists('request') && request() ? request()->bearerToken() : null;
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

    /**
     * Find the Trip model associated with a Manifest or Cargo record.
     */
    public static function findTripForRecord(?string $tripCode, ?string $lantsa = null, ?string $route = null, ?string $departure = null): ?Trip
    {
        if ($tripCode) {
            $trip = Trip::where('code', $tripCode)->first();
            if ($trip) {
                return $trip;
            }
        }

        if (! $lantsa && ! $route) {
            return null;
        }

        $query = Trip::query();
        if ($lantsa) {
            $query->where('lantsa', $lantsa);
        }
        if ($route) {
            $query->where('route', $route);
        }
        if ($departure) {
            $matchedWithDeparture = (clone $query)->whereRaw('UPPER(departure) = ?', [strtoupper(trim($departure))])->first();
            if ($matchedWithDeparture) {
                return $matchedWithDeparture;
            }
        }

        return $query->latest()->first();
    }

    /**
     * Whether a manifest record currently occupies reserved seats on a trip.
     */
    public static function manifestOccupiesSeats(Manifest $manifest): bool
    {
        if (in_array($manifest->status, ['Cancelled', 'Waiting'], true)) {
            return false;
        }

        return ! $manifest->is_waitlist || in_array($manifest->status, ['Moved to seat', 'Checked in', 'Reserved'], true);
    }

    /**
     * Adjust a Trip's reserved seat count and recalculate seats_left and op_status.
     */
    public static function adjustTripReservedSeats(?Trip $trip, int $passengerDelta): void
    {
        if (! $trip || $passengerDelta === 0) {
            return;
        }

        $capacity = max(0, (int) $trip->capacity);
        $newReserved = max(0, min($capacity, (int) $trip->reserved + $passengerDelta));
        $remainingSeats = max(0, $capacity - $newReserved);

        $trip->reserved = $newReserved;
        if ($trip->status === 'Not Available') {
            $trip->seats_left = 'Not Available';
        } else {
            $trip->seats_left = $remainingSeats === 0 ? 'Full' : $remainingSeats.' left';
        }

        if (! in_array($trip->op_status, ['Completed', 'Cancelled', 'Not Available', 'On Going', 'Boarding'], true)) {
            if ($remainingSeats === 0) {
                $trip->op_status = 'Full';
            } elseif ($remainingSeats <= 5) {
                $trip->op_status = 'Almost Full';
            } else {
                $trip->op_status = 'Available';
            }
        }

        if ($trip->status === 'Full' && $remainingSeats > 0) {
            $trip->status = $remainingSeats <= 5 ? 'Almost Full' : 'Available';
        } elseif (! in_array($trip->status, ['Completed', 'Cancelled', 'Not Available', 'On Going', 'Boarding', 'Scheduled'], true) && $remainingSeats === 0) {
            $trip->status = 'Full';
        }

        $trip->save();
    }

    /**
     * Adjust a Trip's cargo item count (clamped to >= 0).
     */
    public static function adjustTripCargoCount(?Trip $trip, int $cargoDelta): void
    {
        if (! $trip || $cargoDelta === 0) {
            return;
        }

        $trip->cargo_count = max(0, (int) $trip->cargo_count + $cargoDelta);
        $trip->save();
    }

    /**
     * Next free ticket reference, e.g. "1000-00001" for passengers or "2000-00001" for cargo.
     */
    public static function generateReferenceCode(string $modelClass, string $prefix): string
    {
        $nextNumber = $modelClass::count() + 1;
        do {
            $referenceCode = sprintf('%s-%05d', $prefix, $nextNumber++);
        } while ($modelClass::where('ref', $referenceCode)->exists());

        return $referenceCode;
    }

    /**
     * Streams rows as a CSV download. Cells that start with = + - @ are escaped so
     * spreadsheet apps (Excel) do not run them as formulas (CSV injection).
     */
    public static function csvDownload(string $fileName, array $csvRows)
    {
        return response()->streamDownload(function () use ($csvRows) {
            $outputStream = fopen('php://output', 'w');
            foreach ($csvRows as $row) {
                $safeRow = array_map(function ($cell) {
                    $isFormula = is_string($cell) && $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true);

                    return $isFormula ? "'".$cell : $cell;
                }, $row);
                fputcsv($outputStream, $safeRow);
            }
            fclose($outputStream);
        }, $fileName, ['Content-Type' => 'text/csv']);
    }

    public static function userToArray(User $user): array
    {
        $existingSessionUser = session('user');
        $sameSessionUser = is_array($existingSessionUser)
            && (int) ($existingSessionUser['id'] ?? 0) === (int) $user->id;

        $activeTokenId = $user->currentAccessToken()?->id
            ?? ($sameSessionUser ? ($existingSessionUser['sanctum_token_id'] ?? null) : null);

        $plainTextToken = $sameSessionUser
            ? ($existingSessionUser['sanctum_token'] ?? null)
            : null;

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
            'approved' => (bool) $user->approved && $user->application_status === 'Approved',
            'application_status' => $user->application_status ?? ($user->approved ? 'Approved' : 'Pending'),
            'decision_note' => $user->decision_note,
            'preferences' => $user->preferences ?? [],
            'sanctum_token' => $plainTextToken,
            'sanctum_token_id' => $activeTokenId,
            'sanctum_abilities' => $user->sanctumAbilities(),
        ];
    }

    /**
     * Returns the account matching the username/email and password, or null.
     * Only real database accounts can log in (no hard-coded fallback passwords).
     */
    public static function findAccount(string $loginInput, string $passwordInput): ?array
    {
        $normalizedLogin = strtolower(trim($loginInput));

        $user = User::whereRaw('LOWER(username) = ?', [$normalizedLogin])
            ->orWhereRaw('LOWER(email) = ?', [$normalizedLogin])
            ->first();

        if ($user && Hash::check($passwordInput, $user->password)) {
            return self::userToArray($user);
        }

        return null;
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

    public static function managedAccounts(): array
    {
        return User::orderBy('id')->get()->map(function (User $user) {
            $accountStatus = 'Active';
            if ($user->role === 'operator') {
                $accountStatus = $user->application_status === 'Approved' ? 'Active' : $user->application_status;
            }

            return [
                'id' => 'ACC-'.$user->id,
                'db_id' => $user->id,
                'name' => ($user->role === 'operator' && $user->business) ? $user->business : $user->name,
                'email' => $user->email,
                'role' => ucfirst($user->role),
                'status' => $accountStatus,
            ];
        })->all();
    }

    public static function homeFor(string $role): string
    {
        return match ($role) {
            'admin' => '/admin/dashboard',
            'operator' => '/operator/dashboard',
            default => '/',
        };
    }

    // ===============================================================
    // PASSENGER PORTAL HELPERS
    // ===============================================================

    /**
     * Split a stored route string (e.g. "Surigao City → Basilisa", "Surigao City - Basilisa",
     * "Surigao City -> Basilisa", or "Surigao City to Basilisa") into [origin, destination].
     *
     * @return array{0: string, 1: string}
     */
    public static function parseRouteEndpoints(?string $route, ?string $fallbackPort = null): array
    {
        $rawRoute = trim((string) $route);
        if ($rawRoute === '') {
            $fallbackDestination = trim((string) $fallbackPort);

            return ['Surigao City', $fallbackDestination !== '' ? $fallbackDestination : 'Destination'];
        }

        $parts = preg_split('/\s*(?:→|->|=>|–|—|\bto\b|-)\s*/iu', $rawRoute, 2);
        $origin = trim((string) ($parts[0] ?? ''));
        $destination = trim((string) ($parts[1] ?? ''));

        if ($origin !== '' && $destination !== '') {
            return [$origin, $destination];
        }

        $fallbackDestination = trim((string) $fallbackPort);
        if ($fallbackDestination !== '' && strcasecmp($fallbackDestination, $rawRoute) !== 0) {
            return [$origin !== '' ? $origin : 'Surigao City', $fallbackDestination];
        }

        return [$origin !== '' ? $origin : 'Surigao City', $rawRoute];
    }

    public static function places(): array
    {
        $places = [
            'Surigao City', 'Dinagat', 'Del Carmen', 'Libjo', 'San Jose',
            'Cabungaan', 'Cagdianao', 'Nonoc Island', 'Hanigad Island', 'Hikdop Island',
        ];

        $knownLower = array_map('strtolower', $places);
        foreach (Trip::pluck('route')->merge(Lantsa::pluck('route')) as $routeString) {
            [$origin, $destination] = self::parseRouteEndpoints((string) $routeString);
            foreach ([$origin, $destination] as $endpoint) {
                $endpoint = trim($endpoint);
                if ($endpoint !== '' && ! in_array(strtolower($endpoint), $knownLower, true)) {
                    $places[] = $endpoint;
                    $knownLower[] = strtolower($endpoint);
                }
            }
        }

        return $places;
    }

    public static function trips(): array
    {
        $scheduledTrips = self::tripScheduleRecords();
        $formattedTrips = [];

        foreach ($scheduledTrips as $index => $tripRow) {
            $tripId = $tripRow['id'] ?? (string) ($index + 1);
            [$origin, $destination] = self::parseRouteEndpoints($tripRow['route'] ?? '', $tripRow['port'] ?? null);
            $seatCapacity = (int) ($tripRow['capacity'] ?? 40);
            $reservedSeats = (int) ($tripRow['reserved'] ?? 0);
            $availableSeats = max(0, $seatCapacity - $reservedSeats);

            $tripStatus = $tripRow['op_status'] ?? $tripRow['status'] ?? 'Available';
            if ($availableSeats === 0 && ! in_array($tripStatus, ['Completed', 'Cancelled', 'Not Available'], true)) {
                $tripStatus = 'Full';
            } elseif ($availableSeats <= 5 && $tripStatus === 'Available') {
                $tripStatus = 'Almost Full';
            }

            $formattedTrips[$tripId] = [
                'id' => $tripId,
                'from' => $origin,
                'to' => $destination,
                'short' => $origin.'-'.$destination,
                'lantsa' => $tripRow['lantsa'] ?? 'Lantsa',
                'departure' => $tripRow['departure'] ?? '12:00 PM',
                'arrival' => $tripRow['arrival'] ?? '01:30 PM',
                'seats' => $seatCapacity,
                'left' => $availableSeats,
                'status' => $tripStatus,
                'departed' => in_array($tripRow['status'] ?? '', ['On Going', 'Completed'], true),
                'date' => $tripRow['date'] ?? date('d-m-Y'),
                'date_long' => $tripRow['date'] ?? date('M d, Y'),
            ];
        }

        return $formattedTrips;
    }

    public static function waitingListTrips(): array
    {
        $waitingList = [];
        foreach (self::trips() as $trip) {
            if (in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
                continue;
            }
            $usedSeats = max(0, $trip['seats'] - $trip['left']);
            $trip['capacity_text'] = $usedSeats.'/'.$trip['seats'];
            $trip['waitlist_count'] = (int) Manifest::where('is_waitlist', true)
                ->where('status', 'Waiting')
                ->where(function ($query) use ($trip) {
                    $query->where('trip_code', $trip['id'])
                        ->orWhere(function ($subQuery) use ($trip) {
                            $subQuery->whereNull('trip_code')
                                ->where('route', $trip['from'].' → '.$trip['to'])
                                ->where('lantsa', $trip['lantsa']);
                        });
                })
                ->sum('passengers');
            $waitingList[] = $trip;
        }

        return $waitingList;
    }

    public static function routeBoard(): array
    {
        $boardRows = [];
        foreach (self::tripScheduleRecords() as $trip) {
            [, $destination] = self::parseRouteEndpoints($trip['route'] ?? '', $trip['port'] ?? null);
            $boardRows[] = [
                $trip['departure'] ?? '',
                $destination,
                $trip['lantsa'] ?? '',
                $trip['seats_left'] ?? '',
                $trip['status'] ?? 'Scheduled',
            ];
        }

        return $boardRows;
    }

    public static function activePassengerTicket(string $ticketType): ?array
    {
        $currentUser = session('user');
        if (! $currentUser || ($currentUser['role'] ?? '') !== 'passenger') {
            return null;
        }

        $userId = $currentUser['id'] ?? null;
        $username = strtolower(trim((string) ($currentUser['username'] ?? '')));
        if (! $userId && $username === '') {
            return null;
        }

        $isWaitlist = ($ticketType === 'waitlist');
        $manifest = Manifest::where(function ($query) use ($userId, $username) {
            if ($userId) {
                $query->where('user_id', $userId);
            }
            if ($username !== '') {
                $query->orWhereRaw('LOWER(username) = ?', [$username]);
            }
        })
            ->where('is_waitlist', $isWaitlist)
            ->where('active_for_user', true)
            ->whereNotIn('status', ['Cancelled'])
            ->latest()
            ->first();

        if (! $manifest) {
            return null;
        }

        [$origin, $destination] = self::parseRouteEndpoints($manifest->route);

        $allTrips = self::trips();
        $matchedTrip = null;
        if ($manifest->trip_code && isset($allTrips[$manifest->trip_code])) {
            $matchedTrip = $allTrips[$manifest->trip_code];
        } else {
            foreach ($allTrips as $candidateTrip) {
                if (
                    ($candidateTrip['from'].' → '.$candidateTrip['to']) === $manifest->route
                    && $candidateTrip['lantsa'] === $manifest->lantsa
                ) {
                    $matchedTrip = $candidateTrip;
                    break;
                }
            }
        }

        $seatCapacity = $matchedTrip['seats'] ?? 40;
        $seatsLeft = $matchedTrip['left'] ?? 0;
        $usedSeats = max(0, $seatCapacity - $seatsLeft);
        $capacityText = $usedSeats.'/'.$seatCapacity;
        $arrivalTime = $matchedTrip['arrival'] ?? '01:30 PM';
        $tripStatus = $matchedTrip['status'] ?? 'On Going';

        $queuePosition = null;
        if ($isWaitlist) {
            $queuePosition = Manifest::where('is_waitlist', true)
                ->where('status', 'Waiting')
                ->where('lantsa', $manifest->lantsa)
                ->where('route', $manifest->route)
                ->where('id', '<=', $manifest->id)
                ->count();
            if ($queuePosition < 1) {
                $queuePosition = 1;
            }
        }

        return [
            'type' => 'passenger',
            'ref' => $manifest->ref,
            'name' => $manifest->name,
            'passengers' => $manifest->passengers,
            'cargo_qty' => $manifest->cargo_qty,
            'route' => $origin.'-'.$destination.', '.$manifest->date.', '.$manifest->departure,
            'lantsa' => $manifest->lantsa,
            'contact' => $manifest->contact,
            'total' => $manifest->total,
            'waitlist' => $isWaitlist,
            'status' => $manifest->status,
            'position' => $queuePosition,
            'trip' => [
                'id' => $manifest->trip_code ?? ($matchedTrip['id'] ?? '1'),
                'from' => $origin,
                'to' => $destination,
                'short' => $origin.'-'.$destination,
                'lantsa' => $manifest->lantsa,
                'departure' => $manifest->departure,
                'arrival' => $arrivalTime,
                'seats' => $seatCapacity,
                'left' => $seatsLeft,
                'capacity_text' => $capacityText,
                'status' => $tripStatus,
                'date' => $manifest->date,
                'date_long' => $manifest->date,
            ],
        ];
    }

    public static function hasActiveCargoReservation(): bool
    {
        $currentUser = session('user');
        if (! $currentUser || ($currentUser['role'] ?? '') !== 'passenger') {
            return false;
        }

        $userId = $currentUser['id'] ?? null;
        $username = strtolower(trim((string) ($currentUser['username'] ?? '')));

        if ($userId && Cargo::where('user_id', $userId)->whereIn('status', ['Pending', 'Checked in', 'In transit'])->exists()) {
            return true;
        }

        if (($userId || $username !== '') && PassengerTransaction::where(function ($query) use ($userId, $username) {
            if ($userId) {
                $query->where('user_id', $userId);
            }
            if ($username !== '') {
                $query->orWhereRaw('LOWER(username) = ?', [$username]);
            }
        })->where('type', 'cargo')->whereIn('status', ['Pending', 'Checked in', 'In transit'])->exists()) {
            return true;
        }

        return false;
    }

    public static function hasActivePassengerOrCargoReservation(): bool
    {
        $currentUser = session('user');
        if (! $currentUser || ($currentUser['role'] ?? '') !== 'passenger') {
            return false;
        }

        if (self::activePassengerTicket('reservation') !== null) {
            return true;
        }

        return self::hasActiveCargoReservation();
    }

    /**
     * Returns an error message if the passenger already holds an active seat,
     * cargo, or waiting list booking (enforcing 1 active booking at a time).
     */
    public static function activeBookingConflictMessage(): ?string
    {
        if (self::activePassengerTicket('reservation') !== null) {
            return 'You already have an active seat reservation. Only one booking (seat, cargo, or waiting list) is allowed at a time.';
        }

        if (self::hasActiveCargoReservation()) {
            return 'You already have an active cargo reservation. Only one booking (seat, cargo, or waiting list) is allowed at a time.';
        }

        if (self::activePassengerTicket('waitlist') !== null) {
            return 'You already have an active waiting list entry. Only one booking (seat, cargo, or waiting list) is allowed at a time.';
        }

        return null;
    }

    public static function passengerNotifications(): array
    {
        $notifications = [];

        $activeReservation = self::activePassengerTicket('reservation');
        if ($activeReservation) {
            $notifications[] = [
                'id' => 'PN-RES-'.$activeReservation['ref'],
                'time' => 'Today',
                'title' => 'Reservation '.$activeReservation['ref'].' confirmed',
                'detail' => $activeReservation['passengers'].' passenger(s) booked on '.$activeReservation['lantsa'].' ('.$activeReservation['route'].').',
                'type' => 'Reservation',
                'status' => 'Unread',
                'url' => url('/schedules'),
                'action_label' => 'View ticket',
            ];
        }

        $activeWaitlist = self::activePassengerTicket('waitlist');
        if ($activeWaitlist) {
            $isPromoted = ($activeWaitlist['status'] ?? 'Waiting') === 'Moved to seat';
            $notifications[] = [
                'id' => 'PN-WL-'.$activeWaitlist['ref'].($isPromoted ? '-PROMOTED' : ''),
                'time' => 'Today',
                'title' => $isPromoted
                    ? 'Seat confirmed from waiting list ('.$activeWaitlist['ref'].')'
                    : 'Joined waiting list ('.$activeWaitlist['ref'].')',
                'detail' => $isPromoted
                    ? 'A seat opened up on '.$activeWaitlist['lantsa'].' ('.$activeWaitlist['trip']['from'].' → '.$activeWaitlist['trip']['to'].'). Your waitlist entry is now a confirmed seat.'
                    : 'Queued (#'.($activeWaitlist['position'] ?? 1).') for '.$activeWaitlist['trip']['from'].' → '.$activeWaitlist['trip']['to'].' on '.$activeWaitlist['lantsa'].'.',
                'type' => 'Waiting list',
                'status' => 'Unread',
                'url' => url('/waiting-list'),
                'action_label' => 'View waitlist',
            ];
        }

        $readIds = session('passenger_notif_read', []);
        foreach ($notifications as &$notification) {
            if (in_array($notification['id'], $readIds, true) || session('passenger_notif_all_read', false)) {
                $notification['status'] = 'Read';
            }
        }

        return $notifications;
    }

    public static function passengerTransactions(): array
    {
        $sessionUser = session('user', []);
        $userId = $sessionUser['id'] ?? null;
        $username = strtolower(trim((string) ($sessionUser['username'] ?? '')));
        if (! $userId && $username === '') {
            return [];
        }

        $query = PassengerTransaction::where(function ($subQuery) use ($userId, $username) {
            if ($userId) {
                $subQuery->where('user_id', $userId);
            }
            if ($username !== '') {
                $subQuery->orWhereRaw('LOWER(username) = ?', [$username]);
            }
        })->latest();

        return $query->get()->map(fn (PassengerTransaction $transaction) => [
            'id' => $transaction->tx_code,
            'ref' => $transaction->ref,
            'category' => $transaction->category,
            'type' => $transaction->type,
            'name' => $transaction->name ?? '',
            'contact' => $transaction->contact ?? '',
            'sender' => $transaction->sender ?? '',
            'sender_contact' => $transaction->sender_contact ?? '',
            'receiver' => $transaction->receiver ?? '',
            'receiver_contact' => $transaction->receiver_contact ?? '',
            'route' => $transaction->route,
            'date' => $transaction->date,
            'lantsa' => $transaction->lantsa,
            'passengers' => $transaction->passengers,
            'cargo_qty' => $transaction->cargo_qty,
            'qty' => $transaction->qty,
            'items' => $transaction->items,
            'total' => $transaction->total,
            'status' => $transaction->status,
        ])->all();
    }

    public static function passengerActivityLog(): array
    {
        $activityLog = [];
        foreach (self::passengerTransactions() as $transaction) {
            $time = $transaction['date'];
            $action = $transaction['category'].' ('.$transaction['ref'].') · '.$transaction['route'].' · '.$transaction['lantsa'].' · ₱'.number_format((int) $transaction['total']);
            $module = $transaction['type'] === 'cargo' ? 'Cargo' : 'Reservations';
            $status = $transaction['status'];

            $activityLog[] = [
                0 => $time,
                1 => $action,
                2 => $module,
                3 => $status,
                'time' => $time,
                'action' => $transaction['category'].' ('.$transaction['ref'].')',
                'detail' => $transaction['route'].' · '.$transaction['lantsa'].' · ₱'.number_format((int) $transaction['total']),
                'status' => $status,
            ];
        }

        return $activityLog;
    }

    // ===============================================================
    // UI BADGES & SIDEBAR MENU
    // ===============================================================

    public static function badge(string $statusLabel): string
    {
        $badgeColors = [
            'Available' => 'green', 'Active' => 'green', 'Completed' => 'green', 'Checked in' => 'green',
            'Approved' => 'green', 'Delivered' => 'green', 'Verified' => 'green', 'Moved to seat' => 'green',
            'Passenger & Cargo' => 'teal',
            'Almost Full' => 'amber', 'Pending' => 'amber', 'Pending approval' => 'amber', 'Reserved' => 'amber',
            'Unread' => 'amber', 'Requested' => 'amber', 'Cargo Only' => 'amber',
            'On Going' => 'blue', 'Needs info' => 'blue', 'Boarding' => 'blue', 'Departed' => 'blue',
            'Waiting' => 'blue', 'In transit' => 'blue', 'Passenger Only' => 'blue',
            'Full' => 'red', 'Suspended' => 'red', 'Rejected' => 'red', 'Cancelled' => 'red',
            'Not Available' => 'red', 'Failed' => 'red',
            'On Time' => 'teal', 'Waitlist Only' => 'orange',
            'Scheduled' => 'grey', 'Read' => 'grey',
        ];

        return $badgeColors[$statusLabel] ?? 'grey';
    }

    public static function menu(string $role): array
    {
        if ($role === 'admin') {
            return [
                [
                    'label' => 'MANAGEMENT',
                    'items' => [
                        self::menuItem('Dashboard', 'admin/dashboard', 'dashboard'),
                        self::menuItem('Operator Approvals', 'admin/approvals', 'shield', self::pendingCount() ?: null),
                        self::menuItem('Operators', 'admin/operators', 'users'),
                        self::menuItem('Lantsa & Routes', 'admin/lantsa-routes', 'ship', self::pendingRouteRequestsCount() ?: null),
                        self::menuItem('Trip Schedule', 'admin/trip-schedule', 'calendar'),
                        self::menuItem('Passenger Manifest', 'admin/passenger-manifest', 'clipboard'),
                        self::menuItem('Cargo', 'admin/cargo', 'box'),
                        self::menuItem('Reports', 'admin/reports', 'chart'),
                        self::menuItem('Notifications', 'admin/notifications', 'bell'),
                        self::menuItem('Settings', 'admin/settings', 'gear'),
                        self::menuItem('Profile', 'admin/profile', 'user'),
                    ],
                ],
            ];
        }

        $unreadOperatorCount = count(array_filter(
            self::operatorNotifications(),
            fn (array $notification) => ($notification['status'] ?? '') === 'Unread'
        ));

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
                    self::menuItem('Notifications', 'operator/notifications', 'bell', $unreadOperatorCount ?: null),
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
    // OPERATOR DASHBOARD & ROUTES HELPERS
    // ===============================================================

    public static function operatorStats(): array
    {
        $vesselName = session('user')['lantsa'] ?? null;
        $manifestList = self::manifestRecords($vesselName);
        $cargoList = self::cargoRecords($vesselName);
        $waitlist = self::waitlistRecords($vesselName);
        $tripList = self::tripScheduleRecords($vesselName);

        $reservedSeatCount = array_sum(array_column($manifestList, 'passengers'));
        $pendingCargoCount = count(array_filter($cargoList, fn (array $cargo) => $cargo['status'] === 'Pending'));
        $waitingPassengerCount = count(array_filter($waitlist, fn (array $waitlistItem) => $waitlistItem['status'] === 'Waiting'));

        return [
            ['Trips Today', (string) count($tripList), 'Scheduled crossings', 'calendar'],
            ['Seats Reserved', (string) $reservedSeatCount, 'Across today’s trips', 'armchair'],
            ['Waiting List', (string) $waitingPassengerCount, 'Passengers in queue', 'waiting'],
            ['Cargo Pending', (string) $pendingCargoCount, 'Items awaiting check-in', 'box'],
        ];
    }

    public static function operatorLiveTrips(): array
    {
        $vesselName = session('user')['lantsa'] ?? null;
        $liveTrips = [];

        foreach (self::tripScheduleRecords($vesselName) as $trip) {
            $liveTrips[] = [
                $trip['route'],
                'Via '.$trip['port'],
                $trip['departure'],
                $trip['seats_left'],
                $trip['op_status'],
                $trip['id'],
            ];
        }

        return $liveTrips;
    }

    public static function operatorRoutes(): array
    {
        $vesselName = session('user')['lantsa'] ?? null;
        $userId = session('user')['id'] ?? null;

        $query = RouteRequest::where('status', 'Approved')
            ->where('operator_status', '!=', 'Deleted')
            ->latest();

        if ($vesselName || $userId) {
            $query->where(function ($subQuery) use ($vesselName, $userId) {
                if ($vesselName) {
                    $subQuery->where('lantsa', $vesselName);
                }
                if ($userId) {
                    $subQuery->orWhere('user_id', $userId);
                }
            });
        }

        $approvedRoutes = $query->get()->map(fn (RouteRequest $routeRequest) => [
            'id' => $routeRequest->code,
            'route' => $routeRequest->route,
            'port' => $routeRequest->port,
            'fare' => $routeRequest->fare,
            'cargo_fee' => $routeRequest->cargo_fee,
            'type' => $routeRequest->type,
            'status' => $routeRequest->operator_status ?: 'Active',
        ])->all();

        if ($vesselName) {
            $existingRouteNames = array_column($approvedRoutes, 'route');
            foreach (Lantsa::where('lantsa', $vesselName)->whereIn('status', ['Active', 'Not Available'])->latest()->get() as $vessel) {
                if (! in_array($vessel->route, $existingRouteNames, true)) {
                    $approvedRoutes[] = [
                        'id' => $vessel->code,
                        'route' => $vessel->route,
                        'port' => $vessel->port,
                        'fare' => (string) $vessel->fare,
                        'cargo_fee' => '25 / item',
                        'type' => $vessel->type ?: 'Passenger & Cargo',
                        'status' => $vessel->status,
                    ];
                }
            }
        }

        return $approvedRoutes;
    }

    public static function routeRequests(): array
    {
        return RouteRequest::latest()->get()->map(fn (RouteRequest $routeRequest) => [
            'id' => $routeRequest->code,
            'business' => $routeRequest->business,
            'operator' => $routeRequest->operator,
            'lantsa' => $routeRequest->lantsa,
            'route' => $routeRequest->route,
            'port' => $routeRequest->port,
            'fare' => $routeRequest->fare,
            'cargo_fee' => $routeRequest->cargo_fee,
            'type' => $routeRequest->type,
            'seats' => $routeRequest->seats,
            'submitted' => $routeRequest->created_at ? $routeRequest->created_at->diffForHumans() : 'Today',
            'notes' => $routeRequest->notes ?? '',
            'status' => $routeRequest->status,
        ])->all();
    }

    public static function pendingRouteRequestsCount(): int
    {
        return RouteRequest::where('status', 'Pending')->count();
    }

    // ===============================================================
    // ADMIN: OPERATOR APPLICATIONS & DOCUMENTS HELPERS
    // ===============================================================

    public static function pendingCount(): int
    {
        return User::where('role', 'operator')
            ->whereIn('application_status', ['Pending', 'Needs info'])
            ->count();
    }

    public static function applications(): array
    {
        $applications = [];
        $operatorUsers = User::with('documents')
            ->where('role', 'operator')
            ->orderBy('id', 'desc')
            ->get();

        foreach ($operatorUsers as $operator) {
            $applicationId = $operator->app_id ?: sprintf('OP-2026-%03d', $operator->id);
            $uploadedDocuments = $operator->documents->map(fn (OperatorDocument $document) => [
                'id' => $document->id,
                'name' => $document->name,
                'filename' => $document->filename,
                'path' => $document->path,
                'size' => $document->size,
                'type' => $document->type,
                'uploaded_at' => $document->created_at ? $document->created_at->format('M d, Y h:i A') : 'Today',
            ])->all();

            $applications[$applicationId] = [
                'id' => $applicationId,
                'user_id' => $operator->id,
                'business' => $operator->business ?: 'Operator Business',
                'owner' => $operator->name ?: $operator->username,
                'email' => $operator->email,
                'contact' => $operator->contact ?: '',
                'address' => $operator->address ?: 'Surigao City, Surigao del Norte',
                'lantsa' => $operator->lantsa ?: 'Lantsa',
                'seats' => $operator->seats ?: 40,
                'service' => $operator->service ?: 'Passenger & Cargo',
                'route' => $operator->route ?: 'Pending route assignment',
                'submitted' => $operator->created_at ? $operator->created_at->format('M d, Y') : 'Today',
                'submitted_long' => $operator->created_at ? $operator->created_at->diffForHumans() : 'today',
                'status' => $operator->application_status ?: ($operator->approved ? 'Approved' : 'Pending'),
                'decision_note' => $operator->decision_note,
                'documents' => $uploadedDocuments,
            ];
        }

        return $applications;
    }

    public static function documents(?string $applicationId = null): array
    {
        if ($applicationId !== null) {
            return OperatorDocument::where('app_id', $applicationId)
                ->orderBy('id')
                ->get()
                ->map(fn (OperatorDocument $document) => [
                    'id' => $document->id,
                    'name' => $document->name,
                    'filename' => $document->filename,
                    'path' => $document->path,
                    'size' => $document->size,
                    'type' => $document->type,
                    'uploaded_at' => $document->created_at ? $document->created_at->format('M d, Y h:i A') : 'Today',
                ])
                ->all();
        }

        return [];
    }

    public static function operatorRecords(): array
    {
        $operatorDirectory = [];

        foreach (self::applications() as $applicationId => $application) {
            $operatorDirectory[] = [
                'business' => $application['business'],
                'vessel' => $application['lantsa'],
                'route' => $application['route'],
                'status' => $application['status'] === 'Approved' ? 'Active' : $application['status'],
                'link' => $application['status'] === 'Approved'
                    ? url('admin/lantsa-routes')
                    : url('admin/approvals/'.$applicationId),
            ];
        }

        return $operatorDirectory;
    }

    public static function lantsaPreview(): array
    {
        $vessels = self::lantsaRecords();
        $previewList = [];
        foreach (array_slice($vessels, 0, 3) as $vessel) {
            $previewList[] = [$vessel['lantsa'], $vessel['route'], $vessel['status']];
        }

        return $previewList;
    }

    public static function dailyReport(): array
    {
        $allTrips = self::tripScheduleRecords();
        $completedTripCount = count(array_filter($allTrips, fn (array $trip) => ($trip['status'] ?? '') === 'Completed'));
        $checkedInPassengerCount = array_sum(array_map(
            fn (array $manifest) => ($manifest['status'] ?? '') === 'Checked in' ? (int) ($manifest['passengers'] ?? 0) : 0,
            self::manifestRecords()
        ));
        $totalCargoCount = array_sum(array_column(self::cargoRecords(), 'qty'));

        return [
            'Trips completed' => $completedTripCount.' / '.count($allTrips),
            'Passengers checked in' => (string) $checkedInPassengerCount,
            'Cargo registered' => (string) $totalCargoCount,
        ];
    }

    public static function routeActivity(): array
    {
        $activityByRoute = [];

        foreach (self::tripScheduleRecords() as $trip) {
            $routeName = $trip['route'] ?? 'Unassigned Route';
            if (! isset($activityByRoute[$routeName])) {
                $activityByRoute[$routeName] = [$routeName, 0, 0, 0];
            }
            if (($trip['status'] ?? '') === 'Completed') {
                $activityByRoute[$routeName][1]++;
            }
        }

        foreach (self::manifestRecords() as $manifest) {
            $routeName = $manifest['route'] ?? 'Unassigned Route';
            if (! isset($activityByRoute[$routeName])) {
                $activityByRoute[$routeName] = [$routeName, 0, 0, 0];
            }
            if (($manifest['status'] ?? '') === 'Checked in') {
                $activityByRoute[$routeName][2] += (int) ($manifest['passengers'] ?? 0);
            }
        }

        foreach (self::cargoRecords() as $cargo) {
            $routeName = $cargo['route'] ?? 'Unassigned Route';
            if (! isset($activityByRoute[$routeName])) {
                $activityByRoute[$routeName] = [$routeName, 0, 0, 0];
            }
            $activityByRoute[$routeName][3] += (int) ($cargo['qty'] ?? 0);
        }

        return array_values($activityByRoute);
    }

    public static function defaultSettings(): array
    {
        $defaultSettings = [
            'workspace_name' => 'SURSEA Administration',
            'service_area' => 'Surigao City',
            'timezone' => 'Philippine Standard Time (PHT)',
            'support_contact' => 'support@sursea.example',
            'admin_name' => 'Administrator',
            'admin_email' => 'admin@sursea.example',
            'require_operator_approval' => 'enabled',
            'require_route_approval' => 'enabled',
        ];

        $storedSettings = Setting::pluck('value', 'key')->all();

        return array_merge($defaultSettings, $storedSettings);
    }

    // ===============================================================
    // DATABASE RECORDS FOR MODULES (ADMIN & OPERATOR)
    // ===============================================================

    public static function lantsaRecords(): array
    {
        $vessels = [];

        foreach (Lantsa::latest()->get() as $vessel) {
            $vessels[] = [
                'id' => $vessel->code,
                'lantsa' => $vessel->lantsa,
                'operator' => $vessel->operator,
                'route' => $vessel->route,
                'port' => $vessel->port,
                'type' => $vessel->type ?: 'Passenger & Cargo',
                'seats' => $vessel->seats,
                'cargo_limit' => $vessel->cargo_limit,
                'fare' => $vessel->fare,
                'status' => $vessel->status,
            ];
        }

        $existingCodes = array_column($vessels, 'id');
        foreach (self::routeRequests() as $routeRequest) {
            $vesselCode = 'LR-'.$routeRequest['id'];
            if ($routeRequest['status'] === 'Approved' && ! in_array($vesselCode, $existingCodes, true)) {
                $vessels[] = [
                    'id' => $vesselCode,
                    'lantsa' => $routeRequest['lantsa'],
                    'operator' => $routeRequest['business'],
                    'route' => $routeRequest['route'],
                    'port' => $routeRequest['port'],
                    'type' => $routeRequest['type'],
                    'seats' => $routeRequest['seats'] ?? 40,
                    'cargo_limit' => '50 items',
                    'fare' => $routeRequest['fare'],
                    'status' => 'Active',
                ];
            }
        }

        return $vessels;
    }

    public static function tripScheduleRecords(?string $vesselFilter = null): array
    {
        $query = Trip::latest();
        if ($vesselFilter) {
            $query->where('lantsa', $vesselFilter);
        }

        return $query->get()->map(fn (Trip $trip) => [
            'id' => $trip->code,
            'departure' => $trip->departure,
            'arrival' => $trip->arrival,
            'date' => $trip->date,
            'route' => $trip->route,
            'port' => $trip->port,
            'lantsa' => $trip->lantsa,
            'operator' => $trip->operator,
            'capacity' => $trip->capacity,
            'reserved' => $trip->reserved,
            'seats_left' => $trip->seats_left,
            'cargo_count' => $trip->cargo_count,
            'status' => $trip->status,
            'op_status' => $trip->op_status ?: $trip->status,
        ])->all();
    }

    public static function manifestRecords(?string $vesselFilter = null): array
    {
        $query = Manifest::latest();
        if ($vesselFilter) {
            $query->where('lantsa', $vesselFilter);
        }

        return $query->get()->map(fn (Manifest $manifest) => [
            'ref' => $manifest->ref,
            'name' => $manifest->name,
            'contact' => $manifest->contact,
            'route' => $manifest->route,
            'departure' => $manifest->departure,
            'date' => $manifest->date,
            'lantsa' => $manifest->lantsa,
            'passengers' => $manifest->passengers,
            'cargo_qty' => $manifest->cargo_qty,
            'cargo_desc' => $manifest->cargo_desc ?: ($manifest->cargo_qty > 0 ? $manifest->cargo_qty.' item(s)' : 'None'),
            'total' => $manifest->total,
            'status' => $manifest->status,
        ])->all();
    }

    public static function waitlistRecords(?string $vesselFilter = null): array
    {
        $query = Manifest::where(function ($subQuery) {
            $subQuery->where('is_waitlist', true)
                ->orWhereIn('status', ['Waiting', 'Moved to seat']);
        })->orderBy('id');

        if ($vesselFilter) {
            $query->where('lantsa', $vesselFilter);
        }

        $queuePosition = 1;
        return $query->get()->map(function (Manifest $manifest) use (&$queuePosition) {
            return [
                'id' => 'WL-'.$manifest->id,
                'position' => $queuePosition++,
                'ref' => $manifest->ref,
                'name' => $manifest->name,
                'contact' => $manifest->contact,
                'route' => $manifest->route,
                'lantsa' => $manifest->lantsa,
                'passengers' => $manifest->passengers,
                'cargo_qty' => $manifest->cargo_qty,
                'status' => $manifest->status,
            ];
        })->all();
    }

    public static function cargoRecords(?string $vesselFilter = null): array
    {
        $query = Cargo::latest();
        if ($vesselFilter) {
            $query->where('lantsa', $vesselFilter);
        }

        return $query->get()->map(fn (Cargo $cargo) => [
            'ref' => $cargo->ref,
            'sender' => $cargo->sender,
            'sender_contact' => $cargo->sender_contact,
            'receiver' => $cargo->receiver,
            'receiver_contact' => $cargo->receiver_contact,
            'items' => $cargo->items,
            'qty' => $cargo->qty,
            'route' => $cargo->route,
            'departure' => $cargo->departure,
            'lantsa' => $cargo->lantsa,
            'fee' => $cargo->fee,
            'status' => $cargo->status,
        ])->all();
    }

    // ===============================================================
    // ADMIN & OPERATOR NOTIFICATIONS
    // ===============================================================

    public static function adminNotifications(): array
    {
        $notifications = [];

        foreach (self::routeRequests() as $routeRequest) {
            if (($routeRequest['status'] ?? '') === 'Pending') {
                $notifications[] = [
                    'id' => 'AN-RR-'.$routeRequest['id'],
                    'received' => $routeRequest['submitted'] ?? 'Today',
                    'notification' => ($routeRequest['business'] ?? 'Operator').' requested route approval: '.$routeRequest['route'].'.',
                    'type' => 'Route request',
                    'status' => 'Unread',
                    'url' => url('admin/lantsa-routes#routeRequestsSection'),
                    'action_label' => 'Review request',
                ];
            }
        }

        foreach (self::applications() as $applicationId => $application) {
            if (($application['status'] ?? '') === 'Pending') {
                $notifications[] = [
                    'id' => 'AN-APP-'.$applicationId,
                    'received' => $application['submitted'] ?? 'Today',
                    'notification' => $application['business'].' sent an operator application ('.$applicationId.').',
                    'type' => 'Approval',
                    'status' => 'Unread',
                    'url' => url('admin/approvals/'.$applicationId),
                    'action_label' => 'Review operator',
                ];
            }
        }

        $readIds = session('admin_notif_read', []);
        foreach ($notifications as &$notification) {
            if (in_array($notification['id'], $readIds, true) || session('admin_notif_all_read', false)) {
                $notification['status'] = 'Read';
            }
        }

        return $notifications;
    }

    public static function operatorNotifications(): array
    {
        $vesselName = session('user')['lantsa'] ?? null;
        $notifications = [];

        foreach (self::cargoRecords($vesselName) as $cargo) {
            if (($cargo['status'] ?? '') === 'Pending') {
                $notifications[] = [
                    'id' => 'ON-CG-'.$cargo['ref'],
                    'received' => 'Today',
                    'notification' => 'New cargo registered: '.$cargo['ref'].' ('.$cargo['qty'].' items for '.$cargo['lantsa'].').',
                    'type' => 'Cargo',
                    'status' => 'Unread',
                    'url' => url('operator/cargo'),
                    'action_label' => 'Open cargo list',
                ];
            }
        }

        foreach (self::waitlistRecords($vesselName) as $waitlistItem) {
            if (($waitlistItem['status'] ?? '') === 'Waiting') {
                $notifications[] = [
                    'id' => 'ON-WL-'.$waitlistItem['ref'],
                    'received' => 'Today',
                    'notification' => $waitlistItem['name'].' joined the waiting list for '.$waitlistItem['route'].'.',
                    'type' => 'Waiting list',
                    'status' => 'Unread',
                    'url' => url('operator/waiting-list'),
                    'action_label' => 'Manage waitlist',
                ];
            }
        }

        $readIds = session('operator_notif_read', []);
        foreach ($notifications as &$notification) {
            if (in_array($notification['id'], $readIds, true) || session('operator_notif_all_read', false)) {
                $notification['status'] = 'Read';
            }
        }

        return $notifications;
    }
}
