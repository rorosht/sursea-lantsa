<?php

namespace App\Services;

use App\Http\Controllers\Controller;
use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\Trip;
use App\Models\TripReport;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Generates daily, weekly, and monthly operations & revenue reports for operators and admins.
 */
class ReportService
{
    public static function normalizePeriod(?string $period): string
    {
        $normalized = strtolower(trim((string) $period));

        return in_array($normalized, ['daily', 'weekly', 'monthly'], true) ? $normalized : 'daily';
    }

    public static function normalizeDate(?string $date): string
    {
        $trimmed = trim((string) $date);
        if ($trimmed !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            try {
                return Carbon::createFromFormat('Y-m-d', $trimmed)->format('Y-m-d');
            } catch (\Throwable) {
                // fall back to today
            }
        }

        return Carbon::now()->format('Y-m-d');
    }

    /**
     * @return array{period: string, date: string, label: string, range_label: string, start: Carbon, end: Carbon}
     */
    public static function periodRange(string $period, ?string $anchorDate = null): array
    {
        $period = self::normalizePeriod($period);
        $normalizedDate = self::normalizeDate($anchorDate);
        $now = Carbon::createFromFormat('Y-m-d', $normalizedDate)->startOfDay();

        return match ($period) {
            'weekly' => [
                'period' => 'weekly',
                'date' => $normalizedDate,
                'label' => 'Weekly',
                'range_label' => $now->copy()->startOfWeek()->format('M d').' – '.$now->copy()->endOfWeek()->format('M d, Y'),
                'start' => $now->copy()->startOfWeek(),
                'end' => $now->copy()->endOfWeek(),
            ],
            'monthly' => [
                'period' => 'monthly',
                'date' => $normalizedDate,
                'label' => 'Monthly',
                'range_label' => $now->format('F Y'),
                'start' => $now->copy()->startOfMonth(),
                'end' => $now->copy()->endOfMonth(),
            ],
            default => [
                'period' => 'daily',
                'date' => $normalizedDate,
                'label' => 'Daily',
                'range_label' => $now->format('M d, Y'),
                'start' => $now->copy()->startOfDay(),
                'end' => $now->copy()->endOfDay(),
            ],
        };
    }

    public static function emptyBreakdown(?string $period = null, ?string $anchorDate = null): array
    {
        $meta = $period ? self::periodRange($period, $anchorDate) : null;

        return [
            'period' => $meta['period'] ?? 'daily',
            'date' => $meta['date'] ?? Carbon::now()->format('Y-m-d'),
            'period_label' => $meta['label'] ?? 'Daily',
            'range_label' => $meta['range_label'] ?? Carbon::now()->format('M d, Y'),
            'trip_rows' => [],
            'lantsa_rows' => [],
            'trips_list' => [],
            'trip_count' => 0,
            'completed_trips' => 0,
            'total_passengers' => 0,
            'checked_in_passengers' => 0,
            'total_seat_capacity' => 0,
            'passenger_revenue' => 0,
            'total_cargo_items' => 0,
            'total_cargo_capacity' => 0,
            'cargo_revenue' => 0,
            'gross_revenue' => 0,
            'utilization_pct' => 0,
        ];
    }

