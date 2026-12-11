<?php

namespace App\Http\Controllers\Operator;

use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Services\TripLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Manages vessel trip scheduling, status transitions, seat layout configuration, and manual seat assignments.
 */
class OperatorTripController extends OperatorBaseController
{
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
            'status' => 'nullable|in:Available,Almost Full,Full,Cargo Only,Boarding,On Going,Scheduled,Arrived,Completed,Cancelled,Not Available',
        ], [
            'departure.regex' => 'Departure time must be in valid format (e.g. 08:30 AM).',
            'arrival.regex' => 'Arrival time must be in valid format (e.g. 10:00 AM).',
        ]);

        $routeParts = explode('|', $formData['route']);
        $routeName = $routeParts[0];
        $portName = $routeParts[1] ?? 'Surigao City Port';

        $routeNorm = strtolower(TripLifecycleService::normalizeRouteLabel($routeName));
        $matchedApprovedRoute = collect(self::operatorRoutes(true))->first(function ($ar) use ($routeNorm) {
            return strtolower(TripLifecycleService::normalizeRouteLabel((string) ($ar['route'] ?? ''))) === $routeNorm;
        });
        if ($matchedApprovedRoute === null) {
            return redirect()->route('operator.module', 'trip-schedule')
                ->withErrors(['route' => 'Please select an active route that has been approved by the administrator.'])
                ->withInput();
        }

        $isCargoOnlyRoute = ($matchedApprovedRoute['type'] ?? '') === 'Cargo Only';
        $isPassengerOnlyRoute = ($matchedApprovedRoute['type'] ?? '') === 'Passenger Only';
        $seatCapacity = $isCargoOnlyRoute ? 0 : (int) ($formData['capacity'] ?? ($matchedApprovedRoute['seats'] ?? 40));
        $cargoCapacity = $isPassengerOnlyRoute ? 0 : max(1, (int) ($matchedApprovedRoute['cargo_capacity'] ?? 50));
        $tripStatus = $formData['status'] ?? ($seatCapacity === 0 ? 'Cargo Only' : 'Available');
        if ($seatCapacity === 0 && ! in_array($tripStatus, self::CLOSED_TRIP_STATUSES, true) && $tripStatus !== 'Boarding') {
            $tripStatus = 'Cargo Only';
        }
        $seatsLeftLabel = TripLifecycleService::resolveSeatsLeftLabel($seatCapacity, 0, $tripStatus);

        $loggedInUser = $request->session()->get('user', []);
        $vesselName = $loggedInUser['lantsa'] ?? 'Lantsa';
        $businessName = $loggedInUser['business'] ?? 'Operator Business';
        $tripCode = self::nextSequentialCode(Trip::class, 'code', 'TS-', Trip::count() + 300);

        $arrivalTime = ! empty($formData['arrival'])
            ? strtoupper(trim((string) $formData['arrival']))
            : self::estimateArrivalTime($formData['departure']);

        $hasExplicitDims = $request->filled('left_rows') && $request->filled('left_cols') && $request->filled('right_rows') && $request->filled('right_cols');
        $dims = Trip::dimensionsForCapacity($seatCapacity);
        $leftRows = $hasExplicitDims ? (int) $formData['left_rows'] : $dims['left_rows'];
        $leftCols = $hasExplicitDims ? (int) $formData['left_cols'] : $dims['left_cols'];
        $rightRows = $hasExplicitDims ? (int) $formData['right_rows'] : $dims['right_rows'];
        $rightCols = $hasExplicitDims ? (int) $formData['right_cols'] : $dims['right_cols'];

        $createdTrip = Trip::create([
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
            'cargo_capacity' => $cargoCapacity,
            'status' => $tripStatus,
            'op_status' => $tripStatus,
        ]);

        if ($tripStatus === 'Arrived') {
            TripLifecycleService::markTripArrived($createdTrip);
        }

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
            'capacity' => 'nullable|integer|min:0|max:200',
            'reserved' => 'nullable|integer|min:0|max:200',
            'status' => 'required|in:Available,Almost Full,Full,Cargo Only,Boarding,On Going,Scheduled,Arrived,Completed,Cancelled,Not Available',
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

        $matchedRoute = null;
        $formNormRoute = strtolower(TripLifecycleService::normalizeRouteLabel($formData['route']));
        foreach (self::operatorRoutes(true) as $approvedRoute) {
            if (strtolower(TripLifecycleService::normalizeRouteLabel((string) ($approvedRoute['route'] ?? ''))) === $formNormRoute) {
                $matchedRoute = $approvedRoute;
                break;
            }
        }

        if ($formData['route'] !== $trip->route && $matchedRoute === null) {
            return redirect()->route('operator.module', 'trip-schedule')
                ->withErrors(['route' => 'Please select an active route that has been approved by the administrator.'])
                ->withInput();
        }

        $seatCapacity = (int) ($formData['capacity'] ?? $trip->capacity);
        $activeBookedSeats = (int) Manifest::where('trip_code', $trip->code)
            ->whereNotIn('status', ['Cancelled', 'Waiting'])
            ->sum('passengers');

        if ($seatCapacity < $activeBookedSeats) {
            return redirect()->route('operator.module', 'trip-schedule')
                ->withErrors(['capacity' => 'Cannot reduce seat capacity to '.$seatCapacity.' while '.$activeBookedSeats.' active passenger seat(s) are booked on this crossing.'])
                ->withInput();
        }

        $tripStatus = $formData['status'];
        $routeIsCargoOnly = ($matchedRoute['type'] ?? '') === 'Cargo Only';

        if ($routeIsCargoOnly && $activeBookedSeats === 0) {
            $seatCapacity = 0;
            if (! in_array($tripStatus, self::CLOSED_TRIP_STATUSES, true) && $tripStatus !== 'Boarding') {
                $tripStatus = 'Cargo Only';
            }
        } elseif (! $routeIsCargoOnly && $seatCapacity === 0 && in_array($tripStatus, ['Available', 'Almost Full', 'Scheduled', 'Boarding'], true)) {
            $seatCapacity = max(1, (int) ($matchedRoute['seats'] ?? 0) ?: (int) session('user.seats', 40));
        }

        $reservedSeats = $seatCapacity === 0 ? 0 : min($seatCapacity, (int) ($formData['reserved'] ?? $trip->reserved));
        $remainingSeats = max(0, $seatCapacity - $reservedSeats);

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

        $currentGridCapacity = ((int) $trip->left_rows * (int) $trip->left_cols) + ((int) $trip->right_rows * (int) $trip->right_cols);
        $dimUpdates = [];
        if ($seatCapacity !== (int) $trip->capacity || ($seatCapacity > 0 && $currentGridCapacity !== $seatCapacity)) {
            $dimUpdates = Trip::dimensionsForCapacity($seatCapacity);
        }

        $trip->update(array_merge([
            'route' => $formData['route'],
            'port' => $formData['port'],
            'departure' => $formData['departure'],
            'arrival' => $arrivalTime,
            'capacity' => $seatCapacity,
            'reserved' => $reservedSeats,
            'seats_left' => $seatsLeftLabel,
            'status' => $tripStatus,
            'op_status' => $tripStatus,
        ], $dimUpdates));

        if ($tripStatus === 'Arrived') {
            TripLifecycleService::markTripArrived($trip);
        }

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
            'status' => 'required|in:Available,Almost Full,Full,Cargo Only,Boarding,On Going,Scheduled,Arrived,Completed,Cancelled,Not Available',
        ]);

        $trip = Trip::where('code', $tripCode)
            ->where('lantsa', $this->currentVessel())
            ->first();

        if (! $trip) {
            return redirect()->route('operator.module', 'trip-schedule')
                ->withErrors(['trip' => 'Trip '.$tripCode.' could not be found for your vessel.']);
        }

        if ($formData['status'] === 'Arrived') {
            TripLifecycleService::markTripArrived($trip);
            $this->recordActivity('Trip Schedule', 'Marked trip Arrived at destination and archived to reports', $tripCode);

            return redirect()->route('operator.module', 'trip-schedule')
                ->with('status', 'Trip '.$tripCode.' marked Arrived. Records saved to Reports and active manifest/cargo list refreshed.');
        }

        if ($formData['status'] === 'Cargo Only') {
            $activeBookedSeats = (int) Manifest::where('trip_code', $trip->code)
                ->whereNotIn('status', ['Cancelled', 'Waiting'])
                ->sum('passengers');
            if ($activeBookedSeats > 0) {
                return redirect()->route('operator.module', 'trip-schedule')
                    ->withErrors(['status' => 'Cannot switch trip to Cargo Only while active passenger seats are booked.']);
            }
            $trip->capacity = 0;
            $trip->reserved = 0;
        } elseif (in_array($formData['status'], ['Available', 'Almost Full', 'Scheduled', 'Boarding'], true) && (int) $trip->capacity === 0) {
            $matchedRoute = collect(self::operatorRoutes(false))->firstWhere('route', $trip->route);
            if ($matchedRoute && ($matchedRoute['type'] ?? '') === 'Cargo Only') {
                return redirect()->route('operator.module', 'trip-schedule')
                    ->withErrors(['status' => 'This route is set to Cargo Only. Update the route service type in My Vessel & Routes first.']);
            }
            $trip->capacity = max(1, (int) session('user.seats', 40));
        }

        $trip->status = $formData['status'];
        $trip->op_status = $formData['status'];
        $trip->seats_left = TripLifecycleService::resolveSeatsLeftLabel((int) $trip->capacity, (int) $trip->reserved, $formData['status']);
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
}
