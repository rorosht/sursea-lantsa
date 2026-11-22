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
use Illuminate\Support\Facades\Hash;

class OperatorController extends Controller
{
    private function currentVessel(): string
    {
        return (string) (session('user.lantsa') ?? self::currentUser()?->lantsa ?? '');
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
        $vesselName = session('user')['lantsa'] ?? null;

        return match ($moduleName) {
            'vessel-routes' => view('operator.vessel-routes'),
            'trip-schedule' => view('operator.trip-schedule', [
                'trips' => self::tripScheduleRecords($vesselName),
                'approvedRoutes' => self::operatorRoutes(),
            ]),
            'waiting-list' => view('operator.waiting-list', [
                'waitlist' => self::waitlistRecords($vesselName),
            ]),
            'check-in' => view('operator.check-in', [
                'manifests' => self::manifestRecords($vesselName),
            ]),
            'manifest' => view('operator.manifest', [
                'manifests' => self::manifestRecords($vesselName),
            ]),
            'cargo' => view('operator.cargo', [
                'cargos' => self::cargoRecords($vesselName),
            ]),
            'reports' => view('operator.reports'),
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
            'seats' => (int) ($loggedInUser['seats'] ?? 40),
            'notes' => $formData['notes'] ?? '',
            'status' => 'Pending',
            'operator_status' => 'Active',
        ]);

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
        $updatedCount = RouteRequest::where('code', $formData['id'])
            ->where('lantsa', $vesselName)
            ->update([
                'route' => $normalizedRoute,
                'port' => $formData['port'],
                'fare' => $formData['fare'],
                'cargo_fee' => $formData['cargo_fee'],
                'type' => $formData['type'],
                'operator_status' => $formData['status'],
            ]);

        if ($updatedCount === 0) {
            $numericFare = (int) preg_replace('/[^0-9]/', '', $formData['fare']) ?: self::PASSENGER_FARE;
            Lantsa::where('code', $formData['id'])
                ->where('lantsa', $vesselName)
                ->update([
                    'route' => $normalizedRoute,
                    'port' => $formData['port'],
                    'fare' => $numericFare,
                    'type' => $formData['type'],
                    'status' => $formData['status'],
                ]);
        }

