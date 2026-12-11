<?php

namespace App\Http\Controllers\Passenger;

use App\Models\Cargo;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Models\User;
use App\Services\CargoItemParser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Handles passenger multi-item cargo booking and cargo cancellation workflows.
 */
class PassengerCargoController extends PassengerBaseController
{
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
            $unitCargoFee = \App\Services\PortalDataService::resolveRouteCargoFee($trip['lantsa'] ?? null, $trip['from'].' → '.$trip['to']);
            $computedCargoTotal = $totalQuantity * $unitCargoFee;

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
                'fee' => $computedCargoTotal,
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
                'fee' => $computedCargoTotal,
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
                'total' => $computedCargoTotal,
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
        if ($cancelledCount > 0) {
            $this->recordPassengerActivity('Cargo', 'Cancelled pending cargo reservation', $cancelledCount.' cargo reservation(s)', 'Cancelled');
        }

        return redirect()->route('schedules')
            ->with('status', 'Your pending cargo reservation has been cancelled.');
    }
}
