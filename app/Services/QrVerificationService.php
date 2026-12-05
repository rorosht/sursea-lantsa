<?php

namespace App\Services;

use App\Http\Controllers\Controller;
use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use Illuminate\Support\Facades\DB;

class QrVerificationService
{
    /**
     * Look up an active Cargo or Manifest ticket for live QR scanner preview.
     *
     * @return array<string, mixed>
     */
    public static function lookup(string $ref, ?string $vessel = null): array
    {
        $cleanRef = trim($ref);
        $vesselScope = $vessel !== null ? trim($vessel) : null;

        if ($cleanRef === '' || ($vesselScope !== null && $vesselScope === '')) {
            return [
                'found' => false,
                'ref' => $cleanRef,
                'message' => 'Enter or scan a valid reference code.',
            ];
        }

        $cargoQuery = Cargo::byRef($cleanRef);
        if ($vesselScope !== null) {
            $cargoQuery->forVessel($vesselScope);
        }
        $cargo = $cargoQuery->first();
        if ($cargo) {
            return [
                'found' => true,
                'kind' => 'cargo',
                'ref' => $cargo->ref,
                'category' => 'Cargo Delivery Ticket',
                'holder' => $cargo->sender.' → '.$cargo->receiver.' ('.$cargo->qty.' items)',
                'route' => TripLifecycleService::normalizeRouteLabel($cargo->route).' · '.$cargo->lantsa,
                'status' => $cargo->status,
                'lantsa' => $cargo->lantsa,
            ];
        }

        $manifestQuery = Manifest::byRef($cleanRef);
        if ($vesselScope !== null) {
            $manifestQuery->forVessel($vesselScope);
        }
        $manifest = $manifestQuery->first();
        if ($manifest) {
            $isWaitlist = ($manifest->is_waitlist || $manifest->status === 'Waiting');
            $trip = TripLifecycleService::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
            $seatMap = PortalDataService::tripSeatMap($trip);

            return [
                'found' => true,
                'kind' => $isWaitlist ? 'waitlist' : 'passenger',
                'ref' => $manifest->ref,
                'category' => $isWaitlist ? 'Waiting List Ticket' : 'Passenger Ticket',
                'holder' => $manifest->name.' ('.$manifest->passengers.' '.((int) $manifest->passengers === 1 ? 'passenger' : 'passengers').' · '.$manifest->cargo_qty.' cargo)',
                'route' => TripLifecycleService::normalizeRouteLabel($manifest->route).' · '.$manifest->lantsa,
                'status' => $manifest->status,
                'lantsa' => $manifest->lantsa,
                'seat_number' => $manifest->seat_number,
                'available_seats' => $seatMap['available'] ?? [],
            ];
        }

        $notFoundMessage = $vesselScope !== null
            ? 'Ticket '.$cleanRef.' was not found for '.$vesselScope.'.'
            : 'Ticket '.$cleanRef.' was not found across active port records.';

        return [
            'found' => false,
            'ref' => $cleanRef,
            'message' => $notFoundMessage,
        ];
    }

