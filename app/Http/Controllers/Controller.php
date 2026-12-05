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
use Illuminate\Http\Request;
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

    // Philippine mobile number format (09XXXXXXXXX, 639XXXXXXXXX, or +639XXXXXXXXX).
    public const PH_PHONE_REGEX = '/^(?:\+63|63|0)9\d{9}$/';

    /**
     * Normalize a phone number string by trimming and removing spaces and hyphens.
     */
    public static function normalizePhoneNumber(?string $value): string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return '';
        }

        return (string) preg_replace('/[\s-]+/', '', $trimmed);
    }

    /**
     * Standard validation messages for Philippine mobile number fields.
     *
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
        $userId = null;
        if (is_array($sessionUser) && isset($sessionUser['id'])) {
            $userId = $sessionUser['id'];
        } else {
            $userId = session('user.id');
        }

        $bearerToken = null;
        if (function_exists('request') && request() !== null) {
            $bearerToken = request()->bearerToken();
        }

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

    /**
     * Find the Trip model associated with a Manifest or Cargo record.
     */
    public static function findTripForRecord(?string $tripCode, ?string $lantsa = null, ?string $route = null, ?string $departure = null): ?Trip
    {
        if ($tripCode !== null && trim($tripCode) !== '') {
            return Trip::where('code', trim($tripCode))->first();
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
            $matchedWithDeparture = (clone $query)->whereRaw('UPPER(departure) = ?', [strtoupper(trim($departure))])->latest()->first();
            if ($matchedWithDeparture) {
                return $matchedWithDeparture;
            }
        }

        return $query->latest()->first();
    }

    /**
     * Scope Manifest or PassengerTransaction query safely to the active passenger.
     */
    public static function scopePassengerRecords($query, ?int $userId, string $username): void
    {
        $query->where(function ($subQuery) use ($userId, $username) {
            if ($userId) {
                $subQuery->where('user_id', $userId);
                if ($username !== '') {
                    $subQuery->orWhere(function ($legacy) use ($username) {
                        $legacy->whereNull('user_id')->whereRaw('LOWER(username) = ?', [$username]);
                    });
                }
            } elseif ($username !== '') {
                $subQuery->whereRaw('LOWER(username) = ?', [$username]);
            }
        });
    }

    /**
     * Scope Cargo query safely without leaking another user's cargo via reused refs.
     *
     * @param  array<int, string>  $cargoRefs
     */
    public static function scopePassengerCargoRecords($query, ?int $userId, array $cargoRefs): void
    {
        $query->where(function ($subQuery) use ($userId, $cargoRefs) {
            if ($userId) {
                $subQuery->where('user_id', $userId);
                if (! empty($cargoRefs)) {
                    $subQuery->orWhere(function ($legacy) use ($cargoRefs) {
                        $legacy->whereNull('user_id')->whereIn('ref', $cargoRefs);
                    });
                }
            } elseif (! empty($cargoRefs)) {
                $subQuery->whereIn('ref', $cargoRefs);
            }
        });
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
     * Estimate an arrival time (+90 minutes) from a departure time string.
     */
    public static function estimateArrivalTime(string $departureTime): string
    {
        $trimmed = trim($departureTime);
        if ($trimmed === '') {
            return '12:00 PM';
        }

        $dt = \DateTime::createFromFormat('h:i A', strtoupper($trimmed));
        if ($dt !== false) {
            $dt->modify('+90 minutes');

            return $dt->format('h:i A');
        }

        $timestamp = strtotime($trimmed);
        if ($timestamp !== false) {
            return date('h:i A', $timestamp + 5400);
        }

        return '12:00 PM';
    }

    /**
     * Release active_for_user flags and cancel unboarded reservations / pending cargo
     * when a trip transitions to Completed, Cancelled, or is being deleted.
     */
    public static function releaseManifestsForClosedTrip(Trip $trip, bool $forceCancel = false): void
    {
        if (! $forceCancel && ! in_array($trip->status, ['Completed', 'Cancelled'], true) && ! in_array($trip->op_status, ['Completed', 'Cancelled'], true)) {
            return;
        }

        $isCancelled = $forceCancel || ($trip->status === 'Cancelled' || $trip->op_status === 'Cancelled');

        $manifests = Manifest::where(function ($query) use ($trip) {
            $query->where('trip_code', $trip->code)
                ->orWhere(function ($subQuery) use ($trip) {
                    $subQuery->whereNull('trip_code')
                        ->where('lantsa', $trip->lantsa)
                        ->where('route', $trip->route)
                        ->whereRaw('UPPER(departure) = ?', [strtoupper(trim((string) $trip->departure))]);
                });
        })->get();

        $checkedInSeats = 0;
        foreach ($manifests as $manifest) {
            if ($manifest->active_for_user) {
                $manifest->active_for_user = false;
            }
            if ($isCancelled && $manifest->status !== 'Checked in') {
                if ($manifest->status !== 'Cancelled') {
                    $manifest->status = 'Cancelled';
                    PassengerTransaction::where('ref', $manifest->ref)
                        ->update(['status' => 'Cancelled']);
                }
            } elseif (! $isCancelled && $manifest->status === 'Waiting') {
                $manifest->status = 'Cancelled';
                PassengerTransaction::where('ref', $manifest->ref)
                    ->update(['status' => 'Cancelled']);
            }
            if ($manifest->status === 'Checked in') {
                $checkedInSeats += (int) $manifest->passengers;
            }
            $manifest->save();
        }

        if ($isCancelled) {
            $pendingCargos = Cargo::where('status', 'Pending')
                ->where(function ($query) use ($trip) {
                    $query->where('trip_code', $trip->code)
                        ->orWhere(function ($subQuery) use ($trip) {
                            $subQuery->whereNull('trip_code')
                                ->where('lantsa', $trip->lantsa)
                                ->where('route', $trip->route)
                                ->whereRaw('UPPER(departure) = ?', [strtoupper(trim((string) $trip->departure))]);
                        });
                })
                ->get();

            $releasedCargoQty = 0;
            foreach ($pendingCargos as $cargo) {
                $cargo->status = 'Cancelled';
                $cargo->save();
                PassengerTransaction::where('ref', $cargo->ref)
                    ->update(['status' => 'Cancelled']);
                $releasedCargoQty += (int) $cargo->qty;
            }

            if (! $forceCancel) {
                if ((int) $trip->capacity > 0) {
                    $trip->reserved = min((int) $trip->capacity, $checkedInSeats);
                }
                if ($releasedCargoQty > 0) {
                    $trip->cargo_count = max(0, (int) $trip->cargo_count - $releasedCargoQty);
                }
                $trip->save();
            }
        }
    }

    /**
     * Adjust a Trip's reserved seat count and recalculate seats_left and status/op_status.
     */
    public static function adjustTripReservedSeats(?Trip $trip, int $passengerDelta): void
    {
        if (! $trip || $passengerDelta === 0) {
            return;
        }

        if (
            in_array($trip->status, ['Completed', 'Cancelled'], true)
            || in_array($trip->op_status, ['Completed', 'Cancelled'], true)
        ) {
            return;
        }

        $capacity = (int) $trip->capacity;
        if ($capacity <= 0) {
            $trip->reserved = 0;
            if ($trip->status !== 'Not Available' && $trip->op_status !== 'Not Available') {
                $trip->seats_left = 'Cargo Only';
            }
            $trip->save();

            return;
        }

        $newReserved = (int) $trip->reserved + $passengerDelta;
        if ($newReserved < 0) {
            $newReserved = 0;
        }
        if ($newReserved > $capacity) {
            $newReserved = $capacity;
        }

        $remainingSeats = $capacity - $newReserved;
        if ($remainingSeats < 0) {
            $remainingSeats = 0;
        }

        $trip->reserved = $newReserved;
        if ($trip->status === 'Not Available' || $trip->op_status === 'Not Available') {
            $trip->seats_left = 'Not Available';
        } elseif ($remainingSeats === 0) {
            $trip->seats_left = 'Full';
        } else {
            $trip->seats_left = $remainingSeats.' left';
        }

        $derivedStatus = $remainingSeats === 0
            ? 'Full'
            : ($remainingSeats <= 5 ? 'Almost Full' : 'Available');

        if (! in_array($trip->op_status, ['Completed', 'Cancelled', 'Not Available', 'On Going', 'Boarding'], true)) {
            $trip->op_status = $derivedStatus;
        }

        if (in_array($trip->status, ['Available', 'Almost Full', 'Full'], true)) {
            $trip->status = $derivedStatus;
        } elseif ($trip->status === 'Scheduled' && $remainingSeats === 0) {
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

        $newCargoCount = (int) $trip->cargo_count + $cargoDelta;
        if ($newCargoCount < 0) {
            $newCargoCount = 0;
        }

        $trip->cargo_count = $newCargoCount;
        $trip->save();
    }

    /**
     * Next free ticket reference, e.g. "1000-00001" for passengers or "2000-00001" for cargo.
     */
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

    /**
     * Clear all user-specific and portal-specific session keys safely.
     */
    public static function clearPortalSession(Request $request): void
    {
        $userId = $request->session()->get('user.id');
        $keys = [
            'user',
            'operator_profile',
            'operator_prefs',
            'admin_profile',
            'passenger_prefs',
            'reservation',
            'waitlist',
            'cargo',
            'admin_notif_read',
            'admin_notif_all_read',
            'admin_audit_log',
            'operator_notif_read',
            'operator_notif_all_read',
            'operator_activity_log',
            'passenger_notif_read',
            'passenger_notif_all_read',
        ];
        if ($userId) {
            $keys[] = 'admin_notif_read_u'.$userId;
            $keys[] = 'operator_notif_read_u'.$userId;
            $keys[] = 'passenger_notif_read_u'.$userId;
        }
        $request->session()->forget($keys);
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
                $safeRow = [];
                foreach ($row as $cell) {
                    if (is_string($cell) && $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                        $safeRow[] = "'".$cell;
                    } else {
                        $safeRow[] = $cell;
                    }
                }
                fputcsv($outputStream, $safeRow);
            }
            fclose($outputStream);
        }, $fileName, ['Content-Type' => 'text/csv']);
    }

    public static function userToArray(User $user): array
    {
        $existingSessionUser = session('user');
        $sameSessionUser = false;
        if (is_array($existingSessionUser) && isset($existingSessionUser['id']) && (int) $existingSessionUser['id'] === (int) $user->id) {
            $sameSessionUser = true;
        }

        $activeTokenId = null;
        $currentAccessToken = $user->currentAccessToken();
        if ($currentAccessToken !== null) {
            $activeTokenId = $currentAccessToken->id;
        } elseif ($sameSessionUser && isset($existingSessionUser['sanctum_token_id'])) {
            $activeTokenId = $existingSessionUser['sanctum_token_id'];
        }

        $plainTextToken = null;
        if ($sameSessionUser && isset($existingSessionUser['sanctum_token'])) {
            $plainTextToken = $existingSessionUser['sanctum_token'];
        }

        $contact = '';
        if ($user->contact !== null) {
            $contact = $user->contact;
        }

        $address = 'Surigao City, Surigao del Norte';
        if ($user->address !== null) {
            $address = $user->address;
        }

        $emergencyContact = '';
        if ($user->emergency_contact !== null) {
            $emergencyContact = $user->emergency_contact;
        }

        $title = 'Port Operations & Maritime System Administrator';
        if ($user->title !== null) {
            $title = $user->title;
        }

        $department = 'SURSEA Maritime Development Office';
        if ($user->department !== null) {
            $department = $user->department;
        }

        $office = 'Surigao City Port Authority Terminal, Surigao del Norte';
        if ($user->office !== null) {
            $office = $user->office;
        }

        $service = 'Passenger & Cargo';
        if ($user->service !== null) {
            $service = $user->service;
        }

        $seats = 40;
        if ($user->seats !== null) {
            $seats = $user->seats;
        }

        $route = 'Pending route assignment';
        if ($user->route !== null) {
            $route = $user->route;
        }

        $applicationStatus = $user->application_status;
        if ($applicationStatus === null) {
            if ($user->approved) {
                $applicationStatus = 'Approved';
            } else {
                $applicationStatus = 'Pending';
            }
        }

        $preferences = [];
        if ($user->preferences !== null) {
            $preferences = $user->preferences;
        }

        return [
            'id' => $user->id,
            'username' => $user->username,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'is_special_admin' => $user->isSpecialAdmin(),
            'contact' => $contact,
            'address' => $address,
            'emergency_contact' => $emergencyContact,
            'title' => $title,
            'department' => $department,
            'office' => $office,
            'business' => $user->business,
            'lantsa' => $user->lantsa,
            'service' => $service,
            'seats' => $seats,
            'route' => $route,
            'app_id' => $user->app_id,
            'approved' => (bool) $user->approved && $applicationStatus === 'Approved',
            'application_status' => $applicationStatus,
            'decision_note' => $user->decision_note,
            'preferences' => $preferences,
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
        $accounts = [];

        foreach (User::orderBy('id')->get() as $user) {
            $accountStatus = 'Active';
            if ($user->role === 'operator') {
                if ($user->application_status === 'Approved') {
                    $accountStatus = 'Active';
                } else {
                    $accountStatus = $user->application_status;
                }
            }

            $displayName = $user->name;
            if ($user->role === 'operator' && $user->business) {
                $displayName = $user->business;
            }

            $accounts[] = [
                'id' => 'ACC-'.$user->id,
                'db_id' => $user->id,
                'name' => $displayName,
                'email' => $user->email,
                'role' => ucfirst($user->role),
                'status' => $accountStatus,
                'is_special_admin' => $user->isSpecialAdmin(),
            ];
        }

        return $accounts;
    }

    public static function homeFor(string $role): string
    {
        if ($role === 'admin') {
            return '/admin/dashboard';
        } elseif ($role === 'operator') {
            return '/operator/dashboard';
        }

        return '/';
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
            if ($fallbackDestination === '') {
                $fallbackDestination = 'Destination';
            }

            return ['Surigao City', $fallbackDestination];
        }

        $separators = ['→', '->', '=>', '–', '—', ' to ', '-'];
        $origin = '';
        $destination = '';
        $foundSeparator = false;

        foreach ($separators as $separator) {
            if ($separator === ' to ') {
                $pos = stripos($rawRoute, $separator);
            } else {
                $pos = strpos($rawRoute, $separator);
            }

            if ($pos !== false) {
                $origin = trim(substr($rawRoute, 0, $pos));
                $destination = trim(substr($rawRoute, $pos + strlen($separator)));
                $foundSeparator = true;
                break;
            }
        }

        if (! $foundSeparator) {
            $origin = $rawRoute;
        }

        if ($origin !== '' && $destination !== '') {
            return [$origin, $destination];
        }

        $resolvedOrigin = 'Surigao City';
        if ($origin !== '') {
            $resolvedOrigin = $origin;
        }

        $fallbackDestination = trim((string) $fallbackPort);
        if ($fallbackDestination !== '' && strcasecmp($fallbackDestination, $rawRoute) !== 0) {
            return [$resolvedOrigin, $fallbackDestination];
        }

        return [$resolvedOrigin, $rawRoute];
    }

    public static function places(): array
    {
        $places = [
            'Surigao City', 'Dinagat', 'Del Carmen', 'Libjo', 'San Jose',
            'Cabungaan', 'Cagdianao', 'Nonoc Island', 'Hanigad Island', 'Hikdop Island',
        ];

        $knownLower = [];
        foreach ($places as $place) {
            $knownLower[] = strtolower($place);
        }

        $routeStrings = [];
        foreach (Trip::select('route')->get() as $tripRow) {
            $routeStrings[] = (string) $tripRow->route;
        }
        foreach (Lantsa::select('route')->get() as $lantsaRow) {
            $routeStrings[] = (string) $lantsaRow->route;
        }

        foreach ($routeStrings as $routeString) {
            $endpoints = self::parseRouteEndpoints($routeString);
            foreach ($endpoints as $endpoint) {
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
            $tripId = (string) ($index + 1);
            if (isset($tripRow['id'])) {
                $tripId = $tripRow['id'];
            }

            $routeText = '';
            if (isset($tripRow['route'])) {
                $routeText = $tripRow['route'];
            }
            $portText = null;
            if (isset($tripRow['port'])) {
                $portText = $tripRow['port'];
            }
            $endpoints = self::parseRouteEndpoints($routeText, $portText);
            $origin = $endpoints[0];
            $destination = $endpoints[1];

            $seatCapacity = 40;
            if (isset($tripRow['capacity'])) {
                $seatCapacity = (int) $tripRow['capacity'];
            }
            $reservedSeats = 0;
            if (isset($tripRow['reserved'])) {
                $reservedSeats = (int) $tripRow['reserved'];
            }
            $availableSeats = $seatCapacity - $reservedSeats;
            if ($availableSeats < 0) {
                $availableSeats = 0;
            }

            $cargoOnly = ($seatCapacity === 0);
            $rawStatus = (string) ($tripRow['status'] ?? '');
            $opStatus = (string) ($tripRow['op_status'] ?? '');

            $tripStatus = 'Available';
            if ($opStatus !== '') {
                $tripStatus = $opStatus;
            } elseif ($rawStatus !== '') {
                $tripStatus = $rawStatus;
            }

            if (in_array($rawStatus, ['Cancelled', 'Completed', 'Not Available', 'On Going'], true) && ! in_array($tripStatus, self::CLOSED_TRIP_STATUSES, true)) {
                $tripStatus = $rawStatus;
            }

            if ($cargoOnly && ! in_array($tripStatus, self::CLOSED_TRIP_STATUSES, true)) {
                $tripStatus = 'Cargo Only';
            } elseif (! $cargoOnly && $availableSeats === 0 && ! in_array($tripStatus, ['Completed', 'Cancelled', 'Not Available', 'On Going', 'Boarding'], true)) {
                $tripStatus = 'Full';
            } elseif (! $cargoOnly && $availableSeats <= 5 && $tripStatus === 'Available') {
                $tripStatus = 'Almost Full';
            }

            $lantsaName = 'Lantsa';
            if (isset($tripRow['lantsa'])) {
                $lantsaName = $tripRow['lantsa'];
            }
            $departureTime = '12:00 PM';
            if (isset($tripRow['departure'])) {
                $departureTime = $tripRow['departure'];
            }
            $arrivalTime = '01:30 PM';
            if (isset($tripRow['arrival'])) {
                $arrivalTime = $tripRow['arrival'];
            }
            $tripDate = date('d-m-Y');
            if (isset($tripRow['date'])) {
                $tripDate = $tripRow['date'];
            }
            $tripDateLong = date('M d, Y');
            if (isset($tripRow['date'])) {
                $tripDateLong = $tripRow['date'];
            }

            $formattedTrips[$tripId] = [
                'id' => $tripId,
                'from' => $origin,
                'to' => $destination,
                'short' => $origin.'-'.$destination,
                'lantsa' => $lantsaName,
                'departure' => $departureTime,
                'arrival' => $arrivalTime,
                'seats' => $seatCapacity,
                'left' => $availableSeats,
                'cargo_only' => $cargoOnly,
                'status' => $tripStatus,
                'departed' => in_array($rawStatus, ['On Going', 'Completed'], true) || in_array($opStatus, ['On Going', 'Completed'], true),
                'date' => $tripDate,
                'date_long' => $tripDateLong,
            ];
        }

        return $formattedTrips;
    }

    public static function waitingListTrips(): array
    {
        $waitingList = [];
        foreach (self::trips() as $trip) {
            if (! empty($trip['cargo_only']) || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
                continue;
            }
            $usedSeats = $trip['seats'] - $trip['left'];
            if ($usedSeats < 0) {
                $usedSeats = 0;
            }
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
            $routeText = '';
            if (isset($trip['route'])) {
                $routeText = $trip['route'];
            }
            $portText = null;
            if (isset($trip['port'])) {
                $portText = $trip['port'];
            }
            $endpoints = self::parseRouteEndpoints($routeText, $portText);
            $origin = $endpoints[0];
            $destination = $endpoints[1];

            $departure = '';
            if (isset($trip['departure'])) {
                $departure = $trip['departure'];
            }
            $lantsa = '';
            if (isset($trip['lantsa'])) {
                $lantsa = $trip['lantsa'];
            }
            $seatsLeft = '';
            if (isset($trip['seats_left'])) {
                $seatsLeft = $trip['seats_left'];
            }
            $status = 'Scheduled';
            if (isset($trip['op_status']) && $trip['op_status'] !== '') {
                $status = $trip['op_status'];
            } elseif (isset($trip['status']) && $trip['status'] !== '') {
                $status = $trip['status'];
            }

            $boardRows[] = [
                $departure,
                $destination,
                $lantsa,
                $seatsLeft,
                $status,
                $origin,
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
        $manifestQuery = Manifest::query();
        self::scopePassengerRecords($manifestQuery, $userId, $username);
        $manifest = $manifestQuery
            ->where('is_waitlist', $isWaitlist)
            ->where('active_for_user', true)
            ->whereNotIn('status', ['Cancelled'])
            ->latest()
            ->first();

        if (! $manifest) {
            return null;
        }

        $tripModel = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
        if ($tripModel && (
            in_array($tripModel->status, ['Completed', 'Cancelled'], true)
            || in_array($tripModel->op_status, ['Completed', 'Cancelled'], true)
        )) {
            $manifest->active_for_user = false;
            if (($tripModel->status === 'Cancelled' || $tripModel->op_status === 'Cancelled') && $manifest->status !== 'Checked in') {
                $manifest->status = 'Cancelled';
                PassengerTransaction::where('ref', $manifest->ref)
                    ->update(['status' => 'Cancelled']);
            }
            $manifest->save();

            return null;
        }

        if ($manifest->trip_code && ! $tripModel) {
            $manifest->active_for_user = false;
            if ($manifest->status !== 'Checked in') {
                $manifest->status = 'Cancelled';
                PassengerTransaction::where('ref', $manifest->ref)
                    ->update(['status' => 'Cancelled']);
            }
            $manifest->save();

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

        $seatCapacity = 40;
        $seatsLeft = 0;
        $arrivalTime = '01:30 PM';
        $tripStatus = 'On Going';
        if ($matchedTrip !== null) {
            $seatCapacity = $matchedTrip['seats'];
            $seatsLeft = $matchedTrip['left'];
            $arrivalTime = $matchedTrip['arrival'];
            $tripStatus = $matchedTrip['status'];
        }

        $usedSeats = $seatCapacity - $seatsLeft;
        if ($usedSeats < 0) {
            $usedSeats = 0;
        }
        $capacityText = $usedSeats.'/'.$seatCapacity;

        $queuePosition = null;
        if ($isWaitlist) {
            $queueQuery = Manifest::where('is_waitlist', true)
                ->where('status', 'Waiting')
                ->where('lantsa', $manifest->lantsa)
                ->where('route', $manifest->route)
                ->where('id', '<=', $manifest->id);

            if ($manifest->trip_code) {
                $queueQuery->where('trip_code', $manifest->trip_code);
            }

            $queuePosition = $queueQuery->count();
            if ($queuePosition < 1) {
                $queuePosition = 1;
            }
        }

        $tripId = '1';
        if ($manifest->trip_code !== null) {
            $tripId = $manifest->trip_code;
        } elseif ($matchedTrip !== null && isset($matchedTrip['id'])) {
            $tripId = $matchedTrip['id'];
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
                'id' => $tripId,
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

    public static function activeCargoTicket(): ?array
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

        $txQuery = PassengerTransaction::where('type', 'cargo')
            ->whereNotIn('status', ['Cancelled', 'Failed']);
        self::scopePassengerRecords($txQuery, $userId, $username);
        $cargoRefs = $txQuery->pluck('ref')->all();

        $cargoQuery = Cargo::query();
        self::scopePassengerCargoRecords($cargoQuery, $userId, $cargoRefs);
        $cargo = $cargoQuery
            ->whereIn('status', ['Pending', 'Checked in', 'In transit'])
            ->latest()
            ->first();

        if (! $cargo) {
            return null;
        }

        $tripModel = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
        $tripClosed = ($tripModel && (
            in_array($tripModel->status, ['Completed', 'Cancelled'], true)
            || in_array($tripModel->op_status, ['Completed', 'Cancelled'], true)
        )) || ($cargo->trip_code && ! $tripModel);

        if ($tripClosed) {
            $tripCancelled = ! $tripModel
                || $tripModel->status === 'Cancelled'
                || $tripModel->op_status === 'Cancelled';
            if ($cargo->status === 'Pending' && $tripCancelled) {
                if ($tripModel) {
                    self::adjustTripCargoCount($tripModel, -((int) $cargo->qty));
                }
                $cargo->status = 'Cancelled';
                $cargo->save();
                PassengerTransaction::where('ref', $cargo->ref)->update(['status' => 'Cancelled']);

                return null;
            }
        }

        [$origin, $destination] = self::parseRouteEndpoints($cargo->route);

        return [
            'type' => 'cargo',
            'ref' => $cargo->ref,
            'sender' => $cargo->sender,
            'sender_contact' => $cargo->sender_contact,
            'receiver' => $cargo->receiver,
            'receiver_contact' => $cargo->receiver_contact,
            'items' => $cargo->items,
            'qty' => $cargo->qty,
            'route' => $cargo->route,
            'from' => $origin,
            'to' => $destination,
            'departure' => $cargo->departure,
            'lantsa' => $cargo->lantsa,
            'fee' => $cargo->fee,
            'status' => $cargo->status,
        ];
    }

    /**
     * Load read notification IDs from both user-scoped session and persisted user preferences.
     *
     * @return array<int, string>
     */
    public static function readNotificationIds(string $sessionKey): array
    {
        $user = self::currentUser();
        $scopedKey = $user ? ($sessionKey.'_u'.$user->id) : $sessionKey;

        $sessionIds = session($scopedKey, []);
        if (! is_array($sessionIds)) {
            $sessionIds = [];
        }

        $userIds = [];
        if ($user && is_array($user->preferences) && isset($user->preferences['notif_read']) && is_array($user->preferences['notif_read'])) {
            $userIds = $user->preferences['notif_read'];
        }

        return array_values(array_unique(array_merge($sessionIds, $userIds)));
    }

    /**
     * Persist one or more read notification IDs into both user-scoped session and user preferences.
     *
     * @param  array<int, string>  $ids
     */
    public static function markNotificationsRead(string $sessionKey, array $ids): void
    {
        $user = self::currentUser();
        $scopedKey = $user ? ($sessionKey.'_u'.$user->id) : $sessionKey;

        $merged = array_values(array_unique(array_merge(self::readNotificationIds($sessionKey), $ids)));
        if (count($merged) > 300) {
            $merged = array_slice($merged, -300);
        }

        session([$scopedKey => $merged]);

        if ($user) {
            $prefs = is_array($user->preferences) ? $user->preferences : [];
            $prefs['notif_read'] = $merged;
            $user->preferences = $prefs;
            $user->save();
        }
    }

    protected static function safeNotificationRedirect(
        Request $request,
        string $fallbackRoute,
        array $fallbackParams = [],
        string $fallbackMessage = 'Notification marked as read.'
    ) {
        $nextUrl = trim((string) $request->input('next', ''));

        if ($nextUrl !== '' && ! str_starts_with($nextUrl, '//')) {
            $parts = parse_url($nextUrl);
            if (is_array($parts)) {
                $host = isset($parts['host']) ? strtolower($parts['host']) : '';
                $allowedHosts = array_filter(array_unique([
                    strtolower((string) $request->getHost()),
                    strtolower((string) parse_url(url('/'), PHP_URL_HOST)),
                    strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
                ]));
                if (app()->environment('local', 'testing')) {
                    $allowedHosts = array_unique(array_merge($allowedHosts, ['localhost', '127.0.0.1']));
                }

                if ($host === '' || in_array($host, $allowedHosts, true)) {
                    $path = (string) ($parts['path'] ?? '/');
                    if ($path === '' || ! str_starts_with($path, '/')) {
                        $path = '/'.$path;
                    }
                    if (! str_starts_with($path, '//')) {
                        $target = $path
                            .(! empty($parts['query']) ? '?'.$parts['query'] : '')
                            .(! empty($parts['fragment']) ? '#'.$parts['fragment'] : '');

                        return redirect()->to($target);
                    }
                }
            }
        }

        return redirect()->route($fallbackRoute, $fallbackParams)
            ->with('status', $fallbackMessage);
    }

    public static function hasActiveCargoReservation(): bool
    {
        return self::activeCargoTicket() !== null;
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
        $seenIds = [];
        $push = function (array $item, int $sortTs) use (&$notifications, &$seenIds): void {
            if (isset($seenIds[$item['id']])) {
                return;
            }
            $seenIds[$item['id']] = true;
            $item['sort_ts'] = $sortTs;
            $notifications[] = $item;
        };

        $currentUser = session('user', []);
        if (! $currentUser || ($currentUser['role'] ?? '') !== 'passenger') {
            return [];
        }

        $userId = $currentUser['id'] ?? null;
        $username = strtolower(trim((string) ($currentUser['username'] ?? '')));
        if (! $userId && $username === '') {
            return [];
        }

        $manifestsQuery = Manifest::query();
        self::scopePassengerRecords($manifestsQuery, $userId, $username);
        $manifests = $manifestsQuery
            ->latest('updated_at')
            ->limit(15)
            ->get();

        $seenManifestRefs = [];
        foreach ($manifests as $manifest) {
            $seenManifestRefs[] = $manifest->ref;
            $statusSlug = strtolower(str_replace(' ', '-', (string) $manifest->status));
            [$origin, $destination] = self::parseRouteEndpoints($manifest->route);
            $timeText = $manifest->updated_at ? $manifest->updated_at->diffForHumans() : 'Today';
            $manifestTs = $manifest->updated_at
                ? $manifest->updated_at->getTimestamp()
                : ($manifest->created_at ? $manifest->created_at->getTimestamp() : 0);

            $tripModel = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
            $tripEnded = $tripModel && in_array($tripModel->op_status ?: $tripModel->status, ['Completed', 'Cancelled'], true);

            if ($manifest->is_waitlist) {
                if ($manifest->status === 'Moved to seat') {
                    $title = 'Seat confirmed from waiting list ('.$manifest->ref.')';
                    $detail = 'A seat opened up on '.$manifest->lantsa.' ('.$origin.' → '.$destination.'). Your waitlist entry is now a confirmed seat.';
                } elseif ($manifest->status === 'Checked in') {
                    $title = 'Waitlist ticket '.$manifest->ref.' checked in';
                    $detail = 'You are checked in for '.$manifest->lantsa.' ('.$origin.' → '.$destination.', '.$manifest->departure.').';
                } elseif ($manifest->status === 'Cancelled') {
                    $title = 'Waiting list entry '.$manifest->ref.' cancelled';
                    $detail = 'Your waiting list entry on '.$manifest->lantsa.' ('.$origin.' → '.$destination.') was cancelled.';
                } else {
                    $queueQuery = Manifest::where('is_waitlist', true)
                        ->where('status', 'Waiting')
                        ->where('lantsa', $manifest->lantsa)
                        ->where('route', $manifest->route)
                        ->where('id', '<=', $manifest->id);
                    if ($manifest->trip_code) {
                        $queueQuery->where('trip_code', $manifest->trip_code);
                    }
                    $queuePosition = max(1, $queueQuery->count());
                    $title = 'Joined waiting list ('.$manifest->ref.')';
                    $detail = 'Queued (#'.$queuePosition.') for '.$origin.' → '.$destination.' on '.$manifest->lantsa.'.';
                }

                $isActiveWaitlist = $manifest->status !== 'Cancelled' && (bool) $manifest->active_for_user && ! $tripEnded;
                $push([
                    'id' => 'PN-WL-'.$manifest->ref.'-'.$statusSlug,
                    'time' => $timeText,
                    'title' => $title,
                    'detail' => $detail,
                    'type' => 'Waiting list',
                    'status' => 'Unread',
                    'url' => $isActiveWaitlist
                        ? url('/waiting-list?ticket=1')
                        : route('passenger.profile', ['tab' => 'transactions']),
                    'action_label' => $isActiveWaitlist ? 'View waitlist' : 'View history',
                ], $manifestTs);
            } else {
                if ($manifest->status === 'Checked in') {
                    $title = 'Reservation '.$manifest->ref.' checked in';
                    $detail = 'You are checked in and ready to board '.$manifest->lantsa.' ('.$origin.' → '.$destination.', '.$manifest->departure.').';
                } elseif ($manifest->status === 'Cancelled') {
                    $title = 'Reservation '.$manifest->ref.' cancelled';
                    $detail = 'Your seat reservation on '.$manifest->lantsa.' ('.$origin.' → '.$destination.') has been cancelled.';
                } else {
                    $title = 'Reservation '.$manifest->ref.' confirmed';
                    $detail = $manifest->passengers.' passenger(s) booked on '.$manifest->lantsa.' ('.$origin.' → '.$destination.', '.$manifest->departure.').';
                }

                $isActiveReservation = $manifest->status !== 'Cancelled' && (bool) $manifest->active_for_user && ! $tripEnded;
                $push([
                    'id' => 'PN-RES-'.$manifest->ref.'-'.$statusSlug,
                    'time' => $timeText,
                    'title' => $title,
                    'detail' => $detail,
                    'type' => 'Reservation',
                    'status' => 'Unread',
                    'url' => $isActiveReservation
                        ? url('/schedules?ticket=1')
                        : route('passenger.profile', ['tab' => 'transactions']),
                    'action_label' => $isActiveReservation ? 'View ticket' : 'View history',
                ], $manifestTs);
            }

            if ($tripModel) {
                $liveTripStatus = $tripModel->op_status ?: $tripModel->status;
                if (in_array($liveTripStatus, ['Boarding', 'On Going', 'Completed', 'Cancelled'], true)) {
                    $tripStatusSlug = strtolower(str_replace(' ', '-', (string) $liveTripStatus));
                    $tripTs = $tripModel->updated_at
                        ? $tripModel->updated_at->getTimestamp()
                        : ($tripModel->created_at ? $tripModel->created_at->getTimestamp() : $manifestTs);
                    $push([
                        'id' => 'PN-TRIP-'.$tripModel->code.'-'.$tripStatusSlug,
                        'time' => $tripModel->updated_at ? $tripModel->updated_at->diffForHumans() : 'Today',
                        'title' => 'Trip '.$tripModel->code.' is now '.$liveTripStatus,
                        'detail' => $tripModel->lantsa.' ('.$tripModel->route.' · '.$tripModel->departure.') status updated to '.$liveTripStatus.'.',
                        'type' => $manifest->is_waitlist ? 'Waiting list' : 'Reservation',
                        'status' => 'Unread',
                        'url' => $manifest->is_waitlist ? url('/waiting-list') : url('/schedules'),
                        'action_label' => 'View schedules',
                    ], $tripTs);
                }
            }
        }

        $txCargoQuery = PassengerTransaction::where('type', 'cargo');
        self::scopePassengerRecords($txCargoQuery, $userId, $username);
        $cargoRefs = $txCargoQuery->pluck('ref')->all();

        $cargosQuery = Cargo::query();
        self::scopePassengerCargoRecords($cargosQuery, $userId, $cargoRefs);
        $cargos = $cargosQuery
            ->latest('updated_at')
            ->limit(15)
            ->get();

        $seenCargoRefs = [];
        foreach ($cargos as $cargo) {
            $seenCargoRefs[] = $cargo->ref;
            $statusSlug = strtolower(str_replace(' ', '-', (string) $cargo->status));
            $cargoFee = (int) ($cargo->fee ?? ($cargo->qty * self::CARGO_FEE));
            $cargoFingerprint = substr(md5(($cargo->items ?? '').'|'.$cargo->qty.'|'.$cargoFee), 0, 6);
            $cargoTs = $cargo->updated_at
                ? $cargo->updated_at->getTimestamp()
                : ($cargo->created_at ? $cargo->created_at->getTimestamp() : 0);

            $push([
                'id' => 'PN-CG-'.$cargo->ref.'-'.$statusSlug.'-'.$cargoFingerprint,
                'time' => $cargo->updated_at ? $cargo->updated_at->diffForHumans() : 'Today',
                'title' => 'Cargo '.$cargo->ref.' ('.$cargo->status.')',
                'detail' => $cargo->items.' ('.$cargo->qty.' items · ₱'.number_format($cargoFee).') for '.$cargo->receiver.' on '.$cargo->lantsa.' ('.$cargo->route.').',
                'type' => 'Cargo',
                'status' => 'Unread',
                'url' => in_array($cargo->status, ['Pending', 'Checked in', 'In transit'], true)
                    ? url('/schedules?ticket=1')
                    : route('passenger.profile', ['tab' => 'transactions']),
                'action_label' => 'View cargo',
            ], $cargoTs);

            if (! in_array($cargo->status, ['Cancelled', 'Failed'], true)) {
                $tripModel = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
                if ($tripModel) {
                    $liveTripStatus = $tripModel->op_status ?: $tripModel->status;
                    if (in_array($liveTripStatus, ['Boarding', 'On Going', 'Completed', 'Cancelled'], true)) {
                        $tripStatusSlug = strtolower(str_replace(' ', '-', (string) $liveTripStatus));
                        $tripTs = $tripModel->updated_at
                            ? $tripModel->updated_at->getTimestamp()
                            : ($tripModel->created_at ? $tripModel->created_at->getTimestamp() : $cargoTs);
                        $push([
                            'id' => 'PN-TRIP-'.$tripModel->code.'-'.$tripStatusSlug,
                            'time' => $tripModel->updated_at ? $tripModel->updated_at->diffForHumans() : 'Today',
                            'title' => 'Trip '.$tripModel->code.' is now '.$liveTripStatus,
                            'detail' => $tripModel->lantsa.' ('.$tripModel->route.' · '.$tripModel->departure.') status updated to '.$liveTripStatus.'.',
                            'type' => 'Cargo',
                            'status' => 'Unread',
                            'url' => url('/schedules'),
                            'action_label' => 'View schedules',
                        ], $tripTs);
                    }
                }
            }
        }

        // Cancelled/deleted bookings whose Manifest/Cargo row was removed still surface cleanly here
        $cancelledTxQuery = PassengerTransaction::where('status', 'Cancelled');
        self::scopePassengerRecords($cancelledTxQuery, $userId, $username);
        $cancelledTransactions = $cancelledTxQuery
            ->latest('updated_at')
            ->limit(10)
            ->get();

        foreach ($cancelledTransactions as $tx) {
            if (in_array($tx->ref, $seenManifestRefs, true) || in_array($tx->ref, $seenCargoRefs, true)) {
                continue;
            }
            $txType = $tx->type === 'cargo'
                ? 'Cargo'
                : (str_contains(strtolower((string) $tx->category), 'waitlist') ? 'Waiting list' : 'Reservation');
            $txTs = $tx->updated_at
                ? $tx->updated_at->getTimestamp()
                : ($tx->created_at ? $tx->created_at->getTimestamp() : 0);

            $push([
                'id' => 'PN-TX-CANCEL-'.$tx->ref,
                'time' => $tx->updated_at ? $tx->updated_at->diffForHumans() : 'Today',
                'title' => ($txType === 'Cargo' ? 'Cargo ' : ($txType === 'Waiting list' ? 'Waiting list ' : 'Reservation ')).$tx->ref.' cancelled',
                'detail' => ($tx->route ? $tx->route.' on '.$tx->lantsa.'. ' : '').'This booking was cancelled or removed.',
                'type' => $txType,
                'status' => 'Unread',
                'url' => route('passenger.profile', ['tab' => 'transactions']),
                'action_label' => 'View history',
            ], $txTs);
        }

        usort($notifications, fn (array $a, array $b) => ($b['sort_ts'] ?? 0) <=> ($a['sort_ts'] ?? 0));

        $readIds = self::readNotificationIds('passenger_notif_read');
        foreach ($notifications as &$notification) {
            unset($notification['sort_ts']);
            if (in_array($notification['id'], $readIds, true)) {
                $notification['status'] = 'Read';
            }
        }

        return $notifications;
    }

    public static function passengerTransactions(): array
    {
        $sessionUser = session('user', []);
        $userId = null;
        if (isset($sessionUser['id'])) {
            $userId = $sessionUser['id'];
        }
        $username = '';
        if (isset($sessionUser['username'])) {
            $username = strtolower(trim((string) $sessionUser['username']));
        }
        if (! $userId && $username === '') {
            return [];
        }

        $query = PassengerTransaction::query();
        self::scopePassengerRecords($query, $userId, $username);
        $query->latest();

        $transactions = [];
        foreach ($query->get() as $transaction) {
            $name = '';
            if ($transaction->name !== null) {
                $name = $transaction->name;
            }
            $contact = '';
            if ($transaction->contact !== null) {
                $contact = $transaction->contact;
            }
            $sender = '';
            if ($transaction->sender !== null) {
                $sender = $transaction->sender;
            }
            $senderContact = '';
            if ($transaction->sender_contact !== null) {
                $senderContact = $transaction->sender_contact;
            }
            $receiver = '';
            if ($transaction->receiver !== null) {
                $receiver = $transaction->receiver;
            }
            $receiverContact = '';
            if ($transaction->receiver_contact !== null) {
                $receiverContact = $transaction->receiver_contact;
            }

            $transactions[] = [
                'id' => $transaction->tx_code,
                'ref' => $transaction->ref,
                'category' => $transaction->category,
                'type' => $transaction->type,
                'name' => $name,
                'contact' => $contact,
                'sender' => $sender,
                'sender_contact' => $senderContact,
                'receiver' => $receiver,
                'receiver_contact' => $receiverContact,
                'route' => $transaction->route,
                'date' => $transaction->date,
                'lantsa' => $transaction->lantsa,
                'passengers' => $transaction->passengers,
                'cargo_qty' => $transaction->cargo_qty,
                'qty' => $transaction->qty,
                'items' => $transaction->items,
                'total' => $transaction->total,
                'status' => $transaction->status,
            ];
        }

        return $transactions;
    }

    public static function passengerActivityLog(): array
    {
        $activityLog = [];
        foreach (self::passengerTransactions() as $transaction) {
            $time = $transaction['date'];
            $action = $transaction['category'].' ('.$transaction['ref'].') · '.$transaction['route'].' · '.$transaction['lantsa'].' · ₱'.number_format((int) $transaction['total']);
            if ($transaction['type'] === 'cargo') {
                $module = 'Cargo';
            } else {
                $module = 'Reservations';
            }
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
            $pendingApprovalsBadge = self::pendingCount();
            if ($pendingApprovalsBadge === 0) {
                $pendingApprovalsBadge = null;
            }

            $pendingRoutesBadge = self::pendingRouteRequestsCount();
            if ($pendingRoutesBadge === 0) {
                $pendingRoutesBadge = null;
            }

            $unreadAdminCount = 0;
            foreach (self::adminNotifications() as $notification) {
                if (isset($notification['status']) && $notification['status'] === 'Unread') {
                    $unreadAdminCount++;
                }
            }
            $unreadAdminBadge = $unreadAdminCount > 0 ? $unreadAdminCount : null;

            return [
                [
                    'label' => 'MANAGEMENT',
                    'items' => [
                        self::menuItem('Dashboard', 'admin/dashboard', 'dashboard'),
                        self::menuItem('Operator Approvals', 'admin/approvals', 'shield', $pendingApprovalsBadge),
                        self::menuItem('Operators', 'admin/operators', 'users'),
                        self::menuItem('Lantsa & Routes', 'admin/lantsa-routes', 'ship', $pendingRoutesBadge),
                        self::menuItem('Trip Schedule', 'admin/trip-schedule', 'calendar'),
                        self::menuItem('Passenger Manifest', 'admin/passenger-manifest', 'clipboard'),
                        self::menuItem('Cargo', 'admin/cargo', 'box'),
                        self::menuItem('Reports', 'admin/reports', 'chart'),
                        self::menuItem('Notifications', 'admin/notifications', 'bell', $unreadAdminBadge),
                        self::menuItem('Settings', 'admin/settings', 'gear'),
                        self::menuItem('Profile', 'admin/profile', 'user'),
                    ],
                ],
            ];
        }

        $unreadOperatorCount = 0;
        foreach (self::operatorNotifications() as $notification) {
            if (isset($notification['status']) && $notification['status'] === 'Unread') {
                $unreadOperatorCount++;
            }
        }
        $unreadBadge = null;
        if ($unreadOperatorCount > 0) {
            $unreadBadge = $unreadOperatorCount;
        }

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
                    self::menuItem('Notifications', 'operator/notifications', 'bell', $unreadBadge),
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
        $vesselName = trim((string) (session('user')['lantsa'] ?? ''));
        if ($vesselName === '') {
            return [
                ['Trips Today', '0', 'Scheduled crossings', 'calendar'],
                ['Seats Reserved', '0', 'Across today’s trips', 'armchair'],
                ['Waiting List', '0', 'Passengers in queue', 'waiting'],
                ['Cargo Pending', '0', 'Items awaiting check-in', 'box'],
            ];
        }

        $manifestList = self::manifestRecords($vesselName);
        $cargoList = self::cargoRecords($vesselName);
        $waitlist = self::waitlistRecords($vesselName);
        $tripList = self::tripScheduleRecords($vesselName);

        $reservedSeatCount = 0;
        foreach ($manifestList as $manifestItem) {
            if ($manifestItem['status'] !== 'Cancelled' && $manifestItem['status'] !== 'Waiting') {
                $reservedSeatCount += (int) $manifestItem['passengers'];
            }
        }

        $pendingCargoCount = 0;
        foreach ($cargoList as $cargoItem) {
            if ($cargoItem['status'] === 'Pending') {
                $pendingCargoCount += (int) ($cargoItem['qty'] ?? 1);
            }
        }

        $waitingPassengerCount = 0;
        foreach ($waitlist as $waitlistItem) {
            if ($waitlistItem['status'] === 'Waiting') {
                $waitingPassengerCount += (int) ($waitlistItem['passengers'] ?? 1);
            }
        }

        return [
            ['Trips Today', (string) count($tripList), 'Scheduled crossings', 'calendar'],
            ['Seats Reserved', (string) $reservedSeatCount, 'Across today’s trips', 'armchair'],
            ['Waiting List', (string) $waitingPassengerCount, 'Passengers in queue', 'waiting'],
            ['Cargo Pending', (string) $pendingCargoCount, 'Items awaiting check-in', 'box'],
        ];
    }

    public static function operatorLiveTrips(): array
    {
        $vesselName = trim((string) (session('user')['lantsa'] ?? ''));
        if ($vesselName === '') {
            return [];
        }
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

    public static function operatorRoutes(bool $onlyActive = false): array
    {
        $vesselName = session('user')['lantsa'] ?? null;
        $userId = session('user')['id'] ?? null;

        $allowedStatuses = $onlyActive ? ['Active'] : ['Active', 'Not Available'];

        $query = RouteRequest::where('status', 'Approved')
            ->whereIn('operator_status', $allowedStatuses)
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

        $approvedRoutes = [];
        $existingRouteNames = [];
        foreach ($query->get() as $routeRequest) {
            $operatorStatus = 'Active';
            if ($routeRequest->operator_status) {
                $operatorStatus = $routeRequest->operator_status;
            }

            $approvedRoutes[] = [
                'id' => $routeRequest->code,
                'route' => $routeRequest->route,
                'port' => $routeRequest->port,
                'fare' => $routeRequest->fare,
                'cargo_fee' => $routeRequest->cargo_fee,
                'type' => $routeRequest->type,
                'status' => $operatorStatus,
            ];
            $existingRouteNames[] = $routeRequest->route;
        }

        if ($vesselName) {
            $vessels = Lantsa::where('lantsa', $vesselName)->whereIn('status', $allowedStatuses)->latest()->get();
            foreach ($vessels as $vessel) {
                if (! in_array($vessel->route, $existingRouteNames, true)) {
                    $vesselType = 'Passenger & Cargo';
                    if ($vessel->type) {
                        $vesselType = $vessel->type;
                    }

                    $approvedRoutes[] = [
                        'id' => $vessel->code,
                        'route' => $vessel->route,
                        'port' => $vessel->port,
                        'fare' => (string) $vessel->fare,
                        'cargo_fee' => '25 / item',
                        'type' => $vesselType,
                        'status' => $vessel->status,
                    ];
                }
            }
        }

        return $approvedRoutes;
    }

    public static function routeRequests(): array
    {
        $requests = [];
        foreach (RouteRequest::latest()->get() as $routeRequest) {
            $submittedText = 'Today';
            if ($routeRequest->created_at !== null) {
                $submittedText = $routeRequest->created_at->diffForHumans();
            }
            $notes = '';
            if ($routeRequest->notes !== null) {
                $notes = $routeRequest->notes;
            }

            $operatorStatus = 'Active';
            if ($routeRequest->operator_status) {
                $operatorStatus = $routeRequest->operator_status;
            }

            $requests[] = [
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
                'submitted' => $submittedText,
                'notes' => $notes,
                'status' => $routeRequest->status,
                'operator_status' => $operatorStatus,
            ];
        }

        return $requests;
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
            if ($operator->app_id) {
                $applicationId = $operator->app_id;
            } else {
                $applicationId = sprintf('OP-2026-%03d', $operator->id);
            }

            $uploadedDocuments = [];
            foreach ($operator->documents as $document) {
                $uploadedAt = 'Today';
                if ($document->created_at !== null) {
                    $uploadedAt = $document->created_at->format('M d, Y h:i A');
                }
                $uploadedDocuments[] = [
                    'id' => $document->id,
                    'name' => $document->name,
                    'filename' => $document->filename,
                    'path' => $document->path,
                    'size' => $document->size,
                    'type' => $document->type,
                    'uploaded_at' => $uploadedAt,
                ];
            }

            $business = 'Operator Business';
            if ($operator->business) {
                $business = $operator->business;
            }
            $owner = $operator->username;
            if ($operator->name) {
                $owner = $operator->name;
            }
            $contact = '';
            if ($operator->contact) {
                $contact = $operator->contact;
            }
            $address = 'Surigao City, Surigao del Norte';
            if ($operator->address) {
                $address = $operator->address;
            }
            $lantsa = 'Lantsa';
            if ($operator->lantsa) {
                $lantsa = $operator->lantsa;
            }
            $seats = 40;
            if ($operator->seats) {
                $seats = $operator->seats;
            }
            $service = 'Passenger & Cargo';
            if ($operator->service) {
                $service = $operator->service;
            }
            $route = 'Pending route assignment';
            if ($operator->route) {
                $route = $operator->route;
            }

            $submitted = 'Today';
            $submittedLong = 'today';
            if ($operator->created_at !== null) {
                $submitted = $operator->created_at->format('M d, Y');
                $submittedLong = $operator->created_at->diffForHumans();
            }

            if ($operator->application_status) {
                $status = $operator->application_status;
            } elseif ($operator->approved) {
                $status = 'Approved';
            } else {
                $status = 'Pending';
            }

            $applications[$applicationId] = [
                'id' => $applicationId,
                'user_id' => $operator->id,
                'business' => $business,
                'owner' => $owner,
                'email' => $operator->email,
                'contact' => $contact,
                'address' => $address,
                'lantsa' => $lantsa,
                'seats' => $seats,
                'service' => $service,
                'route' => $route,
                'submitted' => $submitted,
                'submitted_long' => $submittedLong,
                'status' => $status,
                'decision_note' => $operator->decision_note,
                'documents' => $uploadedDocuments,
            ];
        }

        return $applications;
    }

    public static function documents(?string $applicationId = null): array
    {
        if ($applicationId === null) {
            return [];
        }

        $documents = [];
        $rows = OperatorDocument::where('app_id', $applicationId)
            ->orderBy('id')
            ->get();

        foreach ($rows as $document) {
            $uploadedAt = 'Today';
            if ($document->created_at !== null) {
                $uploadedAt = $document->created_at->format('M d, Y h:i A');
            }
            $documents[] = [
                'id' => $document->id,
                'name' => $document->name,
                'filename' => $document->filename,
                'path' => $document->path,
                'size' => $document->size,
                'type' => $document->type,
                'uploaded_at' => $uploadedAt,
            ];
        }

        return $documents;
    }

    public static function operatorRecords(): array
    {
        $operatorDirectory = [];

        foreach (self::applications() as $applicationId => $application) {
            if ($application['status'] === 'Approved') {
                $status = 'Active';
                $link = url('admin/lantsa-routes');
            } else {
                $status = $application['status'];
                $link = url('admin/approvals/'.$applicationId);
            }

            $operatorDirectory[] = [
                'business' => $application['business'],
                'vessel' => $application['lantsa'],
                'route' => $application['route'],
                'status' => $status,
                'link' => $link,
            ];
        }

        return $operatorDirectory;
    }

    public static function lantsaPreview(): array
    {
        $vessels = self::lantsaRecords();
        $previewList = [];
        $count = 0;
        foreach ($vessels as $vessel) {
            if ($count >= 3) {
                break;
            }
            $previewList[] = [$vessel['lantsa'], $vessel['route'], $vessel['status']];
            $count++;
        }

        return $previewList;
    }

    public static function dailyReport(): array
    {
        $allTrips = self::tripScheduleRecords();
        $completedTripCount = 0;
        foreach ($allTrips as $trip) {
            if (isset($trip['status']) && $trip['status'] === 'Completed') {
                $completedTripCount++;
            }
        }

        $checkedInPassengerCount = 0;
        foreach (self::manifestRecords() as $manifest) {
            if (isset($manifest['status']) && $manifest['status'] === 'Checked in') {
                $checkedInPassengerCount += (int) ($manifest['passengers'] ?? 0);
            }
        }

        $totalCargoCount = 0;
        foreach (self::cargoRecords() as $cargo) {
            if (in_array($cargo['status'] ?? '', ['Cancelled', 'Failed'], true)) {
                continue;
            }
            $totalCargoCount += (int) ($cargo['qty'] ?? 0);
        }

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
            if (in_array($cargo['status'] ?? '', ['Cancelled', 'Failed'], true)) {
                continue;
            }
            $routeName = $cargo['route'] ?? 'Unassigned Route';
            if (! isset($activityByRoute[$routeName])) {
                $activityByRoute[$routeName] = [$routeName, 0, 0, 0];
            }
            $activityByRoute[$routeName][3] += (int) ($cargo['qty'] ?? 0);
        }

        $result = [];
        foreach ($activityByRoute as $row) {
            $result[] = $row;
        }

        return $result;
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

        foreach (Setting::all() as $setting) {
            $defaultSettings[$setting->key] = $setting->value;
        }

        return $defaultSettings;
    }

    // ===============================================================
    // DATABASE RECORDS FOR MODULES (ADMIN & OPERATOR)
    // ===============================================================

    public static function lantsaRecords(): array
    {
        $vessels = [];
        $existingCodes = [];

        foreach (Lantsa::latest()->get() as $vessel) {
            $vesselType = 'Passenger & Cargo';
            if ($vessel->type) {
                $vesselType = $vessel->type;
            }

            $vessels[] = [
                'id' => $vessel->code,
                'lantsa' => $vessel->lantsa,
                'operator' => $vessel->operator,
                'route' => $vessel->route,
                'port' => $vessel->port,
                'type' => $vesselType,
                'seats' => $vessel->seats,
                'cargo_limit' => $vessel->cargo_limit,
                'fare' => $vessel->fare,
                'status' => $vessel->status,
            ];
            $existingCodes[] = $vessel->code;
        }

        foreach (self::routeRequests() as $routeRequest) {
            $vesselCode = 'LR-'.$routeRequest['id'];
            $operatorStatus = 'Active';
            if (isset($routeRequest['operator_status']) && $routeRequest['operator_status'] !== '') {
                $operatorStatus = $routeRequest['operator_status'];
            }
            if ($operatorStatus === 'Deleted') {
                continue;
            }
            if ($routeRequest['status'] === 'Approved' && ! in_array($vesselCode, $existingCodes, true)) {
                $seats = 40;
                if (isset($routeRequest['seats']) && $routeRequest['seats'] !== null) {
                    $seats = $routeRequest['seats'];
                }

                $vessels[] = [
                    'id' => $vesselCode,
                    'lantsa' => $routeRequest['lantsa'],
                    'operator' => $routeRequest['business'],
                    'route' => $routeRequest['route'],
                    'port' => $routeRequest['port'],
                    'type' => $routeRequest['type'],
                    'seats' => $seats,
                    'cargo_limit' => '50 items',
                    'fare' => $routeRequest['fare'],
                    'status' => $operatorStatus,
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

        $records = [];
        foreach ($query->get() as $trip) {
            $opStatus = $trip->status;
            if ($trip->op_status) {
                $opStatus = $trip->op_status;
            }

            $records[] = [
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
                'op_status' => $opStatus,
            ];
        }

        return $records;
    }

    public static function manifestRecords(?string $vesselFilter = null): array
    {
        $query = Manifest::latest();
        if ($vesselFilter) {
            $query->where('lantsa', $vesselFilter);
        }

        $records = [];
        foreach ($query->get() as $manifest) {
            $cargoDesc = 'None';
            if ($manifest->cargo_desc) {
                $cargoDesc = $manifest->cargo_desc;
            } elseif ($manifest->cargo_qty > 0) {
                $cargoDesc = $manifest->cargo_qty.' item(s)';
            }

            $records[] = [
                'ref' => $manifest->ref,
                'name' => $manifest->name,
                'contact' => $manifest->contact,
                'route' => $manifest->route,
                'departure' => $manifest->departure,
                'date' => $manifest->date,
                'lantsa' => $manifest->lantsa,
                'passengers' => $manifest->passengers,
                'cargo_qty' => $manifest->cargo_qty,
                'cargo_desc' => $cargoDesc,
                'total' => $manifest->total,
                'status' => $manifest->status,
            ];
        }

        return $records;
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

        $queueCounters = [];
        $records = [];
        foreach ($query->get() as $manifest) {
            $position = null;
            if ($manifest->status === 'Waiting') {
                $bucketKey = ($manifest->trip_code ?: $manifest->route).'|'.$manifest->lantsa;
                $queueCounters[$bucketKey] = ($queueCounters[$bucketKey] ?? 0) + 1;
                $position = $queueCounters[$bucketKey];
            }
            $records[] = [
                'id' => 'WL-'.$manifest->id,
                'position' => $position ?? '—',
                'ref' => $manifest->ref,
                'name' => $manifest->name,
                'contact' => $manifest->contact,
                'route' => $manifest->route,
                'lantsa' => $manifest->lantsa,
                'passengers' => $manifest->passengers,
                'cargo_qty' => $manifest->cargo_qty,
                'status' => $manifest->status,
            ];
        }

        return $records;
    }

    public static function cargoRecords(?string $vesselFilter = null): array
    {
        $query = Cargo::latest();
        if ($vesselFilter) {
            $query->where('lantsa', $vesselFilter);
        }

        $records = [];
        foreach ($query->get() as $cargo) {
            $records[] = [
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
            ];
        }

        return $records;
    }

    // ===============================================================
    // ADMIN & OPERATOR NOTIFICATIONS
    // ===============================================================

    public static function adminNotifications(): array
    {
        $notifications = [];
        $seenIds = [];
        $push = function (array $item, int $sortTs) use (&$notifications, &$seenIds): void {
            if (isset($seenIds[$item['id']])) {
                return;
            }
            $seenIds[$item['id']] = true;
            $item['sort_ts'] = $sortTs;
            $notifications[] = $item;
        };

        $pendingRouteRequests = RouteRequest::where('status', 'Pending')
            ->latest('updated_at')
            ->limit(15)
            ->get();
        foreach ($pendingRouteRequests as $routeRequest) {
            $ts = $routeRequest->updated_at
                ? $routeRequest->updated_at->getTimestamp()
                : ($routeRequest->created_at ? $routeRequest->created_at->getTimestamp() : 0);
            $push([
                'id' => 'AN-RR-'.$routeRequest->code,
                'received' => $routeRequest->created_at ? $routeRequest->created_at->diffForHumans() : 'Today',
                'notification' => ($routeRequest->business ?: 'Operator').' requested route approval: '.$routeRequest->route.'.',
                'type' => 'Route request',
                'status' => 'Unread',
                'url' => url('admin/lantsa-routes#routeRequestsSection'),
                'action_label' => 'Review request',
            ], $ts);
        }

        $pendingOperators = User::where('role', 'operator')
            ->whereIn('application_status', ['Pending', 'Needs info'])
            ->latest('updated_at')
            ->limit(15)
            ->get();
        foreach ($pendingOperators as $operator) {
            $applicationId = $operator->app_id ?: sprintf('OP-2026-%03d', $operator->id);
            $statusSlug = strtolower(str_replace(' ', '-', (string) $operator->application_status));
            $ts = $operator->updated_at
                ? $operator->updated_at->getTimestamp()
                : ($operator->created_at ? $operator->created_at->getTimestamp() : 0);
            $push([
                'id' => 'AN-APP-'.$applicationId.'-'.$statusSlug,
                'received' => $operator->updated_at ? $operator->updated_at->diffForHumans() : 'Today',
                'notification' => ($operator->business ?: 'Operator Business').' operator application ('.$applicationId.') is '.$operator->application_status.'.',
                'type' => 'Approval',
                'status' => 'Unread',
                'url' => url('admin/approvals/'.$applicationId),
                'action_label' => 'Review operator',
            ], $ts);
        }

        $failedCargos = Cargo::where('status', 'Failed')
            ->latest('updated_at')
            ->limit(10)
            ->get();
        foreach ($failedCargos as $cargo) {
            $ts = $cargo->updated_at
                ? $cargo->updated_at->getTimestamp()
                : ($cargo->created_at ? $cargo->created_at->getTimestamp() : 0);
            $push([
                'id' => 'AN-CG-FAIL-'.$cargo->ref,
                'received' => $cargo->updated_at ? $cargo->updated_at->diffForHumans() : 'Today',
                'notification' => 'Cargo '.$cargo->ref.' ('.$cargo->items.' on '.$cargo->lantsa.') marked Failed.',
                'type' => 'Cargo',
                'status' => 'Unread',
                'url' => url('admin/cargo'),
                'action_label' => 'Review cargo',
            ], $ts);
        }

        usort($notifications, fn (array $a, array $b) => ($b['sort_ts'] ?? 0) <=> ($a['sort_ts'] ?? 0));

        $readIds = self::readNotificationIds('admin_notif_read');
        foreach ($notifications as &$notification) {
            unset($notification['sort_ts']);
            if (in_array($notification['id'], $readIds, true)) {
                $notification['status'] = 'Read';
            }
        }

        return $notifications;
    }

    public static function operatorNotifications(): array
    {
        $sessionUser = session('user', []);
        $vesselName = trim((string) ($sessionUser['lantsa'] ?? ''));
        $userId = $sessionUser['id'] ?? null;
        if ($vesselName === '' && ! $userId) {
            return [];
        }

        $notifications = [];
        $seenIds = [];
        $push = function (array $item, int $sortTs) use (&$notifications, &$seenIds): void {
            if (isset($seenIds[$item['id']])) {
                return;
            }
            $seenIds[$item['id']] = true;
            $item['sort_ts'] = $sortTs;
            $notifications[] = $item;
        };

        if ($vesselName !== '') {
            $reservedManifests = Manifest::where('status', 'Reserved')
                ->where('is_waitlist', false)
                ->where('lantsa', $vesselName)
                ->latest('updated_at')
                ->limit(15)
                ->get();
            foreach ($reservedManifests as $manifest) {
                $ts = $manifest->updated_at
                    ? $manifest->updated_at->getTimestamp()
                    : ($manifest->created_at ? $manifest->created_at->getTimestamp() : 0);
                $push([
                    'id' => 'ON-RES-'.$manifest->ref,
                    'received' => $manifest->updated_at ? $manifest->updated_at->diffForHumans() : 'Today',
                    'notification' => 'New passenger booking: '.$manifest->name.' ('.$manifest->passengers.' pax, '.$manifest->route.').',
                    'type' => 'Reservation',
                    'status' => 'Unread',
                    'url' => url('operator/check-in'),
                    'action_label' => 'Open check-in',
                ], $ts);
            }

            $pendingCargos = Cargo::where('status', 'Pending')
                ->where('lantsa', $vesselName)
                ->latest('updated_at')
                ->limit(15)
                ->get();
            foreach ($pendingCargos as $cargo) {
                $ts = $cargo->updated_at
                    ? $cargo->updated_at->getTimestamp()
                    : ($cargo->created_at ? $cargo->created_at->getTimestamp() : 0);
                $push([
                    'id' => 'ON-CG-'.$cargo->ref,
                    'received' => $cargo->updated_at ? $cargo->updated_at->diffForHumans() : 'Today',
                    'notification' => 'New cargo registered: '.$cargo->ref.' ('.$cargo->qty.' items for '.$cargo->lantsa.').',
                    'type' => 'Cargo',
                    'status' => 'Unread',
                    'url' => url('operator/cargo'),
                    'action_label' => 'Open cargo list',
                ], $ts);
            }

            $waitingManifests = Manifest::where('status', 'Waiting')
                ->where('lantsa', $vesselName)
                ->latest('updated_at')
                ->limit(15)
                ->get();
            foreach ($waitingManifests as $waitlistItem) {
                $ts = $waitlistItem->updated_at
                    ? $waitlistItem->updated_at->getTimestamp()
                    : ($waitlistItem->created_at ? $waitlistItem->created_at->getTimestamp() : 0);
                $push([
                    'id' => 'ON-WL-'.$waitlistItem->ref,
                    'received' => $waitlistItem->updated_at ? $waitlistItem->updated_at->diffForHumans() : 'Today',
                    'notification' => $waitlistItem->name.' joined the waiting list for '.$waitlistItem->route.'.',
                    'type' => 'Waiting list',
                    'status' => 'Unread',
                    'url' => url('operator/waiting-list'),
                    'action_label' => 'Manage waitlist',
                ], $ts);
            }
        }

        if ($vesselName || $userId) {
            $routeRequests = RouteRequest::whereIn('status', ['Approved', 'Rejected'])
                ->where(function ($query) use ($vesselName, $userId) {
                    if ($vesselName) {
                        $query->where('lantsa', $vesselName);
                    }
                    if ($userId) {
                        $query->orWhere('user_id', $userId);
                    }
                })
                ->latest('updated_at')
                ->limit(10)
                ->get();

            foreach ($routeRequests as $routeRequest) {
                $statusSlug = strtolower((string) $routeRequest->status);
                $ts = $routeRequest->updated_at
                    ? $routeRequest->updated_at->getTimestamp()
                    : ($routeRequest->created_at ? $routeRequest->created_at->getTimestamp() : 0);
                $push([
                    'id' => 'ON-RR-'.$routeRequest->code.'-'.$statusSlug,
                    'received' => $routeRequest->updated_at ? $routeRequest->updated_at->diffForHumans() : 'Today',
                    'notification' => 'Route request '.$routeRequest->code.' ('.$routeRequest->route.') was '.$routeRequest->status.' by admin.',
                    'type' => 'Route request',
                    'status' => 'Unread',
                    'url' => url('operator/vessel-routes'),
                    'action_label' => 'View routes',
                ], $ts);
            }
        }

        usort($notifications, fn (array $a, array $b) => ($b['sort_ts'] ?? 0) <=> ($a['sort_ts'] ?? 0));

        $readIds = self::readNotificationIds('operator_notif_read');
        foreach ($notifications as &$notification) {
            unset($notification['sort_ts']);
            if (in_array($notification['id'], $readIds, true)) {
                $notification['status'] = 'Read';
            }
        }

        return $notifications;
    }

    /**
     * Build a consistent revenue and volume breakdown for operator reports and CSV exports
     * using actual Manifest.total (includes accompanying passenger cargo fees) and Cargo.fee.
     */
    public static function operatorTripRevenueBreakdown(?string $vesselName = null): array
    {
        $tripsQuery = Trip::latest();
        $manifestsQuery = Manifest::query();
        $cargosQuery = Cargo::query();

        if ($vesselName) {
            $tripsQuery->where('lantsa', $vesselName);
            $manifestsQuery->where('lantsa', $vesselName);
            $cargosQuery->where('lantsa', $vesselName);
        }

        $trips = $tripsQuery->get();
        $activeManifests = $manifestsQuery->whereNotIn('status', ['Cancelled', 'Waiting'])->get();
        $activeCargos = $cargosQuery->whereNotIn('status', ['Cancelled', 'Failed'])->get();

        $manifestByTrip = [];
        $unlinkedManifests = [];
        foreach ($activeManifests as $manifest) {
            if ($manifest->trip_code) {
                $manifestByTrip[$manifest->trip_code][] = $manifest;
            } else {
                $unlinkedManifests[] = $manifest;
            }
        }

        $cargoByTrip = [];
        $unlinkedCargos = [];
        foreach ($activeCargos as $cargo) {
            if ($cargo->trip_code) {
                $cargoByTrip[$cargo->trip_code][] = $cargo;
            } else {
                $unlinkedCargos[] = $cargo;
            }
        }

        $tripRows = [];
        $totalPassengers = 0;
        $totalSeatCapacity = 0;
        $totalPassengerRevenue = 0;
        $totalCargoItems = 0;
        $totalCargoRevenue = 0;
        $completedTripsCount = 0;

        foreach ($trips as $trip) {
            $tripManifests = $manifestByTrip[$trip->code] ?? [];
            unset($manifestByTrip[$trip->code]);
            foreach ($unlinkedManifests as $idx => $m) {
                if ($m->route === $trip->route && $m->lantsa === $trip->lantsa) {
                    $tripManifests[] = $m;
                    unset($unlinkedManifests[$idx]);
                }
            }

            $tripCargos = $cargoByTrip[$trip->code] ?? [];
            unset($cargoByTrip[$trip->code]);
            foreach ($unlinkedCargos as $idx => $c) {
                if ($c->route === $trip->route && $c->lantsa === $trip->lantsa) {
                    $tripCargos[] = $c;
                    unset($unlinkedCargos[$idx]);
                }
            }

            $status = $trip->op_status ?: $trip->status;
            $isCancelledTrip = ($trip->status === 'Cancelled' || $trip->op_status === 'Cancelled');

            $paxCount = 0;
            $paxRev = 0;
            foreach ($tripManifests as $m) {
                $paxCount += (int) $m->passengers;
                $paxRev += (int) $m->total;
            }
            if (! $isCancelledTrip && count($tripManifests) === 0 && (int) $trip->reserved > 0) {
                $paxCount = (int) $trip->reserved;
                $paxRev = $paxCount * self::PASSENGER_FARE;
            }

            $cargoItems = 0;
            $cargoRev = 0;
            foreach ($tripCargos as $c) {
                $cargoItems += (int) $c->qty;
                $cargoRev += $c->fee !== null ? (int) $c->fee : ((int) $c->qty * self::CARGO_FEE);
            }
            if (! $isCancelledTrip && count($tripCargos) === 0 && (int) $trip->cargo_count > 0) {
                $cargoItems = (int) $trip->cargo_count;
                $cargoRev = $cargoItems * self::CARGO_FEE;
            }

            $capacity = $isCancelledTrip ? 0 : (int) $trip->capacity;
            if ($status === 'Completed') {
                $completedTripsCount++;
            }

            $tripRows[] = [
                'code' => $trip->code,
                'departure' => $trip->departure,
                'route' => $trip->route,
                'passengers' => $paxCount,
                'capacity' => $capacity,
                'passenger_revenue' => $paxRev,
                'cargo_items' => $cargoItems,
                'cargo_revenue' => $cargoRev,
                'gross_revenue' => $paxRev + $cargoRev,
                'status' => $status,
            ];

            $totalPassengers += $paxCount;
            $totalSeatCapacity += $capacity;
            $totalPassengerRevenue += $paxRev;
            $totalCargoItems += $cargoItems;
            $totalCargoRevenue += $cargoRev;
        }

        // Fold any active bookings whose trip was deleted or never linked into a consolidated archived row
        $orphanPax = 0;
        $orphanPaxRev = 0;
        foreach (array_merge($unlinkedManifests, ...array_values($manifestByTrip)) as $m) {
            $orphanPax += (int) $m->passengers;
            $orphanPaxRev += (int) $m->total;
        }
        $orphanCargoQty = 0;
        $orphanCargoRev = 0;
        foreach (array_merge($unlinkedCargos, ...array_values($cargoByTrip)) as $c) {
            $orphanCargoQty += (int) $c->qty;
            $orphanCargoRev += $c->fee !== null ? (int) $c->fee : ((int) $c->qty * self::CARGO_FEE);
        }

        if ($orphanPax > 0 || $orphanCargoQty > 0) {
            $totalPassengers += $orphanPax;
            $totalPassengerRevenue += $orphanPaxRev;
            $totalCargoItems += $orphanCargoQty;
            $totalCargoRevenue += $orphanCargoRev;
            $tripRows[] = [
                'code' => 'UNLINKED',
                'departure' => 'Archived / Unlinked',
                'route' => 'Previously recorded crossings',
                'passengers' => $orphanPax,
                'capacity' => 0,
                'passenger_revenue' => $orphanPaxRev,
                'cargo_items' => $orphanCargoQty,
                'cargo_revenue' => $orphanCargoRev,
                'gross_revenue' => $orphanPaxRev + $orphanCargoRev,
                'status' => 'Completed',
            ];
        }

        $grossRevenue = $totalPassengerRevenue + $totalCargoRevenue;
        $totalCargoCapacity = max(0, count($trips) * 20);
        $utilizationPct = $totalSeatCapacity > 0
            ? round(min(100, ($totalPassengers / $totalSeatCapacity) * 100), 1)
            : 0;

        return [
            'trip_rows' => $tripRows,
            'trip_count' => count($trips),
            'completed_trips' => $completedTripsCount,
            'total_passengers' => $totalPassengers,
            'total_seat_capacity' => $totalSeatCapacity,
            'passenger_revenue' => $totalPassengerRevenue,
            'total_cargo_items' => $totalCargoItems,
            'total_cargo_capacity' => $totalCargoCapacity,
            'cargo_revenue' => $totalCargoRevenue,
            'gross_revenue' => $grossRevenue,
            'utilization_pct' => $utilizationPct,
        ];
    }
}