    public static function operatorBreakdown(?string $vesselName = null, ?string $period = null, ?string $tripCodeFilter = null, ?string $anchorDate = null): array
    {
        $tripCodeFilter = trim((string) $tripCodeFilter) !== '' ? trim((string) $tripCodeFilter) : null;

        $allPeriodTripsQuery = Trip::latest();
        $tripsQuery = Trip::latest();
        $reportsQuery = TripReport::latest('arrived_at');
        $manifestsQuery = Manifest::whereNull('archived_at');
        $cargosQuery = Cargo::whereNull('archived_at');

        if ($vesselName) {
            $allPeriodTripsQuery->forVessel($vesselName);
            $tripsQuery->forVessel($vesselName);
            $reportsQuery->forVessel($vesselName);
            $manifestsQuery->forVessel($vesselName);
            $cargosQuery->forVessel($vesselName);
        }

        if ($tripCodeFilter) {
            $tripsQuery->where('code', $tripCodeFilter);
            $reportsQuery->where('trip_code', $tripCodeFilter);
        }

        $rangeMeta = $period !== null ? self::periodRange($period, $anchorDate) : null;
        if ($rangeMeta !== null) {
            $bounds = [$rangeMeta['start'], $rangeMeta['end']];
            $allPeriodTripsQuery->whereBetween('created_at', $bounds);
            $tripsQuery->whereBetween('created_at', $bounds);
            $reportsQuery->where(function ($query) use ($bounds): void {
                $query->whereBetween('arrived_at', $bounds)
                    ->orWhere(function ($sub) use ($bounds): void {
                        $sub->whereNull('arrived_at')->whereBetween('created_at', $bounds);
                    });
            });
            $manifestsQuery->whereBetween('created_at', $bounds);
            $cargosQuery->whereBetween('created_at', $bounds);
        }

        $trips = $tripsQuery->get();
        $reportsByCode = $reportsQuery->get()->keyBy('trip_code');
        $activeManifests = $manifestsQuery->whereNotIn('status', ['Cancelled', 'Waiting'])->get();
        $activeCargos = $cargosQuery->whereNotIn('status', ['Cancelled', 'Failed'])->get();

        [$manifestByTrip, $unlinkedManifests] = self::groupRecordsByTrip($activeManifests);
        [$cargoByTrip, $unlinkedCargos] = self::groupRecordsByTrip($activeCargos);

        $totals = [
            'passengers' => 0,
            'checked_in' => 0,
            'seat_capacity' => 0,
            'cargo_capacity' => 0,
            'passenger_revenue' => 0,
            'cargo_items' => 0,
            'cargo_revenue' => 0,
            'completed_trips' => 0,
        ];

        $tripRows = [];
        $handledReportCodes = [];

        foreach ($trips as $trip) {
            /** @var TripReport|null $report */
            $report = $reportsByCode->get($trip->code);
            if ($report) {
                $handledReportCodes[$trip->code] = true;
                unset($manifestByTrip[$trip->code], $cargoByTrip[$trip->code]);

                $row = self::formatReportRow($report, $trip);
                $tripRows[] = $row;
                self::sumIntoTotals($totals, $row, true);
                continue;
            }

            $tripManifests = self::takeMatchingRecords($trip, $manifestByTrip, $unlinkedManifests);
            $tripCargos = self::takeMatchingRecords($trip, $cargoByTrip, $unlinkedCargos);

            $row = self::formatLiveTripRow($trip, $tripManifests, $tripCargos);
            $tripRows[] = $row;
            self::sumIntoTotals($totals, $row, in_array($row['status'], ['Arrived', 'Completed'], true));
        }

        // Preserve arrived trip reports even if the active Trip row was deleted later.
        foreach ($reportsByCode as $code => $report) {
            if (isset($handledReportCodes[$code])) {
                continue;
            }

            $row = self::formatReportRow($report);
            $tripRows[] = $row;
            self::sumIntoTotals($totals, $row, true);
        }

        if ($tripCodeFilter === null) {
            $orphanRow = self::buildOrphanRow(
                array_merge($unlinkedManifests, ...array_values($manifestByTrip)),
                array_merge($unlinkedCargos, ...array_values($cargoByTrip)),
                $rangeMeta['range_label'] ?? Carbon::now()->format('M d, Y')
            );
            if ($orphanRow !== null) {
                $tripRows[] = $orphanRow;
                self::sumIntoTotals($totals, $orphanRow, false);
            }
        }

        $grossRevenue = $totals['passenger_revenue'] + $totals['cargo_revenue'];
        $totalTripsCount = count(array_filter($tripRows, fn (array $r): bool => ($r['code'] ?? '') !== 'UNLINKED'));
        $utilizationPct = $totals['seat_capacity'] > 0
            ? round(min(100, ($totals['passengers'] / $totals['seat_capacity']) * 100), 1)
            : 0;

        return [
            'period' => $rangeMeta['period'] ?? 'daily',
            'date' => $rangeMeta['date'] ?? Carbon::now()->format('Y-m-d'),
            'period_label' => $rangeMeta['label'] ?? 'Daily',
            'range_label' => $rangeMeta['range_label'] ?? Carbon::now()->format('M d, Y'),
            'trip_rows' => $tripRows,
            'lantsa_rows' => self::summarizeByLantsa($tripRows),
            'trips_list' => self::buildTripsList($allPeriodTripsQuery->get(), $vesselName, $rangeMeta ? [$rangeMeta['start'], $rangeMeta['end']] : null),
            'trip_count' => $totalTripsCount,
            'completed_trips' => $totals['completed_trips'],
            'total_passengers' => $totals['passengers'],
            'checked_in_passengers' => $totals['checked_in'],
            'total_seat_capacity' => $totals['seat_capacity'],
            'passenger_revenue' => $totals['passenger_revenue'],
            'total_cargo_items' => $totals['cargo_items'],
            'total_cargo_capacity' => $totals['cargo_capacity'],
            'cargo_revenue' => $totals['cargo_revenue'],
            'gross_revenue' => $grossRevenue,
            'utilization_pct' => $utilizationPct,
        ];
    }

