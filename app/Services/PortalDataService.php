<?php

namespace App\Services;

use App\Http\Controllers\Controller;
use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\OperatorDocument;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use App\Models\Setting;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PortalDataService
{
    public static function managedAccounts(): array
    {
        $accounts = [];

        foreach (User::orderBy('id')->get() as $user) {
            $accountStatus = 'Active';
            if ($user->role === 'operator') {
                $accountStatus = $user->application_status === 'Approved' ? 'Active' : $user->application_status;
            }

            $displayName = ($user->role === 'operator' && $user->business) ? $user->business : $user->name;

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
        $manifest = Manifest::forPassenger($userId, $username)
            ->where('is_waitlist', $isWaitlist)
            ->where('active_for_user', true)
            ->whereNotIn('status', ['Cancelled'])
            ->latest()
            ->first();

        if (! $manifest) {
            return null;
        }

        $tripModel = TripLifecycleService::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
        if ($tripModel && (
            in_array($tripModel->status, ['Completed', 'Cancelled'], true)
            || in_array($tripModel->op_status, ['Completed', 'Cancelled'], true)
        )) {
            $manifest->active_for_user = false;
            if ($tripModel->isCancelled() && $manifest->status !== 'Checked in') {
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

        [$origin, $destination] = TripLifecycleService::parseRouteEndpoints($manifest->route);

        $allTrips = TripLifecycleService::trips();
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

        $liveTripStatus = $matchedTrip['status'] ?? ($manifest->status === 'Checked in' ? 'Checked in' : ($isWaitlist ? 'Waitlist Only' : 'Available'));

        if ($matchedTrip === null) {
            $matchedTrip = [
                'id' => 1,
                'from' => $origin,
                'to' => $destination,
                'departure' => $manifest->departure,
                'arrival' => TripLifecycleService::estimateArrivalTime($manifest->departure),
                'seats' => 40,
                'left' => 15,
                'status' => $liveTripStatus,
                'lantsa' => $manifest->lantsa,
                'date_long' => $manifest->date,
            ];
        }

        if (! isset($matchedTrip['capacity_text'])) {
            $usedSeats = max(0, ($matchedTrip['seats'] ?? 40) - ($matchedTrip['left'] ?? 0));
            $matchedTrip['capacity_text'] = $usedSeats.'/'.($matchedTrip['seats'] ?? 40);
        }

        return [
            'type' => $ticketType,
            'trip' => $matchedTrip,
            'ref' => $manifest->ref,
            'name' => $manifest->name,
            'passengers' => $manifest->passengers,
            'cargo_qty' => $manifest->cargo_qty,
            'route' => $origin.'-'.$destination.', '.$manifest->date.', '.$manifest->departure,
            'lantsa' => $manifest->lantsa,
            'contact' => $manifest->contact,
            'total' => (string) $manifest->total,
            'status' => $manifest->status,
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

        $cargoRefs = PassengerTransaction::where('type', 'cargo')
            ->whereNotIn('status', ['Cancelled', 'Failed'])
            ->forPassenger($userId, $username)
            ->pluck('ref')
            ->all();

        $cargo = Cargo::forPassenger($userId, $cargoRefs)
            ->whereIn('status', ['Pending', 'Checked in', 'In transit'])
            ->latest()
            ->first();

        if (! $cargo) {
            return null;
        }

        $tripModel = TripLifecycleService::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
        $tripClosed = ($tripModel && (
            in_array($tripModel->status, ['Completed', 'Cancelled'], true)
            || in_array($tripModel->op_status, ['Completed', 'Cancelled'], true)
        )) || ($cargo->trip_code && ! $tripModel);

        if ($tripClosed && $cargo->status === 'Pending') {
            if ($tripModel) {
                TripLifecycleService::adjustTripCargoCount($tripModel, -((int) $cargo->qty));
            }
            $cargo->status = 'Cancelled';
            $cargo->save();
            PassengerTransaction::where('ref', $cargo->ref)->update(['status' => 'Cancelled']);

            return null;
        }

        [$origin, $destination] = TripLifecycleService::parseRouteEndpoints($cargo->route);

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

        return self::activePassengerTicket('reservation') !== null || self::hasActiveCargoReservation();
    }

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

    public static function passengerTransactions(): array
    {
        $sessionUser = session('user', []);
        $userId = $sessionUser['id'] ?? null;
        $username = strtolower(trim((string) ($sessionUser['username'] ?? '')));
        if (! $userId && $username === '') {
            return [];
        }

        $transactions = [];
        foreach (PassengerTransaction::forPassenger($userId, $username)->latest()->get() as $transaction) {
            $transactions[] = [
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
        $tripList = TripLifecycleService::tripScheduleRecords($vesselName);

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
        foreach (TripLifecycleService::tripScheduleRecords($vesselName) as $trip) {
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
            $approvedRoutes[] = [
                'id' => $routeRequest->code,
                'route' => $routeRequest->route,
                'port' => $routeRequest->port,
                'fare' => $routeRequest->fare,
                'cargo_fee' => $routeRequest->cargo_fee,
                'type' => $routeRequest->type,
                'status' => $routeRequest->operator_status ?: 'Active',
            ];
            $existingRouteNames[] = $routeRequest->route;
        }

        if ($vesselName) {
            $vessels = Lantsa::forVessel($vesselName)->whereIn('status', $allowedStatuses)->latest()->get();
            foreach ($vessels as $vessel) {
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
        $requests = [];
        foreach (RouteRequest::latest()->get() as $routeRequest) {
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
                'submitted' => $routeRequest->created_at ? $routeRequest->created_at->diffForHumans() : 'Today',
                'notes' => $routeRequest->notes ?? '',
                'status' => $routeRequest->status,
                'operator_status' => $routeRequest->operator_status ?: 'Active',
            ];
        }

        return $requests;
    }

    public static function pendingRouteRequests(?string $vesselName = null, ?string $businessName = null): array
    {
        return array_values(array_filter(
            self::routeRequests(),
            function (array $req) use ($vesselName, $businessName): bool {
                if (($req['status'] ?? '') === 'Approved') {
                    return false;
                }
                if ($vesselName !== null || $businessName !== null) {
                    return ($vesselName !== null && ($req['lantsa'] ?? '') === $vesselName)
                        || ($businessName !== null && ($req['business'] ?? '') === $businessName);
                }

                return true;
            }
        ));
    }

    /**
     * Move an approved route request into the Lantsa directory and automatically remove it from requested routes.
     */
    public static function promoteApprovedRouteRequest(RouteRequest $routeRequest): void
    {
        $normalizedRoute = TripLifecycleService::normalizeRouteLabel($routeRequest->route);
        $vesselCode = 'LR-'.$routeRequest->code;

        $numericText = preg_replace('/[^0-9.]/', '', (string) $routeRequest->fare) ?? '';
        $dotPos = strpos($numericText, '.');
        if ($dotPos !== false) {
            $numericText = substr($numericText, 0, $dotPos + 1).str_replace('.', '', substr($numericText, $dotPos + 1));
        }
        $parsedFare = ($numericText !== '' && is_numeric($numericText)) ? (int) round((float) $numericText) : 0;
        $fare = $parsedFare > 0 ? $parsedFare : Controller::PASSENGER_FARE;

        $type = $routeRequest->type ?: 'Passenger & Cargo';
        $seats = $type === 'Cargo Only' ? 0 : ((int) $routeRequest->seats ?: 40);
        $cargoLimit = $type === 'Passenger Only' ? '0 items' : '50 items';

        DB::transaction(function () use ($routeRequest, $vesselCode, $normalizedRoute, $type, $seats, $cargoLimit, $fare): void {
            Lantsa::updateOrCreate(
                ['code' => $vesselCode],
                [
                    'lantsa' => $routeRequest->lantsa,
                    'operator' => $routeRequest->business ?: $routeRequest->operator,
                    'type' => $type,
                    'route' => $normalizedRoute,
                    'port' => $routeRequest->port ?: 'Surigao City Port',
                    'seats' => $seats,
                    'cargo_limit' => $cargoLimit,
                    'fare' => $fare,
                    'status' => $routeRequest->operator_status ?: 'Active',
                ]
            );

            User::where('role', 'operator')
                ->where('lantsa', $routeRequest->lantsa)
                ->where('route', 'Pending route assignment')
                ->update(['route' => $normalizedRoute]);

            $routeRequest->delete();
        });
    }

    public static function pendingRouteRequestsCount(): int
    {
        return RouteRequest::where('status', 'Pending')->count();
    }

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

            $uploadedDocuments = [];
            foreach ($operator->documents as $document) {
                $uploadedDocuments[] = [
                    'id' => $document->id,
                    'name' => $document->name,
                    'filename' => $document->filename,
                    'path' => $document->path,
                    'size' => $document->size,
                    'type' => $document->type,
                    'uploaded_at' => $document->created_at ? $document->created_at->format('M d, Y h:i A') : 'Today',
                ];
            }

            $status = $operator->application_status ?: ($operator->approved ? 'Approved' : 'Pending');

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
        foreach (OperatorDocument::where('app_id', $applicationId)->orderBy('id')->get() as $document) {
            $documents[] = [
                'id' => $document->id,
                'name' => $document->name,
                'filename' => $document->filename,
                'path' => $document->path,
                'size' => $document->size,
                'type' => $document->type,
                'uploaded_at' => $document->created_at ? $document->created_at->format('M d, Y h:i A') : 'Today',
            ];
        }

        return $documents;
    }

    public static function operatorRecords(): array
    {
        $operatorDirectory = [];
        foreach (self::applications() as $applicationId => $application) {
            $isApproved = $application['status'] === 'Approved';
            $operatorDirectory[] = [
                'business' => $application['business'],
                'vessel' => $application['lantsa'],
                'route' => $application['route'],
                'status' => $isApproved ? 'Active' : $application['status'],
                'link' => $isApproved ? url('admin/lantsa-routes') : url('admin/approvals/'.$applicationId),
            ];
        }

        return $operatorDirectory;
    }

    public static function lantsaPreview(): array
    {
        $previewList = [];
        foreach (array_slice(self::lantsaRecords(), 0, 3) as $vessel) {
            $previewList[] = [$vessel['lantsa'], $vessel['route'], $vessel['status']];
        }

        return $previewList;
    }

    public static function dailyReport(): array
    {
        $allTrips = TripLifecycleService::tripScheduleRecords();
        $completedTripCount = count(array_filter($allTrips, fn ($trip) => ($trip['status'] ?? '') === 'Completed'));

        $checkedInPassengerCount = 0;
        foreach (self::manifestRecords() as $manifest) {
            if (($manifest['status'] ?? '') === 'Checked in') {
                $checkedInPassengerCount += (int) ($manifest['passengers'] ?? 0);
            }
        }

        $totalCargoCount = 0;
        foreach (self::cargoRecords() as $cargo) {
            if (! in_array($cargo['status'] ?? '', ['Cancelled', 'Failed'], true)) {
                $totalCargoCount += (int) ($cargo['qty'] ?? 0);
            }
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

        foreach (TripLifecycleService::tripScheduleRecords() as $trip) {
            $routeName = TripLifecycleService::normalizeRouteLabel($trip['route'] ?? 'Unassigned Route') ?: 'Unassigned Route';
            $activityByRoute[$routeName] ??= [$routeName, 0, 0, 0];
            if (($trip['status'] ?? '') === 'Completed') {
                $activityByRoute[$routeName][1]++;
            }
        }

        foreach (self::manifestRecords() as $manifest) {
            $routeName = TripLifecycleService::normalizeRouteLabel($manifest['route'] ?? 'Unassigned Route') ?: 'Unassigned Route';
            $activityByRoute[$routeName] ??= [$routeName, 0, 0, 0];
            if (($manifest['status'] ?? '') === 'Checked in') {
                $activityByRoute[$routeName][2] += (int) ($manifest['passengers'] ?? 0);
            }
        }

        foreach (self::cargoRecords() as $cargo) {
            if (in_array($cargo['status'] ?? '', ['Cancelled', 'Failed'], true)) {
                continue;
            }
            $routeName = TripLifecycleService::normalizeRouteLabel($cargo['route'] ?? 'Unassigned Route') ?: 'Unassigned Route';
            $activityByRoute[$routeName] ??= [$routeName, 0, 0, 0];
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

        foreach (Setting::all() as $setting) {
            $defaultSettings[$setting->key] = $setting->value;
        }

        return $defaultSettings;
    }

    public static function lantsaRecords(): array
    {
        $vessels = [];
        $existingCodes = [];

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
            $existingCodes[] = $vessel->code;
        }

        foreach (self::routeRequests() as $routeRequest) {
            $vesselCode = 'LR-'.$routeRequest['id'];
            $operatorStatus = $routeRequest['operator_status'] ?? 'Active';
            if ($operatorStatus === '' || $operatorStatus === 'Deleted') {
                if ($operatorStatus === 'Deleted') {
                    continue;
                }
                $operatorStatus = 'Active';
            }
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
                    'status' => $operatorStatus,
                ];
            }
        }

        return $vessels;
    }

    public static function manifestRecords(?string $vesselFilter = null, ?string $tripCodeFilter = null): array
    {
        $query = Manifest::orderBy('id');
        if ($vesselFilter) {
            $query->forVessel($vesselFilter);
        }
        if ($tripCodeFilter) {
            $query->where('trip_code', $tripCodeFilter);
        }

        $positionCounters = [];
        $records = [];
        foreach ($query->get() as $manifest) {
            $cargoDesc = $manifest->cargo_desc ?: ($manifest->cargo_qty > 0 ? $manifest->cargo_qty.' item(s)' : 'None');
            $position = null;
            if ($manifest->status !== 'Cancelled') {
                $bucket = ($manifest->trip_code ?: $manifest->route).'|'.$manifest->lantsa;
                $positionCounters[$bucket] = ($positionCounters[$bucket] ?? 0) + 1;
                $position = $positionCounters[$bucket];
            }

            $records[] = [
                'ref' => $manifest->ref,
                'trip_code' => $manifest->trip_code,
                'position' => $position ?? '—',
                'name' => $manifest->name,
                'contact' => $manifest->contact,
                'route' => TripLifecycleService::normalizeRouteLabel($manifest->route),
                'departure' => $manifest->departure,
                'date' => $manifest->date,
                'lantsa' => $manifest->lantsa,
                'passengers' => $manifest->passengers,
                'seat_number' => $manifest->seat_number,
                'cargo_qty' => $manifest->cargo_qty,
                'cargo_desc' => $cargoDesc,
                'total' => $manifest->total,
                'status' => $manifest->status,
            ];
        }

        return array_reverse($records);
    }

    public static function waitlistRecords(?string $vesselFilter = null, ?string $tripCodeFilter = null): array
    {
        $query = Manifest::where(function ($subQuery) {
            $subQuery->where('is_waitlist', true)
                ->orWhereIn('status', ['Waiting', 'Moved to seat']);
        })->orderBy('id');

        if ($vesselFilter) {
            $query->forVessel($vesselFilter);
        }
        if ($tripCodeFilter) {
            $query->where('trip_code', $tripCodeFilter);
        }

        $queueCounters = [];
        $records = [];
        foreach ($query->get() as $manifest) {
            $position = null;
            if ($manifest->status !== 'Cancelled') {
                $bucketKey = ($manifest->trip_code ?: $manifest->route).'|'.$manifest->lantsa;
                $queueCounters[$bucketKey] = ($queueCounters[$bucketKey] ?? 0) + 1;
                $position = $queueCounters[$bucketKey];
            }
            $records[] = [
                'id' => 'WL-'.$manifest->id,
                'trip_code' => $manifest->trip_code,
                'position' => $position ?? '—',
                'ref' => $manifest->ref,
                'name' => $manifest->name,
                'contact' => $manifest->contact,
                'route' => TripLifecycleService::normalizeRouteLabel($manifest->route),
                'lantsa' => $manifest->lantsa,
                'passengers' => $manifest->passengers,
                'seat_number' => $manifest->seat_number,
                'cargo_qty' => $manifest->cargo_qty,
                'cargo_desc' => $manifest->cargo_desc ?: ($manifest->cargo_qty > 0 ? $manifest->cargo_qty.' item(s)' : 'None'),
                'total' => $manifest->total,
                'status' => $manifest->status,
            ];
        }

        return $records;
    }

    public static function cargoRecords(?string $vesselFilter = null, ?string $tripCodeFilter = null): array
    {
        $query = Cargo::latest();
        if ($vesselFilter) {
            $query->forVessel($vesselFilter);
        }
        if ($tripCodeFilter) {
            $query->where('trip_code', $tripCodeFilter);
        }

        $records = [];
        foreach ($query->get() as $cargo) {
            $records[] = [
                'ref' => $cargo->ref,
                'trip_code' => $cargo->trip_code,
                'sender' => $cargo->sender,
                'sender_contact' => $cargo->sender_contact,
                'receiver' => $cargo->receiver,
                'receiver_contact' => $cargo->receiver_contact,
                'items' => $cargo->items,
                'qty' => $cargo->qty,
                'route' => TripLifecycleService::normalizeRouteLabel($cargo->route),
                'departure' => $cargo->departure,
                'lantsa' => $cargo->lantsa,
                'fee' => $cargo->fee,
                'status' => $cargo->status,
            ];
        }

        return $records;
    }

    /**
     * Build the live seat map (left/right grids + occupied seat lookup) for a given trip.
     */
    public static function tripSeatMap(?Trip $trip): ?array
    {
        if (! $trip) {
            return null;
        }

        $grid = $trip->seatGrid();
        $occupied = [];

        $manifests = Manifest::where('trip_code', $trip->code)
            ->whereNotIn('status', ['Cancelled'])
            ->whereNotNull('seat_number')
            ->where('seat_number', '!=', '')
            ->get();

        foreach ($manifests as $m) {
            foreach (array_filter(array_map('trim', explode(',', (string) $m->seat_number))) as $seat) {
                $occupied[strtoupper($seat)] = [
                    'ref' => $m->ref,
                    'name' => $m->name,
                    'status' => $m->status,
                ];
            }
        }

        $available = array_values(array_filter(
            $grid['all'],
            fn (string $code) => ! isset($occupied[$code])
        ));

        return [
            'trip_code' => $trip->code,
            'route' => TripLifecycleService::normalizeRouteLabel($trip->route),
            'departure' => $trip->departure,
            'arrival' => $trip->arrival,
            'capacity' => (int) $trip->capacity,
            'left_rows' => $grid['left_rows'],
            'left_cols' => $grid['left_cols'],
            'right_rows' => $grid['right_rows'],
            'right_cols' => $grid['right_cols'],
            'left' => $grid['left'],
            'right' => $grid['right'],
            'all' => $grid['all'],
            'occupied' => $occupied,
            'available' => $available,
        ];
    }

    /**
     * Validate and normalize seat assignment(s) for a manifest against its trip grid and active bookings.
     *
     * @return array{ok: bool, seat: ?string, error: ?string}
     */
    public static function validateSeatAssignment(Manifest $manifest, ?string $rawSeatInput, ?Trip $trip = null): array
    {
        if ($manifest->status === 'Cancelled') {
            return ['ok' => false, 'seat' => null, 'error' => 'Cannot assign a seat to cancelled booking '.$manifest->ref.'.'];
        }

        $seats = array_values(array_unique(array_filter(array_map(
            fn ($s) => strtoupper(trim($s)),
            explode(',', (string) ($rawSeatInput ?? ''))
        ))));

        if (empty($seats)) {
            return ['ok' => true, 'seat' => null, 'error' => null];
        }

        $trip ??= TripLifecycleService::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
        if ($trip && (int) $trip->capacity > 0) {
            $validSeats = $trip->seatGrid()['all'];
            $invalidSeats = array_values(array_diff($seats, $validSeats));
            if (! empty($invalidSeats)) {
                return ['ok' => false, 'seat' => null, 'error' => 'Seat '.implode(', ', $invalidSeats).' does not exist in '.$trip->code.'\'s seat layout.'];
            }
        }

        if ($manifest->trip_code) {
            $conflict = Manifest::where('trip_code', $manifest->trip_code)
                ->where('id', '!=', $manifest->id)
                ->whereNotIn('status', ['Cancelled'])
                ->whereNotNull('seat_number')
                ->lockForUpdate()
                ->get()
                ->first(function (Manifest $other) use ($seats): bool {
                    $otherSeats = array_map(fn ($s) => strtoupper(trim($s)), explode(',', (string) $other->seat_number));

                    return ! empty(array_intersect($seats, $otherSeats));
                });

            if ($conflict) {
                return ['ok' => false, 'seat' => null, 'error' => 'Seat '.implode(', ', $seats).' is already assigned to '.$conflict->name.' ('.$conflict->ref.').'];
            }
        }

        return ['ok' => true, 'seat' => implode(', ', $seats), 'error' => null];
    }

    public static function normalizeReportPeriod(?string $period): string
    {
        $normalized = strtolower(trim((string) $period));

        return in_array($normalized, ['daily', 'weekly', 'monthly'], true) ? $normalized : 'daily';
    }

    /**
     * @return array{period: string, label: string, range_label: string, start: Carbon, end: Carbon}
     */
    public static function reportPeriodRange(string $period): array
    {
        $period = self::normalizeReportPeriod($period);
        $now = Carbon::now();

        return match ($period) {
            'weekly' => [
                'period' => 'weekly',
                'label' => 'Weekly',
                'range_label' => $now->copy()->startOfWeek()->format('M d').' – '.$now->copy()->endOfWeek()->format('M d, Y'),
                'start' => $now->copy()->startOfWeek(),
                'end' => $now->copy()->endOfWeek(),
            ],
            'monthly' => [
                'period' => 'monthly',
                'label' => 'Monthly',
                'range_label' => $now->format('F Y'),
                'start' => $now->copy()->startOfMonth(),
                'end' => $now->copy()->endOfMonth(),
            ],
            default => [
                'period' => 'daily',
                'label' => 'Daily',
                'range_label' => $now->format('M d, Y'),
                'start' => $now->copy()->startOfDay(),
                'end' => $now->copy()->endOfDay(),
            ],
        };
    }

    public static function emptyRevenueBreakdown(?string $period = null): array
    {
        $meta = $period ? self::reportPeriodRange($period) : null;

        return [
            'period' => $meta['period'] ?? 'daily',
            'period_label' => $meta['label'] ?? 'Daily',
            'range_label' => $meta['range_label'] ?? Carbon::now()->format('M d, Y'),
            'trip_rows' => [],
            'trip_count' => 0,
            'completed_trips' => 0,
            'total_passengers' => 0,
            'total_seat_capacity' => 0,
            'passenger_revenue' => 0,
            'total_cargo_items' => 0,
            'total_cargo_capacity' => 0,
            'cargo_revenue' => 0,
            'gross_revenue' => 0,
            'utilization_pct' => 0,
        ];
    }

    public static function operatorTripRevenueBreakdown(?string $vesselName = null, ?string $period = null): array
    {
        $tripsQuery = Trip::latest();
        $manifestsQuery = Manifest::query();
        $cargosQuery = Cargo::query();

        if ($vesselName) {
            $tripsQuery->forVessel($vesselName);
            $manifestsQuery->forVessel($vesselName);
            $cargosQuery->forVessel($vesselName);
        }

        $rangeMeta = $period !== null ? self::reportPeriodRange($period) : null;
        if ($rangeMeta !== null) {
            $bounds = [$rangeMeta['start'], $rangeMeta['end']];
            $tripsQuery->whereBetween('created_at', $bounds);
            $manifestsQuery->whereBetween('created_at', $bounds);
            $cargosQuery->whereBetween('created_at', $bounds);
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
            $isCancelledTrip = $trip->isCancelled();

            $paxCount = 0;
            $paxRev = 0;
            foreach ($tripManifests as $m) {
                $paxCount += (int) $m->passengers;
                $paxRev += (int) $m->total;
            }
            if (! $isCancelledTrip && count($tripManifests) === 0 && (int) $trip->reserved > 0) {
                $paxCount = (int) $trip->reserved;
                $paxRev = $paxCount * Controller::PASSENGER_FARE;
            }

            $cargoItems = 0;
            $cargoRev = 0;
            foreach ($tripCargos as $c) {
                $cargoItems += (int) $c->qty;
                $cargoRev += $c->fee !== null ? (int) $c->fee : ((int) $c->qty * Controller::CARGO_FEE);
            }
            if (! $isCancelledTrip && count($tripCargos) === 0 && (int) $trip->cargo_count > 0) {
                $cargoItems = (int) $trip->cargo_count;
                $cargoRev = $cargoItems * Controller::CARGO_FEE;
            }

            $capacity = $isCancelledTrip ? 0 : (int) $trip->capacity;
            if ($status === 'Completed') {
                $completedTripsCount++;
            }

            $tripRows[] = [
                'code' => $trip->code,
                'date' => $trip->date ?: ($trip->created_at ? $trip->created_at->format('M d, Y') : date('M d, Y')),
                'departure' => $trip->departure,
                'route' => TripLifecycleService::normalizeRouteLabel($trip->route),
                'lantsa' => $trip->lantsa,
                'operator' => $trip->operator,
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
            $orphanCargoRev += $c->fee !== null ? (int) $c->fee : ((int) $c->qty * Controller::CARGO_FEE);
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
            'period' => $rangeMeta['period'] ?? 'daily',
            'period_label' => $rangeMeta['label'] ?? 'Daily',
            'range_label' => $rangeMeta['range_label'] ?? Carbon::now()->format('M d, Y'),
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

    /**
     * Network-wide operations and revenue report for Admin (daily, weekly, or monthly),
     * broken down by operator/vessel and by route.
     */
    public static function adminOperationsReport(string $period = 'daily', ?string $vesselFilter = null): array
    {
        $range = self::reportPeriodRange($period);
        $bounds = [$range['start'], $range['end']];
        $vesselFilter = trim((string) $vesselFilter) !== '' ? trim((string) $vesselFilter) : null;

        $breakdown = self::operatorTripRevenueBreakdown($vesselFilter, $range['period']);

        $checkedInQuery = Manifest::where('status', 'Checked in')->whereBetween('created_at', $bounds);
        if ($vesselFilter) {
            $checkedInQuery->forVessel($vesselFilter);
        }
        $checkedInPassengers = (int) $checkedInQuery->sum('passengers');

        $byOperator = [];
        $byRoute = [];

        foreach ($breakdown['trip_rows'] as $row) {
            $routeKey = $row['route'] ?: 'Unassigned Route';
            $byRoute[$routeKey] ??= [
                'route' => $routeKey,
                'total_trips' => 0,
                'completed_trips' => 0,
                'passengers' => 0,
                'passenger_revenue' => 0,
                'cargo_items' => 0,
                'cargo_revenue' => 0,
                'gross_revenue' => 0,
            ];
            if (($row['code'] ?? '') !== 'UNLINKED') {
                $byRoute[$routeKey]['total_trips']++;
                if (($row['status'] ?? '') === 'Completed') {
                    $byRoute[$routeKey]['completed_trips']++;
                }
            }
            $byRoute[$routeKey]['passengers'] += (int) $row['passengers'];
            $byRoute[$routeKey]['passenger_revenue'] += (int) $row['passenger_revenue'];
            $byRoute[$routeKey]['cargo_items'] += (int) $row['cargo_items'];
            $byRoute[$routeKey]['cargo_revenue'] += (int) $row['cargo_revenue'];
            $byRoute[$routeKey]['gross_revenue'] += (int) $row['gross_revenue'];

            $isUnlinked = ($row['code'] ?? '') === 'UNLINKED';
            $vesselKey = $isUnlinked ? 'Archived / Unlinked' : ($row['lantsa'] ?: 'Unassigned Vessel');
            $byOperator[$vesselKey] ??= [
                'operator' => $isUnlinked ? 'Unlinked / Archived' : ($row['operator'] ?: 'Operator'),
                'lantsa' => $vesselKey,
                'total_trips' => 0,
                'completed_trips' => 0,
                'passengers' => 0,
                'passenger_revenue' => 0,
                'cargo_items' => 0,
                'cargo_revenue' => 0,
                'gross_revenue' => 0,
            ];
            if (! $isUnlinked) {
                $byOperator[$vesselKey]['total_trips']++;
                if (($row['status'] ?? '') === 'Completed') {
                    $byOperator[$vesselKey]['completed_trips']++;
                }
            }
            $byOperator[$vesselKey]['passengers'] += (int) $row['passengers'];
            $byOperator[$vesselKey]['passenger_revenue'] += (int) $row['passenger_revenue'];
            $byOperator[$vesselKey]['cargo_items'] += (int) $row['cargo_items'];
            $byOperator[$vesselKey]['cargo_revenue'] += (int) $row['cargo_revenue'];
            $byOperator[$vesselKey]['gross_revenue'] += (int) $row['gross_revenue'];
        }

        $totalTrips = $breakdown['trip_count'];
        $completedTrips = $breakdown['completed_trips'];
        $completionPct = $totalTrips > 0 ? (int) round(($completedTrips / $totalTrips) * 100) : 0;

        $operatorsList = User::where('role', 'operator')
            ->where('approved', true)
            ->whereNotNull('lantsa')
            ->where('lantsa', '!=', '')
            ->orderBy('business')
            ->get(['business', 'lantsa'])
            ->map(fn ($u) => ['business' => $u->business ?: $u->lantsa, 'lantsa' => $u->lantsa])
            ->unique('lantsa')
            ->values()
            ->all();

        return [
            'period' => $range['period'],
            'period_label' => $range['label'],
            'range_label' => $range['range_label'],
            'vessel_filter' => $vesselFilter,
            'total_trips' => $totalTrips,
            'completed_trips' => $completedTrips,
            'completion_pct' => $completionPct,
            'checked_in_passengers' => $checkedInPassengers,
            'total_passengers' => $breakdown['total_passengers'],
            'cargo_items' => $breakdown['total_cargo_items'],
            'passenger_revenue' => $breakdown['passenger_revenue'],
            'cargo_revenue' => $breakdown['cargo_revenue'],
            'gross_revenue' => $breakdown['gross_revenue'],
            'operator_rows' => array_values($byOperator),
            'route_rows' => array_values($byRoute),
            'operators_list' => $operatorsList,
        ];
    }
}
