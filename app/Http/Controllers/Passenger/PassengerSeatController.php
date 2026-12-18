<?php

namespace App\Http\Controllers\Passenger;

use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Handles passenger seat reservations, cancellations, and single-active-booking enforcement.
 */
class PassengerSeatController extends PassengerBaseController
{
    public function seatForm($tripId)
    {
        $trip = $this->findTrip($tripId);

        if (! (session('show_ticket') && session('reservation'))) {
            $conflict = self::activeBookingConflictMessage();
            if ($conflict !== null) {
                return redirect()->route('schedules')
                    ->withErrors(['booking' => $conflict]);
            }

            if ($trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
                return redirect()->route('schedules')
                    ->withErrors(['trip' => 'This trip is no longer available for booking.']);
            }

            if (! empty($trip['cargo_only'])) {
                return redirect()->route('cargo.form', $trip['id'])
                    ->with('notice', 'This vessel is Cargo Only. You can book cargo delivery here.');
            }

            if ($trip['status'] === 'Full' || (int) ($trip['left'] ?? 0) < 1) {
                return redirect()->route('waitlist.form', $trip['id'])
                    ->with('notice', 'That trip is full, so you can join the waiting list instead.');
            }
        }

        $tripModel = Trip::where('code', $trip['id'])->first();
        $seatMap = self::tripSeatMap($tripModel);

        return view('passenger.seat-form', [
            'trip' => $trip,
            'seatMap' => $seatMap,
        ]);
    }