    /**
     * Network-wide operations and revenue report for Admin (daily, weekly, or monthly).
     */
    public static function adminReport(string $period = 'daily', ?string $vesselFilter = null, ?string $tripFilter = null, ?string $anchorDate = null): array
    {
        $range = self::periodRange($period, $anchorDate);
        $vesselFilter = trim((string) $vesselFilter) !== '' ? trim((string) $vesselFilter) : null;
        $tripFilter = trim((string) $tripFilter) !== '' ? trim((string) $tripFilter) : null;

        $breakdown = self::operatorBreakdown($vesselFilter, $range['period'], $tripFilter, $range['date']);

        $byOperator = [];
        $byRoute = [];
        $recordedManifests = [];
        $recordedCargos = [];

        foreach ($breakdown['trip_rows'] as $row) {
            $isUnlinked = ($row['code'] ?? '') === 'UNLINKED';
            $isCompleted = ! $isUnlinked && in_array($row['status'] ?? '', ['Arrived', 'Completed'], true);

            $routeKey = $row['route'] ?: 'Unassigned Route';
            $byRoute[$routeKey] ??= [
                'route' => $routeKey,
                'total_trips' => 0,
                'completed_trips' => 0,
                'passengers' => 0,
                'passenger_revenue' => 0,
                'cargo_items' => 0,
                'cargo_revenue' => 0,
                'gross_revenue' => 0,
            ];
            if (! $isUnlinked) {
                $byRoute[$routeKey]['total_trips']++;
                if ($isCompleted) {
                    $byRoute[$routeKey]['completed_trips']++;
                }
            }
            $byRoute[$routeKey]['passengers'] += (int) $row['passengers'];
            $byRoute[$routeKey]['passenger_revenue'] += (int) $row['passenger_revenue'];
            $byRoute[$routeKey]['cargo_items'] += (int) $row['cargo_items'];
            $byRoute[$routeKey]['cargo_revenue'] += (int) $row['cargo_revenue'];
            $byRoute[$routeKey]['gross_revenue'] += (int) $row['gross_revenue'];

            $vesselKey = $isUnlinked ? 'Archived / Unlinked' : ($row['lantsa'] ?: 'Unassigned Vessel');
            $byOperator[$vesselKey] ??= [
                'operator' => $isUnlinked ? 'Unlinked / Archived' : ($row['operator'] ?: 'Operator'),
                'lantsa' => $vesselKey,
                'total_trips' => 0,
                'completed_trips' => 0,
                'passengers' => 0,
                'checked_in' => 0,
                'passenger_revenue' => 0,
                'cargo_items' => 0,
                'cargo_revenue' => 0,
                'gross_revenue' => 0,
            ];
            if (! $isUnlinked) {
                $byOperator[$vesselKey]['total_trips']++;
                if ($isCompleted) {
                    $byOperator[$vesselKey]['completed_trips']++;
                }
            }
            $byOperator[$vesselKey]['passengers'] += (int) $row['passengers'];
            $byOperator[$vesselKey]['checked_in'] += (int) ($row['checked_in'] ?? 0);
            $byOperator[$vesselKey]['passenger_revenue'] += (int) $row['passenger_revenue'];
            $byOperator[$vesselKey]['cargo_items'] += (int) $row['cargo_items'];
            $byOperator[$vesselKey]['cargo_revenue'] += (int) $row['cargo_revenue'];
            $byOperator[$vesselKey]['gross_revenue'] += (int) $row['gross_revenue'];

            foreach ($row['passenger_records'] ?? [] as $paxRec) {
                $recordedManifests[] = array_merge($paxRec, [
                    'trip_code' => $row['code'],
                    'date' => $row['date'] ?? $range['range_label'],
                    'lantsa' => $row['lantsa'],
                    'operator' => $row['operator'] ?? 'Operator',
                    'route' => $row['route'],
                    'departure' => $row['departure'],
                    'arrival' => $row['arrival'] ?? '',
                ]);
            }
            foreach ($row['cargo_records'] ?? [] as $cargoRec) {
                $recordedCargos[] = array_merge($cargoRec, [
                    'trip_code' => $row['code'],
                    'date' => $row['date'] ?? $range['range_label'],
                    'lantsa' => $row['lantsa'],
                    'operator' => $row['operator'] ?? 'Operator',
                    'route' => $row['route'],
                    'departure' => $row['departure'],
                    'arrival' => $row['arrival'] ?? '',
                ]);
            }
        }

        $totalTrips = $breakdown['trip_count'];
        $completedTrips = $breakdown['completed_trips'];
        $completionPct = $totalTrips > 0 ? (int) round(($completedTrips / $totalTrips) * 100) : 0;

        $operatorsList = User::where('role', 'operator')
            ->where('approved', true)
            ->whereNotNull('lantsa')
            ->where('lantsa', '!=', '')
            ->orderBy('business')
            ->get(['business', 'lantsa'])
            ->map(fn ($u): array => ['business' => $u->business ?: $u->lantsa, 'lantsa' => $u->lantsa])
            ->unique('lantsa')
            ->values()
            ->all();

        return [
            'period' => $range['period'],
            'date' => $range['date'],
            'period_label' => $range['label'],
            'range_label' => $range['range_label'],
            'vessel_filter' => $vesselFilter,
            'trip_filter' => $tripFilter,
            'total_trips' => $totalTrips,
            'completed_trips' => $completedTrips,
            'completion_pct' => $completionPct,
            'checked_in_passengers' => $breakdown['checked_in_passengers'],
            'total_passengers' => $breakdown['total_passengers'],
            'cargo_items' => $breakdown['total_cargo_items'],
            'passenger_revenue' => $breakdown['passenger_revenue'],
            'cargo_revenue' => $breakdown['cargo_revenue'],
            'gross_revenue' => $breakdown['gross_revenue'],
            'trip_rows' => $breakdown['trip_rows'],
            'lantsa_rows' => $breakdown['lantsa_rows'],
            'trips_list' => $breakdown['trips_list'],
            'operator_rows' => array_values($byOperator),
            'route_rows' => array_values($byRoute),
            'operators_list' => $operatorsList,
            'recorded_manifests' => $recordedManifests,
            'recorded_cargos' => $recordedCargos,
        ];
    }

