<?php

namespace App\Services;

use App\Http\Controllers\Controller;
use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\Trip;
use App\Models\TripReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class TripLifecycleService
{
    /**
     * Find the Trip model associated with a Manifest or Cargo record.
     */
    public static function findTripForRecord(?string $tripCode, ?string $lantsa = null, ?string $route = null, ?string $departure = null): ?Trip
    {
        if ($tripCode !== null && trim($tripCode) !== '') {
            return Trip::where('code', trim($tripCode))->first();
        }

        if (! $lantsa && ! $route) {
            return null;
        }

        $query = Trip::query();
        if ($lantsa) {
            $query->forVessel($lantsa);
        }
        if ($route) {
            $query->where('route', $route);
        }
        if ($departure) {
            $matchedWithDeparture = (clone $query)->whereRaw('UPPER(departure) = ?', [strtoupper(trim($departure))])->latest()->first();
            if ($matchedWithDeparture) {
                return $matchedWithDeparture;
            }
        }

        return $query->latest()->first();
    }

    /**
     * Prefer the latest open trip for a vessel & route, falling back to any matching trip (so closed-trip errors still trigger).
     */
    public static function findOpenOrLatestTrip(string $lantsa, string $route): ?Trip
    {
        return Trip::forVessel($lantsa)
            ->where('route', $route)
            ->open()
            ->latest()
            ->first()
            ?? self::findTripForRecord(null, $lantsa, $route);
    }

    /**
     * Estimate an arrival time (+90 minutes) from a departure time string.
     */
    public static function estimateArrivalTime(string $departureTime): string
    {
        $trimmed = trim($departureTime);
        if ($trimmed === '') {
            return '12:00 PM';
        }

        $dt = \DateTime::createFromFormat('h:i A', strtoupper($trimmed));
        if ($dt !== false) {
            $dt->modify('+90 minutes');

            return $dt->format('h:i A');
        }

        $timestamp = strtotime($trimmed);
        if ($timestamp !== false) {
            return date('h:i A', $timestamp + 5400);
        }

        return '12:00 PM';
    }

    /**
     * Split a stored route string into [origin, destination].
     *
     * @return array{0: string, 1: string}
     */
    public static function parseRouteEndpoints(?string $route, ?string $fallbackPort = null): array
    {
        $rawRoute = trim((string) $route);
        if ($rawRoute === '') {
            $fallbackDestination = trim((string) $fallbackPort);

            return ['Surigao City', $fallbackDestination !== '' ? $fallbackDestination : 'Destination'];
        }

        $separators = ['→', '->', '=>', '–', '—', ' to ', '-'];
        $origin = '';
        $destination = '';
        $foundSeparator = false;

        foreach ($separators as $separator) {
            $pos = $separator === ' to '
                ? stripos($rawRoute, $separator)
                : strpos($rawRoute, $separator);

            if ($pos !== false) {
                $origin = trim(substr($rawRoute, 0, $pos));
                $destination = trim(substr($rawRoute, $pos + strlen($separator)));
                $foundSeparator = true;
                break;
            }
        }

        if (! $foundSeparator) {
            $origin = $rawRoute;
        }

        if ($origin !== '' && $destination !== '') {
            return [$origin, $destination];
        }

        $resolvedOrigin = $origin !== '' ? $origin : 'Surigao City';
        $fallbackDestination = trim((string) $fallbackPort);
        if ($fallbackDestination !== '' && strcasecmp($fallbackDestination, $rawRoute) !== 0) {
            return [$resolvedOrigin, $fallbackDestination];
        }

        return [$resolvedOrigin, $rawRoute];
    }

    /**
     * Standardize route separator arrows (e.g. "Surigao -> Dinagat" => "Surigao → Dinagat").
     */
    public static function normalizeRouteLabel(?string $route): string
    {
        $raw = trim((string) $route);
        if ($raw === '' || strcasecmp($raw, 'Pending route assignment') === 0 || strcasecmp($raw, 'Unassigned Route') === 0) {
            return $raw;
        }

        if (preg_match('/\s*(?:→|->|=>)\s*/u', $raw) === 1) {
            [$origin, $destination] = self::parseRouteEndpoints($raw);

            return $origin.' → '.$destination;
        }

        return $raw;
    }

    /**
     * Derive the display label for remaining seats given capacity, reserved count, and status.
     */
    public static function resolveSeatsLeftLabel(int $capacity, int $reserved, string $status): string
    {
        if ($status === 'Arrived') {
            return 'Arrived';
        }
        if ($status === 'Not Available') {
            return 'Not Available';
        }
        if ($capacity <= 0) {
            return 'Cargo Only';
        }
        $remaining = max(0, $capacity - $reserved);

        return $remaining === 0 ? 'Full' : $remaining.' left';
    }

    /**
     * Release active_for_user flags and cancel unboarded reservations / pending cargo
     * when a trip transitions to Completed, Cancelled, or is being deleted.
     */
    public static function releaseManifestsForClosedTrip(Trip $trip, bool $forceCancel = false): void
    {
        if (! $forceCancel && ! in_array($trip->status, ['Completed', 'Cancelled'], true) && ! in_array($trip->op_status, ['Completed', 'Cancelled'], true)) {
            return;
        }

        $isCancelled = $forceCancel || $trip->isCancelled();

        $manifests = Manifest::where(function ($query) use ($trip) {
            $query->where('trip_code', $trip->code)
                ->orWhere(function ($subQuery) use ($trip) {
                    $subQuery->whereNull('trip_code')
                        ->where('lantsa', $trip->lantsa)
                        ->where('route', $trip->route)
                        ->whereRaw('UPPER(departure) = ?', [strtoupper(trim((string) $trip->departure))]);
                });
        })->get();

        $checkedInSeats = 0;
        foreach ($manifests as $manifest) {
            if (! $isCancelled && $manifest->is_waitlist && $manifest->status === 'Waiting') {
                // Keep unaccepted waiting list entries active until accepted or explicitly cancelled.
                continue;
            }
            if ($manifest->active_for_user) {
                $manifest->active_for_user = false;
            }
            if ($isCancelled && $manifest->status !== 'Checked in') {
                if ($manifest->status !== 'Cancelled') {
                    $manifest->status = 'Cancelled';
                    PassengerTransaction::where('ref', $manifest->ref)
                        ->update(['status' => 'Cancelled']);
                }
            } elseif (! $isCancelled && $manifest->status === 'Waiting') {
                $manifest->status = 'Cancelled';
                PassengerTransaction::where('ref', $manifest->ref)
                    ->update(['status' => 'Cancelled']);
            }
            if ($manifest->status === 'Checked in') {
                $checkedInSeats += (int) $manifest->passengers;
            }
            $manifest->save();
        }

        $pendingCargos = Cargo::where('status', 'Pending')
            ->where(function ($query) use ($trip) {
                $query->where('trip_code', $trip->code)
                    ->orWhere(function ($subQuery) use ($trip) {
                        $subQuery->whereNull('trip_code')
                            ->where('lantsa', $trip->lantsa)
                            ->where('route', $trip->route)
                            ->whereRaw('UPPER(departure) = ?', [strtoupper(trim((string) $trip->departure))]);
                    });
            })
            ->get();

        $releasedCargoQty = 0;
        foreach ($pendingCargos as $cargo) {
            $cargo->status = 'Cancelled';
            $cargo->save();
            PassengerTransaction::where('ref', $cargo->ref)
                ->update(['status' => 'Cancelled']);
            $releasedCargoQty += (int) $cargo->qty;
        }

        if (! $forceCancel && ($isCancelled || $releasedCargoQty > 0)) {
            if ($isCancelled && (int) $trip->capacity > 0) {
                $trip->reserved = min((int) $trip->capacity, $checkedInSeats);
            }
            if ($releasedCargoQty > 0) {
                $trip->cargo_count = max(0, (int) $trip->cargo_count - $releasedCargoQty);
            }
            $trip->save();
        }
    }

    /**
     * Adjust a Trip's reserved seat count and recalculate seats_left and status/op_status.
     */
    public static function adjustTripReservedSeats(?Trip $trip, int $passengerDelta): void
    {
        if (! $trip || $passengerDelta === 0) {
            return;
        }

        if (
            in_array($trip->status, ['Arrived', 'Completed', 'Cancelled'], true)
            || in_array($trip->op_status, ['Arrived', 'Completed', 'Cancelled'], true)
        ) {
            return;
        }

        $capacity = (int) $trip->capacity;
        if ($capacity <= 0) {
            $trip->reserved = 0;
            if ($trip->status !== 'Not Available' && $trip->op_status !== 'Not Available') {
                $trip->seats_left = 'Cargo Only';
            }
            $trip->save();

            return;
        }

        $newReserved = max(0, min($capacity, (int) $trip->reserved + $passengerDelta));
        $remainingSeats = max(0, $capacity - $newReserved);

        $trip->reserved = $newReserved;
        if ($trip->status === 'Not Available' || $trip->op_status === 'Not Available') {
            $trip->seats_left = 'Not Available';
        } elseif ($remainingSeats === 0) {
            $trip->seats_left = 'Full';
        } else {
            $trip->seats_left = $remainingSeats.' left';
        }

        $derivedStatus = $remainingSeats === 0
            ? 'Full'
            : ($remainingSeats <= 5 ? 'Almost Full' : 'Available');

        if (! in_array($trip->op_status, ['Arrived', 'Completed', 'Cancelled', 'Not Available', 'On Going', 'Boarding'], true)) {
            $trip->op_status = $derivedStatus;
        }

        if (in_array($trip->status, ['Available', 'Almost Full', 'Full'], true)) {
            $trip->status = $derivedStatus;
        } elseif ($trip->status === 'Scheduled' && $remainingSeats === 0) {
            $trip->status = 'Full';
        }

        $trip->save();
    }

    /**
     * Adjust a Trip's cargo item count (clamped to >= 0).
     */
    public static function adjustTripCargoCount(?Trip $trip, int $cargoDelta): void
    {
        if (! $trip || $cargoDelta === 0) {
            return;
        }

        if (
            in_array($trip->status, ['Arrived', 'Completed', 'Cancelled'], true)
            || in_array($trip->op_status, ['Arrived', 'Completed', 'Cancelled'], true)
        ) {
            return;
        }

        $trip->cargo_count = max(0, (int) $trip->cargo_count + $cargoDelta);
        $trip->save();
    }

    /**
     * Mark a trip Arrived: finalize passenger/cargo records into TripReport, mark active cargo Delivered,
     * archive active manifest & cargo rows so live lists refresh to zero, and reset trip counters.
     */
    public static function markTripArrived(Trip $trip): TripReport
    {
        return DB::transaction(function () use ($trip): TripReport {
            $lockedTrip = Trip::where('id', $trip->id)->lockForUpdate()->firstOrFail();
            $now = Carbon::now();

            $tripScope = static function ($query) use ($lockedTrip): void {
                $query->where('trip_code', $lockedTrip->code)
                    ->orWhere(function ($subQuery) use ($lockedTrip): void {
                        $subQuery->whereNull('trip_code')
                            ->where('lantsa', $lockedTrip->lantsa)
                            ->where('route', $lockedTrip->route)
                            ->whereRaw('UPPER(departure) = ?', [strtoupper(trim((string) $lockedTrip->departure))]);
                    });
            };

            $unarchivedManifests = Manifest::whereNull('archived_at')
                ->where($tripScope)
                ->orderBy('id')
                ->get();

            $unarchivedCargos = Cargo::whereNull('archived_at')
                ->where($tripScope)
                ->orderBy('id')
                ->get();

            $passengersCount = 0;
            $checkedInCount = 0;
            $passengerRevenue = 0;
            $passengerRecords = [];

            foreach ($unarchivedManifests as $manifest) {
                if ($manifest->is_waitlist && $manifest->status === 'Waiting') {
                    // Preserve unaccepted waiting list entries until the operator accepts or cancels them.
                    continue;
                }

                $manifest->active_for_user = false;
                if ($manifest->status === 'Waiting') {
                    $manifest->status = 'Cancelled';
                    PassengerTransaction::where('ref', $manifest->ref)
                        ->update(['status' => 'Cancelled']);
                } elseif ($manifest->status !== 'Cancelled') {
                    $pax = (int) $manifest->passengers;
                    $rev = (int) $manifest->total;
                    $passengersCount += $pax;
                    if ($manifest->status === 'Checked in') {
                        $checkedInCount += $pax;
                    }
                    $passengerRevenue += $rev;

                    $passengerRecords[] = [
                        'ref' => $manifest->ref,
                        'name' => $manifest->name,
                        'contact' => $manifest->contact,
                        'route' => self::normalizeRouteLabel($manifest->route),
                        'passengers' => $pax,
                        'seat_number' => $manifest->seat_number,
                        'cargo_qty' => (int) $manifest->cargo_qty,
                        'cargo_desc' => $manifest->cargo_desc ?: ($manifest->cargo_qty > 0 ? $manifest->cargo_qty.' item(s)' : 'None'),
                        'total' => $rev,
                        'status' => $manifest->status,
                    ];
                }

                $manifest->archived_at = $now;
                $manifest->save();
            }

            $cargoItems = 0;
            $cargoRevenue = 0;
            $cargoRecords = [];

            foreach ($unarchivedCargos as $cargo) {
                if (! in_array($cargo->status, ['Cancelled', 'Failed'], true)) {
                    if ($cargo->status !== 'Delivered') {
                        $cargo->status = 'Delivered';
                        PassengerTransaction::where('ref', $cargo->ref)
                            ->update(['status' => 'Delivered']);
                    }

                    $qty = (int) $cargo->qty;
                    $fee = $cargo->fee !== null ? (int) $cargo->fee : ($qty * Controller::CARGO_FEE);
                    $cargoItems += $qty;
                    $cargoRevenue += $fee;

                    $cargoRecords[] = [
                        'ref' => $cargo->ref,
                        'sender' => $cargo->sender,
                        'sender_contact' => $cargo->sender_contact,
                        'receiver' => $cargo->receiver,
                        'receiver_contact' => $cargo->receiver_contact,
                        'route' => self::normalizeRouteLabel($cargo->route),
                        'items' => $cargo->items,
                        'qty' => $qty,
                        'fee' => $fee,
                        'status' => $cargo->status,
                    ];
                }

                $cargo->archived_at = $now;
                $cargo->save();
            }

            $existingReport = TripReport::where('trip_code', $lockedTrip->code)->first();
            $seatCapacity = (int) $lockedTrip->capacity;
            $cargoCapacity = (int) ($lockedTrip->cargo_capacity ?? 50);

            if ($existingReport) {
                if ($unarchivedManifests->isNotEmpty() || $unarchivedCargos->isNotEmpty()) {
                    $existingReport->passengers_count += $passengersCount;
                    $existingReport->checked_in_passengers += $checkedInCount;
                    $existingReport->passenger_revenue += $passengerRevenue;
                    $existingReport->cargo_items += $cargoItems;
                    $existingReport->cargo_revenue += $cargoRevenue;
                    $existingReport->gross_revenue = $existingReport->passenger_revenue + $existingReport->cargo_revenue;
                    $existingReport->passenger_records = array_merge($existingReport->passenger_records ?? [], $passengerRecords);
                    $existingReport->cargo_records = array_merge($existingReport->cargo_records ?? [], $cargoRecords);
                }
                $existingReport->status = 'Arrived';
                $existingReport->arrived_at = $existingReport->arrived_at ?? $now;
                $existingReport->save();
                $report = $existingReport;
            } else {
                $report = TripReport::create([
                    'trip_code' => $lockedTrip->code,
                    'lantsa' => $lockedTrip->lantsa,
                    'operator' => $lockedTrip->operator ?: 'Operator',
                    'route' => self::normalizeRouteLabel($lockedTrip->route),
                    'port' => $lockedTrip->port ?: 'Surigao City Port',
                    'date' => $lockedTrip->date ?: $now->format('M d, Y'),
                    'departure' => $lockedTrip->departure,
                    'arrival' => $lockedTrip->arrival ?: self::estimateArrivalTime((string) $lockedTrip->departure),
                    'seat_capacity' => $seatCapacity,
                    'cargo_capacity' => $cargoCapacity,
                    'passengers_count' => $passengersCount,
                    'checked_in_passengers' => $checkedInCount,
                    'passenger_revenue' => $passengerRevenue,
                    'cargo_items' => $cargoItems,
                    'cargo_revenue' => $cargoRevenue,
                    'gross_revenue' => $passengerRevenue + $cargoRevenue,
                    'status' => 'Arrived',
                    'passenger_records' => $passengerRecords,
                    'cargo_records' => $cargoRecords,
                    'arrived_at' => $now,
                ]);
            }

            // Refresh active operational counters on the trip to zero now that records passed into reports.
            $lockedTrip->reserved = 0;
            $lockedTrip->cargo_count = 0;
            $lockedTrip->status = 'Arrived';
            $lockedTrip->op_status = 'Arrived';
            $lockedTrip->seats_left = 'Arrived';
            $lockedTrip->save();

            return $report;
        });
    }

    public static function places(): array
    {
        $places = [
            'Surigao City', 'Dinagat', 'Del Carmen', 'Libjo', 'San Jose',
            'Cabungaan', 'Cagdianao', 'Nonoc Island', 'Hanigad Island', 'Hikdop Island',
        ];

        $knownLower = array_map('strtolower', $places);

        $routeStrings = array_merge(
            Trip::pluck('route')->all(),
            Lantsa::pluck('route')->all()
        );

        foreach ($routeStrings as $routeString) {
            foreach (self::parseRouteEndpoints((string) $routeString) as $endpoint) {
                $endpoint = trim($endpoint);
                if ($endpoint !== '' && ! in_array(strtolower($endpoint), $knownLower, true)) {
                    $places[] = $endpoint;
                    $knownLower[] = strtolower($endpoint);
                }
            }
        }

        return $places;
    }

    public static function tripScheduleRecords(?string $vesselFilter = null): array
    {
        $query = Trip::latest();
        if ($vesselFilter) {
            $query->forVessel($vesselFilter);
        }

        $records = [];
        foreach ($query->get() as $trip) {
            $records[] = [
                'id' => $trip->code,
                'departure' => $trip->departure,
                'arrival' => $trip->arrival,
                'date' => $trip->date,
                'route' => $trip->route,
                'port' => $trip->port,
                'lantsa' => $trip->lantsa,
                'operator' => $trip->operator,
                'capacity' => $trip->capacity,
                'left_rows' => (int) ($trip->left_rows ?? 5),
                'left_cols' => (int) ($trip->left_cols ?? 4),
                'right_rows' => (int) ($trip->right_rows ?? 5),
                'right_cols' => (int) ($trip->right_cols ?? 4),
                'reserved' => $trip->reserved,
                'seats_left' => $trip->seats_left,
                'cargo_count' => $trip->cargo_count,
                'cargo_capacity' => (int) ($trip->cargo_capacity ?? 50),
                'status' => $trip->status,
                'op_status' => $trip->op_status ?: $trip->status,
            ];
        }

        return $records;
    }

    public static function trips(): array
    {
        $formattedTrips = [];

        foreach (self::tripScheduleRecords() as $index => $tripRow) {
            $tripId = $tripRow['id'] ?? (string) ($index + 1);
            [$origin, $destination] = self::parseRouteEndpoints($tripRow['route'] ?? '', $tripRow['port'] ?? null);

            $seatCapacity = (int) ($tripRow['capacity'] ?? 40);
            $reservedSeats = (int) ($tripRow['reserved'] ?? 0);
            $availableSeats = max(0, $seatCapacity - $reservedSeats);

            $cargoOnly = ($seatCapacity === 0);
            $rawStatus = (string) ($tripRow['status'] ?? '');
            $opStatus = (string) ($tripRow['op_status'] ?? '');

            $tripStatus = $opStatus !== '' ? $opStatus : ($rawStatus !== '' ? $rawStatus : 'Available');

            if (in_array($rawStatus, ['Cancelled', 'Arrived', 'Completed', 'Not Available', 'On Going'], true) && ! in_array($tripStatus, Trip::CLOSED_STATUSES, true)) {
                $tripStatus = $rawStatus;
            }

            if ($cargoOnly && ! in_array($tripStatus, Trip::CLOSED_STATUSES, true)) {
                $tripStatus = 'Cargo Only';
            } elseif (! $cargoOnly && $availableSeats === 0 && ! in_array($tripStatus, ['Arrived', 'Completed', 'Cancelled', 'Not Available', 'On Going', 'Boarding'], true)) {
                $tripStatus = 'Full';
            } elseif (! $cargoOnly && $availableSeats <= 5 && $tripStatus === 'Available') {
                $tripStatus = 'Almost Full';
            }

            $formattedTrips[$tripId] = [
                'id' => $tripId,
                'from' => $origin,
                'to' => $destination,
                'short' => $origin.'-'.$destination,
                'lantsa' => $tripRow['lantsa'] ?? 'Lantsa',
                'departure' => $tripRow['departure'] ?? '12:00 PM',
                'arrival' => $tripRow['arrival'] ?? '01:30 PM',
                'seats' => $seatCapacity,
                'left' => $availableSeats,
                'cargo_fee' => PortalDataService::resolveRouteCargoFee($tripRow['lantsa'] ?? null, $tripRow['route'] ?? null),
                'cargo_only' => $cargoOnly,
                'status' => $tripStatus,
                'departed' => in_array($rawStatus, ['On Going', 'Arrived', 'Completed'], true) || in_array($opStatus, ['On Going', 'Arrived', 'Completed'], true),
                'date' => $tripRow['date'] ?? date('d-m-Y'),
                'date_long' => $tripRow['date'] ?? date('M d, Y'),
            ];
        }

        return $formattedTrips;
    }

    public static function waitingListTrips(): array
    {
        $waitingList = [];
        foreach (self::trips() as $trip) {
            if (! empty($trip['cargo_only']) || in_array($trip['status'], Trip::CLOSED_STATUSES, true)) {
                continue;
            }
            $usedSeats = max(0, $trip['seats'] - $trip['left']);
            $trip['capacity_text'] = $usedSeats.'/'.$trip['seats'];
            $trip['waitlist_count'] = (int) Manifest::where('is_waitlist', true)
                ->where('status', 'Waiting')
                ->where(function ($query) use ($trip) {
                    $query->where('trip_code', $trip['id'])
                        ->orWhere(function ($subQuery) use ($trip) {
                            $subQuery->whereNull('trip_code')
                                ->where('route', $trip['from'].' → '.$trip['to'])
                                ->where('lantsa', $trip['lantsa']);
                        });
                })
                ->sum('passengers');
            $waitingList[] = $trip;
        }

        return $waitingList;
    }

    public static function routeBoard(): array
    {
        $boardRows = [];
        foreach (self::tripScheduleRecords() as $trip) {
            [$origin, $destination] = self::parseRouteEndpoints($trip['route'] ?? '', $trip['port'] ?? null);
            $status = ($trip['op_status'] ?? '') !== '' ? $trip['op_status'] : (($trip['status'] ?? '') !== '' ? $trip['status'] : 'Scheduled');

            $boardRows[] = [
                $trip['departure'] ?? '',
                $destination,
                $trip['lantsa'] ?? '',
                $trip['seats_left'] ?? '',
                $status,
                $origin,
                $trip['arrival'] ?? '',
            ];
        }

        return $boardRows;
    }
}
