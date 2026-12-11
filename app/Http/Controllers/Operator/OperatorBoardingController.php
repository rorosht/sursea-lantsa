<?php

namespace App\Http\Controllers\Operator;

use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Services\QrVerificationService;
use App\Services\TripLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Handles waiting list promotions, live QR ticket lookup/check-in verification, and passenger manifest exports.
 */
class OperatorBoardingController extends OperatorBaseController
{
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
            if (
                $tripModel
                && (
                    in_array($tripModel->status, ['Arrived', 'Completed'], true)
                    || in_array($tripModel->op_status, ['Arrived', 'Completed'], true)
                )
            ) {
                $reassignedTrip = Trip::forVessel($manifest->lantsa)
                    ->where('route', $manifest->route)
                    ->open()
                    ->whereRaw('(capacity - reserved) >= ?', [(int) $manifest->passengers])
                    ->latest()
                    ->first();
                if ($reassignedTrip) {
                    $tripModel = $reassignedTrip;
                    $manifest->trip_code = $reassignedTrip->code;
                }
            }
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

        if ($manifest->status === 'Waiting') {
            return redirect()->route('operator.module', 'waiting-list')
                ->withErrors(['waitlist' => 'Waiting list entry '.$referenceCode.' cannot be deleted until the passenger is accepted (Moved to seat) or cancelled.']);
        }

        self::deleteManifestRecord($manifest);
        $this->recordActivity('Waiting List', 'Removed waiting list entry', $referenceCode);

        return redirect()->route('operator.module', 'waiting-list')
            ->with('status', 'Waiting list entry '.$referenceCode.' removed.');
    }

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

        self::deleteManifestRecord($manifest);
        $this->recordActivity('Check-in', 'Removed check-in reservation', $referenceCode);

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
}