    /**
     * @return array{0: array<string, array<int, mixed>>, 1: array<int, mixed>}
     */
    private static function groupRecordsByTrip(Collection $records): array
    {
        $byTrip = [];
        $unlinked = [];
        foreach ($records as $record) {
            if ($record->trip_code) {
                $byTrip[$record->trip_code][] = $record;
            } else {
                $unlinked[] = $record;
            }
        }

        return [$byTrip, $unlinked];
    }

    /**
     * @param  array<string, array<int, mixed>>  $byTrip
     * @param  array<int, mixed>  $unlinked
     * @return array<int, mixed>
     */
    private static function takeMatchingRecords(Trip $trip, array &$byTrip, array &$unlinked): array
    {
        $matched = $byTrip[$trip->code] ?? [];
        unset($byTrip[$trip->code]);

        foreach ($unlinked as $idx => $record) {
            if ($record->route === $trip->route && $record->lantsa === $trip->lantsa) {
                $matched[] = $record;
                unset($unlinked[$idx]);
            }
        }

        return $matched;
    }

    private static function formatReportRow(TripReport $report, ?Trip $trip = null): array
    {
        $fallbackDate = $trip
            ? ($trip->date ?: ($trip->created_at ? $trip->created_at->format('M d, Y') : date('M d, Y')))
            : date('M d, Y');

        return [
            'code' => $trip ? $trip->code : $report->trip_code,
            'date' => $report->date ?: $fallbackDate,
            'departure' => $report->departure ?: ($trip?->departure ?? ''),
            'arrival' => $report->arrival ?: ($trip?->arrival ?? ''),
            'route' => TripLifecycleService::normalizeRouteLabel($report->route ?: ($trip?->route ?? '')),
            'lantsa' => $report->lantsa ?: ($trip?->lantsa ?? ''),
            'operator' => $report->operator ?: ($trip?->operator ?? 'Operator'),
            'passengers' => (int) $report->passengers_count,
            'checked_in' => (int) $report->checked_in_passengers,
            'capacity' => (int) $report->seat_capacity,
            'cargo_capacity' => (int) $report->cargo_capacity,
            'passenger_revenue' => (int) $report->passenger_revenue,
            'cargo_items' => (int) $report->cargo_items,
            'cargo_revenue' => (int) $report->cargo_revenue,
            'gross_revenue' => (int) $report->gross_revenue,
            'status' => $report->status ?: 'Arrived',
            'arrived_at' => $report->arrived_at ? $report->arrived_at->format('M d, Y h:i A') : null,
            'passenger_records' => $report->passenger_records ?? [],
            'cargo_records' => $report->cargo_records ?? [],
        ];
    }

