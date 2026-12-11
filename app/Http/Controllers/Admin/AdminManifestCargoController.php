<?php

namespace App\Http\Controllers\Admin;

use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Services\CargoItemParser;
use App\Services\QrVerificationService;
use App\Services\TripLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Manages port-wide passenger manifests, admin QR verification, cargo ledgers, and CSV exports.
 */
class AdminManifestCargoController extends AdminBaseController
{
    public function manifestStore(Request $request)
    {
        $request->merge([
            'contact' => self::normalizePhoneNumber($request->input('contact')),
        ]);

        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'route' => 'required|string|max:100',
            'lantsa' => 'required|string|max:100',
            'passengers' => 'required|integer|min:1|max:20',
            'status' => 'required|in:Checked in,Reserved,Waiting',
        ], self::phPhoneMessages(['contact']));

        $referenceCode = self::generateReferenceCode(Manifest::class, self::PASSENGER_TICKET_PREFIX);
        $passengerCount = (int) $formData['passengers'];
        $manifestError = null;

        DB::transaction(function () use ($formData, $referenceCode, $passengerCount, &$manifestError) {
            $trip = self::findTripForRecord(null, $formData['lantsa'], $formData['route']);
            $tripCode = null;
            $tripDeparture = '12:00 PM';
            $tripDate = date('d-m-Y');

            if ($trip !== null) {
                $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                if ($trip) {
                    if (in_array($trip->status, self::CLOSED_TRIP_STATUSES, true) || in_array($trip->op_status, self::CLOSED_TRIP_STATUSES, true)) {
                        $manifestError = 'Cannot add passenger because trip '.$trip->code.' is '.$trip->status.'.';

                        return;
                    }
                    if ((int) $trip->capacity === 0) {
                        $manifestError = 'Cannot add passenger manifest onto Cargo Only trip '.$trip->code.'.';

                        return;
                    }
                    if ($formData['status'] !== 'Waiting') {
                        $remainingSeats = max(0, (int) $trip->capacity - (int) $trip->reserved);
                        if ($remainingSeats < $passengerCount) {
                            $manifestError = 'Not enough available seats on '.$trip->code.' ('.$remainingSeats.' left, '.$passengerCount.' requested).';

                            return;
                        }
                    }
                    $tripCode = $trip->code;
                    $tripDeparture = $trip->departure;
                    $tripDate = $trip->date;
                }
            }

            $manifest = Manifest::create([
                'ref' => $referenceCode,
                'trip_code' => $tripCode,
                'name' => $formData['name'],
                'contact' => $formData['contact'],
                'route' => $formData['route'],
                'departure' => $tripDeparture,
                'date' => $tripDate,
                'lantsa' => $formData['lantsa'],
                'passengers' => $passengerCount,
                'cargo_qty' => 0,
                'cargo_desc' => 'None',
                'total' => $passengerCount * self::PASSENGER_FARE,
                'is_waitlist' => $formData['status'] === 'Waiting',
                'active_for_user' => true,
                'status' => $formData['status'],
            ]);

            if (self::manifestOccupiesSeats($manifest) && $trip) {
                self::adjustTripReservedSeats($trip, $passengerCount);
            }
        });

        if ($manifestError !== null) {
            return redirect()->route('admin.module', 'passenger-manifest')
                ->withErrors(['manifest' => $manifestError])
                ->withInput();
        }

        $this->recordAudit('Passenger Manifest', 'Added manifest passenger', $referenceCode.' ('.$formData['name'].')');

        return redirect()->route('admin.module', 'passenger-manifest')
            ->with('status', 'Passenger '.$formData['name'].' added to manifest (Reference: '.$referenceCode.').');
    }

    public function manifestLookup(Request $request)
    {
        return response()->json(
            QrVerificationService::lookup((string) $request->query('ref', ''))
        );
    }

    public function manifestVerify(Request $request)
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
            null,
            fn (string $mod, string $act, string $det) => $this->recordAudit($mod, $act, $det)
        );
        $targetModule = $result['target'] === 'cargo' ? 'cargo' : 'passenger-manifest';

        if (! $result['ok']) {
            return redirect()->route('admin.module', $targetModule)
                ->withErrors(['ref' => $result['error']]);
        }

        return redirect()->route('admin.module', $targetModule)
            ->with('status', $result['status']);
    }

    public function manifestStatus(Request $request, string $referenceCode)
    {
        $formData = $request->validate(['status' => 'required|in:Checked in,Reserved,Waiting,Moved to seat']);

        $manifest = Manifest::where('ref', $referenceCode)->first();
        if (! $manifest) {
            return redirect()->route('admin.module', 'passenger-manifest')
                ->withErrors(['manifest' => 'Manifest entry '.$referenceCode.' could not be found.']);
        }

        $statusError = null;
        DB::transaction(function () use ($manifest, $formData, $referenceCode, &$statusError) {
            $lockedManifest = Manifest::where('id', $manifest->id)->lockForUpdate()->first();
            if (! $lockedManifest || $lockedManifest->status === 'Cancelled') {
                $statusError = 'Cancelled reservation '.$referenceCode.' cannot be changed back to '.$formData['status'].'.';

                return;
            }

            $previouslyOccupiedSeats = self::manifestOccupiesSeats($lockedManifest);
            $newStatus = $formData['status'];
            $nowOccupiesSeats = ! in_array($newStatus, ['Waiting', 'Cancelled'], true)
                && (! $lockedManifest->is_waitlist || in_array($newStatus, ['Moved to seat', 'Checked in', 'Reserved'], true));

            $trip = self::findTripForRecord($lockedManifest->trip_code, $lockedManifest->lantsa, $lockedManifest->route, $lockedManifest->departure);
            if ($trip) {
                $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
            }

            $blockedStatuses = $previouslyOccupiedSeats
                ? ['Completed', 'Cancelled', 'Not Available']
                : self::CLOSED_TRIP_STATUSES;
            if ($trip && (in_array($trip->status, $blockedStatuses, true) || in_array($trip->op_status, $blockedStatuses, true)) && $nowOccupiesSeats) {
                $statusError = 'Cannot update manifest status because the trip is '.$trip->status.'.';

                return;
            }

            if (! $previouslyOccupiedSeats && $nowOccupiesSeats && $trip) {
                if ((int) $trip->capacity === 0) {
                    $statusError = 'Cannot assign passenger seats onto Cargo Only trip '.$trip->code.'.';

                    return;
                }
                $remainingSeats = max(0, (int) $trip->capacity - (int) $trip->reserved);
                if ($remainingSeats < (int) $lockedManifest->passengers) {
                    $statusError = 'Not enough available seats on this trip ('.$remainingSeats.' left, '.$lockedManifest->passengers.' needed).';

                    return;
                }
            }

            $lockedManifest->status = $newStatus;
            if ($newStatus === 'Waiting') {
                $lockedManifest->is_waitlist = true;
            } elseif (! in_array($newStatus, ['Waiting', 'Moved to seat'], true)) {
                $lockedManifest->is_waitlist = false;
            }
            $lockedManifest->save();

            if ($previouslyOccupiedSeats !== $nowOccupiesSeats) {
                $seatDelta = -((int) $lockedManifest->passengers);
                if ($nowOccupiesSeats) {
                    $seatDelta = (int) $lockedManifest->passengers;
                }
                self::adjustTripReservedSeats($trip, $seatDelta);
            }

            PassengerTransaction::where('ref', $referenceCode)
                ->update(['status' => $newStatus]);
        });

        if ($statusError !== null) {
            return redirect()->route('admin.module', 'passenger-manifest')
                ->withErrors(['status' => $statusError]);
        }

        $this->recordAudit('Passenger Manifest', 'Updated reservation status to '.$formData['status'], $referenceCode);

        return redirect()->route('admin.module', 'passenger-manifest')
            ->with('status', 'Reservation '.$referenceCode.' updated to "'.$formData['status'].'".');
    }

    public function manifestDelete(string $referenceCode)
    {
        $manifest = Manifest::where('ref', $referenceCode)->first();
        if (! $manifest) {
            return redirect()->route('admin.module', 'passenger-manifest')
                ->withErrors(['manifest' => 'Manifest entry '.$referenceCode.' could not be found.']);
        }

        self::deleteManifestRecord($manifest);
        $this->recordAudit('Passenger Manifest', 'Deleted manifest entry', $referenceCode);

        return redirect()->route('admin.module', 'passenger-manifest')
            ->with('status', 'Manifest entry '.$referenceCode.' deleted.');
    }

    public function manifestExport()
    {
        $manifests = self::manifestRecords();
        $csvRows = [['Reference Code', 'Passenger Name', 'Contact', 'Route', 'Departure', 'Lantsa', 'Passengers', 'Cargo', 'Total Paid (PHP)', 'Status']];
        foreach ($manifests as $manifest) {
            $csvRows[] = [
                $manifest['ref'],
                $manifest['name'],
                $manifest['contact'],
                TripLifecycleService::normalizeRouteLabel($manifest['route']),
                $manifest['departure'],
                $manifest['lantsa'],
                $manifest['passengers'],
                $manifest['cargo_desc'] ?? 'None',
                number_format((float) $manifest['total'], 2, '.', ''),
                $manifest['status'],
            ];
        }

        return $this->csvDownload('sursea-passenger-manifest.csv', $csvRows, [
            'Report' => 'SURSEA Passenger Manifest',
            'Generated' => date('M d, Y h:i A'),
            'Total Records' => (string) count($manifests),
        ]);
    }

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
            'lantsa' => 'required|string|max:100',
            'route' => 'required|string|max:100',
            'cargo_name' => 'nullable|array|max:20',
            'cargo_name.*' => 'nullable|string|max:80',
            'cargo_qty' => 'nullable|array|max:20',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
            'items' => 'nullable|string|max:255',
            'qty' => 'nullable|integer|min:1|max:9999',
        ], self::phPhoneMessages(['sender_contact', 'receiver_contact']));

        $parsedCargo = CargoItemParser::parse($formData);
        if ($parsedCargo['error'] !== null) {
            return redirect()->route('admin.module', 'cargo')
                ->withErrors(['cargo_name' => $parsedCargo['error']])
                ->withInput();
        }
        $itemsDescription = $parsedCargo['items'];
        $totalQuantity = $parsedCargo['qty'];

        $referenceCode = self::generateReferenceCode(Cargo::class, self::CARGO_TICKET_PREFIX);
        $trip = TripLifecycleService::findOpenOrLatestTrip($formData['lantsa'], $formData['route']);
        if ($trip && $trip->isClosed()) {
            return redirect()->route('admin.module', 'cargo')
                ->withErrors(['cargo' => 'The selected trip is '.$trip->status.' and cannot accept new cargo.'])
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
            'trip_code' => $tripCode,
            'sender' => $formData['sender'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => $itemsDescription,
            'qty' => $totalQuantity,
            'route' => $formData['route'],
            'departure' => $tripDeparture,
            'lantsa' => $formData['lantsa'],
            'fee' => $totalQuantity * self::CARGO_FEE,
            'status' => 'Pending',
        ]);

        self::adjustTripCargoCount($trip, $totalQuantity);
        $this->recordAudit('Cargo', 'Registered cargo shipment', $referenceCode.' ('.$itemsDescription.')');

        return redirect()->route('admin.module', 'cargo')
            ->with('status', 'Cargo delivery '.$referenceCode.' ('.$itemsDescription.') registered for '.$formData['lantsa'].'.');
    }

    public function cargoStatus(Request $request, string $referenceCode)
    {
        $formData = $request->validate(['status' => 'required|in:Pending,In transit,Delivered,Failed']);

        $cargo = Cargo::where('ref', $referenceCode)->first();
        if (! $cargo) {
            return redirect()->route('admin.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$referenceCode.' could not be found.']);
        }
        if ($cargo->status === 'Cancelled') {
            return redirect()->route('admin.module', 'cargo')
                ->withErrors(['cargo' => 'Cancelled cargo '.$referenceCode.' cannot be updated.']);
        }

        self::updateCargoStatusRecord($cargo, $formData['status']);
        $this->recordAudit('Cargo', 'Updated cargo status to '.$formData['status'], $referenceCode);

        return redirect()->route('admin.module', 'cargo')
            ->with('status', 'Cargo '.$referenceCode.' status updated to "'.$formData['status'].'".');
    }

    public function cargoDelete(string $referenceCode)
    {
        $cargo = Cargo::where('ref', $referenceCode)->first();
        if (! $cargo) {
            return redirect()->route('admin.module', 'cargo')
                ->withErrors(['cargo' => 'Cargo '.$referenceCode.' could not be found.']);
        }

        self::deleteCargoRecord($cargo);
        $this->recordAudit('Cargo', 'Deleted cargo shipment', $referenceCode);

        return redirect()->route('admin.module', 'cargo')
            ->with('status', 'Cargo process '.$referenceCode.' deleted.');
    }

    public function cargoExport()
    {
        $cargos = self::cargoRecords();
        $csvRows = [['Tracking ID', 'Sender', 'Sender Contact', 'Receiver', 'Receiver Contact', 'Items', 'Qty', 'Route', 'Lantsa', 'Fee (PHP)', 'Status']];
        foreach ($cargos as $cargo) {
            $csvRows[] = [
                $cargo['ref'],
                $cargo['sender'],
                $cargo['sender_contact'],
                $cargo['receiver'],
                $cargo['receiver_contact'],
                $cargo['items'],
                $cargo['qty'],
                TripLifecycleService::normalizeRouteLabel($cargo['route']),
                $cargo['lantsa'],
                number_format((float) ($cargo['fee'] ?? ($cargo['qty'] * self::CARGO_FEE)), 2, '.', ''),
                $cargo['status'],
            ];
        }

        return $this->csvDownload('sursea-cargo-deliveries.csv', $csvRows, [
            'Report' => 'SURSEA Cargo Deliveries',
            'Generated' => date('M d, Y h:i A'),
            'Total Records' => (string) count($cargos),
        ]);
    }
}
