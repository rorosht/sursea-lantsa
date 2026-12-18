<?php

namespace App\Http\Controllers\Operator;

use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\Trip;
use App\Services\TripLifecycleService;
use Illuminate\Http\Request;

/**
 * Renders the Operator dashboard, portal module views, and period-filtered CSV operational reports.
 */
class OperatorDashboardController extends OperatorBaseController
{
    public function dashboard()
    {
        $vesselName = trim($this->currentVessel());
        $hasVessel = $vesselName !== '';
        $opTrips = $hasVessel ? self::tripScheduleRecords($vesselName) : [];
        $opCompletedTrips = count(array_filter($opTrips, fn ($t) => in_array($t['status'] ?? '', ['Arrived', 'Completed'], true)));
        $opCheckedInPax = $hasVessel ? array_sum(array_map(
            fn ($m) => ($m['status'] ?? '') === 'Checked in' ? (int) ($m['passengers'] ?? 0) : 0,
            self::manifestRecords($vesselName)
        )) : 0;
        $opCargoTotal = $hasVessel ? array_sum(array_map(
            fn ($c) => in_array($c['status'] ?? '', ['Cancelled', 'Failed'], true) ? 0 : (int) ($c['qty'] ?? 0),
            self::cargoRecords($vesselName)
        )) : 0;

        return view('operator.dashboard', [
            'vesselName' => $hasVessel ? $vesselName : 'Assigned Vessel',
            'stats' => self::operatorStats(),
            'trips' => self::operatorLiveTrips(),
            'opTripsCount' => count($opTrips),
            'opCompletedTrips' => $opCompletedTrips,
            'opCheckedInPax' => $opCheckedInPax,
            'opCargoTotal' => $opCargoTotal,
            'waitlistPreview' => $hasVessel ? array_slice(self::waitlistRecords($vesselName), 0, 3) : [],
        ]);
    }