    /**
     * @param  array<int, Manifest>  $tripManifests
     * @param  array<int, Cargo>  $tripCargos
     */
    private static function formatLiveTripRow(Trip $trip, array $tripManifests, array $tripCargos): array
    {
        $status = $trip->op_status ?: $trip->status;
        $isCancelledTrip = $trip->isCancelled();

        $paxCount = 0;
        $checkedIn = 0;
        $paxRev = 0;
        $tripPaxList = [];

        foreach ($tripManifests as $m) {
            $paxCount += (int) $m->passengers;
            if ($m->status === 'Checked in') {
                $checkedIn += (int) $m->passengers;
            }
            $paxRev += (int) $m->total;
            $tripPaxList[] = [
                'ref' => $m->ref,
                'name' => $m->name,
                'contact' => $m->contact,
                'passengers' => (int) $m->passengers,
                'seat_number' => $m->seat_number,
                'cargo_desc' => $m->cargo_desc ?: ($m->cargo_qty > 0 ? $m->cargo_qty.' item(s)' : 'None'),
                'total' => (int) $m->total,
                'status' => $m->status,
            ];
        }

        if (! $isCancelledTrip && count($tripManifests) === 0 && (int) $trip->reserved > 0) {
            $paxCount = (int) $trip->reserved;
            $paxRev = $paxCount * Controller::PASSENGER_FARE;
        }

        $cargoItems = 0;
        $cargoRev = 0;
        $tripCargoList = [];

        foreach ($tripCargos as $c) {
            $qty = (int) $c->qty;
            $fee = $c->fee !== null ? (int) $c->fee : ($qty * Controller::CARGO_FEE);
            $cargoItems += $qty;
            $cargoRev += $fee;
            $tripCargoList[] = [
                'ref' => $c->ref,
                'sender' => $c->sender,
                'receiver' => $c->receiver,
                'items' => $c->items,
                'qty' => $qty,
                'fee' => $fee,
                'status' => $c->status,
            ];
        }

        if (! $isCancelledTrip && count($tripCargos) === 0 && (int) $trip->cargo_count > 0) {
            $cargoItems = (int) $trip->cargo_count;
            $cargoRev = $cargoItems * Controller::CARGO_FEE;
        }

        $capacity = $isCancelledTrip ? 0 : (int) $trip->capacity;
        $cargoCap = $isCancelledTrip ? 0 : (int) ($trip->cargo_capacity ?? 50);

        return [
            'code' => $trip->code,
            'date' => $trip->date ?: ($trip->created_at ? $trip->created_at->format('M d, Y') : date('M d, Y')),
            'departure' => $trip->departure,
            'arrival' => $trip->arrival,
            'route' => TripLifecycleService::normalizeRouteLabel($trip->route),
            'lantsa' => $trip->lantsa,
            'operator' => $trip->operator,
            'passengers' => $paxCount,
            'checked_in' => $checkedIn,
            'capacity' => $capacity,
            'cargo_capacity' => $cargoCap,
            'passenger_revenue' => $paxRev,
            'cargo_items' => $cargoItems,
            'cargo_revenue' => $cargoRev,
            'gross_revenue' => $paxRev + $cargoRev,
            'status' => $status,
            'arrived_at' => null,
            'passenger_records' => $tripPaxList,
            'cargo_records' => $tripCargoList,
        ];
    }

