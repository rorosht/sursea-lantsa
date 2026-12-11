<?php

namespace App\Http\Controllers\Passenger;

use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Handles full-trip waiting list viewing, queue enrollment, and waitlist cancellations.
 */
class PassengerWaitlistController extends PassengerBaseController
{
    private function resolveSelectedDate(?string $rawDate): string
    {
        $today = Carbon::today();
        $trimmed = trim((string) $rawDate);

        if ($trimmed !== '') {
            try {
                $parsed = Carbon::createFromFormat('Y-m-d', $trimmed)->startOfDay();
                if ($parsed->greaterThanOrEqualTo($today)) {
                    return $parsed->format('Y-m-d');
                }
            } catch (\Throwable) {
                // Fallback to today on invalid date query
            }
        }

        return $today->format('Y-m-d');
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function buildDateChoices(): array
    {
        $today = Carbon::today();

        return [
            ['value' => $today->format('Y-m-d'), 'label' => 'Today ('.$today->format('M d').')'],
            ['value' => $today->copy()->addDay()->format('Y-m-d'), 'label' => 'Tomorrow ('.$today->copy()->addDay()->format('M d').')'],
            ['value' => $today->copy()->addDays(2)->format('Y-m-d'), 'label' => $today->copy()->addDays(2)->format('M d')],
            ['value' => $today->copy()->addDays(3)->format('Y-m-d'), 'label' => $today->copy()->addDays(3)->format('M d')],
        ];
    }

    /**
     * Return [errorField, errorMessage] if the user or trip cannot join the waiting list.
     *
     * @return array{0: string, 1: string}|null
     */
    private function waitlistBlockedError(array $trip): ?array
    {
        if (self::hasActivePassengerOrCargoReservation()) {
            return ['waitlist', 'You cannot join the waiting list while you have an active passenger or cargo reservation.'];
        }

        if (self::activePassengerTicket('waitlist') !== null) {
            return ['waitlist', 'You are already on the waiting list for a trip.'];
        }

        if (! empty($trip['cargo_only']) || $trip['departed'] || in_array($trip['status'], self::CLOSED_TRIP_STATUSES, true)) {
            return ['trip', 'This trip is no longer accepting waiting list entries.'];
        }

        return null;
    }

    public function waitingList(Request $request)
    {
        $selectedDate = $this->resolveSelectedDate($request->query('date'));
        $selectedCarbon = Carbon::createFromFormat('Y-m-d', $selectedDate);

        return view('passenger.waiting-list', [
            'trips' => self::waitingListTrips(),
            'waitlist' => self::activePassengerTicket('waitlist'),
            'selectedDate' => $selectedDate,
            'selectedDateLabel' => $selectedCarbon->isToday() ? 'Today' : $selectedCarbon->format('M d, Y'),
            'dateChoices' => $this->buildDateChoices(),
        ]);
    }

    public function waitlistForm(Request $request, $tripId)
    {
        $trip = $this->findTrip($tripId);

        if (! (session('show_ticket') && session('waitlist'))) {
            $blocked = $this->waitlistBlockedError($trip);
            if ($blocked !== null) {
                return redirect()->route('waiting-list')->withErrors([$blocked[0] => $blocked[1]]);
            }
        }

        return view('passenger.waitlist-form', [
            'trip' => $trip,
            'selectedDate' => $this->resolveSelectedDate($request->query('date')),
            'dateChoices' => $this->buildDateChoices(),
        ]);
    }

    public function waitlistStore(Request $request, $tripId)
    {
        $trip = $this->findTrip($tripId);

        $blocked = $this->waitlistBlockedError($trip);
        if ($blocked !== null) {
            return redirect()->route('waiting-list')->withErrors([$blocked[0] => $blocked[1]]);
        }

        $request->merge([
            'contact' => self::normalizePhoneNumber($request->input('contact')),
        ]);

        $formData = $request->validate([
            'name' => 'required|string|max:100',
            'contact' => ['required', 'string', 'max:20', 'regex:'.self::PH_PHONE_REGEX],
            'passengers' => 'required|integer|min:1|max:10',
            'travel_date' => ['nullable', 'date', 'after_or_equal:today'],
            'cargo_name' => 'nullable|array|max:20',
            'cargo_name.*' => 'nullable|string|max:60',
            'cargo_qty' => 'nullable|array|max:20',
            'cargo_qty.*' => 'nullable|integer|min:1|max:99',
        ], array_merge(self::phPhoneMessages(['contact']), [
            'travel_date.after_or_equal' => 'Please choose today or an upcoming travel date.',
        ]));

        $departureTimeFormatted = strtoupper((string) ($trip['departure'] ?? '08:00 AM'));
        $travelDateFormatted = ! empty($formData['travel_date'])
            ? Carbon::parse($formData['travel_date'])->format('M d, Y')
            : $trip['date'];

        $tripWithDate = array_merge($trip, [
            'date' => $travelDateFormatted,
            'date_long' => $travelDateFormatted,
            'departure' => $departureTimeFormatted,
        ]);

        $cargoSummary = $this->formatCargoSummary($this->parseCargoItems($formData), 'None');
        $cargoDescription = $cargoSummary['description'];
        if (strlen($cargoDescription) > 255) {
            return back()->withErrors(['cargo_name' => 'Combined cargo description exceeds the 255-character limit. Please shorten item names.'])->withInput();
        }

        $sessionUser = session('user', []);
        $username = strtolower(trim((string) ($sessionUser['username'] ?? '')));
        $usernameForDb = $username !== '' ? $username : null;
        $sessionUserId = $sessionUser['id'] ?? null;
        $ticket = null;
        $lockFailureRedirect = null;

        DB::transaction(function () use ($trip, $tripWithDate, $travelDateFormatted, $departureTimeFormatted, $formData, $cargoDescription, $username, $usernameForDb, $sessionUserId, &$ticket, &$lockFailureRedirect) {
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
            $ticket = $this->buildPassengerTicket($tripWithDate, $formData, $referenceCode, true);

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
                'departure' => $departureTimeFormatted,
                'date' => $travelDateFormatted,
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
                'date' => $travelDateFormatted.', '.$departureTimeFormatted,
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

        $this->recordPassengerActivity('Waiting List', 'Removed waiting list entry', 'Queue entry cancelled', 'Cancelled');

        return redirect()->route('waiting-list')
            ->with('notice', 'Your waiting list entry has been removed.');
    }
}
