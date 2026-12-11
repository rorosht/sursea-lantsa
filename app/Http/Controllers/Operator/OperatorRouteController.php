<?php

namespace App\Http\Controllers\Operator;

use App\Models\Cargo;
use App\Models\Lantsa;
use App\Models\Manifest;
use App\Models\PassengerTransaction;
use App\Models\RouteRequest;
use App\Models\Trip;
use App\Services\TripLifecycleService;
use Illuminate\Http\Request;

/**
 * Handles operator route approval requests, route updates, and route deletions scoped to the operator vessel.
 */
class OperatorRouteController extends OperatorBaseController
{
    public function routeRequestStore(Request $request)
    {
        $formData = $request->validate([
            'origin' => 'required_without:route|nullable|string|max:60',
            'destination' => 'required_without:route|nullable|string|max:60',
            'route' => 'required_without_all:origin,destination|nullable|string|max:100',
            'port' => 'required|string|max:100',
            'fare' => 'required_unless:type,Cargo Only|nullable|string|max:30',
            'cargo_fee' => 'required_unless:type,Passenger Only|nullable|string|max:40',
            'seats' => 'nullable|integer|min:0|max:200',
            'cargo_capacity' => 'nullable|integer|min:0|max:500',
            'type' => 'required|in:Passenger & Cargo,Passenger Only,Cargo Only',
            'notes' => 'nullable|string|max:200',
        ]);

        if ($formData['type'] === 'Cargo Only' && $request->filled('seats') && (int) $request->input('seats') > 0) {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['seats' => 'Passenger seat capacity cannot be set for a Cargo Only route.'])
                ->withInput();
        }
        if ($formData['type'] === 'Passenger Only' && $request->filled('cargo_capacity') && (int) $request->input('cargo_capacity') > 0) {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['cargo_capacity' => 'Cargo capacity cannot be set for a Passenger Only route.'])
                ->withInput();
        }

        $resolved = $this->resolveRouteString($formData);
        if ($resolved['error'] !== null) {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['destination' => $resolved['error']])
                ->withInput();
        }
        $normalizedRoute = $resolved['route'];

        $fareValue = $formData['type'] === 'Cargo Only'
            ? 'N/A'
            : (trim((string) ($formData['fare'] ?? '')) ?: '₱'.self::PASSENGER_FARE);
        $cargoFeeValue = $formData['type'] === 'Passenger Only'
            ? 'N/A'
            : (trim((string) ($formData['cargo_fee'] ?? '')) ?: '₱'.self::CARGO_FEE.' / item');

        $loggedInUser = $request->session()->get('user', []);
        $businessName = $loggedInUser['business'] ?? 'Operator Business';
        $operatorName = $loggedInUser['name'] ?? 'Operator';
        $vesselName = $loggedInUser['lantsa'] ?? 'Lantsa';

        $requestCode = self::nextSequentialCode(RouteRequest::class, 'code', 'RR-2026-', RouteRequest::count() + 1, 2);

        $seatLimit = $formData['type'] === 'Cargo Only'
            ? 0
            : max(1, (int) ($formData['seats'] ?? ($loggedInUser['seats'] ?? 40)));
        $cargoCapacity = $formData['type'] === 'Passenger Only'
            ? 0
            : max(1, (int) ($formData['cargo_capacity'] ?? 50));

        RouteRequest::create([
            'code' => $requestCode,
            'user_id' => $loggedInUser['id'] ?? null,
            'business' => $businessName,
            'operator' => $operatorName,
            'lantsa' => $vesselName,
            'route' => $normalizedRoute,
            'port' => $formData['port'],
            'fare' => $fareValue,
            'cargo_fee' => $cargoFeeValue,
            'type' => $formData['type'],
            'seats' => $seatLimit,
            'cargo_capacity' => $cargoCapacity,
            'notes' => $formData['notes'] ?? '',
            'status' => 'Pending',
            'operator_status' => 'Active',
        ]);

        $this->recordActivity('Vessel & Routes', 'Submitted route approval request', $requestCode.' ('.$normalizedRoute.')');

        return redirect()->route('operator.module', 'vessel-routes')
            ->with('status', 'Route approval request ('.$requestCode.': '.$normalizedRoute.') submitted to the administrator.');
    }

    public function routeUpdate(Request $request)
    {
        $formData = $request->validate([
            'id' => 'required|string',
            'origin' => 'required_without:route|nullable|string|max:60',
            'destination' => 'required_without:route|nullable|string|max:60',
            'route' => 'required_without_all:origin,destination|nullable|string|max:100',
            'port' => 'required|string|max:100',
            'fare' => 'required_unless:type,Cargo Only|nullable|string|max:30',
            'cargo_fee' => 'required_unless:type,Passenger Only|nullable|string|max:40',
            'seats' => 'nullable|integer|min:0|max:200',
            'cargo_capacity' => 'nullable|integer|min:0|max:500',
            'type' => 'required|in:Passenger & Cargo,Passenger Only,Cargo Only',
            'status' => 'required|in:Active,Not Available',
        ]);

        if ($formData['type'] === 'Cargo Only' && $request->filled('seats') && (int) $request->input('seats') > 0) {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['seats' => 'Passenger seat capacity cannot be set for a Cargo Only route.'])
                ->withInput();
        }
        if ($formData['type'] === 'Passenger Only' && $request->filled('cargo_capacity') && (int) $request->input('cargo_capacity') > 0) {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['cargo_capacity' => 'Cargo capacity cannot be set for a Passenger Only route.'])
                ->withInput();
        }

        $resolved = $this->resolveRouteString($formData);
        if ($resolved['error'] !== null) {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['destination' => $resolved['error']])
                ->withInput();
        }
        $normalizedRoute = $resolved['route'];

        $fareValue = $formData['type'] === 'Cargo Only'
            ? 'N/A'
            : (trim((string) ($formData['fare'] ?? '')) ?: '₱'.self::PASSENGER_FARE);
        $cargoFeeValue = $formData['type'] === 'Passenger Only'
            ? 'N/A'
            : (trim((string) ($formData['cargo_fee'] ?? '')) ?: '₱'.self::CARGO_FEE.' / item');

        $vesselName = trim($this->currentVessel());
        $vesselKey = strtolower($vesselName);

        $routeRequest = $vesselName !== ''
            ? RouteRequest::where('code', $formData['id'])
                ->whereRaw('LOWER(TRIM(lantsa)) = ?', [$vesselKey])
                ->first()
            : null;

        $updated = false;
        $previousRoute = null;
        $resolvedSeats = (int) session('user.seats', 40) ?: 40;
        $resolvedCargoCapacity = $formData['type'] === 'Passenger Only' ? 0 : 50;

        if ($routeRequest) {
            if ($routeRequest->operator_status === 'Suspended') {
                return redirect()->route('operator.module', 'vessel-routes')
                    ->withErrors(['route' => 'This route has been suspended by the administrator and cannot be modified.']);
            }
            if ($routeRequest->operator_status === 'Deleted') {
                return redirect()->route('operator.module', 'vessel-routes')
                    ->withErrors(['route' => 'Deleted routes cannot be reactivated. Please submit a new route request.']);
            }

            $previousRoute = $routeRequest->route;
            $resolvedSeats = $formData['type'] === 'Cargo Only'
                ? 0
                : max(1, (int) ($formData['seats'] ?? ($routeRequest->seats ?: ((int) session('user.seats', 40) ?: 40))));
            $resolvedCargoCapacity = $formData['type'] === 'Passenger Only'
                ? 0
                : max(1, (int) ($formData['cargo_capacity'] ?? ($routeRequest->cargo_capacity ?: 50)));

            $routeRequest->update([
                'route' => $normalizedRoute,
                'port' => $formData['port'],
                'fare' => $fareValue,
                'cargo_fee' => $cargoFeeValue,
                'type' => $formData['type'],
                'seats' => $resolvedSeats,
                'cargo_capacity' => $resolvedCargoCapacity,
                'operator_status' => $formData['status'],
            ]);
            $updated = true;
        } else {
            $lantsaRecord = $vesselName !== ''
                ? Lantsa::where('code', $formData['id'])
                    ->whereRaw('LOWER(TRIM(lantsa)) = ?', [$vesselKey])
                    ->first()
                : null;

            if ($lantsaRecord) {
                if ($lantsaRecord->status === 'Suspended') {
                    return redirect()->route('operator.module', 'vessel-routes')
                        ->withErrors(['route' => 'This route has been suspended by the administrator and cannot be modified.']);
                }

                $previousRoute = $lantsaRecord->route;
                $resolvedSeats = $formData['type'] === 'Cargo Only'
                    ? 0
                    : max(1, (int) ($formData['seats'] ?? ($lantsaRecord->seats ?: ((int) session('user.seats', 40) ?: 40))));

                $numericFare = $formData['type'] === 'Cargo Only'
                    ? 0
                    : self::parseCurrencyInt($fareValue, self::PASSENGER_FARE);
                $numericCargoFee = $formData['type'] === 'Passenger Only'
                    ? 0
                    : self::parseCurrencyInt($cargoFeeValue, self::CARGO_FEE);

                $existingCargoCap = self::parseCurrencyInt((string) ($lantsaRecord->cargo_limit ?? ''), 50);
                $resolvedCargoCapacity = $formData['type'] === 'Passenger Only'
                    ? 0
                    : max(1, (int) ($formData['cargo_capacity'] ?? $existingCargoCap));
                $cargoLimit = $resolvedCargoCapacity.' items';

                $lantsaRecord->update([
                    'route' => $normalizedRoute,
                    'port' => $formData['port'],
                    'fare' => $numericFare,
                    'cargo_fee' => $numericCargoFee,
                    'cargo_limit' => $cargoLimit,
                    'type' => $formData['type'],
                    'seats' => $resolvedSeats,
                    'status' => $formData['status'],
                ]);
                $updated = true;
            }
        }

        if (! $updated) {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['route' => 'Route '.$formData['id'].' could not be found for your vessel.']);
        }

        $this->syncTripsForUpdatedRoute(
            $vesselName,
            (string) $formData['id'],
            (string) $previousRoute,
            $normalizedRoute,
            $formData['port'],
            $formData['type'],
            $formData['status'],
            $resolvedSeats,
            $resolvedCargoCapacity
        );

        $this->recordActivity('Vessel & Routes', 'Updated route details', $formData['id'].' ('.$normalizedRoute.')');

        return redirect()->route('operator.module', 'vessel-routes')
            ->with('status', 'Route '.$normalizedRoute.' updated.');
    }

    /**
     * Synchronize open scheduled trips for this vessel & route whenever route service type or status changes.
     */
    private function syncTripsForUpdatedRoute(
        string $vesselName,
        string $updatedRecordId,
        string $previousRoute,
        string $normalizedRoute,
        string $newPort,
        string $newType,
        string $newRouteStatus,
        int $resolvedSeats,
        int $resolvedCargoCapacity = 50
    ): void {
        $vesselKey = strtolower(trim($vesselName));
        if ($vesselKey === '') {
            return;
        }

        $targetNormalizedRoutes = array_values(array_unique(array_filter([
            strtolower(TripLifecycleService::normalizeRouteLabel($previousRoute)),
            strtolower(TripLifecycleService::normalizeRouteLabel($normalizedRoute)),
        ])));
        if (empty($targetNormalizedRoutes)) {
            return;
        }

        $otherActiveNormalizedRoutes = [];
        foreach (self::operatorRoutes(false) as $vesselRoute) {
            if (($vesselRoute['id'] ?? '') === $updatedRecordId) {
                continue;
            }
            $otherNorm = strtolower(TripLifecycleService::normalizeRouteLabel((string) ($vesselRoute['route'] ?? '')));
            if ($otherNorm !== '') {
                $otherActiveNormalizedRoutes[] = $otherNorm;
            }
        }
        $otherActiveNormalizedRoutes = array_values(array_unique($otherActiveNormalizedRoutes));

        $trips = Trip::whereRaw('LOWER(TRIM(lantsa)) = ?', [$vesselKey])
            ->whereNotIn('status', ['On Going', 'Arrived', 'Completed', 'Cancelled'])
            ->whereNotIn('op_status', ['On Going', 'Arrived', 'Completed', 'Cancelled'])
            ->get();

        foreach ($trips as $trip) {
            $originalTripRoute = (string) $trip->route;
            $tripNormRoute = strtolower(TripLifecycleService::normalizeRouteLabel($originalTripRoute));

            $matchesTargetRoute = in_array($tripNormRoute, $targetNormalizedRoutes, true);
            $isOrphanedVesselTrip = ! in_array($tripNormRoute, $otherActiveNormalizedRoutes, true);

            if (! $matchesTargetRoute && ! $isOrphanedVesselTrip) {
                continue;
            }

            $trip->route = $normalizedRoute;
            $trip->port = $newPort;
            $trip->cargo_capacity = $resolvedCargoCapacity;

            if ($newRouteStatus === 'Not Available') {
                $trip->status = 'Not Available';
                $trip->op_status = 'Not Available';
                $trip->seats_left = 'Not Available';
            } elseif ($newType === 'Cargo Only') {
                $activeBookedSeats = (int) Manifest::where('trip_code', $trip->code)
                    ->whereNotIn('status', ['Cancelled', 'Waiting'])
                    ->sum('passengers');

                if ($activeBookedSeats === 0) {
                    $trip->capacity = 0;
                    $trip->reserved = 0;
                    $trip->status = 'Cargo Only';
                    $trip->op_status = 'Cargo Only';
                    $trip->seats_left = 'Cargo Only';
                }
            } else {
                $wasCargoOrUnavailable = (int) $trip->capacity === 0
                    || in_array($trip->status, ['Cargo Only', 'Not Available'], true)
                    || in_array($trip->op_status, ['Cargo Only', 'Not Available'], true);

                if ($wasCargoOrUnavailable) {
                    $seatCapacity = (int) $trip->capacity > 0 ? (int) $trip->capacity : max(1, $resolvedSeats);
                    $reservedSeats = min($seatCapacity, max(0, (int) $trip->reserved));
                    $remainingSeats = max(0, $seatCapacity - $reservedSeats);
                    $derivedStatus = $remainingSeats === 0
                        ? 'Full'
                        : ($remainingSeats <= 5 ? 'Almost Full' : 'Available');

                    $dims = Trip::dimensionsForCapacity($seatCapacity);
                    $trip->capacity = $seatCapacity;
                    $trip->left_rows = $dims['left_rows'];
                    $trip->left_cols = $dims['left_cols'];
                    $trip->right_rows = $dims['right_rows'];
                    $trip->right_cols = $dims['right_cols'];
                    $trip->reserved = $reservedSeats;
                    $trip->status = $derivedStatus;
                    $trip->op_status = $derivedStatus;
                    $trip->seats_left = TripLifecycleService::resolveSeatsLeftLabel($seatCapacity, $reservedSeats, $derivedStatus);
                }
            }

            $trip->save();

            if ($originalTripRoute !== $normalizedRoute) {
                Manifest::where('trip_code', $trip->code)
                    ->where('status', '!=', 'Cancelled')
                    ->update(['route' => $normalizedRoute]);
                Cargo::where('trip_code', $trip->code)
                    ->where('status', '!=', 'Cancelled')
                    ->update(['route' => $normalizedRoute]);

                $linkedRefs = array_merge(
                    Manifest::where('trip_code', $trip->code)->where('status', '!=', 'Cancelled')->pluck('ref')->all(),
                    Cargo::where('trip_code', $trip->code)->where('status', '!=', 'Cancelled')->pluck('ref')->all()
                );
                if (! empty($linkedRefs)) {
                    PassengerTransaction::whereIn('ref', $linkedRefs)
                        ->update(['route' => $normalizedRoute]);
                }
            }
        }
    }

    public function routeDelete(string $requestCode)
    {
        $vesselName = $this->currentVessel();
        $routeRequest = RouteRequest::where('code', $requestCode)
            ->where('lantsa', $vesselName)
            ->first();

        if ($routeRequest) {
            if ($routeRequest->operator_status === 'Suspended') {
                return redirect()->route('operator.module', 'vessel-routes')
                    ->withErrors(['route' => 'Suspended routes cannot be deleted. Contact the port administrator.']);
            }
            $routeRequest->operator_status = 'Deleted';
            if ($routeRequest->status === 'Pending') {
                $routeRequest->status = 'Cancelled';
            }
            $routeRequest->save();
            $this->recordActivity('Vessel & Routes', 'Removed route from active list', $requestCode);

            return redirect()->route('operator.module', 'vessel-routes')
                ->with('status', 'Route removed from your active routes list.');
        }

        $lantsaRecord = Lantsa::where('code', $requestCode)
            ->where('lantsa', $vesselName)
            ->first();

        if (! $lantsaRecord) {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['route' => 'Route '.$requestCode.' could not be found for your vessel.']);
        }

        if ($lantsaRecord->status === 'Suspended') {
            return redirect()->route('operator.module', 'vessel-routes')
                ->withErrors(['route' => 'Suspended routes cannot be deleted. Contact the port administrator.']);
        }

        $lantsaRecord->delete();
        $this->recordActivity('Vessel & Routes', 'Removed route from active list', $requestCode);

        return redirect()->route('operator.module', 'vessel-routes')
            ->with('status', 'Route removed from your active routes list.');
    }
}