    /**
     * @param  array<int, Manifest>  $manifests
     * @param  array<int, Cargo>  $cargos
     */
    private static function buildOrphanRow(array $manifests, array $cargos, string $dateLabel): ?array
    {
        $orphanPax = 0;
        $orphanCheckedIn = 0;
        $orphanPaxRev = 0;
        foreach ($manifests as $m) {
            $orphanPax += (int) $m->passengers;
            if ($m->status === 'Checked in') {
                $orphanCheckedIn += (int) $m->passengers;
            }
            $orphanPaxRev += (int) $m->total;
        }

        $orphanCargoQty = 0;
        $orphanCargoRev = 0;
        foreach ($cargos as $c) {
            $orphanCargoQty += (int) $c->qty;
            $orphanCargoRev += $c->fee !== null ? (int) $c->fee : ((int) $c->qty * Controller::CARGO_FEE);
        }

        if ($orphanPax === 0 && $orphanCargoQty === 0) {
            return null;
        }

        return [
            'code' => 'UNLINKED',
            'date' => $dateLabel,
            'departure' => 'Archived / Unlinked',
            'arrival' => '—',
            'route' => 'Previously recorded crossings',
            'lantsa' => 'Archived / Unlinked',
            'operator' => 'Unlinked / Archived',
            'passengers' => $orphanPax,
            'checked_in' => $orphanCheckedIn,
            'capacity' => 0,
            'cargo_capacity' => 0,
            'passenger_revenue' => $orphanPaxRev,
            'cargo_items' => $orphanCargoQty,
            'cargo_revenue' => $orphanCargoRev,
            'gross_revenue' => $orphanPaxRev + $orphanCargoRev,
            'status' => 'Completed',
            'arrived_at' => null,
            'passenger_records' => [],
            'cargo_records' => [],
        ];
    }

