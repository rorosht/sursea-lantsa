<?php

namespace App\Http\Controllers\Admin;

use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\RouteRequest;
use App\Models\Trip;
use App\Services\TripLifecycleService;
use Illuminate\Http\Request;

/**
 * Manages registered lantsa vessels, route statuses, port-wide trip schedules, and schedule exports.
 */
class AdminFleetController extends AdminBaseController
{
    public function lantsaStore(Request $request)
    {
        $formData = $request->validate([
            'lantsa' => 'required|string|max:100',
            'operator' => 'required|string|max:100',
            'type' => 'required|in:Passenger & Cargo,Passenger Only,Cargo Only',
            'origin' => 'required_without:route|nullable|string|max:60',
            'destination' => 'required_without:route|nullable|string|max:60',
            'route' => 'nullable|string|max:100',
            'seats' => 'nullable|integer|min:0|max:200',
            'cargo_capacity' => 'nullable|integer|min:0|max:500',
            'port' => 'nullable|string|max:100',
        ]);

        if ($formData['type'] === 'Cargo Only' && $request->filled('seats') && (int) $request->input('seats') > 0) {
            return redirect()->route('admin.module', 'lantsa-routes')
                ->withErrors(['seats' => 'Passenger seat capacity cannot be set for a Cargo Only vessel/route.'])
                ->withInput();
        }
        if ($formData['type'] === 'Passenger Only' && $request->filled('cargo_capacity') && (int) $request->input('cargo_capacity') > 0) {
            return redirect()->route('admin.module', 'lantsa-routes')
                ->withErrors(['cargo_capacity' => 'Cargo capacity cannot be set for a Passenger Only vessel/route.'])
                ->withInput();
        }

        $origin = trim((string) ($formData['origin'] ?? ''));
        $destination = trim((string) ($formData['destination'] ?? ''));

        if ($origin !== '' || $destination !== '') {
            if ($origin === '' || $destination === '' || strcasecmp($origin, $destination) === 0) {
                return redirect()->route('admin.module', 'lantsa-routes')
                    ->withErrors(['destination' => 'Origin and destination must be different.'])
                    ->withInput();
            }
            $resolvedRoute = $origin.' → '.$destination;
        } else {
            $resolvedRoute = TripLifecycleService::normalizeRouteLabel((string) ($formData['route'] ?? ''));
        }

        $vesselCode = self::nextSequentialCode(Lantsa::class, 'code', 'LR-', Lantsa::count() + 10);
        $seatLimit = $formData['type'] === 'Cargo Only' ? 0 : max(1, (int) ($formData['seats'] ?? 40));
        $cargoCapacity = $formData['type'] === 'Passenger Only' ? 0 : max(1, (int) ($formData['cargo_capacity'] ?? 60));

        Lantsa::create([
            'code' => $vesselCode,
            'lantsa' => $formData['lantsa'],
            'operator' => $formData['operator'],
            'type' => $formData['type'],
            'route' => $resolvedRoute,
            'port' => ($formData['port'] ?? '') ?: 'Surigao City Port',
            'seats' => $seatLimit,
            'cargo_limit' => $cargoCapacity.' items',
            'fare' => self::PASSENGER_FARE,
            'cargo_fee' => $formData['type'] === 'Passenger Only' ? 0 : self::CARGO_FEE,
            'status' => 'Active',
        ]);

        $this->recordAudit('Lantsa & Routes', 'Registered vessel '.$formData['lantsa'], $vesselCode.' ('.$resolvedRoute.')');

        return redirect()->route('admin.module', 'lantsa-routes')
            ->with('status', $formData['lantsa'].' ('.$formData['type'].') was registered and assigned to '.$resolvedRoute.'.');
    }

    public function lantsaStatus(Request $request, string $vesselCode)
    {
        $formData = $request->validate(['status' => 'required|in:Active,Suspended']);

        $updated = false;
        $vessel = Lantsa::where('code', $vesselCode)->first();
        if ($vessel) {
            $vessel->status = $formData['status'];
            $vessel->save();
            $updated = true;
        } elseif (strlen($vesselCode) >= 3 && substr($vesselCode, 0, 3) === 'LR-') {
            $requestCode = substr($vesselCode, 3);
            $updated = RouteRequest::where('code', $requestCode)->update([
                'operator_status' => $formData['status'],
            ]) > 0;
        }

        if (! $updated) {
            return redirect()->route('admin.module', 'lantsa-routes')
                ->withErrors(['lantsa' => 'Vessel record '.$vesselCode.' could not be found.']);
        }

        $this->recordAudit('Lantsa & Routes', 'Updated vessel status to '.$formData['status'], $vesselCode);

        return redirect()->route('admin.module', 'lantsa-routes')
            ->with('status', 'Vessel operating status updated to '.$formData['status'].'.');
    }

    public function lantsaDelete(string $vesselCode)
    {
        Lantsa::where('code', $vesselCode)->delete();
        if (strlen($vesselCode) >= 3 && substr($vesselCode, 0, 3) === 'LR-') {
            RouteRequest::where('code', substr($vesselCode, 3))->delete();
        }

        $this->recordAudit('Lantsa & Routes', 'Deleted vessel from directory', $vesselCode);

        return redirect()->route('admin.module', 'lantsa-routes')
            ->with('status', 'Vessel '.$vesselCode.' removed from directory.');
    }