    /**
     * Verify a scanned, uploaded, or simulated QR code across Cargo, Manifest, and Simulated Demo tickets.
     *
     * @param  array<string, mixed>  $formData
     * @param  callable(string, string, string): void|null  $onActivity
     * @return array{ok: bool, target: string, status: ?string, error: ?string}
     */
    public static function verify(array $formData, ?string $vessel = null, ?callable $onActivity = null): array
    {
        $referenceCode = trim((string) ($formData['ref'] ?? ''));
        $ticketType = (string) ($formData['ticket_type'] ?? 'passenger');
        if ($ticketType === '') {
            $ticketType = 'passenger';
        }
        $vesselScope = $vessel !== null ? trim($vessel) : null;

        // 1. Check real Cargo tickets
        $cargoQuery = Cargo::byRef($referenceCode);
        if ($vesselScope !== null) {
            $cargoQuery->forVessel($vesselScope);
        }
        $cargo = $cargoQuery->first();
        if ($cargo) {
            if (in_array($cargo->status, ['Cancelled', 'Failed', 'Delivered'], true)) {
                return [
                    'ok' => false,
                    'target' => 'default',
                    'status' => null,
                    'error' => 'Cargo '.$cargo->ref.' is already '.$cargo->status.' and cannot be checked in.',
                ];
            }

            $cargoTrip = TripLifecycleService::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
            if ($cargoTrip && $cargoTrip->isTerminallyClosed()) {
                return [
                    'ok' => false,
                    'target' => 'default',
                    'status' => null,
                    'error' => 'Cannot check in cargo '.$cargo->ref.' because the trip is '.$cargoTrip->status.'.',
                ];
            }

            $cargo->status = 'In transit';
            $cargo->save();

            PassengerTransaction::where('ref', $cargo->ref)
                ->update(['status' => 'In transit']);

            if ($onActivity) {
                $onActivity('Check-in', 'Verified cargo QR ticket', $cargo->ref.' (In transit)');
            }

            $message = $vesselScope !== null
                ? 'QR Ticket Verified [CARGO]: Tracking '.$cargo->ref.' ('.$cargo->items.', '.$cargo->qty.' items from '.$cargo->sender.' to '.$cargo->receiver.') checked in and marked In transit.'
                : 'QR Ticket Verified [CARGO]: Tracking '.$cargo->ref.' ('.$cargo->items.', '.$cargo->qty.' items on '.$cargo->lantsa.') verified and marked In transit.';

            return ['ok' => true, 'target' => 'default', 'status' => $message, 'error' => null];
        }

        // 2. Check real Passenger & Waiting List Manifest tickets
        $manifestQuery = Manifest::byRef($referenceCode);
        if ($vesselScope !== null) {
            $manifestQuery->forVessel($vesselScope);
        }
        $manifest = $manifestQuery->first();
        if ($manifest) {
            $checkInError = null;
            $wasWaitlist = ($manifest->status === 'Waiting' || $manifest->is_waitlist || $ticketType === 'waitlist');
            $requestedSeat = strtoupper(trim((string) ($formData['seat_number'] ?? '')));

            DB::transaction(function () use ($manifest, $requestedSeat, &$checkInError) {
                $lockedManifest = Manifest::where('id', $manifest->id)->lockForUpdate()->first();
                if (! $lockedManifest || $lockedManifest->status === 'Cancelled') {
                    $checkInError = 'Ticket '.$manifest->ref.' was cancelled and cannot be checked in.';

                    return;
                }

                $previouslyOccupiedSeats = $lockedManifest->occupiesSeats();
                $trip = TripLifecycleService::findTripForRecord($lockedManifest->trip_code, $lockedManifest->lantsa, $lockedManifest->route, $lockedManifest->departure);
                if ($trip) {
                    $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                    $isBlocked = $trip && ($previouslyOccupiedSeats ? $trip->isTerminallyClosed() : $trip->isClosed());
                    if ($isBlocked) {
                        $checkInError = 'Cannot check in '.$lockedManifest->ref.' because the trip is '.$trip->status.'.';

                        return;
                    }
                }

                if ($requestedSeat !== '') {
                    $seatCheck = PortalDataService::validateSeatAssignment($lockedManifest, $requestedSeat, $trip);
                    if (! $seatCheck['ok']) {
                        $checkInError = $seatCheck['error'];

                        return;
                    }
                    $lockedManifest->seat_number = $seatCheck['seat'];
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
                    TripLifecycleService::adjustTripReservedSeats($trip, (int) $lockedManifest->passengers);
                }

                $lockedManifest->status = 'Checked in';
                $lockedManifest->save();

                PassengerTransaction::where('ref', $lockedManifest->ref)
                    ->update(['status' => 'Checked in']);
            });

            if ($checkInError !== null) {
                return ['ok' => false, 'target' => 'default', 'status' => null, 'error' => $checkInError];
            }

            $manifest->refresh();
            if ($onActivity) {
                $onActivity('Check-in', 'Checked in passenger ticket', $manifest->ref.' ('.$manifest->name.')');
            }

            $ticketLabel = $wasWaitlist ? 'WAITLIST PASSENGER' : 'PASSENGER';
            $cargoDescLabel = ($manifest->cargo_desc !== null && $manifest->cargo_desc !== '') ? $manifest->cargo_desc : 'None';

            $message = $vesselScope !== null
                ? 'QR Ticket Verified ['.$ticketLabel.']: '.$manifest->name.' (Ref: '.$manifest->ref.', '.$manifest->passengers.' pax, Cargo: '.$cargoDescLabel.') is now Checked in.'
                : 'QR Ticket Verified ['.$ticketLabel.'] '.$manifest->ref.': '.$manifest->name.' ('.$manifest->passengers.' pax) is now Checked in for '.$manifest->lantsa.'.';

            return ['ok' => true, 'target' => 'default', 'status' => $message, 'error' => null];
        }

        // 3. Quick Simulate QR fallback when no matching DB ticket exists yet
        $simulatedFlag = (string) ($formData['simulated'] ?? '0');
        $isSimulated = ($simulatedFlag === '1')
            || in_array($referenceCode, ['0000-00003', '0000-00005', '0000-00111'], true);

        $canSimulate = $isSimulated && ($vesselScope === null || $vesselScope !== '');
        if ($canSimulate) {
            return self::verifySimulated($formData, $referenceCode, $ticketType, $vesselScope);
        }

        return [
            'ok' => false,
            'target' => 'default',
            'status' => null,
            'error' => 'QR Ticket / Reference "'.$referenceCode.'" was not found in Passenger, Waiting List, or Cargo records.',
        ];
    }

