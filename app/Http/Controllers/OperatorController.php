<?php

namespace App\Http\Controllers;

use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class OperatorController extends Controller
{
    private function recordActivity(string $moduleName, string $actionText, string $detailText): void
    {
        $existingLogs = session('operator_activity_log', []);
        $updatedLogs = [
            [
                'time' => date('M d, Y h:i A'),
                'module' => $moduleName,
                'action' => $actionText,
                'detail' => $detailText,
            ],
        ];

        $count = 1;
        foreach ($existingLogs as $entry) {
            if ($count >= 50) {
                break;
            }
            $updatedLogs[] = $entry;
            $count++;
        }

        session(['operator_activity_log' => $updatedLogs]);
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

    public function module(string $moduleName)
    {
        $vesselName = null;
        $sessionUser = session('user');
        if (is_array($sessionUser) && isset($sessionUser['lantsa'])) {
            $vesselName = $sessionUser['lantsa'];
        }

        if ($moduleName === 'vessel-routes') {
            return view('operator.vessel-routes');
        } elseif ($moduleName === 'trip-schedule') {
            return view('operator.trip-schedule', [
                'trips' => self::tripScheduleRecords($vesselName),
                'approvedRoutes' => self::operatorRoutes(true),
            ]);
        } elseif ($moduleName === 'waiting-list') {
            return view('operator.waiting-list', [
                'waitlist' => self::waitlistRecords($vesselName),
            ]);
        } elseif ($moduleName === 'check-in') {
            return view('operator.check-in', [
                'manifests' => self::manifestRecords($vesselName),
            ]);
        } elseif ($moduleName === 'manifest') {
            return view('operator.manifest', [
                'manifests' => self::manifestRecords($vesselName),
            ]);
        } elseif ($moduleName === 'cargo') {
            return view('operator.cargo', [
                'cargos' => self::cargoRecords($vesselName),
            ]);
        } elseif ($moduleName === 'reports') {
            return view('operator.reports');
        } elseif ($moduleName === 'notifications') {
            return view('panel.notifications');
        } elseif ($moduleName === 'profile') {
            return view('operator.profile');
        }

        abort(404);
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
            'capacity' => 'nullable|integer|min:0|max:200',
            'status' => 'nullable|in:Available,Almost Full,Full,Cargo Only,Boarding,On Going,Scheduled,Completed,Cancelled,Not Available',
        ], [
            'departure.regex' => 'Departure time must be in valid format (e.g. 08:30 AM).',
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

        Trip::create([
            'code' => $tripCode,
            'departure' => $formData['departure'],
            'arrival' => self::estimateArrivalTime($formData['departure']),
            'date' => date('M d, Y'),
            'route' => $routeName,
            'port' => $portName,
            'lantsa' => $vesselName,
            'operator' => $businessName,
            'capacity' => $seatCapacity,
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
            'capacity' => 'required|integer|min:0|max:200',
            'reserved' => 'required|integer|min:0|max:200',
            'status' => 'required|in:Available,Almost Full,Full,Cargo Only,Boarding,On Going,Scheduled,Completed,Cancelled,Not Available',
        ], [
            'departure.regex' => 'Departure time must be in valid format (e.g. 08:30 AM).',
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

        $trip->update([
            'route' => $formData['route'],
            'port' => $formData['port'],
            'departure' => $formData['departure'],
            'arrival' => self::estimateArrivalTime($formData['departure']),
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

    public function waitlistPromote(string $referenceCode)
    {
        $vesselName = $this->currentVessel();
        $failureError = null;

        DB::transaction(function () use ($referenceCode, $vesselName, &$failureError) {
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
        $ref = trim((string) $request->query('ref', ''));
        $vessel = $this->currentVessel();

        if ($ref === '' || $vessel === '') {
            return response()->json([
                'found' => false,
                'ref' => $ref,
                'message' => 'Enter or scan a valid reference code.',
            ]);
        }

        $cargo = Cargo::whereRaw('LOWER(ref) = ?', [strtolower($ref)])
            ->where('lantsa', $vessel)
            ->first();
        if ($cargo) {
            return response()->json([
                'found' => true,
                'kind' => 'cargo',
                'ref' => $cargo->ref,
                'category' => 'Cargo Delivery Ticket',
                'holder' => $cargo->sender.' → '.$cargo->receiver.' ('.$cargo->qty.' items)',
                'route' => $cargo->route.' · '.$cargo->lantsa,
                'status' => $cargo->status,
                'lantsa' => $cargo->lantsa,
            ]);
        }

        $manifest = Manifest::whereRaw('LOWER(ref) = ?', [strtolower($ref)])
            ->where('lantsa', $vessel)
            ->first();
        if ($manifest) {
            $isWaitlist = ($manifest->is_waitlist || $manifest->status === 'Waiting');

            return response()->json([
                'found' => true,
                'kind' => $isWaitlist ? 'waitlist' : 'passenger',
                'ref' => $manifest->ref,
                'category' => $isWaitlist ? 'Waiting List Ticket' : 'Passenger Ticket',
                'holder' => $manifest->name.' ('.$manifest->passengers.' pax · '.$manifest->cargo_qty.' cargo)',
                'route' => $manifest->route.' · '.$manifest->lantsa,
                'status' => $manifest->status,
                'lantsa' => $manifest->lantsa,
            ]);
        }

        return response()->json([
            'found' => false,
            'ref' => $ref,
            'message' => 'Ticket '.$ref.' was not found for '.$vessel.'.',
        ]);
    }

    public function checkinVerify(Request $request)
    {
        $formData = $request->validate([
            'ref' => 'required|string|max:40',
            'ticket_type' => 'nullable|in:auto,passenger,waitlist,cargo',
            'simulated' => 'nullable|in:0,1',
            'sim_name' => 'nullable|string|max:100',
            'sim_receiver' => 'nullable|string|max:100',
            'sim_route' => 'nullable|string|max:120',
            'sim_passengers' => 'nullable|integer|min:1|max:20',
            'sim_cargo_qty' => 'nullable|integer|min:0|max:99',
            'sim_items' => 'nullable|string|max:150',
        ]);
        $referenceCode = trim($formData['ref']);
        $ticketType = $formData['ticket_type'] ?? 'passenger';
        $vesselName = $this->currentVessel();

        // 1. Check Cargo tickets assigned to this operator's vessel
        $cargo = Cargo::whereRaw('LOWER(ref) = ?', [strtolower($referenceCode)])
            ->where('lantsa', $vesselName)
            ->first();
        if ($cargo) {
            if (in_array($cargo->status, ['Cancelled', 'Failed', 'Delivered'], true)) {
                return redirect()->route('operator.module', 'check-in')
                    ->withErrors(['ref' => 'Cargo '.$cargo->ref.' is already '.$cargo->status.' and cannot be checked in.']);
            }
            $cargoTrip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
            $terminalStatuses = ['Completed', 'Cancelled', 'Not Available'];
            if ($cargoTrip && (in_array($cargoTrip->status, $terminalStatuses, true) || in_array($cargoTrip->op_status, $terminalStatuses, true))) {
                return redirect()->route('operator.module', 'check-in')
                    ->withErrors(['ref' => 'Cannot check in cargo '.$cargo->ref.' because the trip is '.$cargoTrip->status.'.']);
            }

            $cargo->status = 'In transit';
            $cargo->save();

            PassengerTransaction::where('ref', $cargo->ref)
                ->update(['status' => 'In transit']);

            $this->recordActivity('Check-in', 'Verified cargo QR ticket', $cargo->ref.' (In transit)');

            return redirect()->route('operator.module', 'check-in')
                ->with('status', 'QR Ticket Verified [CARGO]: Tracking '.$cargo->ref.' ('.$cargo->items.', '.$cargo->qty.' items from '.$cargo->sender.' to '.$cargo->receiver.') checked in and marked In transit.');
        }

        // 2. Check Waiting list / Passenger manifest records assigned to this operator's vessel
        $manifest = Manifest::whereRaw('LOWER(ref) = ?', [strtolower($referenceCode)])
            ->where('lantsa', $vesselName)
            ->first();
        if ($manifest) {
            $checkInError = null;
            $wasWaitlist = ($manifest->status === 'Waiting' || $manifest->is_waitlist || $ticketType === 'waitlist');

            DB::transaction(function () use ($manifest, &$checkInError) {
                $lockedManifest = Manifest::where('id', $manifest->id)->lockForUpdate()->first();
                if (! $lockedManifest || $lockedManifest->status === 'Cancelled') {
                    $checkInError = 'Ticket '.$manifest->ref.' was cancelled and cannot be checked in.';

                    return;
                }

                $previouslyOccupiedSeats = self::manifestOccupiesSeats($lockedManifest);
                $trip = self::findTripForRecord($lockedManifest->trip_code, $lockedManifest->lantsa, $lockedManifest->route, $lockedManifest->departure);
                if ($trip) {
                    $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                    $blockedStatuses = $previouslyOccupiedSeats
                        ? ['Completed', 'Cancelled', 'Not Available']
                        : self::CLOSED_TRIP_STATUSES;
                    if ($trip && (in_array($trip->status, $blockedStatuses, true) || in_array($trip->op_status, $blockedStatuses, true))) {
                        $checkInError = 'Cannot check in '.$lockedManifest->ref.' because the trip is '.$trip->status.'.';

                        return;
                    }
                }

                if (! $previouslyOccupiedSeats && $trip) {
                    if ((int) $trip->capacity === 0) {
                        $checkInError = 'Cannot check in passenger ticket '.$lockedManifest->ref.' onto a Cargo Only trip.';

                        return;
                    }
                    $remainingSeats = max(0, (int) $trip->capacity - (int) $trip->reserved);
                    if ($remainingSeats < (int) $lockedManifest->passengers) {
                        $checkInError = 'Not enough available seats to check in waiting list ticket '.$lockedManifest->ref.'.';

                        return;
                    }
                    self::adjustTripReservedSeats($trip, (int) $lockedManifest->passengers);
                }

                $lockedManifest->status = 'Checked in';
                $lockedManifest->save();

                PassengerTransaction::where('ref', $lockedManifest->ref)
                    ->update(['status' => 'Checked in']);
            });

            if ($checkInError !== null) {
                return redirect()->route('operator.module', 'check-in')
                    ->withErrors(['ref' => $checkInError]);
            }

            $manifest->refresh();
            $this->recordActivity('Check-in', 'Checked in passenger ticket', $manifest->ref.' ('.$manifest->name.')');

            $ticketLabel = 'PASSENGER';
            if ($wasWaitlist) {
                $ticketLabel = 'WAITLIST PASSENGER';
            }

            $cargoDescLabel = 'None';
            if ($manifest->cargo_desc !== null && $manifest->cargo_desc !== '') {
                $cargoDescLabel = $manifest->cargo_desc;
            }

            return redirect()->route('operator.module', 'check-in')
                ->with('status', 'QR Ticket Verified ['.$ticketLabel.']: '.$manifest->name.' (Ref: '.$manifest->ref.', '.$manifest->passengers.' pax, Cargo: '.$cargoDescLabel.') is now Checked in.');
        }

        // 3. Support Quick Simulate QR scan when no matching DB ticket exists yet
        $simulatedFlag = '0';
        if (isset($formData['simulated'])) {
            $simulatedFlag = $formData['simulated'];
        }
        $isSimulated = ($simulatedFlag === '1')
            || in_array($referenceCode, ['0000-00003', '0000-00005', '0000-00111'], true);

        if ($isSimulated && $vesselName !== '') {
            $simRoute = '';
            if (isset($formData['sim_route'])) {
                $simRoute = trim((string) $formData['sim_route']);
            }
            if ($simRoute === '') {
                $vesselTrips = self::tripScheduleRecords($vesselName);
                if (isset($vesselTrips[0]['route'])) {
                    $simRoute = $vesselTrips[0]['route'];
                } else {
                    $approvedRoutes = self::operatorRoutes();
                    if (isset($approvedRoutes[0]['route'])) {
                        $simRoute = $approvedRoutes[0]['route'];
                    } else {
                        $simRoute = 'Surigao City → Dinagat';
                    }
                }
            }
            $trip = self::findTripForRecord(null, $vesselName, $simRoute);
            if ($trip && (in_array($trip->status, self::CLOSED_TRIP_STATUSES, true) || in_array($trip->op_status, self::CLOSED_TRIP_STATUSES, true))) {
                return redirect()->route('operator.module', 'check-in')
                    ->withErrors(['ref' => 'Cannot run simulated QR scan because trip '.$trip->code.' is '.$trip->status.'.']);
            }

            $tripCode = null;
            $tripDeparture = '12:00 PM';
            $tripDate = date('d-m-Y');
            if ($trip !== null) {
                $tripCode = $trip->code;
                $tripDeparture = $trip->departure;
                $tripDate = $trip->date;
            }

            if ($ticketType === 'cargo' || $referenceCode === '0000-00111') {
                $cargoRef = $referenceCode;
                if (Cargo::whereRaw('LOWER(ref) = ?', [strtolower($referenceCode)])->exists()) {
                    $cargoRef = self::generateReferenceCode(Cargo::class, self::CARGO_TICKET_PREFIX);
                }

                $cargoQty = 9;
                if (isset($formData['sim_cargo_qty'])) {
                    $cargoQty = (int) $formData['sim_cargo_qty'];
                }
                if ($cargoQty < 1) {
                    $cargoQty = 1;
                }

                $senderName = 'Robert Zabala';
                if (isset($formData['sim_name']) && trim((string) $formData['sim_name']) !== '') {
                    $senderName = trim((string) $formData['sim_name']);
                }

                $receiverName = 'Earl Fermillan';
                if (isset($formData['sim_receiver']) && trim((string) $formData['sim_receiver']) !== '') {
                    $receiverName = trim((string) $formData['sim_receiver']);
                }

                $itemsDesc = 'Cargo Package ('.$cargoQty.')';
                if (isset($formData['sim_items']) && trim((string) $formData['sim_items']) !== '') {
                    $itemsDesc = trim((string) $formData['sim_items']);
                }

                $createdCargo = Cargo::create([
                    'ref' => $cargoRef,
                    'trip_code' => $tripCode,
                    'sender' => $senderName,
                    'sender_contact' => '09171234567',
                    'receiver' => $receiverName,
                    'receiver_contact' => '09187654321',
                    'items' => $itemsDesc,
                    'qty' => $cargoQty,
                    'route' => $simRoute,
                    'departure' => $tripDeparture,
                    'lantsa' => $vesselName,
                    'fee' => $cargoQty * self::CARGO_FEE,
                    'status' => 'In transit',
                ]);
                self::adjustTripCargoCount($trip, $cargoQty);

                return redirect()->route('operator.module', 'cargo')
                    ->with('status', 'Simulated QR Ticket Verified [CARGO]: Tracking '.$createdCargo->ref.' ('.$createdCargo->items.') added and marked In transit.');
            }

            if ($trip && (int) $trip->capacity === 0) {
                return redirect()->route('operator.module', 'check-in')
                    ->withErrors(['ref' => 'Trip '.$trip->code.' is Cargo Only and cannot accept passenger QR check-ins.']);
            }

            $manifestRef = $referenceCode;
            if (Manifest::whereRaw('LOWER(ref) = ?', [strtolower($referenceCode)])->exists()) {
                $manifestRef = self::generateReferenceCode(Manifest::class, self::PASSENGER_TICKET_PREFIX);
            }
            $isWaitlistSim = ($ticketType === 'waitlist' || $referenceCode === '0000-00005');

            if (isset($formData['sim_passengers'])) {
                $paxCount = (int) $formData['sim_passengers'];
            } elseif ($isWaitlistSim) {
                $paxCount = 2;
            } else {
                $paxCount = 3;
            }
            if ($paxCount < 1) {
                $paxCount = 1;
            }

            if (isset($formData['sim_cargo_qty'])) {
                $cargoQty = (int) $formData['sim_cargo_qty'];
            } elseif ($isWaitlistSim) {
                $cargoQty = 0;
            } else {
                $cargoQty = 2;
            }
            if ($cargoQty < 0) {
                $cargoQty = 0;
            }

            if (isset($formData['sim_name']) && trim((string) $formData['sim_name']) !== '') {
                $paxName = trim((string) $formData['sim_name']);
            } elseif ($isWaitlistSim) {
                $paxName = 'Pedro Lim';
            } else {
                $paxName = 'Juan Reyes';
            }

            $cargoDesc = 'None';
            if ($cargoQty > 0) {
                $cargoDesc = $cargoQty.' item(s)';
            }

            $createdManifest = Manifest::create([
                'ref' => $manifestRef,
                'trip_code' => $tripCode,
                'name' => $paxName,
                'contact' => '09171234567',
                'route' => $simRoute,
                'departure' => $tripDeparture,
                'date' => $tripDate,
                'lantsa' => $vesselName,
                'passengers' => $paxCount,
                'cargo_qty' => $cargoQty,
                'cargo_desc' => $cargoDesc,
                'total' => ($paxCount * self::PASSENGER_FARE) + ($cargoQty * self::CARGO_FEE),
                'is_waitlist' => $isWaitlistSim,
                'active_for_user' => true,
                'status' => 'Checked in',
            ]);
            self::adjustTripReservedSeats($trip, $paxCount);

            $ticketLabel = 'PASSENGER';
            if ($isWaitlistSim) {
                $ticketLabel = 'WAITLIST PASSENGER';
            }

            return redirect()->route('operator.module', 'check-in')
                ->with('status', 'Simulated QR Ticket Verified ['.$ticketLabel.']: '.$createdManifest->name.' (Ref: '.$createdManifest->ref.') added to check-in list and marked Checked in.');
        }

        return redirect()->route('operator.module', 'check-in')
            ->with('status', 'QR Ticket / Reference "'.$referenceCode.'" not found in Passenger, Waiting List, or Cargo records.');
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
        $vesselName = session('user')['lantsa'] ?? null;
        $csvRows = [['Reference', 'Passenger', 'Contact', 'Route', 'Passengers', 'Cargo', 'Status']];
        foreach (self::manifestRecords($vesselName) as $manifest) {
            $csvRows[] = [$manifest['ref'], $manifest['name'], $manifest['contact'], $manifest['route'], $manifest['passengers'], $manifest['cargo_desc'] ?? 'None', $manifest['status']];
        }

        return self::csvDownload('operator-manifest.csv', $csvRows);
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

        $parsedItems = [];
        $totalQuantity = 0;
        $cargoNames = [];
        if (isset($formData['cargo_name']) && is_array($formData['cargo_name'])) {
            $cargoNames = $formData['cargo_name'];
        }
        foreach ($cargoNames as $index => $cargoName) {
            $cargoName = trim((string) $cargoName);
            if ($cargoName === '') {
                continue;
            }
            $cargoQuantity = 1;
            if (isset($formData['cargo_qty'][$index])) {
                $cargoQuantity = (int) $formData['cargo_qty'][$index];
            }
            if ($cargoQuantity < 1) {
                $cargoQuantity = 1;
            }
            $parsedItems[] = $cargoName.' ('.$cargoQuantity.')';
            $totalQuantity += $cargoQuantity;
        }

        if (empty($parsedItems)) {
            $itemsDescription = 'General Cargo';
            if (isset($formData['items']) && $formData['items'] !== '') {
                $itemsDescription = $formData['items'];
            }
            $totalQuantity = 1;
            if (isset($formData['qty'])) {
                $totalQuantity = (int) $formData['qty'];
            }
            if ($totalQuantity < 1) {
                $totalQuantity = 1;
            }
        } else {
            $itemsDescription = implode(', ', $parsedItems);
        }

        if (strlen($itemsDescription) > 255) {
            return redirect()->route('operator.module', 'cargo')
                ->withErrors(['cargo_name' => 'Combined cargo description exceeds the 255-character limit.'])
                ->withInput();
        }

        if (array_key_exists('fee', $formData) && $formData['fee'] !== null && $formData['fee'] !== '') {
            $cargoFee = (int) $formData['fee'];
        } else {
            $cargoFee = $totalQuantity * self::CARGO_FEE;
        }

        $vesselName = $this->currentVessel();
        if ($vesselName === '') {
            $vesselName = $request->session()->get('user.lantsa', 'Lantsa');
        }
        $routeName = 'Surigao City → Dinagat';
        if (isset($formData['route']) && $formData['route'] !== '') {
            $routeName = $formData['route'];
        }
        $referenceCode = self::generateReferenceCode(Cargo::class, self::CARGO_TICKET_PREFIX);
        $trip = self::findTripForRecord(null, $vesselName, $routeName);
        if ($trip && (in_array($trip->status, self::CLOSED_TRIP_STATUSES, true) || in_array($trip->op_status, self::CLOSED_TRIP_STATUSES, true))) {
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

        if (isset($formData['cargo_name']) && is_array($formData['cargo_name'])) {
            $parsedItems = [];
            $totalQuantity = 0;
            foreach ($formData['cargo_name'] as $index => $cargoName) {
                $cargoName = trim((string) $cargoName);
                if ($cargoName === '') {
                    continue;
                }
                $cargoQuantity = isset($formData['cargo_qty'][$index]) ? (int) $formData['cargo_qty'][$index] : 1;
                if ($cargoQuantity < 1) {
                    $cargoQuantity = 1;
                }
                $parsedItems[] = $cargoName.' ('.$cargoQuantity.')';
                $totalQuantity += $cargoQuantity;
            }

            if (empty($parsedItems)) {
                return back()->withErrors(['cargo_name' => 'Please add at least one cargo item.'])->withInput();
            }

            $itemsDescription = implode(', ', $parsedItems);
            $newQty = $totalQuantity;
        } else {
            $itemsDescription = trim((string) ($formData['items'] ?? 'General Cargo'));
            $newQty = max(1, (int) ($formData['qty'] ?? 1));
        }

        if (strlen($itemsDescription) > 255) {
            return back()->withErrors(['cargo_name' => 'Combined cargo description exceeds the 255-character limit.'])->withInput();
        }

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

    public function reportsExport()
    {
        $vesselName = session('user')['lantsa'] ?? null;
        $breakdown = self::operatorTripRevenueBreakdown($vesselName);
        $csvRows = [
            ['Departure', 'Route', 'Passengers (Reserved/Cap)', 'Passenger Revenue (PHP)', 'Cargo Items', 'Cargo Freight (PHP)', 'Total Gross Revenue (PHP)', 'Status'],
        ];

        foreach ($breakdown['trip_rows'] as $trip) {
            $csvRows[] = [
                $trip['departure'],
                $trip['route'],
                $trip['passengers'].' / '.$trip['capacity'],
                $trip['passenger_revenue'],
                $trip['cargo_items'],
                $trip['cargo_revenue'],
                $trip['gross_revenue'],
                $trip['status'],
            ];
        }

        $csvRows[] = [
            'TOTAL',
            $breakdown['trip_count'].' Trips',
            $breakdown['total_passengers'].' / '.$breakdown['total_seat_capacity'].' seats',
            $breakdown['passenger_revenue'],
            $breakdown['total_cargo_items'].' items',
            $breakdown['cargo_revenue'],
            $breakdown['gross_revenue'],
            '',
        ];

        return self::csvDownload('operator-operations-revenue.csv', $csvRows);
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
                        ->where('user_id', '!=', $operatorUser->id)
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
