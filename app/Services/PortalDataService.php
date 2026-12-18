<?php

namespace App\Services;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\OperatorDocument;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use App\Models\Setting;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PortalDataService
{
    public static function managedAccounts(): array
    {
        return User::orderBy('id')->get()->map(fn (User $user) => [
            'id' => 'ACC-'.$user->id,
            'db_id' => $user->id,
            'name' => ($user->role === 'operator' && $user->business) ? $user->business : $user->name,
            'email' => $user->email,
            'role' => ucfirst($user->role),
            'status' => $user->role === 'operator'
                ? ($user->application_status === 'Approved' ? 'Active' : $user->application_status)
                : 'Active',
            'is_special_admin' => $user->isSpecialAdmin(),
        ])->all();
    }

    /**
     * Return [userId, username] when logged in as a passenger, or null otherwise.
     *
     * @return array{0: int|null, 1: string}|null
     */
    private static function currentPassengerSession(): ?array
    {
        $currentUser = session('user');
        if (! is_array($currentUser) || ($currentUser['role'] ?? '') !== 'passenger') {
            return null;
        }

        $userId = $currentUser['id'] ?? null;
        $username = strtolower(trim((string) ($currentUser['username'] ?? '')));

        return ($userId || $username !== '') ? [$userId, $username] : null;
    }

    public static function activePassengerTicket(string $ticketType): ?array
    {
        $passengerSession = self::currentPassengerSession();
        if (! $passengerSession) {
            return null;
        }
        [$userId, $username] = $passengerSession;

        $isWaitlist = ($ticketType === 'waitlist');
        $manifest = Manifest::forPassenger($userId, $username)
            ->where('is_waitlist', $isWaitlist)
            ->where('active_for_user', true)
            ->whereNull('archived_at')
            ->whereNotIn('status', ['Cancelled'])
            ->latest()
            ->first();

        if (! $manifest) {
            return null;
        }

        $tripModel = TripLifecycleService::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
        $keepPendingWaitlist = $isWaitlist && $manifest->status === 'Waiting';
        if ($tripModel && (
            in_array($tripModel->status, ['Arrived', 'Completed', 'Cancelled'], true)
            || in_array($tripModel->op_status, ['Arrived', 'Completed', 'Cancelled'], true)
        )) {
            $tripIsCancelled = $tripModel->isCancelled();
            if (! $keepPendingWaitlist || $tripIsCancelled) {
                $manifest->active_for_user = false;
                if ($tripIsCancelled && $manifest->status !== 'Checked in') {
                    $manifest->status = 'Cancelled';
                    PassengerTransaction::where('ref', $manifest->ref)
                        ->update(['status' => 'Cancelled']);
                }
                $manifest->save();

                return null;
            }
        }

        if ($manifest->trip_code && ! $tripModel && ! $keepPendingWaitlist) {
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
            'seat_number' => $manifest->seat_number,
            'cargo_qty' => $manifest->cargo_qty,
            'route' => $origin.'-'.$destination.', '.$manifest->date.', '.$manifest->departure,
            'date' => $manifest->date,
            'departure' => $manifest->departure,
            'arrival' => $matchedTrip['arrival'] ?? TripLifecycleService::estimateArrivalTime((string) $manifest->departure),
            'lantsa' => $manifest->lantsa,
            'contact' => $manifest->contact,
            'total' => (string) $manifest->total,
            'status' => $manifest->status,
        ];
    }