        return redirect()->route('operator.module', 'vessel-routes')
            ->with('status', 'Route '.$normalizedRoute.' updated.');
    }

    public function routeDelete(string $requestCode)
    {
        $vesselName = $this->currentVessel();
        $updatedCount = RouteRequest::where('code', $requestCode)
            ->where('lantsa', $vesselName)
            ->update([
                'operator_status' => 'Deleted',
            ]);

        if ($updatedCount === 0) {
            Lantsa::where('code', $requestCode)
                ->where('lantsa', $vesselName)
                ->delete();
        }

        return redirect()->route('operator.module', 'vessel-routes')
            ->with('status', 'Route removed from your active routes list.');
    }

    // ---------- TRIP SCHEDULE ACTIONS ----------

    public function tripStore(Request $request)
    {
        $formData = $request->validate([
            'route' => 'required|string',
            'departure' => 'required|string|max:30',
            'capacity' => 'nullable|integer|min:1|max:200',
            'status' => 'nullable|in:Available,Almost Full,Boarding,On Going,Scheduled,Completed,Not Available',
        ]);

        [$routeName, $portName] = array_pad(explode('|', $formData['route']), 2, 'Surigao City Port');

        $approvedRouteNames = array_column(self::operatorRoutes(), 'route');
        if (! in_array($routeName, $approvedRouteNames, true)) {
            return redirect()->route('operator.module', 'trip-schedule')
                ->withErrors(['route' => 'Please select a route that has been approved by the administrator.']);
        }

        $seatCapacity = (int) ($formData['capacity'] ?? 40);
        $tripStatus = $formData['status'] ?? 'Available';

        $loggedInUser = $request->session()->get('user', []);
        $vesselName = $loggedInUser['lantsa'] ?? 'Lantsa';
        $businessName = $loggedInUser['business'] ?? 'Operator Business';

        $nextTripNumber = Trip::count() + 300;
        do {
            $tripCode = 'TS-'.$nextTripNumber++;
        } while (Trip::where('code', $tripCode)->exists());

        Trip::create([
            'code' => $tripCode,
            'departure' => $formData['departure'],
            'arrival' => '12:00 PM',
            'date' => date('M d, Y'),
            'route' => $routeName,
            'port' => $portName,
            'lantsa' => $vesselName,
            'operator' => $businessName,
            'capacity' => $seatCapacity,
            'reserved' => 0,
            'seats_left' => $tripStatus === 'Not Available' ? 'Not Available' : ($seatCapacity.' left'),
            'cargo_count' => 0,
            'status' => $tripStatus,
            'op_status' => $tripStatus,
        ]);

        return redirect()->route('operator.module', 'trip-schedule')
            ->with('status', 'Added crossing '.$routeName.' at '.$formData['departure'].' ('.$seatCapacity.' seats, '.$tripStatus.') for '.$vesselName.'.');
    }

    public function tripUpdate(Request $request)
    {
        $formData = $request->validate([
            'id' => 'required|string',
            'route' => 'required|string|max:100',
            'port' => 'required|string|max:100',
            'departure' => 'required|string|max:30',
            'capacity' => 'required|integer|min:1|max:200',
            'reserved' => 'required|integer|min:0|max:200',
            'status' => 'required|in:Available,Almost Full,Boarding,On Going,Scheduled,Completed,Not Available',
        ]);

        $seatCapacity = (int) $formData['capacity'];
        $reservedSeats = min($seatCapacity, (int) $formData['reserved']);
        $remainingSeats = max(0, $seatCapacity - $reservedSeats);
        $seatsLeftLabel = $formData['status'] === 'Not Available'
            ? 'Not Available'
            : ($remainingSeats === 0 ? 'Full' : $remainingSeats.' left');

        Trip::where('code', $formData['id'])
            ->where('lantsa', $this->currentVessel())
            ->update([
                'route' => $formData['route'],
                'port' => $formData['port'],
                'departure' => $formData['departure'],
                'capacity' => $seatCapacity,
                'reserved' => $reservedSeats,
                'seats_left' => $seatsLeftLabel,
                'status' => $formData['status'],
                'op_status' => $formData['status'],
            ]);

        return redirect()->route('operator.module', 'trip-schedule')
            ->with('status', 'Trip '.$formData['id'].' updated ('.$formData['route'].' · '.$formData['departure'].').');
    }

    public function tripStatus(Request $request, string $tripCode)
    {
        $formData = $request->validate([
            'status' => 'required|in:Available,Almost Full,Boarding,On Going,Scheduled,Completed,Not Available',
        ]);

        $trip = Trip::where('code', $tripCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if ($trip) {
            $remainingSeats = max(0, (int) $trip->capacity - (int) $trip->reserved);
            $trip->status = $formData['status'];
            $trip->op_status = $formData['status'];
            $trip->seats_left = $formData['status'] === 'Not Available'
                ? 'Not Available'
                : ($remainingSeats === 0 ? 'Full' : $remainingSeats.' left');
            $trip->save();
        }

        return redirect()->route('operator.module', 'trip-schedule')
            ->with('status', 'Trip status updated to '.$formData['status'].'.');
    }

    public function tripDelete(string $tripCode)
    {
        Trip::where('code', $tripCode)
            ->where('lantsa', $this->currentVessel())
            ->delete();

        return redirect()->route('operator.module', 'trip-schedule')
            ->with('status', 'Trip '.$tripCode.' deleted from schedule.');
    }

    // ---------- WAITING LIST ACTIONS ----------

    public function waitlistPromote(string $referenceCode)
    {
        $manifest = Manifest::where('ref', $referenceCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if ($manifest && $manifest->status !== 'Moved to seat') {
            $manifest->status = 'Moved to seat';
            $manifest->save();

            PassengerTransaction::where('ref', $referenceCode)
                ->update(['status' => 'Moved to seat']);

            $tripQuery = Trip::where('lantsa', $manifest->lantsa);
            if ($manifest->trip_code) {
                $tripQuery->where('code', $manifest->trip_code);
            } else {
                $tripQuery->where('route', $manifest->route);
            }
            $tripModel = $tripQuery->first();
            if ($tripModel) {
                $newReservedCount = min($tripModel->capacity, $tripModel->reserved + (int) $manifest->passengers);
                $remainingSeats = max(0, $tripModel->capacity - $newReservedCount);
                $tripModel->reserved = $newReservedCount;
                $tripModel->seats_left = $remainingSeats === 0 ? 'Full' : $remainingSeats.' left';
                if ($remainingSeats === 0 && ! in_array($tripModel->op_status, ['Completed', 'Cancelled', 'Not Available'], true)) {
                    $tripModel->op_status = 'Full';
                }
                $tripModel->save();
            }
        }

        return redirect()->route('operator.module', 'waiting-list')
            ->with('status', 'Passenger '.$referenceCode.' moved from waiting list to a confirmed seat and notified.');
    }

    public function waitlistDelete(string $referenceCode)
    {
        $manifest = Manifest::where('ref', $referenceCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if ($manifest) {
            if (self::manifestOccupiesSeats($manifest)) {
                $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
            }
            $manifest->delete();

            PassengerTransaction::where('ref', $referenceCode)
                ->update(['status' => 'Cancelled']);
        }

        return redirect()->route('operator.module', 'waiting-list')
            ->with('status', 'Waiting list entry '.$referenceCode.' removed.');
    }

    // ---------- CHECK-IN & QR TICKET VERIFICATION ----------

    public function checkinVerify(Request $request)
    {
        $formData = $request->validate([
            'ref' => 'required|string|max:40',
            'ticket_type' => 'nullable|in:auto,passenger,waitlist,cargo',
        ]);
        $referenceCode = trim($formData['ref']);
        $ticketType = $formData['ticket_type'] ?? 'passenger';
        $vesselName = $this->currentVessel();

        // 1. Check Cargo tickets assigned to this operator's vessel
        $cargo = Cargo::whereRaw('LOWER(ref) = ?', [strtolower($referenceCode)])
            ->where('lantsa', $vesselName)
            ->first();
        if ($cargo) {
            $cargo->status = 'In transit';
            $cargo->save();

            PassengerTransaction::where('ref', $cargo->ref)
                ->update(['status' => 'In transit']);

            return redirect()->route('operator.module', 'check-in')
                ->with('status', 'QR Ticket Verified [CARGO]: Tracking '.$cargo->ref.' ('.$cargo->items.', '.$cargo->qty.' items from '.$cargo->sender.' to '.$cargo->receiver.') checked in and marked In transit.');
        }

        // 2. Check Waiting list / Passenger manifest records assigned to this operator's vessel
        $manifest = Manifest::whereRaw('LOWER(ref) = ?', [strtolower($referenceCode)])
            ->where('lantsa', $vesselName)
            ->first();
        if ($manifest) {
            $wasWaitlist = ($manifest->status === 'Waiting' || $manifest->is_waitlist || $ticketType === 'waitlist');
            $previouslyOccupiedSeats = self::manifestOccupiesSeats($manifest);

            $manifest->status = 'Checked in';
            $manifest->save();

            PassengerTransaction::where('ref', $manifest->ref)
                ->update(['status' => 'Checked in']);

            if (! $previouslyOccupiedSeats) {
                $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                self::adjustTripReservedSeats($trip, (int) $manifest->passengers);
            }

            $ticketLabel = $wasWaitlist ? 'WAITLIST PASSENGER' : 'PASSENGER';

            return redirect()->route('operator.module', 'check-in')
                ->with('status', 'QR Ticket Verified ['.$ticketLabel.']: '.$manifest->name.' (Ref: '.$manifest->ref.', '.$manifest->passengers.' pax, Cargo: '.($manifest->cargo_desc ?: 'None').') is now Checked in.');
        }

        return redirect()->route('operator.module', 'check-in')
            ->with('status', 'QR Ticket / Reference "'.$referenceCode.'" not found in Passenger, Waiting List, or Cargo records.');
    }

    public function checkinDelete(string $referenceCode)
    {
        $manifest = Manifest::where('ref', $referenceCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if ($manifest) {
            if (self::manifestOccupiesSeats($manifest)) {
                $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
            }
            $manifest->delete();

            PassengerTransaction::where('ref', $referenceCode)
                ->update(['status' => 'Cancelled']);
        }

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
        $formData = $request->validate([
            'sender' => 'required|string|max:100',
            'sender_contact' => 'required|string|max:25',
            'receiver' => 'required|string|max:100',
            'receiver_contact' => 'required|string|max:25',
            'route' => 'nullable|string|max:100',
            'fee' => 'nullable|integer|min:0',
            'cargo_name' => 'nullable|array',
            'cargo_name.*' => 'nullable|string|max:80',
            'cargo_qty' => 'nullable|array',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
            'items' => 'nullable|string|max:150',
            'qty' => 'nullable|integer|min:1|max:99',
        ]);

        $parsedItems = [];
        $totalQuantity = 0;
        foreach (($formData['cargo_name'] ?? []) as $index => $cargoName) {
            $cargoName = trim((string) $cargoName);
            if ($cargoName === '') {
                continue;
            }
            $cargoQuantity = max(1, (int) ($formData['cargo_qty'][$index] ?? 1));
            $parsedItems[] = $cargoName.' ('.$cargoQuantity.')';
            $totalQuantity += $cargoQuantity;
        }

        if (empty($parsedItems)) {
            $itemsDescription = $formData['items'] ?? 'General Cargo';
            $totalQuantity = max(1, (int) ($formData['qty'] ?? 1));
        } else {
            $itemsDescription = implode(', ', $parsedItems);
        }

        $cargoFee = ! empty($formData['fee']) ? (int) $formData['fee'] : ($totalQuantity * self::CARGO_FEE);
        $vesselName = $this->currentVessel() ?: $request->session()->get('user.lantsa', 'Lantsa');
        $routeName = $formData['route'] ?? 'Surigao City → Dinagat';
        $referenceCode = self::generateReferenceCode(Cargo::class, self::CARGO_TICKET_PREFIX);
        $trip = self::findTripForRecord(null, $vesselName, $routeName);

        Cargo::create([
            'ref' => $referenceCode,
            'user_id' => $request->session()->get('user.id'),
            'trip_code' => $trip?->code,
            'sender' => $formData['sender'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => $itemsDescription,
            'qty' => $totalQuantity,
            'route' => $routeName,
            'departure' => $trip?->departure ?? '12:00 PM',
            'lantsa' => $vesselName,
            'fee' => $cargoFee,
            'status' => 'Pending',
        ]);

        self::adjustTripCargoCount($trip, $totalQuantity);

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' ('.$itemsDescription.' · ₱'.$cargoFee.') recorded for '.$vesselName.'.');
    }

    public function cargoAmount(Request $request)
    {
        $formData = $request->validate([
            'ref' => 'required|string',
            'fee' => 'required|integer|min:1',
        ]);

        $cargo = Cargo::where('ref', $formData['ref'])
            ->where('lantsa', $this->currentVessel())
            ->first();

        if ($cargo) {
            $cargo->fee = (int) $formData['fee'];
            $cargo->save();

            PassengerTransaction::where('ref', $cargo->ref)
                ->update(['total' => (int) $formData['fee']]);
        }

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$formData['ref'].' total amount set to ₱'.number_format((int) $formData['fee']).'.');
    }

    public function cargoUpdate(Request $request)
    {
        $formData = $request->validate([
            'ref' => 'required|string',
            'sender' => 'required|string|max:100',
            'sender_contact' => 'required|string|max:25',
            'receiver' => 'required|string|max:100',
            'receiver_contact' => 'required|string|max:25',
            'items' => 'required|string|max:180',
            'qty' => 'required|integer|min:1|max:99',
            'fee' => 'required|integer|min:0',
            'status' => 'required|in:Pending,In transit,Delivered,Failed',
        ]);

        $cargo = Cargo::where('ref', $formData['ref'])
            ->where('lantsa', $this->currentVessel())
            ->first();

        if ($cargo) {
            $oldQty = (int) $cargo->qty;
            $oldActive = ! in_array($cargo->status, ['Cancelled', 'Failed'], true);
            $newQty = (int) $formData['qty'];
            $newActive = ! in_array($formData['status'], ['Cancelled', 'Failed'], true);

            $cargo->update([
                'sender' => $formData['sender'],
                'sender_contact' => $formData['sender_contact'],
                'receiver' => $formData['receiver'],
                'receiver_contact' => $formData['receiver_contact'],
                'items' => $formData['items'],
                'qty' => $newQty,
                'fee' => (int) $formData['fee'],
                'status' => $formData['status'],
            ]);

            $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
            $delta = ($newActive ? $newQty : 0) - ($oldActive ? $oldQty : 0);
            self::adjustTripCargoCount($trip, $delta);

            PassengerTransaction::where('ref', $cargo->ref)->update([
                'name' => $formData['sender'],
                'sender' => $formData['sender'],
                'sender_contact' => $formData['sender_contact'],
                'receiver' => $formData['receiver'],
                'receiver_contact' => $formData['receiver_contact'],
                'items' => $formData['items'],
                'cargo_qty' => $newQty,
                'qty' => $newQty,
                'total' => (int) $formData['fee'],
                'status' => $formData['status'],
            ]);
        }

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$formData['ref'].' details updated.');
    }

    public function cargoStatus(Request $request, string $referenceCode)
    {
        $formData = $request->validate(['status' => 'required|in:Pending,In transit,Delivered,Failed']);

        $cargo = Cargo::where('ref', $referenceCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if ($cargo) {
            $oldActive = ! in_array($cargo->status, ['Cancelled', 'Failed'], true);
            $newActive = ! in_array($formData['status'], ['Cancelled', 'Failed'], true);

            $cargo->status = $formData['status'];
            $cargo->save();

            if ($oldActive !== $newActive) {
                $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
                self::adjustTripCargoCount($trip, $newActive ? (int) $cargo->qty : -((int) $cargo->qty));
            }

            PassengerTransaction::where('ref', $cargo->ref)
                ->update(['status' => $formData['status']]);
        }

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' updated to "'.$formData['status'].'".');
    }

    public function cargoDelete(string $referenceCode)
    {
        $cargo = Cargo::where('ref', $referenceCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if ($cargo) {
            if (! in_array($cargo->status, ['Cancelled', 'Failed'], true)) {
                $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
                self::adjustTripCargoCount($trip, -((int) $cargo->qty));
            }
            $cargo->delete();

            PassengerTransaction::where('ref', $referenceCode)
                ->update(['status' => 'Cancelled']);
        }

        return redirect()->route('operator.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' deleted from cargo list.');
    }

    // ---------- REPORTS, NOTIFICATIONS & PROFILE ----------

    public function reportsExport()
    {
        $vesselName = session('user')['lantsa'] ?? null;
        $tripList = self::tripScheduleRecords($vesselName);
        $csvRows = [
            ['Departure', 'Route', 'Passengers (Reserved/Cap)', 'Passenger Revenue (PHP)', 'Cargo Items', 'Cargo Freight (PHP)', 'Total Gross Revenue (PHP)', 'Status'],
        ];

        $totalPassengers = 0;
        $totalSeatCapacity = 0;
        $totalPassengerRevenue = 0;
        $totalCargoItems = 0;
        $totalCargoRevenue = 0;

        foreach ($tripList as $trip) {
            $reservedPassengers = (int) ($trip['reserved'] ?? 0);
            $seatCapacity = (int) ($trip['capacity'] ?? 40);
            $passengerRevenue = $reservedPassengers * 150;
            $cargoItems = (int) ($trip['cargo_count'] ?? 0);
            $cargoRevenue = $cargoItems * 25;
            $grossRevenue = $passengerRevenue + $cargoRevenue;

            $totalPassengers += $reservedPassengers;
            $totalSeatCapacity += $seatCapacity;
            $totalPassengerRevenue += $passengerRevenue;
            $totalCargoItems += $cargoItems;
            $totalCargoRevenue += $cargoRevenue;

            $csvRows[] = [
                $trip['departure'],
                $trip['route'],
                $reservedPassengers.' / '.$seatCapacity,
                $passengerRevenue,
                $cargoItems,
                $cargoRevenue,
                $grossRevenue,
                $trip['op_status'] ?? $trip['status'],
            ];
        }

        $csvRows[] = [
            'TOTAL',
            count($tripList).' Trips',
            $totalPassengers.' / '.$totalSeatCapacity.' seats',
            $totalPassengerRevenue,
            $totalCargoItems.' items',
            $totalCargoRevenue,
            $totalPassengerRevenue + $totalCargoRevenue,
            '',
        ];

        return self::csvDownload('operator-operations-revenue.csv', $csvRows);
    }

    public function notificationRead(string $notificationId)
    {
        $readIds = session('operator_notif_read', []);
        if (! in_array($notificationId, $readIds, true)) {
            $readIds[] = $notificationId;
        }
        session(['operator_notif_read' => $readIds]);

        return redirect()->route('operator.module', 'notifications')
            ->with('status', 'Notification marked as read.');
    }

    public function notificationsReadAll()
    {
        session(['operator_notif_all_read' => true]);

        return redirect()->route('operator.module', 'notifications')
            ->with('status', 'All operator notifications marked as read.');
    }

    public function profileSave(Request $request)
    {
        $formData = $request->validate([
            'business' => 'required|string|max:100',
            'lantsa' => 'required|string|max:100',
            'service' => 'nullable|string|max:60',
            'seats' => 'nullable|integer|min:0|max:200',
            'email' => 'required|email|max:100',
            'contact' => 'required|string|max:20',
            'address' => 'required|string|max:150',
        ]);

        $formData['service'] = $formData['service'] ?? 'Passenger & Cargo';
        $formData['seats'] = (int) ($formData['seats'] ?? 40);

        $operatorUser = self::currentUser();
        if ($operatorUser) {
            if (self::accountExists($operatorUser->username, $formData['email'], $operatorUser->id)) {
                return redirect()->back()
                    ->withErrors(['email' => 'That email address is already used by another account.'])
                    ->withInput();
            }

            $previousVesselName = (string) ($operatorUser->lantsa ?? '');
            $previousBusinessName = (string) ($operatorUser->business ?? '');
            $newVesselName = trim($formData['lantsa']);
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

            if ($previousVesselName !== '' && $previousVesselName !== $newVesselName) {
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
        }

        session(['operator_profile' => array_merge($formData, ['seats' => (string) $formData['seats']])]);

        return redirect()->route('operator.module', 'profile')
            ->with('status', 'Business & vessel profile updated.');
    }

    public function profilePassword(Request $request)
    {
        $formData = $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required_without:password|nullable|string|min:6|confirmed',
            'password' => 'required_without:new_password|nullable|string|min:6|confirmed',
        ]);

        $newPassword = $formData['new_password'] ?? $formData['password'] ?? null;
        $operatorUser = self::currentUser();
        if (! $operatorUser || ! Hash::check($formData['current_password'], $operatorUser->password)) {
            return redirect()->back()
                ->withErrors(['current_password' => 'Your current password is incorrect.']);
        }

        $operatorUser->password = Hash::make((string) $newPassword);
        $operatorUser->save();

        return redirect()->route('operator.module', 'profile')
            ->with('status', 'Operator account password updated.');
    }

    public function profilePreferences(Request $request)
    {
        $preferences = [
            'auto_waitlist_promote' => $request->boolean('auto_waitlist_promote'),
            'qr_sound_alert' => $request->boolean('qr_sound_alert'),
            'cargo_sms_receipt' => $request->boolean('cargo_sms_receipt'),
        ];

        $sessionUser = session('user', []);
        if (! empty($sessionUser['id'])) {
            $operatorUser = User::find($sessionUser['id']);
            if ($operatorUser) {
                $operatorUser->preferences = $preferences;
                $operatorUser->save();
            }
        }

        session(['operator_prefs' => $preferences]);

        return redirect()->route('operator.module', 'profile')
            ->with('status', 'Operator operational preferences saved.');
    }
}