    /**
     * @param  array<string, mixed>  $formData
     * @return array{ok: bool, target: string, status: ?string, error: ?string}
     */
    private static function verifySimulated(array $formData, string $referenceCode, string $ticketType, ?string $vesselScope): array
    {
        $simRoute = trim((string) ($formData['sim_route'] ?? ''));

        if ($vesselScope !== null) {
            if ($simRoute === '') {
                $vesselTrips = TripLifecycleService::tripScheduleRecords($vesselScope);
                if (isset($vesselTrips[0]['route'])) {
                    $simRoute = $vesselTrips[0]['route'];
                } else {
                    $approvedRoutes = PortalDataService::operatorRoutes();
                    $simRoute = $approvedRoutes[0]['route'] ?? 'Surigao City → Dinagat';
                }
            }
            $simVessel = $vesselScope;
        } else {
            $tripSchedules = TripLifecycleService::tripScheduleRecords();
            $firstTrip = $tripSchedules[0] ?? null;
            if ($simRoute === '') {
                $simRoute = $firstTrip['route'] ?? 'Surigao City → Dinagat';
            }
            $simVessel = $firstTrip['lantsa'] ?? 'MV Isla Norte';
        }

        $trip = TripLifecycleService::findTripForRecord(null, $simVessel, $simRoute);
        if ($trip && $trip->isClosed()) {
            return [
                'ok' => false,
                'target' => 'default',
                'status' => null,
                'error' => 'Cannot run simulated QR scan because trip '.$trip->code.' is '.$trip->status.'.',
            ];
        }

        $tripCode = $trip ? $trip->code : null;
        $tripDeparture = $trip ? $trip->departure : '12:00 PM';
        $tripDate = $trip ? $trip->date : date('d-m-Y');

        if ($ticketType === 'cargo' || $referenceCode === '0000-00111') {
            $cargoRef = $referenceCode;
            if (Cargo::byRef($referenceCode)->exists()) {
                $cargoRef = Controller::generateReferenceCode(Cargo::class, Controller::CARGO_TICKET_PREFIX);
            }

            $cargoQty = max(1, (int) ($formData['sim_cargo_qty'] ?? 9));
            $senderName = trim((string) ($formData['sim_name'] ?? '')) ?: 'Robert Zabala';
            $receiverName = trim((string) ($formData['sim_receiver'] ?? '')) ?: 'Earl Fermillan';
            $itemsDesc = trim((string) ($formData['sim_items'] ?? '')) ?: ('Cargo Package ('.$cargoQty.')');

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
                'lantsa' => $simVessel,
                'fee' => $cargoQty * Controller::CARGO_FEE,
                'status' => 'In transit',
            ]);
            TripLifecycleService::adjustTripCargoCount($trip, $cargoQty);