    public function module(Request $request, string $moduleName)
    {
        $vesselName = trim($this->currentVessel());
        $hasVessel = $vesselName !== '';
        $user = session('user', []);
        $businessName = $user['business'] ?? 'Operator Business';

        if ($moduleName === 'vessel-routes') {
            return view('operator.vessel-routes', [
                'user' => $user,
                'vesselName' => $hasVessel ? $vesselName : 'Assigned Vessel',
                'routes' => self::operatorRoutes(),
                'routeRequests' => self::pendingRouteRequests($hasVessel ? $vesselName : null, $businessName),
                'places' => self::places(),
            ]);
        }

        if ($moduleName === 'reports') {
            $period = self::normalizeReportPeriod($request->query('period', 'daily'));
            $dateFilter = \App\Services\ReportService::normalizeDate($request->query('date'));
            $tripFilter = trim((string) $request->query('trip', '')) ?: null;
            $range = \App\Services\PortalDataService::reportPeriodRange($period, $dateFilter);
            $bounds = [$range['start'], $range['end']];

            $manifestsQuery = $hasVessel
                ? Manifest::forVessel($vesselName)->whereBetween('created_at', $bounds)
                : null;
            if ($manifestsQuery && $tripFilter) {
                $manifestsQuery->where('trip_code', $tripFilter);
            }

            $arrivalMap = \App\Services\PortalDataService::tripArrivalMap();
            $manifests = $manifestsQuery
                ? $manifestsQuery->latest()->get()->map(fn ($m) => [
                    'ref' => $m->ref,
                    'trip_code' => $m->trip_code,
                    'date' => $m->date ?: ($m->created_at ? $m->created_at->format('M d, Y') : date('M d, Y')),
                    'departure' => $m->departure,
                    'arrival' => \App\Services\PortalDataService::resolveArrivalTime($m->trip_code, $m->departure, $arrivalMap),
                    'lantsa' => $m->lantsa,
                    'business' => $businessName,
                    'name' => $m->name,
                    'contact' => $m->contact,
                    'route' => TripLifecycleService::normalizeRouteLabel($m->route),
                    'passengers' => $m->passengers,
                    'seat_number' => $m->seat_number,
                    'cargo_desc' => $m->cargo_desc ?: ($m->cargo_qty > 0 ? $m->cargo_qty.' item(s)' : 'No cargo'),
                    'total' => $m->total,
                    'status' => $m->status,
                ])->all()
                : [];

            $cargosQuery = $hasVessel
                ? Cargo::forVessel($vesselName)->whereBetween('created_at', $bounds)
                : null;
            if ($cargosQuery && $tripFilter) {
                $cargosQuery->where('trip_code', $tripFilter);
            }

            $cargos = $cargosQuery
                ? $cargosQuery->latest()->get()->map(fn ($c) => [
                    'ref' => $c->ref,
                    'trip_code' => $c->trip_code,
                    'date' => $c->created_at ? $c->created_at->format('M d, Y') : date('M d, Y'),
                    'departure' => $c->departure,
                    'arrival' => \App\Services\PortalDataService::resolveArrivalTime($c->trip_code, $c->departure, $arrivalMap),
                    'lantsa' => $c->lantsa,
                    'business' => $businessName,
                    'sender' => $c->sender,
                    'sender_contact' => $c->sender_contact,
                    'receiver' => $c->receiver,
                    'route' => TripLifecycleService::normalizeRouteLabel($c->route),
                    'qty' => $c->qty,
                    'items' => $c->items,
                    'fee' => $c->fee ?? ($c->qty * self::CARGO_FEE),
                    'status' => $c->status,
                ])->all()
                : [];

            return view('operator.reports', [
                'period' => $period,
                'dateFilter' => $dateFilter,
                'tripFilter' => $tripFilter ?? '',
                'vesselName' => $hasVessel ? $vesselName : 'Assigned Vessel',
                'businessName' => $businessName,
                'manifests' => $manifests,
                'cargos' => $cargos,
                'breakdown' => $hasVessel
                    ? self::operatorTripRevenueBreakdown($vesselName, $period, $tripFilter, $dateFilter)
                    : self::emptyRevenueBreakdown($period, $dateFilter),
            ]);
        }

        $selectedTrip = trim((string) $request->query('trip', ''));
        $tripFilter = $selectedTrip !== '' ? $selectedTrip : null;
        $tripSchedules = $hasVessel ? self::tripScheduleRecords($vesselName) : [];

        $buildSeatMaps = static function () use ($hasVessel, $vesselName): array {
            if (! $hasVessel) {
                return [];
            }
            $maps = [];
            foreach (Trip::forVessel($vesselName)->latest()->get() as $tripModel) {
                $maps[$tripModel->code] = self::tripSeatMap($tripModel);
            }

            return $maps;
        };

        if ($moduleName === 'trip-schedule') {
            $seatMaps = $buildSeatMaps();
            $activeSeatTrip = $selectedTrip !== '' && isset($seatMaps[$selectedTrip])
                ? $selectedTrip
                : (array_key_first($seatMaps) ?? '');

            return view('operator.trip-schedule', [
                'trips' => $tripSchedules,
                'approvedRoutes' => $hasVessel ? self::operatorRoutes(true) : [],
                'seatMaps' => $seatMaps,
                'activeSeatTrip' => $activeSeatTrip,
                'activeSeatMap' => $activeSeatTrip !== '' ? ($seatMaps[$activeSeatTrip] ?? null) : null,
            ]);
        }

        return match ($moduleName) {
            'waiting-list' => view('operator.waiting-list', [
                'waitlist' => $hasVessel ? self::waitlistRecords($vesselName, $tripFilter) : [],
                'tripSchedules' => $tripSchedules,
                'fullTripsCount' => count(array_filter($tripSchedules, fn ($t) => ($t['seats_left'] ?? '') === 'Full')),
                'selectedTrip' => $selectedTrip,
                'seatMaps' => $buildSeatMaps(),
            ]),
            'check-in' => view('operator.check-in', [
                'manifests' => $hasVessel ? self::manifestRecords($vesselName, $tripFilter) : [],
                'tripSchedules' => $tripSchedules,
                'nextTrip' => $tripSchedules[0] ?? null,
                'selectedTrip' => $selectedTrip,
                'seatMaps' => $buildSeatMaps(),
            ]),
            'manifest' => view('operator.manifest', [
                'manifests' => $hasVessel ? self::manifestRecords($vesselName, $tripFilter) : [],
                'tripSchedules' => $tripSchedules,
                'selectedTrip' => $selectedTrip,
            ]),
            'cargo' => view('operator.cargo', [
                'cargos' => $hasVessel ? self::cargoRecords($vesselName, $tripFilter) : [],
                'approvedOperatorRoutes' => $hasVessel ? self::operatorRoutes() : [],
                'tripSchedules' => $tripSchedules,
                'selectedTrip' => $selectedTrip,
            ]),
            'notifications' => view('panel.notifications'),
            'profile' => view('operator.profile', [
                'activityLogs' => self::operatorActivityLogs(isset($user['id']) ? (int) $user['id'] : null, $hasVessel ? $vesselName : null),
            ]),
            default => abort(404),
        };
    }

