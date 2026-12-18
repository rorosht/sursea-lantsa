<?php

namespace App\Http\Controllers\Passenger;

use App\Http\Controllers\Controller;
use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use Illuminate\Support\Facades\DB;

/**
 * Shared trip lookup, reference generation, cargo parsing, and ticket formatting helpers for passenger bookings.
 */
abstract class PassengerBaseController extends Controller
{
    protected function findTrip($tripId): array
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

    protected function nextReferenceCode(string $recordType): string
    {
        if ($recordType === 'cargo') {
            return self::generateReferenceCode(Cargo::class, self::CARGO_TICKET_PREFIX);
        }

        return self::generateReferenceCode(Manifest::class, self::PASSENGER_TICKET_PREFIX);
    }

    protected function nextTransactionCode(): string
    {
        $nextNumber = max((int) PassengerTransaction::max('id'), PassengerTransaction::count()) + 10;
        do {
            $transactionCode = 'TX-'.$nextNumber++;
        } while (PassengerTransaction::where('tx_code', $transactionCode)->exists());

        return $transactionCode;
    }

    protected function parseCargoItems(array $formData): array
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

    protected function formatCargoSummary(array $cargoItemList, string $emptyText): array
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

    protected function buildPassengerTicket(array $trip, array $formData, string $referenceCode, bool $isWaitlist): array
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

        $unitCargoFee = \App\Services\PortalDataService::resolveRouteCargoFee(
            $trip['lantsa'] ?? null,
            ($trip['from'] ?? '').' → '.($trip['to'] ?? '')
        );

        return [
            'type' => 'passenger',
            'ref' => $referenceCode,
            'name' => $formData['name'],
            'passengers' => $passengerCount,
            'seat_number' => $formData['seat_number'] ?? null,
            'cargo_qty' => $totalCargoQuantity,
            'route' => $trip['short'].', '.$trip['date'].', '.$trip['departure'],
            'departure' => $trip['departure'] ?? '',
            'arrival' => $trip['arrival'] ?? '',
            'lantsa' => $trip['lantsa'],
            'contact' => $formData['contact'],
            'total' => ($passengerCount * self::PASSENGER_FARE) + ($totalCargoQuantity * $unitCargoFee),
            'waitlist' => $isWaitlist,
            'status' => $ticketStatus,
            'trip' => $trip,
        ];
    }

    /**
     * Cancel the current passenger's active waiting list entry inside a row-locked transaction,
     * releasing any promoted seat allocation back to the trip.
     */
    protected function cancelActiveWaitlistForCurrentUser(): ?string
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

    protected function recordPassengerActivity(
        string $moduleName,
        string $actionText,
        string $detailText = '',
        string $status = 'Completed'
    ): void {
        self::recordActivityLog('passenger', $moduleName, $actionText, $detailText, $status);
    }
}