    public function seatStore(Request $request, $tripId)
    {
        $trip = $this->findTrip($tripId);

        $conflict = self::activeBookingConflictMessage();
        if ($conflict !== null) {
            return redirect()->route('schedules')
                ->withErrors(['booking' => $conflict]);
        }

        if ($trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
            return redirect()->route('schedules')
                ->withErrors(['trip' => 'This trip is no longer available for booking.']);
        }

        if (! empty($trip['cargo_only'])) {
            return redirect()->route('cargo.form', $trip['id'])
                ->with('notice', 'This vessel is Cargo Only. You can book cargo delivery here.');
        }

        if ($trip['status'] === 'Full' || $trip['left'] < 1) {
            return redirect()->route('waitlist.form', $trip['id']);
        }

        $request->merge([
            'contact' => self::normalizePhoneNumber($request->input('contact')),
        ]);

        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'passengers' => 'required|integer|min:1|max:'.$trip['left'],
            'seat_number' => 'required|string|max:120',
            'cargo_name' => 'nullable|array|max:20',
            'cargo_name.*' => 'nullable|string|max:60',
            'cargo_qty' => 'nullable|array|max:20',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
        ], array_merge(self::phPhoneMessages(['contact']), [
            'seat_number.required' => 'Please select your preferred seat number(s) before reserving.',
        ]));

        $selectedSeats = array_values(array_unique(array_filter(array_map(
            fn ($s) => strtoupper(trim($s)),
            explode(',', (string) ($formData['seat_number'] ?? ''))
        ))));
        $requiredSeatsCount = (int) $formData['passengers'];
        if (count($selectedSeats) !== $requiredSeatsCount) {
            return back()
                ->withErrors(['seat_number' => 'Please select exactly '.$requiredSeatsCount.' preferred '.($requiredSeatsCount === 1 ? 'seat' : 'seats').' to match your number of passengers.'])
                ->withInput();
        }
        $normalizedSeatString = implode(', ', $selectedSeats);
        $formData['seat_number'] = $normalizedSeatString;

        $cargoItemList = $this->parseCargoItems($formData);
        $cargoSummary = $this->formatCargoSummary($cargoItemList, 'None');
        $cargoDescription = $cargoSummary['description'];
        if (strlen($cargoDescription) > 255) {
            return back()->withErrors(['cargo_name' => 'Combined cargo description exceeds the 255-character limit. Please shorten item names.'])->withInput();
        }

        $sessionUser = session('user', []);
        $username = '';
        if (isset($sessionUser['username'])) {
            $username = strtolower((string) $sessionUser['username']);
        }

        $usernameForDb = $username !== '' ? $username : null;
        $sessionUserId = $sessionUser['id'] ?? null;

        $ticket = null;
        $lockFailureRedirect = null;

        DB::transaction(function () use ($trip, $formData, $selectedSeats, $normalizedSeatString, $cargoDescription, $username, $usernameForDb, $sessionUserId, &$ticket, &$lockFailureRedirect) {
            if ($sessionUserId) {
                User::where('id', $sessionUserId)->lockForUpdate()->first();
            }

            $txConflict = self::activeBookingConflictMessage();
            if ($txConflict !== null) {
                $lockFailureRedirect = redirect()->route('schedules')
                    ->withErrors(['booking' => $txConflict]);

                return;
            }

            $tripModel = Trip::where('code', $trip['id'])->lockForUpdate()->first();
            if (! $tripModel) {
                $lockFailureRedirect = redirect()->route('schedules')
                    ->withErrors(['trip' => 'This trip is no longer available for booking.']);

                return;
            }

            if (
                in_array($tripModel->status, self::CLOSED_TRIP_STATUSES, true)
                || in_array($tripModel->op_status, self::CLOSED_TRIP_STATUSES, true)
                || (int) $tripModel->capacity === 0
            ) {
                $lockFailureRedirect = redirect()->route('schedules')
                    ->withErrors(['trip' => 'This trip is no longer available for passenger seat booking.']);

                return;
            }
            $remainingSeats = max(0, (int) $tripModel->capacity - (int) $tripModel->reserved);
            if ($remainingSeats < (int) $formData['passengers']) {
                $lockFailureRedirect = redirect()->route('schedules')
                    ->withErrors(['passengers' => 'Not enough seats remain on this crossing.']);

                return;
            }

            $validSeats = $tripModel->seatGrid()['all'];
            $invalidSeats = array_values(array_diff($selectedSeats, $validSeats));
            if (! empty($invalidSeats)) {
                $lockFailureRedirect = back()
                    ->withErrors(['seat_number' => 'Selected seat(s) '.implode(', ', $invalidSeats).' are not valid for this vessel.'])
                    ->withInput();

                return;
            }

            $occupiedSeats = [];
            Manifest::where('trip_code', $tripModel->code)
                ->whereNull('archived_at')
                ->whereNotIn('status', ['Cancelled'])
                ->whereNotNull('seat_number')
                ->where('seat_number', '!=', '')
                ->lockForUpdate()
                ->get()
                ->each(function (Manifest $existing) use (&$occupiedSeats): void {
                    foreach (array_filter(array_map('trim', explode(',', (string) $existing->seat_number))) as $code) {
                        $occupiedSeats[strtoupper($code)] = true;
                    }
                });

            $takenSeats = array_values(array_filter($selectedSeats, fn (string $code) => isset($occupiedSeats[$code])));
            if (! empty($takenSeats)) {
                $lockFailureRedirect = back()
                    ->withErrors(['seat_number' => 'Seat(s) '.implode(', ', $takenSeats).' are already taken. Please select other available seat(s).'])
                    ->withInput();

                return;
            }

            self::adjustTripReservedSeats($tripModel, (int) $formData['passengers']);

            $referenceCode = $this->nextReferenceCode('manifest');
            $ticket = $this->buildPassengerTicket($trip, $formData, $referenceCode, false);

            if ($username !== '') {
                Manifest::where('username', $username)
                    ->where('is_waitlist', false)
                    ->update(['active_for_user' => false]);
            }

            Manifest::create([
                'ref' => $referenceCode,
                'user_id' => $sessionUserId,
                'username' => $usernameForDb,
                'trip_code' => $trip['id'],
                'name' => $ticket['name'],
                'contact' => $ticket['contact'],
                'route' => $trip['from'].' → '.$trip['to'],
                'departure' => strtoupper($trip['departure']),
                'date' => $trip['date'],
                'lantsa' => $trip['lantsa'],
                'passengers' => $ticket['passengers'],
                'seat_number' => $normalizedSeatString,
                'cargo_qty' => $ticket['cargo_qty'],
                'cargo_desc' => $cargoDescription,
                'total' => $ticket['total'],
                'is_waitlist' => false,
                'active_for_user' => true,
                'status' => 'Reserved',
            ]);

            PassengerTransaction::create([
                'tx_code' => $this->nextTransactionCode(),
                'user_id' => $sessionUserId,
                'username' => $usernameForDb,
                'ref' => $referenceCode,
                'category' => 'Seat Reservation',
                'type' => 'passenger',
                'name' => $ticket['name'],
                'contact' => $ticket['contact'],
                'route' => $trip['from'].' → '.$trip['to'],
                'date' => $trip['date'].', '.strtoupper($trip['departure']),
                'lantsa' => $trip['lantsa'],
                'passengers' => $ticket['passengers'],
                'seat_number' => $normalizedSeatString,
                'cargo_qty' => $ticket['cargo_qty'],
                'qty' => $ticket['cargo_qty'],
                'items' => $cargoDescription,
                'total' => $ticket['total'],
                'status' => 'Reserved',
            ]);
        });

        if ($lockFailureRedirect !== null) {
            return $lockFailureRedirect;
        }

        session(['reservation' => $ticket]);

        return redirect()->route('schedules')->with('show_ticket', true);
    }

    public function seatCancel()
    {
        $sessionUser = session('user', []);
        $userId = $sessionUser['id'] ?? null;
        $username = strtolower(trim((string) ($sessionUser['username'] ?? '')));
        $cancelError = null;

        if ($userId || $username !== '') {
            DB::transaction(function () use ($userId, $username, &$cancelError) {
                $query = Manifest::where('is_waitlist', false)
                    ->where('active_for_user', true)
                    ->lockForUpdate();
                self::scopePassengerRecords($query, $userId, $username);
                $activeReservations = $query->get();

                foreach ($activeReservations as $manifest) {
                    if ($manifest->status === 'Checked in') {
                        $cancelError = 'Checked-in tickets can no longer be cancelled.';
                        continue;
                    }
                    $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                    if ($trip && (
                        in_array($trip->status, ['On Going', 'Completed'], true)
                        || in_array($trip->op_status, ['On Going', 'Completed'], true)
                    )) {
                        $cancelError = 'Reservations for an On Going or Completed trip cannot be cancelled.';
                        continue;
                    }

                    if ($trip) {
                        $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                    }
                    if (self::manifestOccupiesSeats($manifest)) {
                        self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
                    }
                    $manifest->active_for_user = false;
                    $manifest->status = 'Cancelled';
                    $manifest->save();

                    PassengerTransaction::where('ref', $manifest->ref)
                        ->update(['status' => 'Cancelled']);
                }
            });
        }

        if ($cancelError !== null) {
            return redirect()->route('schedules')
                ->withErrors(['booking' => $cancelError]);
        }

        session()->forget('reservation');
        $this->recordPassengerActivity('Reservations', 'Cancelled active seat reservation', 'Active reservation removed', 'Cancelled');

        return redirect()->route('schedules')
            ->with('status', 'Your active seat reservation has been removed.');
    }

    public function reservationDelete(Request $request)
    {
        $targetType = $request->input('target', 'reservation');
        if ($targetType === 'waitlist') {
            $errorMessage = $this->cancelActiveWaitlistForCurrentUser();
            if ($errorMessage !== null) {
                return redirect()->route('waiting-list')
                    ->withErrors(['waitlist' => $errorMessage]);
            }

            $this->recordPassengerActivity('Waiting List', 'Removed waiting list entry', 'Queue entry cancelled', 'Cancelled');

            return redirect()->route('waiting-list')
                ->with('status', 'Your waiting list entry has been removed.');
        }

        return $this->seatCancel();
    }
}
