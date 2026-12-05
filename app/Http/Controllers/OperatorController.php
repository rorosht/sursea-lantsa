<?php

namespace App\Http\Controllers;

use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use App\Models\Trip;
use App\Models\User;
use App\Services\CargoItemParser;
use App\Services\QrVerificationService;
use App\Services\TripLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class OperatorController extends Controller
{
    private function recordActivity(string $moduleName, string $actionText, string $detailText): void
    {
        self::appendSessionLog('operator_activity_log', [
            'time' => date('M d, Y h:i A'),
            'module' => $moduleName,
            'action' => $actionText,
            'detail' => $detailText,
        ]);
    }
    private function currentVessel(): string
    {
        $sessionVessel = session('user.lantsa');
        if ($sessionVessel !== null && $sessionVessel !== '') {
            return (string) $sessionVessel;
        }

        $currentUser = self::currentUser();
        if ($currentUser !== null && $currentUser->lantsa !== null) {
            return (string) $currentUser->lantsa;
        }

        return '';
    }

    private function extractDigitsAsInt(string $text, int $fallback): int
    {
        $numericText = preg_replace('/[^0-9.]/', '', $text) ?? '';
        $dotPos = strpos($numericText, '.');
        if ($dotPos !== false) {
            $numericText = substr($numericText, 0, $dotPos + 1).str_replace('.', '', substr($numericText, $dotPos + 1));
        }

        if ($numericText !== '' && is_numeric($numericText)) {
            $numericValue = (int) round((float) $numericText);
            if ($numericValue > 0) {
                return $numericValue;
            }
        }

        return $fallback;
    }

    public function dashboard()
    {
        return view('operator.dashboard', [
            'stats' => self::operatorStats(),
            'trips' => self::operatorLiveTrips(),
        ]);
    }

    public function module(Request $request, string $moduleName)
    {
        $vesselName = trim($this->currentVessel());
        $hasVessel = $vesselName !== '';
        $user = session('user', []);
        $businessName = $user['business'] ?? 'Operator Business';

        if ($moduleName === 'vessel-routes') {
            return view('operator.vessel-routes', [
                'user' => $user,
                'vesselName' => $hasVessel ? $vesselName : 'Assigned Vessel',
                'routes' => self::operatorRoutes(),
                'routeRequests' => self::pendingRouteRequests($hasVessel ? $vesselName : null, $businessName),
                'places' => self::places(),
            ]);
        }

        if ($moduleName === 'reports') {
            $period = self::normalizeReportPeriod($request->query('period', 'daily'));
            $range = \App\Services\PortalDataService::reportPeriodRange($period);
            $bounds = [$range['start'], $range['end']];

            $manifests = $hasVessel
                ? Manifest::forVessel($vesselName)->whereBetween('created_at', $bounds)->latest()->get()->map(fn ($m) => [
                    'ref' => $m->ref,
                    'name' => $m->name,
                    'contact' => $m->contact,
                    'route' => TripLifecycleService::normalizeRouteLabel($m->route),
                    'passengers' => $m->passengers,
                    'cargo_desc' => $m->cargo_desc ?: ($m->cargo_qty > 0 ? $m->cargo_qty.' item(s)' : 'No cargo'),
                    'total' => $m->total,
                    'status' => $m->status,
                ])->all()
                : [];

            $cargos = $hasVessel
                ? Cargo::forVessel($vesselName)->whereBetween('created_at', $bounds)->latest()->get()->map(fn ($c) => [
                    'ref' => $c->ref,
                    'sender' => $c->sender,
                    'sender_contact' => $c->sender_contact,
                    'receiver' => $c->receiver,
                    'route' => TripLifecycleService::normalizeRouteLabel($c->route),
                    'qty' => $c->qty,
                    'items' => $c->items,
                    'fee' => $c->fee ?? ($c->qty * self::CARGO_FEE),
                    'status' => $c->status,
                ])->all()
                : [];

            return view('operator.reports', [
                'period' => $period,
                'vesselName' => $hasVessel ? $vesselName : 'Assigned Vessel',
                'manifests' => $manifests,
                'cargos' => $cargos,
                'breakdown' => $hasVessel
                    ? self::operatorTripRevenueBreakdown($vesselName, $period)
                    : self::emptyRevenueBreakdown($period),
            ]);
        }

        $selectedTrip = trim((string) $request->query('trip', ''));
        $tripFilter = $selectedTrip !== '' ? $selectedTrip : null;
        $tripSchedules = $hasVessel ? self::tripScheduleRecords($vesselName) : [];

        $buildSeatMaps = static function () use ($hasVessel, $vesselName): array {
            if (! $hasVessel) {
                return [];
            }
            $maps = [];
            foreach (Trip::forVessel($vesselName)->latest()->get() as $tripModel) {
                $maps[$tripModel->code] = self::tripSeatMap($tripModel);
            }

            return $maps;
        };

        if ($moduleName === 'trip-schedule') {
            $seatMaps = $buildSeatMaps();
            $activeSeatTrip = $selectedTrip !== '' && isset($seatMaps[$selectedTrip])
                ? $selectedTrip
                : (array_key_first($seatMaps) ?? '');

            return view('operator.trip-schedule', [
                'trips' => $tripSchedules,
                'approvedRoutes' => $hasVessel ? self::operatorRoutes(true) : [],
                'seatMaps' => $seatMaps,
                'activeSeatTrip' => $activeSeatTrip,
                'activeSeatMap' => $activeSeatTrip !== '' ? ($seatMaps[$activeSeatTrip] ?? null) : null,
            ]);
        }

        return match ($moduleName) {
            'waiting-list' => view('operator.waiting-list', [
                'waitlist' => $hasVessel ? self::waitlistRecords($vesselName, $tripFilter) : [],
                'tripSchedules' => $tripSchedules,
                'selectedTrip' => $selectedTrip,
                'seatMaps' => $buildSeatMaps(),
            ]),
            'check-in' => view('operator.check-in', [
                'manifests' => $hasVessel ? self::manifestRecords($vesselName, $tripFilter) : [],
                'tripSchedules' => $tripSchedules,
                'selectedTrip' => $selectedTrip,
                'seatMaps' => $buildSeatMaps(),
            ]),
            'manifest' => view('operator.manifest', [
                'manifests' => $hasVessel ? self::manifestRecords($vesselName, $tripFilter) : [],
                'tripSchedules' => $tripSchedules,
                'selectedTrip' => $selectedTrip,
            ]),
            'cargo' => view('operator.cargo', [
                'cargos' => $hasVessel ? self::cargoRecords($vesselName, $tripFilter) : [],
                'tripSchedules' => $tripSchedules,
                'selectedTrip' => $selectedTrip,
            ]),
            'notifications' => view('panel.notifications'),
            'profile' => view('operator.profile'),
            default => abort(404),
        };
    }

    // ---------- MY VESSEL & ROUTES ACTIONS ----------

    public function routeRequestStore(Request $request)
    {
        $formData = $request->validate([
            'origin' => 'required_without:route|nullable|string|max:60',
            'destination' => 'required_without:route|nullable|string|max:60',
            'route' => 'required_without_all:origin,destination|nullable|string|max:100',
            'port' => 'required|string|max:100',
            'fare' => 'required|string|max:30',
            'cargo_fee' => 'required|string|max:40',
            'type' => 'required|in:Passenger & Cargo,Passenger Only,Cargo Only',
            'notes' => 'nullable|string|max:200',
        ]);

        $origin = trim((string) ($formData['origin'] ?? ''));
        $destination = trim((string) ($formData['destination'] ?? ''));

        if ($origin !== '' && $destination !== '') {
            if (strcasecmp($origin, $destination) === 0) {
                return redirect()->route('operator.module', 'vessel-routes')
                    ->withErrors(['destination' => 'Origin and destination must be different locations.'])
                    ->withInput();
            }
            $normalizedRoute = $origin.' → '.$destination;
        } else {
            [$parsedOrigin, $parsedDestination] = self::parseRouteEndpoints($formData['route'] ?? '', $formData['port'] ?? null);
            $normalizedRoute = $parsedOrigin.' → '.$parsedDestination;
        }

        $loggedInUser = $request->session()->get('user', []);
        $businessName = $loggedInUser['business'] ?? 'Operator Business';
        $operatorName = $loggedInUser['name'] ?? 'Operator';
        $vesselName = $loggedInUser['lantsa'] ?? 'Lantsa';

        $nextRequestNumber = RouteRequest::count() + 1;
        do {
            $requestCode = sprintf('RR-2026-%02d', $nextRequestNumber++);
        } while (RouteRequest::where('code', $requestCode)->exists());

        $seatLimit = $formData['type'] === 'Cargo Only'
            ? 0
            : (int) ($loggedInUser['seats'] ?? 40);

        RouteRequest::create([
            'code' => $requestCode,
            'user_id' => $loggedInUser['id'] ?? null,
            'business' => $businessName,
            'operator' => $operatorName,
            'lantsa' => $vesselName,
            'route' => $normalizedRoute,
            'port' => $formData['port'],
            'fare' => $formData['fare'],
            'cargo_fee' => $formData['cargo_fee'],
            'type' => $formData['type'],
            'seats' => $seatLimit,
            'notes' => $formData['notes'] ?? '',
            'status' => 'Pending',
            'operator_status' => 'Active',
        ]);

        $this->recordActivity('Vessel & Routes', 'Submitted route approval request', $requestCode.' ('.$normalizedRoute.')');

        return redirect()->route('operator.module', 'vessel-routes')
            ->with('status', 'Route approval request ('.$requestCode.': '.$normalizedRoute.') submitted to the administrator.');
    }

    public function routeUpdate(Request $request)
    {
        $formData = $request->validate([
            'id' => 'required|string',
            'origin' => 'required_without:route|nullable|string|max:60',
            'destination' => 'required_without:route|nullable|string|max:60',
            'route' => 'required_without_all:origin,destination|nullable|string|max:100',
            'port' => 'required|string|max:100',
            'fare' => 'required|string|max:30',
            'cargo_fee' => 'required|string|max:40',
            'type' => 'required|in:Passenger & Cargo,Passenger Only,Cargo Only',
            'status' => 'required|in:Active,Not Available',
        ]);

        $origin = trim((string) ($formData['origin'] ?? ''));
        $destination = trim((string) ($formData['destination'] ?? ''));

        if ($origin !== '' && $destination !== '') {
            if (strcasecmp($origin, $destination) === 0) {
                return redirect()->route('operator.module', 'vessel-routes')
                    ->withErrors(['destination' => 'Origin and destination must be different locations.'])
                    ->withInput();
            }
            $normalizedRoute = $origin.' → '.$destination;
        } else {
            [$parsedOrigin, $parsedDestination] = self::parseRouteEndpoints($formData['route'] ?? '', $formData['port'] ?? null);
            $normalizedRoute = $parsedOrigin.' → '.$parsedDestination;
        }

        $vesselName = $this->currentVessel();
        $routeRequest = RouteRequest::where('code', $formData['id'])
            ->where('lantsa', $vesselName)
            ->first();

        $updated = false;
        if ($routeRequest) {
            if ($routeRequest->operator_status === 'Suspended') {
                return redirect()->route('operator.module', 'vessel-routes')
                    ->withErrors(['route' => 'This route has been suspended by the administrator and cannot be modified.']);
            }
            if ($routeRequest->operator_status === 'Deleted') {
                return redirect()->route('operator.module', 'vessel-routes')
                    ->withErrors(['route' => 'Deleted routes cannot be reactivated. Please submit a new route request.']);
            }

            $routeRequest->update([
                'route' => $normalizedRoute,
                'port' => $formData['port'],
                'fare' => $formData['fare'],
                'cargo_fee' => $formData['cargo_fee'],
                'type' => $formData['type'],
                'seats' => $formData['type'] === 'Cargo Only' ? 0 : ($routeRequest->seats ?: 40),
                'operator_status' => $formData['status'],
            ]);
            $updated = true;
        } else {
            $lantsaRecord = Lantsa::where('code', $formData['id'])
                ->where('lantsa', $vesselName)
                ->first();

            if ($lantsaRecord) {
                if ($lantsaRecord->status === 'Suspended') {
                    return redirect()->route('operator.module', 'vessel-routes')
                        ->withErrors(['route' => 'This route has been suspended by the administrator and cannot be modified.']);
                }

                $numericFare = $this->extractDigitsAsInt((string) $formData['fare'], self::PASSENGER_FARE);
                $lantsaRecord->update([
                    'route' => $normalizedRoute,
                    'port' => $formData['port'],
                    'fare' => $numericFare,
                    'type' => $formData['type'],
                    'seats' => $formData['type'] === 'Cargo Only' ? 0 : ($lantsaRecord->seats ?: 40),
                    'status' => $formData['status'],
                ]);
                $updated = true;
            }
        }

        if (! $updated) {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['route' => 'Route '.$formData['id'].' could not be found for your vessel.']);
        }

        $this->recordActivity('Vessel & Routes', 'Updated route details', $formData['id'].' ('.$normalizedRoute.')');

        return redirect()->route('operator.module', 'vessel-routes')
            ->with('status', 'Route '.$normalizedRoute.' updated.');
    }

    public function routeDelete(string $requestCode)
    {
        $vesselName = $this->currentVessel();
        $routeRequest = RouteRequest::where('code', $requestCode)
            ->where('lantsa', $vesselName)
            ->first();

        if ($routeRequest) {
            if ($routeRequest->operator_status === 'Suspended') {
                return redirect()->route('operator.module', 'vessel-routes')
                    ->withErrors(['route' => 'Suspended routes cannot be deleted. Contact the port administrator.']);
            }
            $routeRequest->operator_status = 'Deleted';
            if ($routeRequest->status === 'Pending') {
                $routeRequest->status = 'Cancelled';
            }
            $routeRequest->save();

            return redirect()->route('operator.module', 'vessel-routes')
                ->with('status', 'Route removed from your active routes list.');
        }

        $lantsaRecord = Lantsa::where('code', $requestCode)
            ->where('lantsa', $vesselName)
            ->first();

        if (! $lantsaRecord) {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['route' => 'Route '.$requestCode.' could not be found for your vessel.']);
        }

        if ($lantsaRecord->status === 'Suspended') {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['route' => 'Suspended routes cannot be deleted. Contact the port administrator.']);
        }

        $lantsaRecord->delete();

        return redirect()->route('operator.module', 'vessel-routes')
            ->with('status', 'Route removed from your active routes list.');
    }

    // ---------- TRIP SCHEDULE ACTIONS ----------

    public function tripStore(Request $request)
    {
        $formData = $request->validate([
            'route' => 'required|string',
            'departure' => ['required', 'string', 'max:30', 'regex:/^(0?[1-9]|1[0-2]):[0-5]\d\s?(AM|PM)$/i'],
            'arrival' => ['nullable', 'string', 'max:30', 'regex:/^(0?[1-9]|1[0-2]):[0-5]\d\s?(AM|PM)$/i'],
            'capacity' => 'nullable|integer|min:0|max:200',
            'left_rows' => 'nullable|integer|min:1|max:20',
            'left_cols' => 'nullable|integer|min:1|max:10',
            'right_rows' => 'nullable|integer|min:1|max:20',
            'right_cols' => 'nullable|integer|min:1|max:10',
            'status' => 'nullable|in:Available,Almost Full,Full,Cargo Only,Boarding,On Going,Scheduled,Completed,Cancelled,Not Available',
        ], [
            'departure.regex' => 'Departure time must be in valid format (e.g. 08:30 AM).',
            'arrival.regex' => 'Arrival time must be in valid format (e.g. 10:00 AM).',
        ]);

        $routeParts = explode('|', $formData['route']);
        $routeName = $routeParts[0];
        $portName = 'Surigao City Port';
        if (isset($routeParts[1])) {
            $portName = $routeParts[1];
        }

        $matchedApprovedRoute = null;
        foreach (self::operatorRoutes(true) as $approvedRoute) {
            if ($approvedRoute['route'] === $routeName) {
                $matchedApprovedRoute = $approvedRoute;
                break;
            }
        }
        if ($matchedApprovedRoute === null) {
            return redirect()->route('operator.module', 'trip-schedule')
                ->withErrors(['route' => 'Please select an active route that has been approved by the administrator.'])
                ->withInput();
        }

        $isCargoOnlyRoute = ($matchedApprovedRoute['type'] ?? '') === 'Cargo Only';
        $seatCapacity = $isCargoOnlyRoute ? 0 : (int) ($formData['capacity'] ?? 40);
        $tripStatus = $formData['status'] ?? ($seatCapacity === 0 ? 'Cargo Only' : 'Available');

        if ($seatCapacity === 0) {
            $seatsLeftLabel = $tripStatus === 'Not Available' ? 'Not Available' : 'Cargo Only';
            if (! in_array($tripStatus, self::CLOSED_TRIP_STATUSES, true) && $tripStatus !== 'Boarding') {
                $tripStatus = 'Cargo Only';
            }
        } elseif ($tripStatus === 'Not Available') {
            $seatsLeftLabel = 'Not Available';
        } elseif ($tripStatus === 'Full') {
            $seatsLeftLabel = 'Full';
        } else {
            $seatsLeftLabel = $seatCapacity.' left';
        }

        $loggedInUser = $request->session()->get('user', []);
        $vesselName = 'Lantsa';
        if (isset($loggedInUser['lantsa'])) {
            $vesselName = $loggedInUser['lantsa'];
        }
        $businessName = 'Operator Business';
        if (isset($loggedInUser['business'])) {
            $businessName = $loggedInUser['business'];
        }

        $nextTripNumber = Trip::count() + 300;
        do {
            $tripCode = 'TS-'.$nextTripNumber++;
        } while (Trip::where('code', $tripCode)->exists());

        $arrivalTime = ! empty($formData['arrival'])
            ? strtoupper(trim((string) $formData['arrival']))
            : self::estimateArrivalTime($formData['departure']);

        $leftRows = (int) ($formData['left_rows'] ?? 5);
        $leftCols = (int) ($formData['left_cols'] ?? 4);
        $rightRows = (int) ($formData['right_rows'] ?? 5);
        $rightCols = (int) ($formData['right_cols'] ?? 4);

        Trip::create([
            'code' => $tripCode,
            'departure' => $formData['departure'],
            'arrival' => $arrivalTime,
            'date' => date('M d, Y'),
            'route' => $routeName,
            'port' => $portName,
            'lantsa' => $vesselName,
            'operator' => $businessName,
            'capacity' => $seatCapacity,
            'left_rows' => $leftRows,
            'left_cols' => $leftCols,
            'right_rows' => $rightRows,
            'right_cols' => $rightCols,
            'reserved' => 0,
            'seats_left' => $seatsLeftLabel,
            'cargo_count' => 0,
            'status' => $tripStatus,
            'op_status' => $tripStatus,
        ]);

        $this->recordActivity('Trip Schedule', 'Scheduled new crossing', $tripCode.' ('.$routeName.' · '.$formData['departure'].')');

        return redirect()->route('operator.module', 'trip-schedule')
            ->with('status', 'Added crossing '.$routeName.' at '.$formData['departure'].' ('.$seatCapacity.' seats, '.$tripStatus.') for '.$vesselName.'.');
    }

    public function tripUpdate(Request $request)
    {
        $formData = $request->validate([
            'id' => 'required|string',
            'route' => 'required|string|max:100',
            'port' => 'required|string|max:100',
            'departure' => ['required', 'string', 'max:30', 'regex:/^(0?[1-9]|1[0-2]):[0-5]\d\s?(AM|PM)$/i'],
            'arrival' => ['nullable', 'string', 'max:30', 'regex:/^(0?[1-9]|1[0-2]):[0-5]\d\s?(AM|PM)$/i'],
            'capacity' => 'required|integer|min:0|max:200',
            'reserved' => 'required|integer|min:0|max:200',
            'status' => 'required|in:Available,Almost Full,Full,Cargo Only,Boarding,On Going,Scheduled,Completed,Cancelled,Not Available',
        ], [
            'departure.regex' => 'Departure time must be in valid format (e.g. 08:30 AM).',
            'arrival.regex' => 'Arrival time must be in valid format (e.g. 10:00 AM).',
        ]);

        $trip = Trip::where('code', $formData['id'])
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $trip) {
            return redirect()->route('operator.module', 'trip-schedule')
                ->withErrors(['trip' => 'Trip '.$formData['id'].' could not be found for your vessel.']);
        }

        if ($formData['route'] !== $trip->route) {
            $isApprovedRoute = false;
            foreach (self::operatorRoutes(true) as $approvedRoute) {
                if ($approvedRoute['route'] === $formData['route']) {
                    $isApprovedRoute = true;
                    break;
                }
            }
            if (! $isApprovedRoute) {
                return redirect()->route('operator.module', 'trip-schedule')
                    ->withErrors(['route' => 'Please select an active route that has been approved by the administrator.'])
                    ->withInput();
            }
        }

        $seatCapacity = (int) $formData['capacity'];
        $activeBookedSeats = (int) Manifest::where('trip_code', $trip->code)
            ->whereNotIn('status', ['Cancelled', 'Waiting'])
            ->sum('passengers');

        if ($seatCapacity < $activeBookedSeats) {
            return redirect()->route('operator.module', 'trip-schedule')
                ->withErrors(['capacity' => 'Cannot reduce seat capacity to '.$seatCapacity.' while '.$activeBookedSeats.' active passenger seat(s) are booked on this crossing.'])
                ->withInput();
        }

        $reservedSeats = $seatCapacity === 0 ? 0 : min($seatCapacity, (int) $formData['reserved']);
        $remainingSeats = max(0, $seatCapacity - $reservedSeats);

        $tripStatus = $formData['status'];
        if ($tripStatus === 'Not Available') {
            $seatsLeftLabel = 'Not Available';
        } elseif ($seatCapacity === 0) {
            $seatsLeftLabel = 'Cargo Only';
            if (! in_array($tripStatus, self::CLOSED_TRIP_STATUSES, true) && $tripStatus !== 'Boarding') {
                $tripStatus = 'Cargo Only';
            }
        } elseif ($remainingSeats === 0) {
            $seatsLeftLabel = 'Full';
            if (in_array($tripStatus, ['Available', 'Almost Full', 'Scheduled'], true)) {
                $tripStatus = 'Full';
            }
        } else {
            $seatsLeftLabel = $remainingSeats.' left';
        }

        $arrivalTime = ! empty($formData['arrival'])
            ? strtoupper(trim((string) $formData['arrival']))
            : ($trip->arrival ?: self::estimateArrivalTime($formData['departure']));

        $trip->update([
            'route' => $formData['route'],
            'port' => $formData['port'],
            'departure' => $formData['departure'],
            'arrival' => $arrivalTime,
            'capacity' => $seatCapacity,
            'reserved' => $reservedSeats,
            'seats_left' => $seatsLeftLabel,
            'status' => $tripStatus,
            'op_status' => $tripStatus,
        ]);

        Manifest::where('trip_code', $trip->code)
            ->where('status', '!=', 'Cancelled')
            ->update([
                'route' => $formData['route'],
                'departure' => $formData['departure'],
            ]);
        Cargo::where('trip_code', $trip->code)
            ->where('status', '!=', 'Cancelled')
            ->update([
                'route' => $formData['route'],
                'departure' => $formData['departure'],
            ]);

        $linkedRefs = array_merge(
            Manifest::where('trip_code', $trip->code)->where('status', '!=', 'Cancelled')->pluck('ref')->all(),
            Cargo::where('trip_code', $trip->code)->where('status', '!=', 'Cancelled')->pluck('ref')->all()
        );
        if (! empty($linkedRefs)) {
            PassengerTransaction::whereIn('ref', $linkedRefs)
                ->update(['route' => $formData['route']]);
        }

        self::releaseManifestsForClosedTrip($trip);
        $this->recordActivity('Trip Schedule', 'Updated crossing details', $trip->code.' ('.$tripStatus.')');

        return redirect()->route('operator.module', 'trip-schedule')
            ->with('status', 'Trip '.$formData['id'].' updated ('.$formData['route'].' · '.$formData['departure'].').');
    }

    public function tripStatus(Request $request, string $tripCode)
    {
        $formData = $request->validate([
            'status' => 'required|in:Available,Almost Full,Full,Cargo Only,Boarding,On Going,Scheduled,Completed,Cancelled,Not Available',
        ]);

        $trip = Trip::where('code', $tripCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $trip) {
            return redirect()->route('operator.module', 'trip-schedule')
                ->withErrors(['trip' => 'Trip '.$tripCode.' could not be found for your vessel.']);
        }

        $remainingSeats = max(0, (int) $trip->capacity - (int) $trip->reserved);
        $trip->status = $formData['status'];
        $trip->op_status = $formData['status'];
        if ($formData['status'] === 'Not Available') {
            $trip->seats_left = 'Not Available';
        } elseif ((int) $trip->capacity === 0) {
            $trip->seats_left = 'Cargo Only';
        } elseif ($remainingSeats === 0) {
            $trip->seats_left = 'Full';
        } else {
            $trip->seats_left = $remainingSeats.' left';
        }
        $trip->save();

        self::releaseManifestsForClosedTrip($trip);
        $this->recordActivity('Trip Schedule', 'Updated trip status to '.$formData['status'], $tripCode);

        return redirect()->route('operator.module', 'trip-schedule')
            ->with('status', 'Trip status updated to '.$formData['status'].'.');
    }

    public function tripSeatLayout(Request $request, string $tripCode)
    {
        $formData = $request->validate([
            'left_rows' => 'required|integer|min:1|max:20',
            'left_cols' => 'required|integer|min:1|max:10',
            'right_rows' => 'required|integer|min:1|max:20',
            'right_cols' => 'required|integer|min:1|max:10',
        ]);

        $trip = Trip::where('code', $tripCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $trip) {
            return redirect()->route('operator.module', 'trip-schedule')
                ->withErrors(['trip' => 'Trip '.$tripCode.' could not be found for your vessel.']);
        }

        if ($trip->isTerminallyClosed() || (int) $trip->capacity === 0) {
            return redirect()->route('operator.module', ['module' => 'trip-schedule', 'trip' => $trip->code])
                ->withErrors(['seat_layout' => 'Cannot update seat layout for a '.$trip->status.' or Cargo Only trip.']);
        }

        $leftRows = (int) $formData['left_rows'];
        $leftCols = (int) $formData['left_cols'];
        $rightRows = (int) $formData['right_rows'];
        $rightCols = (int) $formData['right_cols'];
        $newCapacity = ($leftRows * $leftCols) + ($rightRows * $rightCols);

        if ($newCapacity > 200) {
            return redirect()->route('operator.module', ['module' => 'trip-schedule', 'trip' => $trip->code])
                ->withErrors(['seat_layout' => 'Total seat capacity ('.$newCapacity.') cannot exceed 200 seats.']);
        }

        $activeBookedSeats = (int) Manifest::where('trip_code', $trip->code)
            ->whereNotIn('status', ['Cancelled', 'Waiting'])
            ->sum('passengers');

        if ($newCapacity < $activeBookedSeats) {
            return redirect()->route('operator.module', ['module' => 'trip-schedule', 'trip' => $trip->code])
                ->withErrors(['seat_layout' => 'Cannot set seat layout to '.$newCapacity.' seats while '.$activeBookedSeats.' active seat(s) are already booked.']);
        }

        $remainingSeats = max(0, $newCapacity - (int) $trip->reserved);
        $derivedStatus = $remainingSeats === 0
            ? 'Full'
            : ($remainingSeats <= 5 ? 'Almost Full' : 'Available');

        $newStatus = in_array($trip->status, ['Available', 'Almost Full', 'Full', 'Scheduled'], true)
            ? $derivedStatus
            : $trip->status;
        $newOpStatus = in_array($trip->op_status, ['Available', 'Almost Full', 'Full', 'Scheduled'], true)
            ? $derivedStatus
            : $trip->op_status;

        $trip->update([
            'left_rows' => $leftRows,
            'left_cols' => $leftCols,
            'right_rows' => $rightRows,
            'right_cols' => $rightCols,
            'capacity' => $newCapacity,
            'seats_left' => $remainingSeats === 0 ? 'Full' : $remainingSeats.' left',
            'status' => $newStatus,
            'op_status' => $newOpStatus,
        ]);

        $this->recordActivity('Trip Schedule', 'Updated seat layout', $tripCode.' (L '.$leftRows.'×'.$leftCols.' · R '.$rightRows.'×'.$rightCols.' = '.$newCapacity.' seats)');

        return redirect()->route('operator.module', ['module' => 'trip-schedule', 'trip' => $trip->code])
            ->with('status', 'Seat layout updated for '.$tripCode.': Left '.$leftRows.'×'.$leftCols.', Right '.$rightRows.'×'.$rightCols.' ('.$newCapacity.' total seats).');
    }

    public function seatAssign(Request $request)
    {
        $formData = $request->validate([
            'ref' => 'required|string|max:40',
            'seat_number' => 'nullable|string|max:120',
        ]);

        $vesselName = $this->currentVessel();
        $assignError = null;
        $assignedLabel = null;
        $passengerName = '';

        DB::transaction(function () use ($formData, $vesselName, &$assignError, &$assignedLabel, &$passengerName): void {
            $manifest = Manifest::where('ref', $formData['ref'])
                ->where('lantsa', $vesselName)
                ->lockForUpdate()
                ->first();

            if (! $manifest) {
                $assignError = 'Booking '.$formData['ref'].' could not be found for your vessel.';

                return;
            }

            $check = \App\Services\PortalDataService::validateSeatAssignment($manifest, $formData['seat_number'] ?? null);
            if (! $check['ok']) {
                $assignError = $check['error'];

                return;
            }

            $manifest->seat_number = $check['seat'];
            $manifest->save();
            $assignedLabel = $manifest->seat_number;
            $passengerName = $manifest->name;
        });

        if ($assignError !== null) {
            return redirect()->back()->withErrors(['seat_number' => $assignError]);
        }

        $this->recordActivity('Seat Assignment', 'Assigned seat '.($assignedLabel ?: 'None'), $formData['ref']);

        return redirect()->back()
            ->with('status', 'Seat '.($assignedLabel ?: 'cleared').' updated for '.$passengerName.' ('.$formData['ref'].').');
    }

    public function tripDelete(string $tripCode)
    {
        $trip = Trip::where('code', $tripCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $trip) {
            return redirect()->route('operator.module', 'trip-schedule')
                ->withErrors(['trip' => 'Trip '.$tripCode.' could not be found for your vessel.']);
        }

        self::releaseManifestsForClosedTrip($trip, true);
        $trip->delete();
        $this->recordActivity('Trip Schedule', 'Deleted trip', $tripCode);

        return redirect()->route('operator.module', 'trip-schedule')
            ->with('status', 'Trip '.$tripCode.' deleted from schedule.');
    }

    // ---------- WAITING LIST ACTIONS ----------

    public function waitlistPromote(Request $request, string $referenceCode)
    {
        $requestedSeat = strtoupper(trim((string) $request->input('seat_number', '')));
        $vesselName = $this->currentVessel();
        $failureError = null;

        DB::transaction(function () use ($referenceCode, $vesselName, $requestedSeat, &$failureError) {
            $manifest = Manifest::where('ref', $referenceCode)
                ->where('lantsa', $vesselName)
                ->lockForUpdate()
                ->first();

            if (! $manifest) {
                $failureError = 'Waiting list entry '.$referenceCode.' could not be found.';

                return;
            }

            if ($manifest->status !== 'Waiting') {
                $failureError = 'Only entries with Waiting status can be promoted to a seat.';

                return;
            }

            $tripModel = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
            if ($tripModel) {
                $tripModel = Trip::where('id', $tripModel->id)->lockForUpdate()->first();
                if ($tripModel) {
                    if (
                        in_array($tripModel->status, self::CLOSED_TRIP_STATUSES, true)
                        || in_array($tripModel->op_status, self::CLOSED_TRIP_STATUSES, true)
                    ) {
                        $failureError = 'Cannot promote waiting list passenger because the trip is already '.$tripModel->status.'.';

                        return;
                    }

                    $remainingSeats = max(0, (int) $tripModel->capacity - (int) $tripModel->reserved);
                    if ($remainingSeats < (int) $manifest->passengers) {
                        $failureError = 'Not enough available seats on '.$tripModel->code.' to promote '.$referenceCode.' ('.$remainingSeats.' left, '.$manifest->passengers.' needed).';

                        return;
                    }

                    self::adjustTripReservedSeats($tripModel, (int) $manifest->passengers);
                }
            }

            if ($requestedSeat !== '') {
                $seatCheck = \App\Services\PortalDataService::validateSeatAssignment($manifest, $requestedSeat, $tripModel);
                if (! $seatCheck['ok']) {
                    $failureError = $seatCheck['error'];

                    return;
                }
                $manifest->seat_number = $seatCheck['seat'];
            }
            $manifest->status = 'Moved to seat';
            $manifest->save();

            PassengerTransaction::where('ref', $referenceCode)
                ->update(['status' => 'Moved to seat']);
        });

        if ($failureError !== null) {
            return redirect()->route('operator.module', 'waiting-list')
                ->withErrors(['waitlist' => $failureError]);
        }

        $this->recordActivity('Waiting List', 'Promoted passenger to confirmed seat', $referenceCode);

        return redirect()->route('operator.module', 'waiting-list')
            ->with('status', 'Passenger '.$referenceCode.' moved from waiting list to a confirmed seat and notified.');
    }

    public function waitlistDelete(string $referenceCode)
    {
        $manifest = Manifest::where('ref', $referenceCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $manifest) {
            return redirect()->route('operator.module', 'waiting-list')
                ->withErrors(['waitlist' => 'Waiting list entry '.$referenceCode.' could not be found.']);
        }

        if (self::manifestOccupiesSeats($manifest)) {
            $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
            self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
        }
        $manifest->delete();

        PassengerTransaction::where('ref', $referenceCode)
            ->update(['status' => 'Cancelled']);

        return redirect()->route('operator.module', 'waiting-list')
            ->with('status', 'Waiting list entry '.$referenceCode.' removed.');
    }

    // ---------- CHECK-IN & QR TICKET VERIFICATION ----------

    public function checkinLookup(Request $request)
    {
        return response()->json(
            QrVerificationService::lookup((string) $request->query('ref', ''), $this->currentVessel())
        );
    }

    public function checkinVerify(Request $request)
    {
        $formData = $request->validate([
            'ref' => 'required|string|max:40',
            'ticket_type' => 'nullable|in:auto,passenger,waitlist,cargo',
            'seat_number' => 'nullable|string|max:120',
            'simulated' => 'nullable|in:0,1',
            'sim_name' => 'nullable|string|max:100',
            'sim_receiver' => 'nullable|string|max:100',
            'sim_route' => 'nullable|string|max:120',
            'sim_passengers' => 'nullable|integer|min:1|max:20',
            'sim_cargo_qty' => 'nullable|integer|min:0|max:99',
            'sim_items' => 'nullable|string|max:150',
        ]);

        $result = QrVerificationService::verify(
            $formData,
            $this->currentVessel(),
            fn (string $mod, string $act, string $det) => $this->recordActivity($mod, $act, $det)
        );

        $targetModule = $result['target'] === 'cargo' ? 'cargo' : 'check-in';
        if (! $result['ok']) {
            return redirect()->route('operator.module', $targetModule)
                ->withErrors(['ref' => $result['error']]);
        }

        return redirect()->route('operator.module', $targetModule)
            ->with('status', $result['status']);
    }

    public function checkinDelete(string $referenceCode)
    {
        $manifest = Manifest::where('ref', $referenceCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $manifest) {
            return redirect()->route('operator.module', 'check-in')
                ->withErrors(['ref' => 'Reservation '.$referenceCode.' could not be found.']);
        }

        if (self::manifestOccupiesSeats($manifest)) {
            $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
            self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
        }
        $manifest->delete();

        PassengerTransaction::where('ref', $referenceCode)
            ->update(['status' => 'Cancelled']);

        return redirect()->route('operator.module', 'check-in')
            ->with('status', 'Reservation '.$referenceCode.' removed from check-in list.');
    }

    public function manifestExport()
    {
        $vesselName = trim($this->currentVessel());
        $manifests = $vesselName !== '' ? self::manifestRecords($vesselName) : [];
        $csvRows = [['Reference Code', 'Passenger Name', 'Contact', 'Route', 'Departure', 'Passengers', 'Cargo', 'Total Paid (PHP)', 'Status']];

        foreach ($manifests as $manifest) {
            $csvRows[] = [
                $manifest['ref'],
                $manifest['name'],
                $manifest['contact'],
                TripLifecycleService::normalizeRouteLabel($manifest['route']),
                $manifest['departure'],
                $manifest['passengers'],
                $manifest['cargo_desc'] ?? 'None',
                number_format((float) $manifest['total'], 2, '.', ''),
                $manifest['status'],
            ];
        }

        return self::csvDownload('operator-manifest.csv', $csvRows, [
            'Report' => 'SURSEA Operator Passenger Manifest',
            'Vessel' => $vesselName !== '' ? $vesselName : 'Assigned Vessel',
            'Generated' => date('M d, Y h:i A'),
            'Total Records' => (string) count($manifests),
        ]);
    }

    // ---------- CARGO ACTIONS ----------

    public function cargoStore(Request $request)
    {
        $request->merge([
            'sender_contact' => self::normalizePhoneNumber($request->input('sender_contact')),
            'receiver_contact' => self::normalizePhoneNumber($request->input('receiver_contact')),
        ]);

        $formData = $request->validate([
            'sender' => 'required|string|max:100',
            'sender_contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'receiver' => 'required|string|max:100',
            'receiver_contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'route' => 'nullable|string|max:100',
            'fee' => 'nullable|integer|min:0|max:10000000',
            'cargo_name' => 'nullable|array|max:20',
            'cargo_name.*' => 'nullable|string|max:80',
            'cargo_qty' => 'nullable|array|max:20',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
            'items' => 'nullable|string|max:255',
            'qty' => 'nullable|integer|min:1|max:9999',
        ], self::phPhoneMessages(['sender_contact', 'receiver_contact']));

        $parsedCargo = CargoItemParser::parse($formData);
        if ($parsedCargo['error'] !== null) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo_name' => $parsedCargo['error']])
                ->withInput();
        }
        $itemsDescription = $parsedCargo['items'];
        $totalQuantity = $parsedCargo['qty'];

        $cargoFee = (array_key_exists('fee', $formData) && $formData['fee'] !== null && $formData['fee'] !== '')
            ? (int) $formData['fee']
            : ($totalQuantity * self::CARGO_FEE);

        $vesselName = $this->currentVessel() ?: $request->session()->get('user.lantsa', 'Lantsa');
        $routeName = (isset($formData['route']) && $formData['route'] !== '') ? $formData['route'] : 'Surigao City → Dinagat';

        $referenceCode = self::generateReferenceCode(Cargo::class, self::CARGO_TICKET_PREFIX);
        $trip = TripLifecycleService::findOpenOrLatestTrip($vesselName, $routeName);
        if ($trip && $trip->isClosed()) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'The selected route trip is already '.$trip->status.' and cannot accept new cargo.'])
                ->withInput();
        }
        $tripCode = null;
        $tripDeparture = '12:00 PM';
        if ($trip !== null) {
            $tripCode = $trip->code;
            $tripDeparture = $trip->departure;
        }

        Cargo::create([
            'ref' => $referenceCode,
            'user_id' => null,
            'trip_code' => $tripCode,
            'sender' => $formData['sender'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => $itemsDescription,
            'qty' => $totalQuantity,
            'route' => $routeName,
            'departure' => $tripDeparture,
            'lantsa' => $vesselName,
            'fee' => $cargoFee,
            'status' => 'Pending',
        ]);

        self::adjustTripCargoCount($trip, $totalQuantity);

        $this->recordActivity('Cargo', 'Recorded new cargo', $referenceCode.' (₱'.$cargoFee.')');

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' ('.$itemsDescription.' · ₱'.$cargoFee.') recorded for '.$vesselName.'.');
    }

    public function cargoAmount(Request $request)
    {
        $formData = $request->validate([
            'ref' => 'required|string',
            'fee' => 'required|integer|min:0|max:10000000',
        ]);

        $cargo = Cargo::where('ref', $formData['ref'])
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $cargo) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$formData['ref'].' could not be found for your vessel.']);
        }

        if ($cargo->status === 'Cancelled') {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cancelled cargo '.$cargo->ref.' cannot have its amount updated.']);
        }

        $cargo->fee = (int) $formData['fee'];
        $cargo->save();

        PassengerTransaction::where('ref', $cargo->ref)
            ->update(['total' => (int) $formData['fee']]);

        $this->recordActivity('Cargo', 'Updated cargo amount', $cargo->ref.' (₱'.(int) $formData['fee'].')');

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$formData['ref'].' total amount set to ₱'.number_format((int) $formData['fee']).'.');
    }

    public function cargoUpdate(Request $request)
    {
        $request->merge([
            'sender_contact' => self::normalizePhoneNumber($request->input('sender_contact')),
            'receiver_contact' => self::normalizePhoneNumber($request->input('receiver_contact')),
        ]);

        $formData = $request->validate([
            'ref' => 'required|string',
            'sender' => 'required|string|max:100',
            'sender_contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'receiver' => 'required|string|max:100',
            'receiver_contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'cargo_name' => 'nullable|array|max:20',
            'cargo_name.*' => 'nullable|string|max:80',
            'cargo_qty' => 'nullable|array|max:20',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
            'items' => 'required_without:cargo_name|nullable|string|max:255',
            'qty' => 'required_without:cargo_name|nullable|integer|min:1|max:9999',
            'fee' => 'required|integer|min:0|max:10000000',
            'status' => 'required|in:Pending,In transit,Delivered,Failed',
        ], self::phPhoneMessages(['sender_contact', 'receiver_contact']));

        $cargo = Cargo::where('ref', $formData['ref'])
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $cargo) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$formData['ref'].' could not be found for your vessel.']);
        }

        if ($cargo->status === 'Cancelled') {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cancelled cargo '.$cargo->ref.' cannot be reactivated or edited.']);
        }

        $parsedCargo = CargoItemParser::parse(
            $formData,
            ! (isset($formData['cargo_name']) && is_array($formData['cargo_name']))
        );
        if ($parsedCargo['error'] !== null) {
            $message = $parsedCargo['error'] === 'Please enter at least one cargo item.'
                ? 'Please add at least one cargo item.'
                : $parsedCargo['error'];

            return back()->withErrors(['cargo_name' => $message])->withInput();
        }
        $itemsDescription = $parsedCargo['items'];
        $newQty = $parsedCargo['qty'];

        $oldQty = (int) $cargo->qty;
        $oldActive = ! in_array($cargo->status, ['Cancelled', 'Failed'], true);
        $newActive = ! in_array($formData['status'], ['Cancelled', 'Failed'], true);

        $cargo->update([
            'sender' => $formData['sender'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => $itemsDescription,
            'qty' => $newQty,
            'fee' => (int) $formData['fee'],
            'status' => $formData['status'],
        ]);

        $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
        $oldQtyForTrip = $oldActive ? $oldQty : 0;
        $newQtyForTrip = $newActive ? $newQty : 0;
        $delta = $newQtyForTrip - $oldQtyForTrip;
        self::adjustTripCargoCount($trip, $delta);

        PassengerTransaction::where('ref', $cargo->ref)->update([
            'name' => $formData['sender'],
            'sender' => $formData['sender'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => $itemsDescription,
            'cargo_qty' => $newQty,
            'qty' => $newQty,
            'total' => (int) $formData['fee'],
            'status' => $formData['status'],
        ]);

        $this->recordActivity('Cargo', 'Updated cargo details', $cargo->ref.' ('.$itemsDescription.' · ₱'.(int) $formData['fee'].')');

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$formData['ref'].' details updated.');
    }

    public function cargoStatus(Request $request, string $referenceCode)
    {
        $formData = $request->validate(['status' => 'required|in:Pending,In transit,Delivered,Failed']);

        $cargo = Cargo::where('ref', $referenceCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $cargo) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$referenceCode.' could not be found for your vessel.']);
        }
        if ($cargo->status === 'Cancelled') {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cancelled cargo '.$referenceCode.' cannot be updated.']);
        }

        $oldActive = ! in_array($cargo->status, ['Cancelled', 'Failed'], true);
        $newActive = ! in_array($formData['status'], ['Cancelled', 'Failed'], true);

        $cargo->status = $formData['status'];
        $cargo->save();

        if ($oldActive !== $newActive) {
            $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
            $cargoDelta = -((int) $cargo->qty);
            if ($newActive) {
                $cargoDelta = (int) $cargo->qty;
            }
            self::adjustTripCargoCount($trip, $cargoDelta);
        }

        PassengerTransaction::where('ref', $cargo->ref)
            ->update(['status' => $formData['status']]);

        $this->recordActivity('Cargo', 'Updated cargo status to '.$formData['status'], $referenceCode);

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' updated to "'.$formData['status'].'".');
    }

    public function cargoDelete(string $referenceCode)
    {
        $cargo = Cargo::where('ref', $referenceCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $cargo) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$referenceCode.' could not be found for your vessel.']);
        }

        if (! in_array($cargo->status, ['Cancelled', 'Failed'], true)) {
            $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
            self::adjustTripCargoCount($trip, -((int) $cargo->qty));
        }
        $cargo->delete();

        PassengerTransaction::where('ref', $referenceCode)
            ->update(['status' => 'Cancelled']);

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' deleted from cargo list.');
    }

    // ---------- REPORTS, NOTIFICATIONS & PROFILE ----------

    public function reportsExport(Request $request)
    {
        $vesselName = trim($this->currentVessel());
        $period = self::normalizeReportPeriod($request->query('period', 'daily'));
        $breakdown = $vesselName !== ''
            ? self::operatorTripRevenueBreakdown($vesselName, $period)
            : self::emptyRevenueBreakdown($period);

        // Separate Passengers and Seat Capacity into numeric columns so Excel never parses "1 / 40" as a date ("Jan-40").
        $csvRows = [
            ['Date', 'Departure', 'Route', 'Passengers', 'Seat Capacity', 'Passenger Revenue (PHP)', 'Cargo Items', 'Cargo Freight (PHP)', 'Total Gross Revenue (PHP)', 'Status'],
        ];

        foreach ($breakdown['trip_rows'] as $trip) {
            $csvRows[] = [
                $trip['date'] ?? date('M d, Y'),
                $trip['departure'],
                TripLifecycleService::normalizeRouteLabel($trip['route']),
                $trip['passengers'],
                $trip['capacity'],
                number_format((float) $trip['passenger_revenue'], 2, '.', ''),
                $trip['cargo_items'],
                number_format((float) $trip['cargo_revenue'], 2, '.', ''),
                number_format((float) $trip['gross_revenue'], 2, '.', ''),
                $trip['status'],
            ];
        }

        $csvRows[] = [
            'TOTAL',
            $breakdown['trip_count'].' Trip(s)',
            '',
            $breakdown['total_passengers'],
            $breakdown['total_seat_capacity'],
            number_format((float) $breakdown['passenger_revenue'], 2, '.', ''),
            $breakdown['total_cargo_items'],
            number_format((float) $breakdown['cargo_revenue'], 2, '.', ''),
            number_format((float) $breakdown['gross_revenue'], 2, '.', ''),
            '',
        ];

        return self::csvDownload('operator-'.$period.'-operations-revenue.csv', $csvRows, [
            'Report' => 'SURSEA Operator Operations & Revenue Report',
            'Vessel' => $vesselName !== '' ? $vesselName : 'Assigned Vessel',
            'Period' => $breakdown['period_label'].' ('.$breakdown['range_label'].')',
            'Generated' => date('M d, Y h:i A'),
        ]);
    }

    public function notificationRead(Request $request, string $notificationId)
    {
        self::markNotificationsRead('operator_notif_read', [$notificationId]);

        return self::safeNotificationRedirect($request, 'operator.module', ['module' => 'notifications']);
    }

    public function notificationsReadAll()
    {
        $ids = array_map(fn ($n) => $n['id'], self::operatorNotifications());
        self::markNotificationsRead('operator_notif_read', $ids);
        session()->forget('operator_notif_all_read');

        return redirect()->route('operator.module', 'notifications')
            ->with('status', 'All operator notifications marked as read.');
    }

    public function profileSave(Request $request)
    {
        $request->merge([
            'contact' => self::normalizePhoneNumber($request->input('contact')),
        ]);

        $formData = $request->validate([
            'business' => 'required|string|max:100',
            'lantsa' => 'required|string|max:100',
            'service' => 'nullable|string|max:60',
            'seats' => 'nullable|integer|min:0|max:200',
            'email' => 'required|email|max:100',
            'contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'address' => 'required|string|max:150',
        ], self::phPhoneMessages(['contact']));

        $formData['service'] = $formData['service'] ?? 'Passenger & Cargo';
        $formData['seats'] = (int) ($formData['seats'] ?? 40);

        $operatorUser = self::currentUser();
        if ($operatorUser) {
            if (self::accountExists($operatorUser->username, $formData['email'], $operatorUser->id)) {
                return redirect()->back()
                    ->withErrors(['email' => 'That email address is already used by another account.'])
                    ->withInput();
            }

            $newVesselName = trim($formData['lantsa']);
            $previousVesselName = (string) ($operatorUser->lantsa ?? '');
            $normalizedNewVessel = strtolower($newVesselName);
            $normalizedPrevVessel = strtolower(trim($previousVesselName));

            $vesselConflict = User::where('role', 'operator')
                ->where('id', '!=', $operatorUser->id)
                ->whereRaw('LOWER(lantsa) = ?', [$normalizedNewVessel])
                ->exists();

            if (! $vesselConflict && $normalizedNewVessel !== $normalizedPrevVessel) {
                $vesselConflict = Lantsa::whereRaw('LOWER(lantsa) = ?', [$normalizedNewVessel])->exists()
                    || Trip::whereRaw('LOWER(lantsa) = ?', [$normalizedNewVessel])->exists()
                    || RouteRequest::whereRaw('LOWER(lantsa) = ?', [$normalizedNewVessel])
                        ->where(function ($query) use ($operatorUser) {
                            $query->whereNull('user_id')
                                ->orWhere('user_id', '!=', $operatorUser->id);
                        })
                        ->exists();
            }

            if ($vesselConflict) {
                return redirect()->back()
                    ->withErrors(['lantsa' => 'That vessel / lantsa name is already assigned to another operator or existing vessel.'])
                    ->withInput();
            }

            $previousBusinessName = (string) ($operatorUser->business ?? '');
            $newBusinessName = trim($formData['business']);

            $operatorUser->update([
                'business' => $newBusinessName,
                'lantsa' => $newVesselName,
                'service' => $formData['service'],
                'seats' => $formData['seats'],
                'email' => $formData['email'],
                'contact' => $formData['contact'],
                'address' => $formData['address'],
            ]);

            $isUnassignedPlaceholder = $previousVesselName === '' || str_starts_with($previousVesselName, 'Unassigned Vessel');
            if (! $isUnassignedPlaceholder && $previousVesselName !== $newVesselName) {
                Trip::where('lantsa', $previousVesselName)->update([
                    'lantsa' => $newVesselName,
                    'operator' => $newBusinessName,
                ]);
                Manifest::where('lantsa', $previousVesselName)->update(['lantsa' => $newVesselName]);
                Cargo::where('lantsa', $previousVesselName)->update(['lantsa' => $newVesselName]);
                PassengerTransaction::where('lantsa', $previousVesselName)->update(['lantsa' => $newVesselName]);
                RouteRequest::where(function ($query) use ($operatorUser, $previousVesselName) {
                    $query->where('lantsa', $previousVesselName)
                        ->orWhere('user_id', $operatorUser->id);
                })->update([
                    'lantsa' => $newVesselName,
                    'business' => $newBusinessName,
                ]);
                Lantsa::where('lantsa', $previousVesselName)->update([
                    'lantsa' => $newVesselName,
                    'operator' => $newBusinessName,
                ]);
            } elseif ($previousBusinessName !== '' && $previousBusinessName !== $newBusinessName) {
                Trip::where('lantsa', $newVesselName)->update(['operator' => $newBusinessName]);
                RouteRequest::where(function ($query) use ($operatorUser, $newVesselName) {
                    $query->where('lantsa', $newVesselName)
                        ->orWhere('user_id', $operatorUser->id);
                })->update(['business' => $newBusinessName]);
                Lantsa::where('lantsa', $newVesselName)->update(['operator' => $newBusinessName]);
            }

            session(['user' => self::userToArray($operatorUser)]);
            $this->recordActivity('Profile', 'Updated business & vessel profile', $newBusinessName.' · '.$newVesselName);
        }

        $operatorProfile = $formData;
        $operatorProfile['seats'] = (string) $formData['seats'];
        session(['operator_profile' => $operatorProfile]);

        return redirect()->route('operator.module', 'profile')
            ->with('status', 'Business & vessel profile updated.');
    }

    public function profilePassword(Request $request)
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'current_password' => 'required|string',
            'new_password' => 'required_without:password|nullable|string|min:6|confirmed',
            'password' => 'required_without:new_password|nullable|string|min:6|confirmed',
        ]);
        if ($validator->fails()) {
            return redirect()->route('operator.module', 'profile')
                ->with('active_tab', 'security')
                ->withErrors($validator);
        }

        $formData = $validator->validated();
        $newPassword = null;
        if (isset($formData['new_password']) && $formData['new_password'] !== '') {
            $newPassword = $formData['new_password'];
        } elseif (isset($formData['password']) && $formData['password'] !== '') {
            $newPassword = $formData['password'];
        }
        $operatorUser = self::currentUser();
        if (! $operatorUser || ! Hash::check($formData['current_password'], $operatorUser->password)) {
            return redirect()->route('operator.module', 'profile')
                ->with('active_tab', 'security')
                ->withErrors(['current_password' => 'Your current password is incorrect.']);
        }

        $operatorUser->password = Hash::make((string) $newPassword);
        $operatorUser->save();

        return redirect()->route('operator.module', 'profile')
            ->with('active_tab', 'security')
            ->with('status', 'Operator account password updated.');
    }

    public function profilePreferences(Request $request)
    {
        $preferences = [
            'auto_waitlist_promote' => $request->boolean('auto_waitlist_promote'),
            'qr_sound_alert' => $request->boolean('qr_sound_alert'),
            'cargo_sms_receipt' => $request->boolean('cargo_sms_receipt'),
        ];

        $operatorUser = self::currentUser();
        if ($operatorUser) {
            $existing = is_array($operatorUser->preferences) ? $operatorUser->preferences : [];
            $operatorUser->preferences = array_merge($existing, $preferences);
            $operatorUser->save();
            $this->recordActivity('Profile', 'Updated operational preferences', $operatorUser->username);
        }

        session(['operator_prefs' => $preferences]);

        return redirect()->route('operator.module', 'profile')
            ->with('active_tab', 'preferences')
            ->with('status', 'Operator operational preferences saved.');
    }
}
