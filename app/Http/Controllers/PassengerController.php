<?php

namespace App\Http\Controllers;

use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Models\User;
use App\Services\CargoItemParser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PassengerController extends Controller
{
    // ---------------------------------------------------------------
    // PUBLIC PAGES
    // ---------------------------------------------------------------

    public function home()
    {
        $boardPreview = [];
        $count = 0;
        foreach (self::routeBoard() as $boardRow) {
            if ($count >= 4) {
                break;
            }
            $boardPreview[] = $boardRow;
            $count++;
        }

        return view('passenger.home', [
            'places' => self::places(),
            'board' => $boardPreview,
        ]);
    }

    public function schedules(Request $request)
    {
        $selectedOrigin = $request->query('from', 'all');
        $selectedDestination = $request->query('to', 'all');
        $selectedDate = trim((string) $request->query('date', ''));
        $minPassengers = max(0, (int) $request->query('passengers', 0));
        $selectedDateTs = $selectedDate !== '' ? strtotime($selectedDate) : false;

        $filteredTrips = [];
        foreach (self::trips() as $tripId => $trip) {
            $matchesOrigin = ($selectedOrigin === 'all' || $trip['from'] === $selectedOrigin);
            $matchesDestination = ($selectedDestination === 'all' || $trip['to'] === $selectedDestination);

            $matchesDate = true;
            if ($selectedDateTs !== false) {
                $tripDateRaw = trim((string) ($trip['date'] ?? ''));
                $tripDateTs = $tripDateRaw !== '' ? strtotime($tripDateRaw) : false;
                if ($tripDateTs !== false) {
                    $matchesDate = (date('Y-m-d', $tripDateTs) === date('Y-m-d', $selectedDateTs));
                }
            }

            $matchesSeats = true;
            if ($minPassengers > 0) {
                $matchesSeats = empty($trip['cargo_only']) && ((int) ($trip['left'] ?? 0) >= $minPassengers);
            }

            if ($matchesOrigin && $matchesDestination && $matchesDate && $matchesSeats) {
                $filteredTrips[$tripId] = $trip;
            }
        }

        return view('passenger.schedules', [
            'trips' => $filteredTrips,
            'places' => self::places(),
            'from' => $selectedOrigin,
            'to' => $selectedDestination,
            'date' => $selectedDate,
            'passengers' => $minPassengers,
            'reservation' => self::activePassengerTicket('reservation'),
            'cargoReservation' => self::activeCargoTicket(),
        ]);
    }

    public function routeList()
    {
        return view('passenger.routes', ['board' => self::routeBoard()]);
    }

    // ---------------------------------------------------------------
    // WAITING LIST PAGE
    // ---------------------------------------------------------------

    public function waitingList()
    {
        return view('passenger.waiting-list', [
            'trips' => self::waitingListTrips(),
            'waitlist' => self::activePassengerTicket('waitlist'),
        ]);
    }

    // ---------------------------------------------------------------
    // SEAT RESERVATION
    // ---------------------------------------------------------------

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

        return view('passenger.seat-form', ['trip' => $trip]);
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
            'cargo_name' => 'nullable|array|max:20',
            'cargo_name.*' => 'nullable|string|max:60',
            'cargo_qty' => 'nullable|array|max:20',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
        ], self::phPhoneMessages(['contact']));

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

        DB::transaction(function () use ($trip, $formData, $cargoDescription, $username, $usernameForDb, $sessionUserId, &$ticket, &$lockFailureRedirect) {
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

            return redirect()->route('waiting-list')
                ->with('status', 'Your waiting list entry has been removed.');
        }

        return $this->seatCancel();
    }

    // ---------------------------------------------------------------
    // WAITING LIST RESERVATION
    // ---------------------------------------------------------------

    public function waitlistForm($tripId)
    {
        $trip = $this->findTrip($tripId);

        if (! (session('show_ticket') && session('waitlist'))) {
            if (self::hasActivePassengerOrCargoReservation()) {
                return redirect()->route('waiting-list')
                    ->withErrors(['waitlist' => 'You cannot join the waiting list while you have an active passenger or cargo reservation.']);
            }

            if (self::activePassengerTicket('waitlist') !== null) {
                return redirect()->route('waiting-list')
                    ->withErrors(['waitlist' => 'You are already on the waiting list for a trip.']);
            }

            if (! empty($trip['cargo_only']) || $trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
                return redirect()->route('waiting-list')
                    ->withErrors(['trip' => 'This trip is no longer accepting waiting list entries.']);
            }
        }

        return view('passenger.waitlist-form', ['trip' => $trip]);
    }

    public function waitlistStore(Request $request, $tripId)
    {
        $trip = $this->findTrip($tripId);

        if (self::hasActivePassengerOrCargoReservation()) {
            return redirect()->route('waiting-list')
                ->withErrors(['waitlist' => 'You cannot join the waiting list while you have an active passenger or cargo reservation.']);
        }

        if (self::activePassengerTicket('waitlist') !== null) {
            return redirect()->route('waiting-list')
                ->withErrors(['waitlist' => 'You are already on the waiting list for a trip.']);
        }

        if (! empty($trip['cargo_only']) || $trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
            return redirect()->route('waiting-list')
                ->withErrors(['trip' => 'This trip is no longer accepting waiting list entries.']);
        }

        $request->merge([
            'contact' => self::normalizePhoneNumber($request->input('contact')),
        ]);

        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'passengers' => 'required|integer|min:1|max:10',
            'cargo_name' => 'nullable|array|max:20',
            'cargo_name.*' => 'nullable|string|max:60',
            'cargo_qty' => 'nullable|array|max:20',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
        ], self::phPhoneMessages(['contact']));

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

        DB::transaction(function () use ($trip, $formData, $cargoDescription, $username, $usernameForDb, $sessionUserId, &$ticket, &$lockFailureRedirect) {
            if ($sessionUserId) {
                User::where('id', $sessionUserId)->lockForUpdate()->first();
            }

            if (self::hasActivePassengerOrCargoReservation()) {
                $lockFailureRedirect = redirect()->route('waiting-list')
                    ->withErrors(['waitlist' => 'You cannot join the waiting list while you have an active passenger or cargo reservation.']);

                return;
            }
            if (self::activePassengerTicket('waitlist') !== null) {
                $lockFailureRedirect = redirect()->route('waiting-list')
                    ->withErrors(['waitlist' => 'You are already on the waiting list for a trip.']);

                return;
            }

            $tripModel = Trip::where('code', $trip['id'])->lockForUpdate()->first();
            if (
                ! $tripModel
                || (int) $tripModel->capacity === 0
                || in_array($tripModel->status, self::CLOSED_TRIP_STATUSES, true)
                || in_array($tripModel->op_status, self::CLOSED_TRIP_STATUSES, true)
            ) {
                $lockFailureRedirect = redirect()->route('waiting-list')
                    ->withErrors(['trip' => 'This trip is no longer accepting waiting list entries.']);

                return;
            }

            $referenceCode = $this->nextReferenceCode('manifest');
            $ticket = $this->buildPassengerTicket($trip, $formData, $referenceCode, true);

            if ($username !== '') {
                Manifest::where('username', $username)
                    ->where('is_waitlist', true)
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
                'cargo_qty' => $ticket['cargo_qty'],
                'cargo_desc' => $cargoDescription,
                'total' => $ticket['total'],
                'is_waitlist' => true,
                'active_for_user' => true,
                'status' => 'Waiting',
            ]);

            PassengerTransaction::create([
                'tx_code' => $this->nextTransactionCode(),
                'user_id' => $sessionUserId,
                'username' => $usernameForDb,
                'ref' => $referenceCode,
                'category' => 'Waitlist Reservation',
                'type' => 'passenger',
                'name' => $ticket['name'],
                'contact' => $ticket['contact'],
                'route' => $trip['from'].' → '.$trip['to'],
                'date' => $trip['date'].', '.strtoupper($trip['departure']),
                'lantsa' => $trip['lantsa'],
                'passengers' => $ticket['passengers'],
                'cargo_qty' => $ticket['cargo_qty'],
                'qty' => $ticket['cargo_qty'],
                'items' => $cargoDescription,
                'total' => $ticket['total'],
                'status' => 'Waiting',
            ]);
        });

        if ($lockFailureRedirect !== null) {
            return $lockFailureRedirect;
        }

        session(['waitlist' => $ticket]);

        return redirect()->route('waiting-list')->with('show_ticket', true);
    }

    public function waitlistCancel()
    {
        $error = $this->cancelActiveWaitlistForCurrentUser();
        if ($error !== null) {
            return redirect()->route('waiting-list')
                ->withErrors(['waitlist' => $error]);
        }

        return redirect()->route('waiting-list')
            ->with('notice', 'Your waiting list entry has been removed.');
    }

    private function cancelActiveWaitlistForCurrentUser(): ?string
    {
        $sessionUser = session('user', []);
        $userId = $sessionUser['id'] ?? null;
        $username = strtolower(trim((string) ($sessionUser['username'] ?? '')));
        $cancelError = null;

        if ($userId || $username !== '') {
            DB::transaction(function () use ($userId, $username, &$cancelError) {
                $query = Manifest::where('is_waitlist', true)
                    ->where('active_for_user', true)
                    ->lockForUpdate();
                self::scopePassengerRecords($query, $userId, $username);
                $activeWaitlistManifests = $query->get();

                foreach ($activeWaitlistManifests as $manifest) {
                    if ($manifest->status === 'Checked in') {
                        $cancelError = 'Checked-in waitlist tickets can no longer be cancelled.';
                        continue;
                    }
                    $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                    if ($trip && (
                        in_array($trip->status, ['On Going', 'Completed'], true)
                        || in_array($trip->op_status, ['On Going', 'Completed'], true)
                    )) {
                        $cancelError = 'Waiting list entries for an On Going or Completed trip cannot be cancelled.';
                        continue;
                    }

                    if ($trip) {
                        $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                    }
                    if (in_array($manifest->status, ['Waiting', 'Moved to seat'], true)) {
                        if (self::manifestOccupiesSeats($manifest)) {
                            self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
                        }
                        $manifest->status = 'Cancelled';
                        PassengerTransaction::where('ref', $manifest->ref)
                            ->update(['status' => 'Cancelled']);
                    }
                    $manifest->active_for_user = false;
                    $manifest->save();
                }
            });
        }
        if ($cancelError === null) {
            session()->forget('waitlist');
        }

        return $cancelError;
    }

    // ---------------------------------------------------------------
    // CARGO RESERVATION
    // ---------------------------------------------------------------

    public function cargoForm($tripId)
    {
        $trip = $this->findTrip($tripId);

        if (! (session('show_ticket') && session('cargo'))) {
            $conflict = self::activeBookingConflictMessage();
            if ($conflict !== null) {
                return redirect()->route('schedules')
                    ->withErrors(['booking' => $conflict]);
            }

            if ($trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
                return redirect()->route('schedules')
                    ->withErrors(['trip' => 'This trip is no longer available for cargo booking.']);
            }
        }

        return view('passenger.cargo-form', ['trip' => $trip]);
    }

    public function cargoStore(Request $request, $tripId)
    {
        $trip = $this->findTrip($tripId);

        $conflict = self::activeBookingConflictMessage();
        if ($conflict !== null) {
            return redirect()->route('schedules')
                ->withErrors(['booking' => $conflict]);
        }

        if ($trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
            return redirect()->route('schedules')
                ->withErrors(['trip' => 'This trip is no longer available for cargo booking.']);
        }

        $request->merge([
            'sender_contact' => self::normalizePhoneNumber($request->input('sender_contact')),
            'receiver_contact' => self::normalizePhoneNumber($request->input('receiver_contact')),
        ]);

        $formData = $request->validate([
            'sender_name' => 'required|string|max:100',
            'sender_contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'receiver_name' => 'required|string|max:100',
            'receiver_contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'cargo_name' => 'required|array|max:20',
            'cargo_name.*' => 'nullable|string|max:60',
            'cargo_qty' => 'nullable|array|max:20',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
        ], self::phPhoneMessages(['sender_contact', 'receiver_contact']));

        $parsedCargo = CargoItemParser::parse($formData, false);
        if ($parsedCargo['error'] !== null) {
            $errorMessage = $parsedCargo['error'] === 'Combined cargo description exceeds the 255-character limit.'
                ? 'Combined cargo description exceeds the 255-character limit. Please shorten item names.'
                : 'Please add at least one cargo item.';

            return back()->withErrors(['cargo_name' => $errorMessage])->withInput();
        }
        $itemsDescription = $parsedCargo['items'];
        $totalQuantity = $parsedCargo['qty'];

        $sessionUser = session('user', []);
        $username = '';
        if (isset($sessionUser['username'])) {
            $username = strtolower((string) $sessionUser['username']);
        }
        $usernameForDb = $username !== '' ? $username : null;
        $sessionUserId = $sessionUser['id'] ?? null;

        $cargoTicket = null;
        $lockFailureRedirect = null;
        DB::transaction(function () use ($trip, $formData, $itemsDescription, $totalQuantity, $usernameForDb, $sessionUserId, &$cargoTicket, &$lockFailureRedirect) {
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
            if (
                ! $tripModel
                || in_array($tripModel->status, self::CLOSED_TRIP_STATUSES, true)
                || in_array($tripModel->op_status, self::CLOSED_TRIP_STATUSES, true)
            ) {
                $lockFailureRedirect = redirect()->route('schedules')
                    ->withErrors(['trip' => 'This trip is no longer available for cargo booking.']);

                return;
            }

            $referenceCode = $this->nextReferenceCode('cargo');

            $cargoTicket = [
                'type' => 'cargo',
                'ref' => $referenceCode,
                'sender' => $formData['sender_name'],
                'sender_contact' => $formData['sender_contact'],
                'receiver' => $formData['receiver_name'],
                'receiver_contact' => $formData['receiver_contact'],
                'items' => $itemsDescription,
                'qty' => $totalQuantity,
                'route' => $trip['from'].' → '.$trip['to'],
                'departure' => strtoupper($trip['departure']),
                'lantsa' => $trip['lantsa'],
                'fee' => $totalQuantity * self::CARGO_FEE,
                'status' => 'Pending',
            ];

            Cargo::create([
                'ref' => $referenceCode,
                'user_id' => $sessionUserId,
                'trip_code' => $trip['id'],
                'sender' => $formData['sender_name'],
                'sender_contact' => $formData['sender_contact'],
                'receiver' => $formData['receiver_name'],
                'receiver_contact' => $formData['receiver_contact'],
                'items' => $itemsDescription,
                'qty' => $totalQuantity,
                'route' => $trip['from'].' → '.$trip['to'],
                'departure' => strtoupper($trip['departure']),
                'lantsa' => $trip['lantsa'],
                'fee' => $totalQuantity * self::CARGO_FEE,
                'status' => 'Pending',
            ]);

            self::adjustTripCargoCount($tripModel, $totalQuantity);

            PassengerTransaction::create([
                'tx_code' => $this->nextTransactionCode(),
                'user_id' => $sessionUserId,
                'username' => $usernameForDb,
                'ref' => $referenceCode,
                'category' => 'Cargo Delivery',
                'type' => 'cargo',
                'name' => $formData['sender_name'],
                'sender' => $formData['sender_name'],
                'sender_contact' => $formData['sender_contact'],
                'receiver' => $formData['receiver_name'],
                'receiver_contact' => $formData['receiver_contact'],
                'route' => $trip['from'].' → '.$trip['to'],
                'date' => $trip['date'].', '.strtoupper($trip['departure']),
                'lantsa' => $trip['lantsa'],
                'passengers' => 0,
                'cargo_qty' => $totalQuantity,
                'qty' => $totalQuantity,
                'items' => $itemsDescription,
                'total' => $totalQuantity * self::CARGO_FEE,
                'status' => 'Pending',
            ]);
        });

        if ($lockFailureRedirect !== null) {
            return $lockFailureRedirect;
        }

        session(['cargo' => $cargoTicket]);

        return redirect()->route('schedules')->with('show_ticket', true);
    }

    public function cargoCancel()
    {
        $sessionUser = session('user', []);
        $userId = $sessionUser['id'] ?? null;
        $username = strtolower(trim((string) ($sessionUser['username'] ?? '')));
        $cancelledCount = 0;
        $cancelError = null;

        if ($userId || $username !== '') {
            DB::transaction(function () use ($userId, $username, &$cancelledCount, &$cancelError) {
                $txQuery = PassengerTransaction::where('type', 'cargo')
                    ->whereNotIn('status', ['Cancelled', 'Failed']);
                self::scopePassengerRecords($txQuery, $userId, $username);
                $cargoRefs = $txQuery->pluck('ref')->all();

                $cargoQuery = Cargo::query()->lockForUpdate();
                self::scopePassengerCargoRecords($cargoQuery, $userId, $cargoRefs);
                $userCargos = $cargoQuery
                    ->whereIn('status', ['Pending', 'Checked in', 'In transit'])
                    ->get();

                foreach ($userCargos as $cargo) {
                    if ($cargo->status !== 'Pending') {
                        $cancelError = 'Cargo reservations already in transit or checked in cannot be cancelled.';
                        continue;
                    }
                    $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
                    if ($trip && (
                        in_array($trip->status, ['On Going', 'Completed'], true)
                        || in_array($trip->op_status, ['On Going', 'Completed'], true)
                    )) {
                        $cancelError = 'Cargo on an On Going or Completed trip cannot be cancelled.';
                        continue;
                    }

                    if ($trip) {
                        $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                        self::adjustTripCargoCount($trip, -((int) $cargo->qty));
                    }
                    PassengerTransaction::where('ref', $cargo->ref)
                        ->update(['status' => 'Cancelled']);
                    $cargo->delete();
                    $cancelledCount++;
                }
            });
        }

        if ($cancelError !== null && $cancelledCount === 0) {
            return redirect()->route('schedules')
                ->withErrors(['booking' => $cancelError]);
        }

        session()->forget('cargo');

        return redirect()->route('schedules')
            ->with('status', 'Your pending cargo reservation has been cancelled.');
    }

    // ---------------------------------------------------------------
    // PASSENGER NOTIFICATIONS & PROFILE HUB
    // ---------------------------------------------------------------

    public function notifications()
    {
        return view('passenger.notifications', [
            'notifications' => self::passengerNotifications(),
        ]);
    }

    public function notificationRead(Request $request, string $notificationId)
    {
        self::markNotificationsRead('passenger_notif_read', [$notificationId]);

        return self::safeNotificationRedirect($request, 'passenger.notifications');
    }

    public function notificationsReadAll()
    {
        $ids = array_map(fn ($n) => $n['id'], self::passengerNotifications());
        self::markNotificationsRead('passenger_notif_read', $ids);
        session()->forget('passenger_notif_all_read');

        return redirect()->route('passenger.notifications')
            ->with('status', 'All notifications marked as read.');
    }

    public function profile()
    {
        $passengerUser = session('user', [
            'name' => '',
            'username' => '',
            'email' => '',
            'contact' => '',
        ]);

        if (! empty($passengerUser['id'])) {
            $databaseUser = User::find($passengerUser['id']);
            if ($databaseUser) {
                $passengerUser = self::userToArray($databaseUser);
            }
        }

        return view('passenger.profile', [
            'user' => $passengerUser,
            'transactions' => self::passengerTransactions(),
            'activities' => self::passengerActivityLog(),
        ]);
    }

    public function profileSave(Request $request)
    {
        $request->merge([
            'username' => trim((string) $request->input('username')),
            'email' => trim((string) $request->input('email')),
            'contact' => self::normalizePhoneNumber($request->input('contact')),
            'emergency_contact' => $request->filled('emergency_contact')
                ? self::normalizePhoneNumber($request->input('emergency_contact'))
                : null,
        ]);

        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'email' => 'required|email|max:100',
            'contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'address' => 'nullable|string|max:150',
            'emergency_contact' => ['nullable', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
        ], array_merge(
            self::phPhoneMessages(['contact', 'emergency_contact']),
            [
                'username.regex' => 'Username may only contain letters, numbers, dots, underscores, and hyphens.',
            ]
        ));

        $passengerUser = self::currentUser();
        if ($passengerUser) {
            $duplicateUsername = User::whereRaw('LOWER(username) = ?', [strtolower(trim($formData['username']))])
                ->where('id', '!=', $passengerUser->id)
                ->exists();
            if ($duplicateUsername) {
                return redirect()->back()
                    ->withErrors(['username' => 'That username is already used by another account.'])
                    ->withInput();
            }

            $duplicateEmail = User::whereRaw('LOWER(email) = ?', [strtolower(trim($formData['email']))])
                ->where('id', '!=', $passengerUser->id)
                ->exists();
            if ($duplicateEmail) {
                return redirect()->back()
                    ->withErrors(['email' => 'That email address is already used by another account.'])
                    ->withInput();
            }

            $previousUsername = strtolower(trim((string) $passengerUser->username));
            $newUsername = trim($formData['username']);
            $normalizedNewUsername = strtolower($newUsername);

            $passengerUser->update([
                'name' => $formData['name'],
                'username' => $newUsername,
                'email' => $formData['email'],
                'contact' => $formData['contact'],
                'address' => $request->has('address') ? $formData['address'] : $passengerUser->address,
                'emergency_contact' => $request->has('emergency_contact') ? $formData['emergency_contact'] : $passengerUser->emergency_contact,
            ]);

            if ($previousUsername !== '' && $previousUsername !== $normalizedNewUsername) {
                Manifest::where('user_id', $passengerUser->id)
                    ->update(['username' => $normalizedNewUsername]);

                PassengerTransaction::where('user_id', $passengerUser->id)
                    ->update(['username' => $normalizedNewUsername]);
            }

            session(['user' => self::userToArray($passengerUser)]);
        }

        return redirect()->route('passenger.profile', ['tab' => 'settings'])
            ->with('status', 'Passenger profile details updated.');
    }

    public function profilePassword(Request $request)
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'current_password' => 'required|string',
            'password' => 'required_without:new_password|nullable|string|min:6|confirmed',
            'new_password' => 'required_without:password|nullable|string|min:6|confirmed',
        ]);

        if ($validator->fails()) {
            return redirect()->route('passenger.profile', ['tab' => 'security'])
                ->withErrors($validator);
        }

        $formData = $validator->validated();

        $newPassword = null;
        if (isset($formData['new_password']) && $formData['new_password'] !== '') {
            $newPassword = $formData['new_password'];
        } elseif (isset($formData['password']) && $formData['password'] !== '') {
            $newPassword = $formData['password'];
        }
        $passengerUser = self::currentUser();

        if (! $passengerUser || ! Hash::check($formData['current_password'], $passengerUser->password)) {
            return redirect()->route('passenger.profile', ['tab' => 'security'])
                ->withErrors(['current_password' => 'Your current password is incorrect.']);
        }

        $passengerUser->password = Hash::make((string) $newPassword);
        $passengerUser->save();

        return redirect()->route('passenger.profile', ['tab' => 'security'])
            ->with('status', 'Your account password has been updated.');
    }

    public function profileSettings(Request $request)
    {
        $preferences = [
            'sms_alerts' => $request->boolean('sms_alerts'),
            'email_receipts' => $request->boolean('email_receipts'),
            'waitlist_auto' => $request->boolean('waitlist_auto'),
        ];

        $passengerUser = self::currentUser();
        if ($passengerUser) {
            $existing = is_array($passengerUser->preferences) ? $passengerUser->preferences : [];
            $passengerUser->preferences = array_merge($existing, $preferences);
            $passengerUser->save();
        }

        session(['passenger_prefs' => $preferences]);

        return redirect()->route('passenger.profile')
            ->with('status', 'Notification and booking preferences saved.');
    }

    public function transactionDelete(string $referenceCode)
    {
        $username = strtolower(trim((string) (session('user.username') ?? '')));
        $userId = session('user.id');

        if (! $userId && $username === '') {
            return redirect()->route('passenger.profile');
        }

        $deleted = false;
        DB::transaction(function () use ($referenceCode, $userId, $username, &$deleted) {
            $txQuery = PassengerTransaction::where('ref', $referenceCode)->lockForUpdate();
            self::scopePassengerRecords($txQuery, $userId, $username);
            $transaction = $txQuery->first();

            if (! $transaction) {
                return;
            }

            $manifestQuery = Manifest::where('ref', $referenceCode)->lockForUpdate();
            self::scopePassengerRecords($manifestQuery, $userId, $username);
            $manifests = $manifestQuery->get();

            foreach ($manifests as $manifest) {
                $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                $tripDepartedOrDone = $trip && (
                    in_array($trip->status, ['On Going', 'Completed'], true)
                    || in_array($trip->op_status, ['On Going', 'Completed'], true)
                );

                if ($manifest->status === 'Checked in') {
                    // Checked-in boarding record still counts toward active travel
                    continue;
                }

                $manifest->active_for_user = false;
                if (! $tripDepartedOrDone) {
                    if (self::manifestOccupiesSeats($manifest) && $trip) {
                        $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                        self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
                    }
                    if (! in_array($manifest->status, ['Completed'], true)) {
                        $manifest->status = 'Cancelled';
                    }
                }
                $manifest->save();
            }

            $cargoQuery = Cargo::where('ref', $referenceCode)->lockForUpdate();
            if ($userId) {
                $cargoQuery->where(function ($q) use ($userId) {
                    $q->where('user_id', $userId)->orWhereNull('user_id');
                });
            }
            $cargos = $cargoQuery->get();
            foreach ($cargos as $cargo) {
                if ($cargo->status === 'Pending') {
                    $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
                    $tripDepartedOrDone = $trip && (
                        in_array($trip->status, ['On Going', 'Completed'], true)
                        || in_array($trip->op_status, ['On Going', 'Completed'], true)
                    );
                    if (! $tripDepartedOrDone) {
                        if ($trip) {
                            $trip = Trip::where('id', $trip->id)->lockForUpdate()->first();
                            self::adjustTripCargoCount($trip, -((int) $cargo->qty));
                        }
                        $cargo->delete();
                    }
                }
            }

            $transaction->delete();
            $deleted = true;
        });

        if (! $deleted) {
            return redirect()->route('passenger.profile')
                ->withErrors(['transaction' => 'Transaction '.$referenceCode.' could not be found.']);
        }

        foreach (['reservation', 'waitlist', 'cargo'] as $sessionKey) {
            if ((session($sessionKey.'.ref') ?? '') === $referenceCode) {
                session()->forget($sessionKey);
            }
        }

        return redirect()->route('passenger.profile')
            ->with('status', 'Transaction '.$referenceCode.' removed from your history.');
    }

    // ---------------------------------------------------------------
    // SMALL HELPERS
    // ---------------------------------------------------------------

    private function findTrip($tripId): array
    {
        $allTrips = self::trips();
        $trip = null;
        if (isset($allTrips[$tripId])) {
            $trip = $allTrips[$tripId];
        } elseif (isset($allTrips[(int) $tripId])) {
            $trip = $allTrips[(int) $tripId];
        }

        if ($trip === null) {
            abort(404);
        }

        return $trip;
    }

    private function nextReferenceCode(string $recordType): string
    {
        if ($recordType === 'cargo') {
            return self::generateReferenceCode(Cargo::class, self::CARGO_TICKET_PREFIX);
        }

        return self::generateReferenceCode(Manifest::class, self::PASSENGER_TICKET_PREFIX);
    }

    private function nextTransactionCode(): string
    {
        $nextNumber = max((int) PassengerTransaction::max('id'), PassengerTransaction::count()) + 10;
        do {
            $transactionCode = 'TX-'.$nextNumber++;
        } while (PassengerTransaction::where('tx_code', $transactionCode)->exists());

        return $transactionCode;
    }

    private function parseCargoItems(array $formData): array
    {
        $cargoItems = [];
        $names = [];
        if (isset($formData['cargo_name']) && is_array($formData['cargo_name'])) {
            $names = $formData['cargo_name'];
        }

        foreach ($names as $index => $cargoName) {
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
            $cargoItems[] = [
                'name' => $cargoName,
                'qty' => $cargoQuantity,
            ];
        }

        return $cargoItems;
    }

    private function formatCargoSummary(array $cargoItemList, string $emptyText): array
    {
        if (count($cargoItemList) === 0) {
            return [
                'description' => $emptyText,
                'total_qty' => 0,
            ];
        }

        $description = '';
        $totalQuantity = 0;
        foreach ($cargoItemList as $item) {
            if ($description !== '') {
                $description .= ', ';
            }
            $description .= $item['name'].' ('.$item['qty'].')';
            $totalQuantity += (int) $item['qty'];
        }

        return [
            'description' => $description,
            'total_qty' => $totalQuantity,
        ];
    }

    private function buildPassengerTicket(array $trip, array $formData, string $referenceCode, bool $isWaitlist): array
    {
        $cargoItemList = $this->parseCargoItems($formData);
        $cargoSummary = $this->formatCargoSummary($cargoItemList, 'None');
        $totalCargoQuantity = $cargoSummary['total_qty'];
        $passengerCount = (int) $formData['passengers'];

        $totalSeats = 40;
        if (isset($trip['seats'])) {
            $totalSeats = (int) $trip['seats'];
        }
        $seatsLeft = 0;
        if (isset($trip['left'])) {
            $seatsLeft = (int) $trip['left'];
        }
        $usedSeats = $totalSeats - $seatsLeft;
        if ($usedSeats < 0) {
            $usedSeats = 0;
        }

        if (! isset($trip['capacity_text'])) {
            $trip['capacity_text'] = $usedSeats.'/'.$totalSeats;
        }

        $ticketStatus = 'Reserved';
        if ($isWaitlist) {
            $ticketStatus = 'Waiting';
        }

        return [
            'type' => 'passenger',
            'ref' => $referenceCode,
            'name' => $formData['name'],
            'passengers' => $passengerCount,
            'cargo_qty' => $totalCargoQuantity,
            'route' => $trip['short'].', '.$trip['date'].', '.$trip['departure'],
            'lantsa' => $trip['lantsa'],
            'contact' => $formData['contact'],
            'total' => ($passengerCount * self::PASSENGER_FARE) + ($totalCargoQuantity * self::CARGO_FEE),
            'waitlist' => $isWaitlist,
            'status' => $ticketStatus,
            'trip' => $trip,
        ];
    }
}