    public static function activeCargoTicket(): ?array
    {
        $passengerSession = self::currentPassengerSession();
        if (! $passengerSession) {
            return null;
        }
        [$userId, $username] = $passengerSession;

        $cargoRefs = PassengerTransaction::where('type', 'cargo')
            ->whereNotIn('status', ['Cancelled', 'Failed'])
            ->forPassenger($userId, $username)
            ->pluck('ref')
            ->all();

        $cargo = Cargo::forPassenger($userId, $cargoRefs)
            ->whereNull('archived_at')
            ->whereIn('status', ['Pending', 'Checked in', 'In transit'])
            ->latest()
            ->first();

        if (! $cargo) {
            return null;
        }

        $tripModel = TripLifecycleService::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
        $tripClosed = ($tripModel && (
            in_array($tripModel->status, ['Arrived', 'Completed', 'Cancelled'], true)
            || in_array($tripModel->op_status, ['Arrived', 'Completed', 'Cancelled'], true)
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
            'arrival' => ($tripModel && $tripModel->arrival) ? $tripModel->arrival : ($cargo->departure ? TripLifecycleService::estimateArrivalTime((string) $cargo->departure) : ''),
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
        if (! self::currentPassengerSession()) {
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
        $passengerSession = self::currentPassengerSession();
        if (! $passengerSession) {
            return [];
        }
        [$userId, $username] = $passengerSession;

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

    public static function operatorActivityLogs(?int $userId = null, ?string $vesselName = null, int $limit = 100): array
    {
        $query = ActivityLog::where('role', 'operator');
        $cleanVessel = trim((string) $vesselName);

        if ($userId) {
            $query->where('user_id', $userId);
        } elseif ($cleanVessel !== '') {
            $query->where('lantsa', $cleanVessel);
        } else {
            return [];
        }

        return $query->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (ActivityLog $log): array => [
                'time' => $log->created_at ? $log->created_at->format('M d, Y h:i A') : date('M d, Y h:i A'),
                'module' => $log->module,
                'action' => $log->action,
                'detail' => $log->detail ?? '',
                'status' => $log->status ?: 'Completed',
            ])
            ->all();
    }

    public static function adminAuditLogs(int $limit = 100): array
    {
        return ActivityLog::where('role', 'admin')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (ActivityLog $log): array => [
                'time' => $log->created_at ? $log->created_at->format('M d, Y h:i A') : date('M d, Y h:i A'),
                'module' => $log->module,
                'action' => $log->action,
                'target' => $log->detail ?? '',
                'status' => $log->status ?: 'Completed',
            ])
            ->all();
    }

    public static function passengerActivityLog(): array
    {
        $sessionUser = session('user', []);
        $userId = isset($sessionUser['id']) ? (int) $sessionUser['id'] : null;

        $entries = [];
        foreach (self::passengerTransactions() as $transaction) {
            $time = $transaction['date'];
            $action = $transaction['category'].' ('.$transaction['ref'].') · '.$transaction['route'].' · '.$transaction['lantsa'].' · ₱'.number_format((int) $transaction['total']);
            $module = $transaction['type'] === 'cargo' ? 'Cargo' : 'Reservations';
            $status = $transaction['status'];
            $sortTs = strtotime((string) $time) ?: 0;

            $entries[] = [
                '_ts' => $sortTs,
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

        if ($userId) {
            $logs = ActivityLog::where('role', 'passenger')
                ->where('user_id', $userId)
                ->latest('id')
                ->limit(100)
                ->get();

            foreach ($logs as $log) {
                $time = $log->created_at ? $log->created_at->format('M d, Y h:i A') : date('M d, Y h:i A');
                $desc = $log->detail ? $log->action.' · '.$log->detail : $log->action;
                $entries[] = [
                    '_ts' => $log->created_at ? $log->created_at->getTimestamp() : time(),
                    0 => $time,
                    1 => $desc,
                    2 => $log->module,
                    3 => $log->status ?: 'Completed',
                    'time' => $time,
                    'action' => $log->action,
                    'detail' => $log->detail ?? '',
                    'status' => $log->status ?: 'Completed',
                ];
            }
        }

        usort($entries, fn (array $a, array $b): int => $b['_ts'] <=> $a['_ts']);

        return array_map(static function (array $item): array {
            unset($item['_ts']);

            return $item;
        }, $entries);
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

        $reservedSeatCount = collect($manifestList)
            ->reject(fn ($m) => in_array($m['status'], ['Cancelled', 'Waiting'], true))
            ->sum('passengers');
        $pendingCargoCount = collect($cargoList)->where('status', 'Pending')->sum(fn ($c) => (int) ($c['qty'] ?? 1));
        $waitingPassengerCount = collect($waitlist)->where('status', 'Waiting')->sum(fn ($w) => (int) ($w['passengers'] ?? 1));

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

        return $vesselName === ''
            ? []
            : array_map(
                fn ($trip) => [$trip['route'], 'Via '.$trip['port'], $trip['departure'], $trip['seats_left'], $trip['op_status'], $trip['id'], $trip['lantsa'] ?? $vesselName, $trip['operator'] ?? (session('user.business') ?? ''), $trip['date'] ?? '', $trip['arrival'] ?? ''],
                TripLifecycleService::tripScheduleRecords($vesselName)
            );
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
            $reqType = $routeRequest->type ?: 'Passenger & Cargo';
            $approvedRoutes[] = [
                'id' => $routeRequest->code,
                'route' => $routeRequest->route,
                'port' => $routeRequest->port,
                'fare' => $routeRequest->fare,
                'cargo_fee' => $routeRequest->cargo_fee,
                'type' => $reqType,
                'seats' => $reqType === 'Cargo Only' ? 0 : ((int) ($routeRequest->seats ?? 40) ?: 40),
                'cargo_capacity' => $reqType === 'Passenger Only' ? 0 : ((int) ($routeRequest->cargo_capacity ?? 50) ?: 50),
                'status' => $routeRequest->operator_status ?: 'Active',
            ];
            $existingRouteNames[] = $routeRequest->route;
        }

        if ($vesselName) {
            $vessels = Lantsa::forVessel($vesselName)->whereIn('status', $allowedStatuses)->latest()->get();
            foreach ($vessels as $vessel) {
                if (! in_array($vessel->route, $existingRouteNames, true)) {
                    $vesselType = $vessel->type ?: 'Passenger & Cargo';
                    $vesselCargoFee = (int) ($vessel->cargo_fee ?? Controller::CARGO_FEE);
                    if ($vesselCargoFee <= 0 && $vesselType !== 'Passenger Only') {
                        $vesselCargoFee = Controller::CARGO_FEE;
                    }
                    $vesselCargoCapacity = $vesselType === 'Passenger Only'
                        ? 0
                        : Controller::parseCurrencyInt((string) ($vessel->cargo_limit ?? ''), 50);
                    $approvedRoutes[] = [
                        'id' => $vessel->code,
                        'route' => $vessel->route,
                        'port' => $vessel->port,
                        'fare' => $vesselType === 'Cargo Only' ? 'N/A' : (string) $vessel->fare,
                        'cargo_fee' => $vesselType === 'Passenger Only' ? 'N/A' : ('₱'.$vesselCargoFee.' / item'),
                        'type' => $vesselType,
                        'seats' => $vesselType === 'Cargo Only' ? 0 : ((int) ($vessel->seats ?? 40) ?: 40),
                        'cargo_capacity' => $vesselCargoCapacity,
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
            $reqType = $routeRequest->type ?: 'Passenger & Cargo';
            $requests[] = [
                'id' => $routeRequest->code,
                'business' => $routeRequest->business,
                'operator' => $routeRequest->operator,
                'lantsa' => $routeRequest->lantsa,
                'route' => $routeRequest->route,
                'port' => $routeRequest->port,
                'fare' => $routeRequest->fare,
                'cargo_fee' => $routeRequest->cargo_fee,
                'type' => $reqType,
                'seats' => $reqType === 'Cargo Only' ? 0 : (int) ($routeRequest->seats ?? 40),
                'cargo_capacity' => $reqType === 'Passenger Only' ? 0 : (int) ($routeRequest->cargo_capacity ?? 50),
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
        $type = $routeRequest->type ?: 'Passenger & Cargo';
        $fare = $type === 'Cargo Only'
            ? 0
            : Controller::parseCurrencyInt((string) $routeRequest->fare, Controller::PASSENGER_FARE);
        $cargoFee = $type === 'Passenger Only'
            ? 0
            : Controller::parseCurrencyInt((string) $routeRequest->cargo_fee, Controller::CARGO_FEE);
        $seats = $type === 'Cargo Only' ? 0 : ((int) $routeRequest->seats ?: 40);
        $cargoCapacity = $type === 'Passenger Only' ? 0 : max(1, (int) ($routeRequest->cargo_capacity ?: 50));
        $cargoLimit = $cargoCapacity.' items';

        DB::transaction(function () use ($routeRequest, $vesselCode, $normalizedRoute, $type, $seats, $cargoLimit, $fare, $cargoFee): void {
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
                    'cargo_fee' => $cargoFee,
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
        return array_map(
            fn ($v) => [$v['lantsa'], $v['route'], $v['status']],
            array_slice(self::lantsaRecords(), 0, 3)
        );
    }

    public static function dailyReport(): array
    {
        $allTrips = TripLifecycleService::tripScheduleRecords();
        $completedTripCount = collect($allTrips)->where('status', 'Completed')->count();
        $checkedInPassengerCount = collect(self::manifestRecords())->where('status', 'Checked in')->sum('passengers');
        $totalCargoCount = collect(self::cargoRecords())
            ->reject(fn ($c) => in_array($c['status'] ?? '', ['Cancelled', 'Failed'], true))
            ->sum('qty');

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
            $vesselType = $vessel->type ?: 'Passenger & Cargo';
            $vessels[] = [
                'id' => $vessel->code,
                'lantsa' => $vessel->lantsa,
                'operator' => $vessel->operator,
                'route' => $vessel->route,
                'port' => $vessel->port,
                'type' => $vesselType,
                'seats' => $vessel->seats,
                'cargo_limit' => $vessel->cargo_limit,
                'cargo_capacity' => $vesselType === 'Passenger Only' ? 0 : Controller::parseCurrencyInt((string) ($vessel->cargo_limit ?? ''), 50),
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
                $reqCargoCap = ($routeRequest['type'] ?? '') === 'Passenger Only' ? 0 : (int) ($routeRequest['cargo_capacity'] ?? 50);
                $vessels[] = [
                    'id' => $vesselCode,
                    'lantsa' => $routeRequest['lantsa'],
                    'operator' => $routeRequest['business'],
                    'route' => $routeRequest['route'],
                    'port' => $routeRequest['port'],
                    'type' => $routeRequest['type'],
                    'seats' => $routeRequest['seats'] ?? 40,
                    'cargo_limit' => $reqCargoCap.' items',
                    'cargo_capacity' => $reqCargoCap,
                    'fare' => $routeRequest['fare'],
                    'status' => $operatorStatus,
                ];
            }
        }

        return $vessels;
    }

    public static function manifestRecords(?string $vesselFilter = null, ?string $tripCodeFilter = null): array
    {
        $query = Manifest::whereNull('archived_at')->orderBy('id');
        if ($vesselFilter) {
            $query->forVessel($vesselFilter);
        }
        if ($tripCodeFilter) {
            $query->where('trip_code', $tripCodeFilter);
        }

        return array_reverse(self::formatManifestList($query->get()));
    }

    public static function waitlistRecords(?string $vesselFilter = null, ?string $tripCodeFilter = null): array
    {
        $query = Manifest::whereNull('archived_at')->where(function ($subQuery) {
            $subQuery->where('is_waitlist', true)
                ->orWhereIn('status', ['Waiting', 'Moved to seat']);
        })->orderBy('id');

        if ($vesselFilter) {
            $query->forVessel($vesselFilter);
        }
        if ($tripCodeFilter) {
            $query->where('trip_code', $tripCodeFilter);
        }

        return self::formatManifestList($query->get(), true);
    }

    public static function vesselBusinessMap(): array
    {
        $map = [];
        foreach (Lantsa::all(['lantsa', 'operator']) as $vessel) {
            $key = strtolower(trim((string) $vessel->lantsa));
            if ($key !== '' && trim((string) $vessel->operator) !== '') {
                $map[$key] = trim((string) $vessel->operator);
            }
        }
        foreach (User::where('role', 'operator')->get(['lantsa', 'business', 'name']) as $op) {
            $key = strtolower(trim((string) $op->lantsa));
            $biz = trim((string) ($op->business ?: $op->name));
            if ($key !== '' && $biz !== '') {
                $map[$key] = $biz;
            }
        }

        return $map;
    }

    public static function tripArrivalMap(): array
    {
        $map = [];
        foreach (Trip::all(['code', 'arrival']) as $trip) {
            if ($trip->code && trim((string) $trip->arrival) !== '') {
                $map[$trip->code] = trim((string) $trip->arrival);
            }
        }

        return $map;
    }

    public static function resolveArrivalTime(?string $tripCode, ?string $departure, array $arrivalMap = []): string
    {
        if ($tripCode && isset($arrivalMap[$tripCode]) && $arrivalMap[$tripCode] !== '') {
            return $arrivalMap[$tripCode];
        }
        $cleanDep = trim((string) $departure);
        if ($cleanDep !== '' && $cleanDep !== '—') {
            return TripLifecycleService::estimateArrivalTime($cleanDep);
        }

        return '';
    }

    /**
     * Format manifests with per-trip queue positions for Manifest and Waiting List views.
     *
     * @param  iterable<int, Manifest>  $manifests
     * @return array<int, array<string, mixed>>
     */
    private static function formatManifestList(iterable $manifests, bool $includeWaitlistId = false): array
    {
        $positionCounters = [];
        $records = [];
        $businessMap = self::vesselBusinessMap();
        $arrivalMap = self::tripArrivalMap();

        foreach ($manifests as $manifest) {
            $cargoDesc = $manifest->cargo_desc ?: ($manifest->cargo_qty > 0 ? $manifest->cargo_qty.' item(s)' : 'None');
            $position = null;
            if ($manifest->status !== 'Cancelled') {
                $bucket = ($manifest->trip_code ?: $manifest->route).'|'.$manifest->lantsa;
                $positionCounters[$bucket] = ($positionCounters[$bucket] ?? 0) + 1;
                $position = $positionCounters[$bucket];
            }
            $vesselKey = strtolower(trim((string) $manifest->lantsa));

            $item = [
                'ref' => $manifest->ref,
                'trip_code' => $manifest->trip_code,
                'position' => $position ?? '—',
                'name' => $manifest->name,
                'contact' => $manifest->contact,
                'route' => TripLifecycleService::normalizeRouteLabel($manifest->route),
                'departure' => $manifest->departure,
                'arrival' => self::resolveArrivalTime($manifest->trip_code, $manifest->departure, $arrivalMap),
                'date' => $manifest->date,
                'lantsa' => $manifest->lantsa,
                'business' => $businessMap[$vesselKey] ?? '',
                'passengers' => $manifest->passengers,
                'seat_number' => $manifest->seat_number,
                'cargo_qty' => $manifest->cargo_qty,
                'cargo_desc' => $cargoDesc,
                'total' => $manifest->total,
                'status' => $manifest->status,
            ];

            if ($includeWaitlistId) {
                $item['id'] = 'WL-'.$manifest->id;
            }

            $records[] = $item;
        }

        return $records;
    }

    public static function cargoRecords(?string $vesselFilter = null, ?string $tripCodeFilter = null): array
    {
        $query = Cargo::whereNull('archived_at')->latest();
        if ($vesselFilter) {
            $query->forVessel($vesselFilter);
        }
        if ($tripCodeFilter) {
            $query->where('trip_code', $tripCodeFilter);
        }

        $businessMap = self::vesselBusinessMap();
        $arrivalMap = self::tripArrivalMap();
        $records = [];
        foreach ($query->get() as $cargo) {
            $vesselKey = strtolower(trim((string) $cargo->lantsa));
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
                'arrival' => self::resolveArrivalTime($cargo->trip_code, $cargo->departure, $arrivalMap),
                'date' => $cargo->created_at ? $cargo->created_at->format('M d, Y') : date('M d, Y'),
                'lantsa' => $cargo->lantsa,
                'business' => $businessMap[$vesselKey] ?? '',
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
            ->whereNull('archived_at')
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

    public static function normalizeReportPeriod(?string $period): string { return ReportService::normalizePeriod($period); }

    public static function reportPeriodRange(string $period, ?string $anchorDate = null): array { return ReportService::periodRange($period, $anchorDate); }

    public static function emptyRevenueBreakdown(?string $period = null, ?string $anchorDate = null): array { return ReportService::emptyBreakdown($period, $anchorDate); }

    public static function operatorTripRevenueBreakdown(?string $vesselName = null, ?string $period = null, ?string $tripCodeFilter = null, ?string $anchorDate = null): array
    {
        return ReportService::operatorBreakdown($vesselName, $period, $tripCodeFilter, $anchorDate);
    }

    public static function adminOperationsReport(string $period = 'daily', ?string $vesselFilter = null, ?string $tripFilter = null, ?string $anchorDate = null): array
    {
        return ReportService::adminReport($period, $vesselFilter, $tripFilter, $anchorDate);
    }

    /**
     * Resolve the per-item cargo freight fee configured for a vessel & route, falling back to Controller::CARGO_FEE.
     */
    public static function resolveRouteCargoFee(?string $vesselName, ?string $routeName): int
    {
        $vesselKey = strtolower(trim((string) $vesselName));
        $normalizedRouteKey = strtolower(TripLifecycleService::normalizeRouteLabel((string) $routeName));

        if ($vesselKey !== '') {
            $vessels = Lantsa::whereRaw('LOWER(TRIM(lantsa)) = ?', [$vesselKey])->latest()->get();
            foreach ($vessels as $vessel) {
                $vesselRouteKey = strtolower(TripLifecycleService::normalizeRouteLabel((string) $vessel->route));
                if ($normalizedRouteKey === '' || $vesselRouteKey === $normalizedRouteKey) {
                    $fee = (int) ($vessel->cargo_fee ?? 0);
                    if ($fee > 0) {
                        return $fee;
                    }
                }
            }

            $requests = RouteRequest::whereRaw('LOWER(TRIM(lantsa)) = ?', [$vesselKey])
                ->where('status', 'Approved')
                ->where('operator_status', '!=', 'Deleted')
                ->latest()
                ->get();
            foreach ($requests as $req) {
                $reqRouteKey = strtolower(TripLifecycleService::normalizeRouteLabel((string) $req->route));
                if ($normalizedRouteKey === '' || $reqRouteKey === $normalizedRouteKey) {
                    if ($req->type !== 'Passenger Only') {
                        $parsed = Controller::parseCurrencyInt((string) $req->cargo_fee, 0);
                        if ($parsed > 0) {
                            return $parsed;
                        }
                    }
                }
            }
        }

        return Controller::CARGO_FEE;
    }
}
