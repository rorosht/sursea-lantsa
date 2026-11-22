<?php

namespace App\Http\Controllers;

use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class PassengerController extends Controller
{
    const PASSENGER_FARE = 150;
    const CARGO_FEE = 25;

    // ---------------------------------------------------------------
    // PUBLIC PAGES
    // ---------------------------------------------------------------

    public function home()
    {
        return view('passenger.home', [
            'places' => self::places(),
            'board' => array_slice(self::routeBoard(), 0, 4),
        ]);
    }

    public function schedules(Request $request)
    {
        $selectedOrigin = $request->query('from', 'all');
        $selectedDestination = $request->query('to', 'all');

        $filteredTrips = array_filter(self::trips(), function (array $trip) use ($selectedOrigin, $selectedDestination) {
            $matchesOrigin = ($selectedOrigin === 'all' || $trip['from'] === $selectedOrigin);
            $matchesDestination = ($selectedDestination === 'all' || $trip['to'] === $selectedDestination);
            return $matchesOrigin && $matchesDestination;
        });

        return view('passenger.schedules', [
            'trips' => $filteredTrips,
            'places' => self::places(),
            'from' => $selectedOrigin,
            'to' => $selectedDestination,
            'reservation' => self::activePassengerTicket('reservation'),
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
            if ($conflict = self::activeBookingConflictMessage()) {
                return redirect()->route('schedules')
                    ->withErrors(['booking' => $conflict]);
            }

            if ($trip['status'] === 'Full') {
                return redirect()->route('waitlist.form', $trip['id'])
                    ->with('notice', 'That trip is full, so you can join the waiting list instead.');
            }
        }

        return view('passenger.seat-form', ['trip' => $trip]);
    }

    public function seatStore(Request $request, $tripId)
    {
        $trip = $this->findTrip($tripId);

        if ($conflict = self::activeBookingConflictMessage()) {
            return redirect()->route('schedules')
                ->withErrors(['booking' => $conflict]);
        }

        if ($trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
            return redirect()->route('schedules')
                ->withErrors(['trip' => 'This trip is no longer available for booking.']);
        }

        if ($trip['status'] === 'Full' || $trip['left'] < 1) {
            return redirect()->route('waitlist.form', $trip['id']);
        }

        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'contact' => 'required|string|max:20',
            'passengers' => 'required|integer|min:1|max:'.$trip['left'],
            'cargo_name' => 'nullable|array',
            'cargo_name.*' => 'nullable|string|max:60',
            'cargo_qty' => 'nullable|array',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
        ]);

        $referenceCode = $this->nextReferenceCode('manifest');
        $ticket = $this->buildPassengerTicket($trip, $formData, $referenceCode, false);

        // Update trip reserved seats in database
        $tripModel = Trip::where('code', $trip['id'])->first();
        if ($tripModel) {
            $newReservedCount = min($tripModel->capacity, $tripModel->reserved + (int) $formData['passengers']);
            $remainingSeats = max(0, $tripModel->capacity - $newReservedCount);
            $tripModel->reserved = $newReservedCount;
            $tripModel->seats_left = $remainingSeats === 0 ? 'Full' : $remainingSeats.' left';
            if ($remainingSeats === 0 && ! in_array($tripModel->op_status, ['Completed', 'Cancelled', 'Not Available'], true)) {
                $tripModel->op_status = 'Full';
            }
            $tripModel->save();
        }

        $cargoItemList = $this->parseCargoItems($formData);
        $cargoDescription = count($cargoItemList) > 0
            ? implode(', ', array_map(fn (array $item) => $item['name'].' ('.$item['qty'].')', $cargoItemList))
            : 'None';

        $sessionUser = session('user', []);
        $username = strtolower((string) ($sessionUser['username'] ?? ''));

        if ($username !== '') {
            Manifest::where('username', $username)
                ->where('is_waitlist', false)
                ->update(['active_for_user' => false]);
        }

        Manifest::create([
            'ref' => $referenceCode,
            'user_id' => $sessionUser['id'] ?? null,
            'username' => $username ?: null,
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
            'user_id' => $sessionUser['id'] ?? null,
            'username' => $username ?: null,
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

        session(['reservation' => $ticket]);

        return redirect()->route('seat.form', $trip['id'])->with('show_ticket', true);
    }

    public function seatCancel()
    {
        $sessionUser = session('user', []);
        $userId = $sessionUser['id'] ?? null;
        $username = strtolower(trim((string) ($sessionUser['username'] ?? '')));

        if ($userId || $username !== '') {
            $activeReservations = Manifest::where(function ($query) use ($userId, $username) {
                if ($userId) {
                    $query->where('user_id', $userId);
                }
                if ($username !== '') {
                    $query->orWhereRaw('LOWER(username) = ?', [$username]);
                }
            })
                ->where('is_waitlist', false)
                ->where('active_for_user', true)
                ->get();

            foreach ($activeReservations as $manifest) {
                $manifest->active_for_user = false;
                if ($manifest->status !== 'Checked in') {
                    if (self::manifestOccupiesSeats($manifest)) {
                        $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                        self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
                    }
                    $manifest->status = 'Cancelled';
                    PassengerTransaction::where('ref', $manifest->ref)
                        ->update(['status' => 'Cancelled']);
                }
                $manifest->save();
            }
        }
        session()->forget('reservation');

        return redirect()->route('schedules')
            ->with('status', 'Your active seat reservation has been removed.');
    }

    public function reservationDelete(Request $request)
    {
        $targetType = $request->input('target', 'reservation');
        if ($targetType === 'waitlist') {
            $this->cancelActiveWaitlistForCurrentUser();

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

            if ($trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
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

        if ($trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
            return redirect()->route('waiting-list')
                ->withErrors(['trip' => 'This trip is no longer accepting waiting list entries.']);
        }

        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'contact' => 'required|string|max:20',
            'passengers' => 'required|integer|min:1|max:10',
            'cargo_name' => 'nullable|array',
            'cargo_name.*' => 'nullable|string|max:60',
            'cargo_qty' => 'nullable|array',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
        ]);

        $referenceCode = $this->nextReferenceCode('manifest');
        $ticket = $this->buildPassengerTicket($trip, $formData, $referenceCode, true);

        $cargoItemList = $this->parseCargoItems($formData);
        $cargoDescription = count($cargoItemList) > 0
            ? implode(', ', array_map(fn (array $item) => $item['name'].' ('.$item['qty'].')', $cargoItemList))
            : 'None';

        $sessionUser = session('user', []);
        $username = strtolower((string) ($sessionUser['username'] ?? ''));

        if ($username !== '') {
            Manifest::where('username', $username)
                ->where('is_waitlist', true)
                ->update(['active_for_user' => false]);
        }

        Manifest::create([
            'ref' => $referenceCode,
            'user_id' => $sessionUser['id'] ?? null,
            'username' => $username ?: null,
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
            'user_id' => $sessionUser['id'] ?? null,
            'username' => $username ?: null,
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

        session(['waitlist' => $ticket]);

        return redirect()->route('waitlist.form', $trip['id'])->with('show_ticket', true);
    }

    public function waitlistCancel()
    {
        $this->cancelActiveWaitlistForCurrentUser();

        return redirect()->route('waiting-list')
            ->with('notice', 'Your waiting list entry has been removed.');
    }

    private function cancelActiveWaitlistForCurrentUser(): void
    {
        $sessionUser = session('user', []);
        $userId = $sessionUser['id'] ?? null;
        $username = strtolower(trim((string) ($sessionUser['username'] ?? '')));

        if ($userId || $username !== '') {
            $activeWaitlistManifests = Manifest::where(function ($query) use ($userId, $username) {
                if ($userId) {
                    $query->where('user_id', $userId);
                }
                if ($username !== '') {
                    $query->orWhereRaw('LOWER(username) = ?', [$username]);
                }
            })
                ->where('is_waitlist', true)
                ->where('active_for_user', true)
                ->get();

            foreach ($activeWaitlistManifests as $manifest) {
                $manifest->active_for_user = false;
                if (in_array($manifest->status, ['Waiting', 'Moved to seat'], true)) {
                    if (self::manifestOccupiesSeats($manifest)) {
                        $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                        self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
                    }
                    $manifest->status = 'Cancelled';
                    PassengerTransaction::where('ref', $manifest->ref)
                        ->update(['status' => 'Cancelled']);
                }
                $manifest->save();
            }
        }
        session()->forget('waitlist');
    }

    // ---------------------------------------------------------------
    // CARGO RESERVATION
    // ---------------------------------------------------------------

    public function cargoForm($tripId)
    {
        $trip = $this->findTrip($tripId);

        if (! (session('show_ticket') && session('cargo'))) {
            if ($conflict = self::activeBookingConflictMessage()) {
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

        if ($conflict = self::activeBookingConflictMessage()) {
            return redirect()->route('schedules')
                ->withErrors(['booking' => $conflict]);
        }

        if ($trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
            return redirect()->route('schedules')
                ->withErrors(['trip' => 'This trip is no longer available for cargo booking.']);
        }

        $formData = $request->validate([
            'sender_name' => 'required|string|max:100',
            'sender_contact' => 'required|string|max:20',
            'receiver_name' => 'required|string|max:100',
            'receiver_contact' => 'required|string|max:20',
            'cargo_name' => 'required|array',
            'cargo_name.*' => 'nullable|string|max:60',
            'cargo_qty' => 'nullable|array',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
        ]);

        $cargoItemList = $this->parseCargoItems($formData);

        if (count($cargoItemList) === 0) {
            return back()->withErrors(['cargo_name' => 'Please add at least one cargo item.'])->withInput();
        }

        $formattedCargoItems = array_map(fn (array $item) => $item['name'].' ('.$item['qty'].')', $cargoItemList);
        $totalQuantity = array_sum(array_column($cargoItemList, 'qty'));
        $referenceCode = $this->nextReferenceCode('cargo');

        $sessionUser = session('user', []);
        $username = strtolower((string) ($sessionUser['username'] ?? ''));

        $cargoTicket = [
            'type' => 'cargo',
            'ref' => $referenceCode,
            'sender' => $formData['sender_name'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver_name'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => implode(', ', $formattedCargoItems),
            'qty' => $totalQuantity,
            'route' => $trip['from'].' → '.$trip['to'],
            'departure' => strtoupper($trip['departure']),
            'lantsa' => $trip['lantsa'],
            'fee' => $totalQuantity * self::CARGO_FEE,
            'status' => 'Pending',
        ];

        Cargo::create([
            'ref' => $referenceCode,
            'user_id' => $sessionUser['id'] ?? null,
            'trip_code' => $trip['id'],
            'sender' => $formData['sender_name'],
            'sender_contact' => $formData['sender_contact'],
            'receiver' => $formData['receiver_name'],
            'receiver_contact' => $formData['receiver_contact'],
            'items' => implode(', ', $formattedCargoItems),
            'qty' => $totalQuantity,
            'route' => $trip['from'].' → '.$trip['to'],
            'departure' => strtoupper($trip['departure']),
            'lantsa' => $trip['lantsa'],
            'fee' => $totalQuantity * self::CARGO_FEE,
            'status' => 'Pending',
        ]);

        Trip::where('code', $trip['id'])->increment('cargo_count', $totalQuantity);

        PassengerTransaction::create([
            'tx_code' => $this->nextTransactionCode(),
            'user_id' => $sessionUser['id'] ?? null,
            'username' => $username ?: null,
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
            'items' => implode(', ', $formattedCargoItems),
            'total' => $totalQuantity * self::CARGO_FEE,
            'status' => 'Pending',
        ]);

        session(['cargo' => $cargoTicket]);

        return redirect()->route('cargo.form', $trip['id'])->with('show_ticket', true);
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

    public function notificationRead(string $notificationId)
    {
        $readIds = session('passenger_notif_read', []);
        if (! in_array($notificationId, $readIds, true)) {
            $readIds[] = $notificationId;
        }
        session(['passenger_notif_read' => $readIds]);

        return redirect()->route('passenger.notifications')
            ->with('status', 'Notification marked as read.');
    }

    public function notificationsReadAll()
    {
        session(['passenger_notif_all_read' => true]);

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
        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'username' => 'required|string|max:60',
            'email' => 'required|email|max:100',
            'contact' => 'required|string|max:25',
            'address' => 'nullable|string|max:150',
            'emergency_contact' => 'nullable|string|max:100',
        ]);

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
                'address' => $formData['address'] ?? $passengerUser->address,
                'emergency_contact' => $formData['emergency_contact'] ?? $passengerUser->emergency_contact,
            ]);

            if ($previousUsername !== '' && $previousUsername !== $normalizedNewUsername) {
                Manifest::where(function ($query) use ($passengerUser, $previousUsername) {
                    $query->where('user_id', $passengerUser->id)
                        ->orWhereRaw('LOWER(username) = ?', [$previousUsername]);
                })->update([
                    'user_id' => $passengerUser->id,
                    'username' => $normalizedNewUsername,
                ]);

                PassengerTransaction::where(function ($query) use ($passengerUser, $previousUsername) {
                    $query->where('user_id', $passengerUser->id)
                        ->orWhereRaw('LOWER(username) = ?', [$previousUsername]);
                })->update([
                    'user_id' => $passengerUser->id,
                    'username' => $normalizedNewUsername,
                ]);
            }

            session(['user' => self::userToArray($passengerUser)]);
        }

        return redirect()->route('passenger.profile', ['tab' => 'settings'])
            ->with('status', 'Passenger profile details updated.');
    }

    public function profilePassword(Request $request)
    {
        $formData = $request->validate([
            'current_password' => 'required|string',
            'password' => 'required_without:new_password|nullable|string|min:6|confirmed',
            'new_password' => 'required_without:password|nullable|string|min:6|confirmed',
        ]);

        $newPassword = $formData['new_password'] ?? $formData['password'] ?? null;
        $passengerUser = self::currentUser();

        if (! $passengerUser || ! Hash::check($formData['current_password'], $passengerUser->password)) {
            return redirect()->back()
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
            $passengerUser->preferences = $preferences;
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

        $ownerMatch = function ($query) use ($userId, $username) {
            if ($userId) {
                $query->where('user_id', $userId);
            }
            if ($username !== '') {
                $query->orWhereRaw('LOWER(username) = ?', [$username]);
            }
        };

        $transaction = PassengerTransaction::where('ref', $referenceCode)
            ->where($ownerMatch)
            ->first();

        if (! $transaction) {
            return redirect()->route('passenger.profile')
                ->withErrors(['transaction' => 'Transaction '.$referenceCode.' could not be found.']);
        }

        $manifests = Manifest::where('ref', $referenceCode)
            ->where($ownerMatch)
            ->get();

        foreach ($manifests as $manifest) {
            if (self::manifestOccupiesSeats($manifest) && $manifest->status !== 'Checked in') {
                $trip = self::findTripForRecord($manifest->trip_code, $manifest->lantsa, $manifest->route, $manifest->departure);
                self::adjustTripReservedSeats($trip, -((int) $manifest->passengers));
            }
            $manifest->active_for_user = false;
            if (! in_array($manifest->status, ['Checked in', 'Completed'], true)) {
                $manifest->status = 'Cancelled';
            }
            $manifest->save();
        }

        $cargoQuery = Cargo::where('ref', $referenceCode);
        if ($userId) {
            $cargoQuery->where(function ($q) use ($userId) {
                $q->where('user_id', $userId)->orWhereNull('user_id');
            });
        }
        $cargos = $cargoQuery->get();
        foreach ($cargos as $cargo) {
            if (! in_array($cargo->status, ['Cancelled', 'Failed', 'Delivered'], true)) {
                $trip = self::findTripForRecord($cargo->trip_code, $cargo->lantsa, $cargo->route, $cargo->departure);
                self::adjustTripCargoCount($trip, -((int) $cargo->qty));
            }
            $cargo->delete();
        }

        $transaction->delete();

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
        $trip = $allTrips[$tripId] ?? $allTrips[(int) $tripId] ?? null;
        abort_if($trip === null, 404);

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
        $nextNumber = PassengerTransaction::count() + 10;
        do {
            $transactionCode = 'TX-'.$nextNumber++;
        } while (PassengerTransaction::where('tx_code', $transactionCode)->exists());

        return $transactionCode;
    }

    private function parseCargoItems(array $formData): array
    {
        $cargoItems = [];

        foreach (($formData['cargo_name'] ?? []) as $index => $cargoName) {
            $cargoName = trim((string) $cargoName);
            if ($cargoName === '') {
                continue;
            }
            $cargoQuantity = (int) ($formData['cargo_qty'][$index] ?? 1);
            $cargoItems[] = [
                'name' => $cargoName,
                'qty' => $cargoQuantity > 0 ? $cargoQuantity : 1,
            ];
        }

        return $cargoItems;
    }

    private function buildPassengerTicket(array $trip, array $formData, string $referenceCode, bool $isWaitlist): array
    {
        $cargoItemList = $this->parseCargoItems($formData);
        $totalCargoQuantity = array_sum(array_column($cargoItemList, 'qty'));
        $passengerCount = (int) $formData['passengers'];

        $usedSeats = max(0, ($trip['seats'] ?? 40) - ($trip['left'] ?? 0));
        $trip['capacity_text'] = $trip['capacity_text'] ?? ($usedSeats.'/'.($trip['seats'] ?? 40));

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
            'status' => $isWaitlist ? 'Waiting' : 'Reserved',
            'trip' => $trip,
        ];
    }
}