    private static function sumIntoTotals(array &$totals, array $row, bool $isCompleted): void
    {
        if ($isCompleted) {
            $totals['completed_trips']++;
        }
        $totals['passengers'] += (int) $row['passengers'];
        $totals['checked_in'] += (int) $row['checked_in'];
        $totals['seat_capacity'] += (int) $row['capacity'];
        $totals['cargo_capacity'] += (int) $row['cargo_capacity'];
        $totals['passenger_revenue'] += (int) $row['passenger_revenue'];
        $totals['cargo_items'] += (int) $row['cargo_items'];
        $totals['cargo_revenue'] += (int) $row['cargo_revenue'];
    }

    /**
     * @param  array<int, array<string, mixed>>  $tripRows
     * @return array<int, array<string, mixed>>
     */
    private static function summarizeByLantsa(array $tripRows): array
    {
        $byLantsa = [];
        foreach ($tripRows as $row) {
            $lantsaKey = $row['lantsa'] ?: 'Unassigned Vessel';
            $byLantsa[$lantsaKey] ??= [
                'lantsa' => $lantsaKey,
                'operator' => $row['operator'] ?: 'Operator',
                'trip_count' => 0,
                'arrived_trips' => 0,
                'passengers' => 0,
                'checked_in' => 0,
                'passenger_revenue' => 0,
                'cargo_items' => 0,
                'cargo_revenue' => 0,
                'gross_revenue' => 0,
            ];
            if (($row['code'] ?? '') !== 'UNLINKED') {
                $byLantsa[$lantsaKey]['trip_count']++;
                if (in_array($row['status'] ?? '', ['Arrived', 'Completed'], true)) {
                    $byLantsa[$lantsaKey]['arrived_trips']++;
                }
            }
            $byLantsa[$lantsaKey]['passengers'] += (int) $row['passengers'];
            $byLantsa[$lantsaKey]['checked_in'] += (int) ($row['checked_in'] ?? 0);
            $byLantsa[$lantsaKey]['passenger_revenue'] += (int) $row['passenger_revenue'];
            $byLantsa[$lantsaKey]['cargo_items'] += (int) $row['cargo_items'];
            $byLantsa[$lantsaKey]['cargo_revenue'] += (int) $row['cargo_revenue'];
            $byLantsa[$lantsaKey]['gross_revenue'] += (int) $row['gross_revenue'];
        }

        return array_values($byLantsa);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function buildTripsList(Collection $allPeriodTrips, ?string $vesselName, ?array $bounds = null): array
    {
        $tripsList = [];
        $seenTripCodes = [];

        foreach ($allPeriodTrips as $t) {
            $seenTripCodes[$t->code] = true;
            $tripsList[] = [
                'code' => $t->code,
                'lantsa' => $t->lantsa,
                'route' => TripLifecycleService::normalizeRouteLabel($t->route),
                'departure' => $t->departure,
                'date' => $t->date ?: ($t->created_at ? $t->created_at->format('M d, Y') : ''),
                'status' => $t->op_status ?: $t->status,
            ];
        }

        $extraReportsQuery = TripReport::latest('arrived_at');
        if ($vesselName) {
            $extraReportsQuery->forVessel($vesselName);
        }
        if ($bounds !== null) {
            $extraReportsQuery->where(function ($query) use ($bounds): void {
                $query->whereBetween('arrived_at', $bounds)
                    ->orWhere(function ($sub) use ($bounds): void {
                        $sub->whereNull('arrived_at')->whereBetween('created_at', $bounds);
                    });
            });
        }

        foreach ($extraReportsQuery->get() as $r) {
            if (isset($seenTripCodes[$r->trip_code])) {
                continue;
            }
            $tripsList[] = [
                'code' => $r->trip_code,
                'lantsa' => $r->lantsa,
                'route' => TripLifecycleService::normalizeRouteLabel($r->route),
                'departure' => $r->departure,
                'date' => $r->date ?: ($r->arrived_at ? $r->arrived_at->format('M d, Y') : ''),
                'status' => $r->status ?: 'Arrived',
            ];
        }

        return $tripsList;
    }
}