    public function reportsExport(Request $request)
    {
        $vesselName = trim($this->currentVessel());
        $period = self::normalizeReportPeriod($request->query('period', 'daily'));
        $dateFilter = \App\Services\ReportService::normalizeDate($request->query('date'));
        $tripFilter = trim((string) $request->query('trip', '')) ?: null;
        $breakdown = $vesselName !== ''
            ? self::operatorTripRevenueBreakdown($vesselName, $period, $tripFilter, $dateFilter)
            : self::emptyRevenueBreakdown($period, $dateFilter);

        // Separate numeric columns cleanly so Excel never parses "1 / 40" as a date ("Jan-40").
        $csvRows = [
            ['TRIP OPERATIONS & REVENUE SUMMARY'],
            ['Trip ID', 'Lantsa', 'Date', 'Departure', 'Arrival', 'Route', 'Passengers', 'Checked In', 'Seat Capacity', 'Passenger Revenue (PHP)', 'Cargo Items', 'Cargo Capacity', 'Cargo Freight (PHP)', 'Total Gross Revenue (PHP)', 'Status', 'Arrived At'],
        ];

        $passengerDetailRows = [];
        $cargoDetailRows = [];

        foreach ($breakdown['trip_rows'] as $trip) {
            $csvRows[] = [
                $trip['code'] ?? '',
                $trip['lantsa'] ?? $vesselName,
                $trip['date'] ?? date('M d, Y'),
                $trip['departure'],
                $trip['arrival'] ?? '—',
                TripLifecycleService::normalizeRouteLabel($trip['route']),
                $trip['passengers'],
                $trip['checked_in'] ?? 0,
                $trip['capacity'],
                number_format((float) $trip['passenger_revenue'], 2, '.', ''),
                $trip['cargo_items'],
                $trip['cargo_capacity'] ?? 50,
                number_format((float) $trip['cargo_revenue'], 2, '.', ''),
                number_format((float) $trip['gross_revenue'], 2, '.', ''),
                $trip['status'],
                $trip['arrived_at'] ?? '—',
            ];

            foreach ($trip['passenger_records'] ?? [] as $paxRec) {
                $passengerDetailRows[] = [
                    $trip['code'] ?? '',
                    $paxRec['ref'] ?? '',
                    $paxRec['name'] ?? '',
                    $paxRec['contact'] ?? '',
                    $trip['route'] ?? '',
                    $paxRec['passengers'] ?? 1,
                    $paxRec['seat_number'] ?: '—',
                    number_format((float) ($paxRec['total'] ?? 0), 2, '.', ''),
                    $paxRec['status'] ?? '',
                ];
            }

            foreach ($trip['cargo_records'] ?? [] as $cargoRec) {
                $cargoDetailRows[] = [
                    $trip['code'] ?? '',
                    $cargoRec['ref'] ?? '',
                    $cargoRec['sender'] ?? '',
                    $cargoRec['receiver'] ?? '',
                    $trip['route'] ?? '',
                    $cargoRec['items'] ?? '',
                    $cargoRec['qty'] ?? 1,
                    number_format((float) ($cargoRec['fee'] ?? 0), 2, '.', ''),
                    $cargoRec['status'] ?? '',
                ];
            }
        }

        $csvRows[] = [
            'TOTAL',
            $vesselName !== '' ? $vesselName : 'Assigned Vessel',
            $breakdown['trip_count'].' Trip(s)',
            '',
            '',
            '',
            $breakdown['total_passengers'],
            $breakdown['checked_in_passengers'],
            $breakdown['total_seat_capacity'],
            number_format((float) $breakdown['passenger_revenue'], 2, '.', ''),
            $breakdown['total_cargo_items'],
            $breakdown['total_cargo_capacity'],
            number_format((float) $breakdown['cargo_revenue'], 2, '.', ''),
            number_format((float) $breakdown['gross_revenue'], 2, '.', ''),
            '',
            '',
        ];

        if (! empty($passengerDetailRows)) {
            $csvRows[] = [];
            $csvRows[] = ['PASSENGER RECORDS BY TRIP'];
            $csvRows[] = ['Trip ID', 'Reference', 'Passenger Name', 'Contact', 'Route', 'Passengers', 'Seat #', 'Total Paid (PHP)', 'Status'];
            foreach ($passengerDetailRows as $pRow) {
                $csvRows[] = $pRow;
            }
        }

        if (! empty($cargoDetailRows)) {
            $csvRows[] = [];
            $csvRows[] = ['CARGO RECORDS BY TRIP'];
            $csvRows[] = ['Trip ID', 'Tracking ID', 'Sender', 'Receiver', 'Route', 'Items', 'Qty', 'Freight (PHP)', 'Status'];
            foreach ($cargoDetailRows as $cRow) {
                $csvRows[] = $cRow;
            }
        }

        return self::csvDownload('operator-'.$period.'-operations-revenue.csv', $csvRows, [
            'Report' => 'SURSEA Operator Operations & Revenue Report',
            'Vessel' => $vesselName !== '' ? $vesselName : 'Assigned Vessel',
            'Trip Scope' => $tripFilter ?: 'All Trips',
            'Period' => $breakdown['period_label'].' ('.$breakdown['range_label'].')',
            'Generated' => date('M d, Y h:i A'),
        ]);
    }
}