            return [
                'ok' => true,
                'target' => 'cargo',
                'status' => 'Simulated QR Ticket Verified [CARGO]: Tracking '.$createdCargo->ref.' ('.$createdCargo->items.') added and marked In transit.',
                'error' => null,
            ];
        }

        $isWaitlistSim = ($ticketType === 'waitlist' || $referenceCode === '0000-00005');
        $paxCount = max(1, (int) ($formData['sim_passengers'] ?? ($isWaitlistSim ? 2 : 3)));
        $cargoQty = max(0, (int) ($formData['sim_cargo_qty'] ?? ($isWaitlistSim ? 0 : 2)));
        $paxName = trim((string) ($formData['sim_name'] ?? '')) ?: ($isWaitlistSim ? 'Pedro Lim' : 'Juan Reyes');
        $cargoDesc = $cargoQty > 0 ? $cargoQty.' item(s)' : 'None';

        $simPaxError = null;
        $createdManifest = null;

        DB::transaction(function () use (
            $trip,
            $tripCode,
            $tripDeparture,
            $tripDate,
            $simRoute,
            $simVessel,
            $referenceCode,
            $paxCount,
            $cargoQty,
            $paxName,
            $cargoDesc,
            $isWaitlistSim,
            &$simPaxError,
            &$createdManifest
        ) {
            $lockedTrip = $trip ? Trip::where('id', $trip->id)->lockForUpdate()->first() : null;
            if ($lockedTrip) {
                if ($lockedTrip->isClosed()) {
                    $simPaxError = 'Cannot run simulated QR scan because trip '.$lockedTrip->code.' is '.$lockedTrip->status.'.';

                    return;
                }
                if ((int) $lockedTrip->capacity === 0) {
                    $simPaxError = 'Trip '.$lockedTrip->code.' is Cargo Only and cannot accept passenger QR check-ins.';

                    return;
                }
                $remainingSeats = max(0, (int) $lockedTrip->capacity - (int) $lockedTrip->reserved);
                if ($remainingSeats < $paxCount) {
                    $simPaxError = 'Not enough available seats on trip '.$lockedTrip->code.' for this check-in.';

                    return;
                }
            }

            $manifestRef = $referenceCode;
            if (Manifest::byRef($referenceCode)->exists()) {
                $manifestRef = Controller::generateReferenceCode(Manifest::class, Controller::PASSENGER_TICKET_PREFIX);
            }

            $createdManifest = Manifest::create([
                'ref' => $manifestRef,
                'trip_code' => $tripCode,
                'name' => $paxName,
                'contact' => '09171234567',
                'route' => $simRoute,
                'departure' => $tripDeparture,
                'date' => $tripDate,
                'lantsa' => $simVessel,
                'passengers' => $paxCount,
                'cargo_qty' => $cargoQty,
                'cargo_desc' => $cargoDesc,
                'total' => ($paxCount * Controller::PASSENGER_FARE) + ($cargoQty * Controller::CARGO_FEE),
                'is_waitlist' => $isWaitlistSim,
                'active_for_user' => true,
                'status' => 'Checked in',
            ]);
            TripLifecycleService::adjustTripReservedSeats($lockedTrip, $paxCount);
        });

        if ($simPaxError !== null || ! $createdManifest) {
            return [
                'ok' => false,
                'target' => 'default',
                'status' => null,
                'error' => $simPaxError ?? 'Could not complete simulated QR check-in.',
            ];
        }

        $ticketLabel = $isWaitlistSim ? 'WAITLIST PASSENGER' : 'PASSENGER';
        $message = $vesselScope !== null
            ? 'Simulated QR Ticket Verified ['.$ticketLabel.']: '.$createdManifest->name.' (Ref: '.$createdManifest->ref.') added to check-in list and marked Checked in.'
            : 'Simulated QR Ticket Verified ['.$ticketLabel.'] '.$createdManifest->ref.': '.$createdManifest->name.' added and marked Checked in.';

        return ['ok' => true, 'target' => 'default', 'status' => $message, 'error' => null];
    }
}