    public function tripStore(Request $request)
    {
        $formData = $request->validate([
            'lantsa' => 'required|string',
            'route' => 'required|string',
            'departure' => ['required', 'string', 'max:30', 'regex:/^(0?[1-9]|1[0-2]):[0-5]\d\s?(AM|PM)$/i'],
            'arrival' => ['nullable', 'string', 'max:30', 'regex:/^(0?[1-9]|1[0-2]):[0-5]\d\s?(AM|PM)$/i'],
            'status' => 'required|in:Scheduled,Boarding,On Going,Cargo Only',
        ], [
            'departure.regex' => 'Departure time must be in valid format (e.g. 08:30 AM).',
            'arrival.regex' => 'Arrival time must be in valid format (e.g. 10:00 AM).',
        ]);

        $lantsaParts = explode('|', $formData['lantsa']);
        $vesselName = $lantsaParts[0];
        $operatorName = ($lantsaParts[1] ?? '') ?: 'Operator';
        $seatCapacityText = $lantsaParts[2] ?? '40';

        $routeParts = explode('|', $formData['route']);
        $routeName = $routeParts[0];
        $portName = $routeParts[1] ?? 'Surigao City Port';

        $vesselRecord = collect(self::lantsaRecords())->firstWhere('lantsa', $vesselName);
        if ($vesselRecord && in_array($vesselRecord['status'] ?? '', ['Suspended', 'Not Available'], true)) {
            return redirect()->route('admin.module', 'trip-schedule')
                ->withErrors(['lantsa' => $vesselName.' is currently '.$vesselRecord['status'].' and cannot be scheduled.'])
                ->withInput();
        }

        $tripCode = self::nextSequentialCode(Trip::class, 'code', 'TS-', Trip::count() + 200);
        $seatCapacity = $formData['status'] === 'Cargo Only' ? 0 : max(0, (int) $seatCapacityText);
        $tripStatus = ($seatCapacity === 0 && $formData['status'] !== 'On Going') ? 'Cargo Only' : $formData['status'];
        $seatsLeftLabel = TripLifecycleService::resolveSeatsLeftLabel($seatCapacity, 0, $tripStatus);
        $opStatus = $tripStatus;

        $arrivalTime = ! empty($formData['arrival'])
            ? strtoupper(trim((string) $formData['arrival']))
            : self::estimateArrivalTime($formData['departure']);

        $dims = Trip::dimensionsForCapacity($seatCapacity);
        $cargoCapacity = ($vesselRecord['type'] ?? '') === 'Passenger Only'
            ? 0
            : max(1, (int) ($vesselRecord['cargo_capacity'] ?? 50));

        Trip::create([
            'code' => $tripCode,
            'departure' => $formData['departure'],
            'arrival' => $arrivalTime,
            'date' => date('M d, Y'),
            'route' => $routeName,
            'port' => $portName,
            'lantsa' => $vesselName,
            'operator' => $operatorName,
            'capacity' => $seatCapacity,
            'left_rows' => $dims['left_rows'],
            'left_cols' => $dims['left_cols'],
            'right_rows' => $dims['right_rows'],
            'right_cols' => $dims['right_cols'],
            'reserved' => 0,
            'seats_left' => $seatsLeftLabel,
            'cargo_count' => 0,
            'cargo_capacity' => $cargoCapacity,
            'status' => $tripStatus,
            'op_status' => $opStatus,
        ]);

        $this->recordAudit('Trip Schedule', 'Scheduled new crossing', $tripCode.' ('.$vesselName.' · '.$routeName.')');

        return redirect()->route('admin.module', 'trip-schedule')
            ->with('status', 'New crossing scheduled for '.$vesselName.' on '.$routeName.' at '.$formData['departure'].'.');
    }

    public function tripStatus(Request $request, string $tripCode)
    {
        $formData = $request->validate([
            'status' => 'required|in:Available,Almost Full,Full,Cargo Only,Scheduled,Boarding,On Going,Arrived,Completed,Cancelled,Not Available',
        ]);

        $trip = Trip::where('code', $tripCode)->first();
        if (! $trip) {
            return redirect()->route('admin.module', 'trip-schedule')
                ->withErrors(['trip' => 'Trip '.$tripCode.' could not be found.']);
        }

        if ($formData['status'] === 'Arrived') {
            TripLifecycleService::markTripArrived($trip);
            $this->recordAudit('Trip Schedule', 'Marked trip Arrived and archived to reports', $tripCode);

            return redirect()->route('admin.module', 'trip-schedule')
                ->with('status', 'Trip '.$tripCode.' marked Arrived. Records archived to Reports and active manifest/cargo list refreshed.');
        }

        $trip->status = $formData['status'];
        $trip->op_status = $formData['status'];
        $trip->seats_left = TripLifecycleService::resolveSeatsLeftLabel((int) $trip->capacity, (int) $trip->reserved, $formData['status']);
        $trip->save();

        self::releaseManifestsForClosedTrip($trip);
        $this->recordAudit('Trip Schedule', 'Updated trip status to '.$formData['status'], $tripCode);

        return redirect()->route('admin.module', 'trip-schedule')
            ->with('status', 'Trip '.$tripCode.' status updated to '.$formData['status'].'.');
    }

    public function tripsExport()
    {
        $trips = self::tripScheduleRecords();
        $csvRows = [['Trip ID', 'Departure', 'Route', 'Port', 'Lantsa', 'Operator', 'Reserved Seats', 'Seat Capacity', 'Seats Left', 'Status']];
        foreach ($trips as $trip) {
            $csvRows[] = [
                $trip['id'],
                $trip['departure'],
                TripLifecycleService::normalizeRouteLabel($trip['route']),
                $trip['port'],
                $trip['lantsa'],
                $trip['operator'],
                $trip['reserved'],
                $trip['capacity'],
                $trip['seats_left'],
                $trip['status'],
            ];
        }

        return $this->csvDownload('sursea-trip-schedules.csv', $csvRows, [
            'Report' => 'SURSEA Trip Schedules',
            'Generated' => date('M d, Y h:i A'),
            'Total Trips' => (string) count($trips),
        ]);
    }
}
