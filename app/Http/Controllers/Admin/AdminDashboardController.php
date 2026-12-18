<?php

namespace App\Http\Controllers\Admin;

use App\Models\Cargo;
use App\Models\Manifest;
use App\Models\Trip;
use App\Services\TripLifecycleService;
use Illuminate\Http\Request;

/**
 * Renders the Admin dashboard, module views, operator directory, and system-wide reporting/CSV exports.
 */
class AdminDashboardController extends AdminBaseController
{
    public function dashboard(Request $request)
    {
        $selectedRoute = trim((string) $request->query('route', 'all'));
        if ($selectedRoute === '') {
            $selectedRoute = 'all';
        }
        $selectedPeriod = self::normalizeReportPeriod($request->query('period', 'daily'));
        $range = \App\Services\PortalDataService::reportPeriodRange($selectedPeriod);
        $bounds = [$range['start'], $range['end']];

        $allApplications = self::applications();
        $lantsas = self::lantsaRecords();

        // Build the unique list of active routes from registered vessels and scheduled trips.
        $availableRoutes = collect($lantsas)
            ->pluck('route')
            ->merge(collect(self::tripScheduleRecords())->pluck('route'))
            ->map(fn ($route) => TripLifecycleService::normalizeRouteLabel((string) $route))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $routeMatches = static function (?string $candidateRoute) use ($selectedRoute): bool {
            if ($selectedRoute === 'all') {
                return true;
            }

            return strcasecmp(
                TripLifecycleService::normalizeRouteLabel((string) $candidateRoute),
                TripLifecycleService::normalizeRouteLabel($selectedRoute)
            ) === 0;
        };

        // Filter vessels, trips, manifests, and cargo by the chosen route and reporting window.
        $filteredLantsas = collect($lantsas)
            ->filter(fn ($v) => $routeMatches($v['route'] ?? ''))
            ->values();

        $periodTrips = Trip::whereBetween('created_at', $bounds)->get()
            ->filter(fn (Trip $t) => $routeMatches($t->route));
        $completedTrips = $periodTrips->filter(fn (Trip $t) => in_array($t->status, ['Arrived', 'Completed'], true) || in_array($t->op_status, ['Arrived', 'Completed'], true))->count();

        $checkedInPassengers = Manifest::whereBetween('created_at', $bounds)->get()
            ->filter(fn (Manifest $m) => $routeMatches($m->route) && $m->status === 'Checked in')
            ->sum('passengers');

        $registeredCargo = Cargo::whereBetween('created_at', $bounds)->get()
            ->filter(fn (Cargo $c) => $routeMatches($c->route) && ! in_array($c->status, ['Cancelled', 'Failed'], true))
            ->sum('qty');

        $periodLabel = match ($selectedPeriod) {
            'weekly' => 'Weekly report',
            'monthly' => 'Monthly report',
            default => 'Daily report',
        };

        return view('admin.dashboard', [
            'pending' => self::pendingCount(),
            'totalApplications' => count($allApplications),
            'applications' => array_slice($allApplications, 0, 3, true),
            'activeOperatorsCount' => collect(self::operatorRecords())->where('status', 'Active')->count(),
            'activeLantsasCount' => $filteredLantsas->where('status', 'Active')->count(),
            'tripsTodayCount' => $periodTrips->count(),
            'lantsas' => $filteredLantsas->take(3)->map(fn ($v) => [$v['lantsa'], $v['route'], $v['status'], $v['operator'] ?? ''])->all(),
            'availableRoutes' => $availableRoutes,
            'selectedRoute' => $selectedRoute,
            'selectedPeriod' => $selectedPeriod,
            'periodLabel' => $periodLabel,
            'report' => [
                'Trips completed' => $completedTrips.' / '.$periodTrips->count(),
                'Passengers checked in' => (string) $checkedInPassengers,
                'Cargo registered' => (string) $registeredCargo,
            ],
        ]);
    }

    public function module(Request $request, string $moduleName)
    {
        if ($moduleName === 'lantsa-routes') {
            $lantsas = self::lantsaRecords();

            return view('admin.lantsa-routes', [
                'lantsas' => $lantsas,
                'places' => self::places(),
                'activeLantsasCount' => collect($lantsas)->where('status', 'Active')->count(),
                'suspendedLantsasCount' => collect($lantsas)->where('status', 'Suspended')->count(),
                'routeRequests' => self::pendingRouteRequests(),
                'pendingRouteReqs' => self::pendingRouteRequestsCount(),
            ]);
        }

        $selectedTrip = trim((string) $request->query('trip', ''));
        $tripFilter = $selectedTrip !== '' ? $selectedTrip : null;
        $allTrips = self::tripScheduleRecords();
        $allLantsas = self::lantsaRecords();

        $activeVessels = collect($allLantsas)
            ->where('status', 'Active')
            ->pluck('lantsa')
            ->filter()
            ->unique()
            ->values()
            ->all();
        if (empty($activeVessels)) {
            $activeVessels = ['MV Isla Norte', 'MV Marajaw', 'M/B Nonoc Express', 'M/B Alona Waves', 'M/B Island Voyager'];
        }

        $knownRoutes = collect($allTrips)
            ->pluck('route')
            ->merge(collect($allLantsas)->pluck('route'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return match ($moduleName) {
            'trip-schedule' => view('admin.trip-schedule', [
                'trips' => $allTrips,
                'lantsas' => $allLantsas,
            ]),
            'passenger-manifest' => view('admin.passenger-manifest', [
                'manifests' => self::manifestRecords(null, $tripFilter),
                'tripSchedules' => $allTrips,
                'manifestVessels' => $activeVessels,
                'manifestRoutes' => ! empty($knownRoutes) ? $knownRoutes : [
                    'Surigao City → Dinagat',
                    'Dinagat → Surigao City',
                    'Surigao City → Cabungaan',
                    'Surigao City → Cagdianao',
                    'Surigao City → Del Carmen',
                    'Libjo → Surigao City',
                    'San Jose → Surigao City',
                ],
                'selectedTrip' => $selectedTrip,
            ]),
            'cargo' => view('admin.cargo', [
                'cargos' => self::cargoRecords(null, $tripFilter),
                'tripSchedules' => $allTrips,
                'cargoVessels' => $activeVessels,
                'cargoRoutes' => ! empty($knownRoutes) ? $knownRoutes : [
                    'Dinagat → Surigao City',
                    'Surigao City → Dinagat',
                    'Surigao City → Cabungaan',
                    'Surigao City → Cagdianao',
                    'Libjo → Surigao City',
                ],
                'selectedTrip' => $selectedTrip,
            ]),
            'notifications' => view('panel.notifications'),
            default => abort(404),
        };
    }

    public function operators()
    {
        return view('admin.operators', [
            'operators' => self::operatorRecords(),
            'pending' => self::pendingCount(),
            'registeredVesselsCount' => count(self::lantsaRecords()),
        ]);
    }

    public function operatorsExport()
    {
        $operators = self::operatorRecords();
        $csvRows = [['Business Name', 'Assigned Vessel', 'Primary Route', 'Status']];
        foreach ($operators as $operator) {
            $csvRows[] = [
                $operator['business'],
                $operator['vessel'],
                TripLifecycleService::normalizeRouteLabel($operator['route']),
                $operator['status'],
            ];
        }

        return $this->csvDownload('sursea-operators.csv', $csvRows, [
            'Report' => 'SURSEA Registered Operators Directory',
            'Generated' => date('M d, Y h:i A'),
            'Total Operators' => (string) count($operators),
        ]);
    }

    public function reports(Request $request)
    {
        $period = self::normalizeReportPeriod($request->query('period', 'daily'));
        $dateFilter = \App\Services\ReportService::normalizeDate($request->query('date'));
        $vesselFilter = trim((string) $request->query('operator', ''));
        $tripFilter = trim((string) $request->query('trip', ''));
        $reportData = self::adminOperationsReport(
            $period,
            $vesselFilter !== '' ? $vesselFilter : null,
            $tripFilter !== '' ? $tripFilter : null,
            $dateFilter
        );

        return view('admin.reports', [
            'reportData' => $reportData,
            'period' => $period,
            'dateFilter' => $dateFilter,
            'vesselFilter' => $vesselFilter,
            'tripFilter' => $tripFilter,
        ]);
    }

    public function reportsExport(Request $request)
    {
        $period = self::normalizeReportPeriod($request->query('period', 'daily'));
        $dateFilter = \App\Services\ReportService::normalizeDate($request->query('date'));
        $vesselFilter = trim((string) $request->query('operator', ''));
        $tripFilter = trim((string) $request->query('trip', ''));
        $data = self::adminOperationsReport(
            $period,
            $vesselFilter !== '' ? $vesselFilter : null,
            $tripFilter !== '' ? $tripFilter : null,
            $dateFilter
        );

        $csvRows = [
            ['CROSSING OPERATIONS & REVENUE REPORT'],
            ['Trip ID', 'Date', 'Departure', 'Arrival', 'Operator', 'Vessel', 'Route', 'Status', 'Arrived At', 'Passengers', 'Checked In', 'Seat Capacity', 'Passenger Revenue (PHP)', 'Cargo Items', 'Cargo Capacity', 'Cargo Freight (PHP)', 'Gross Revenue (PHP)'],
        ];

        foreach ($data['trip_rows'] as $row) {
            $csvRows[] = [
                $row['code'],
                $row['date'] ?? $data['range_label'],
                $row['departure'],
                $row['arrival'] ?? '—',
                $row['operator'] ?? 'Operator',
                $row['lantsa'] ?? 'Unassigned Vessel',
                TripLifecycleService::normalizeRouteLabel($row['route']),
                $row['status'],
                $row['arrived_at'] ?? '—',
                $row['passengers'],
                $row['checked_in'] ?? 0,
                $row['capacity'],
                number_format((float) $row['passenger_revenue'], 2, '.', ''),
                $row['cargo_items'],
                $row['cargo_capacity'] ?? 50,
                number_format((float) $row['cargo_revenue'], 2, '.', ''),
                number_format((float) $row['gross_revenue'], 2, '.', ''),
            ];
        }

        $csvRows[] = [
            'TOTAL',
            count($data['trip_rows']).' Crossing(s)',
            '',
            '',
            $vesselFilter !== '' ? $vesselFilter : 'All Operators',
            '',
            '',
            '',
            '',
            $data['total_passengers'],
            $data['checked_in_passengers'],
            '',
            number_format((float) $data['passenger_revenue'], 2, '.', ''),
            $data['cargo_items'],
            '',
            number_format((float) $data['cargo_revenue'], 2, '.', ''),
            number_format((float) $data['gross_revenue'], 2, '.', ''),
        ];

        if (! empty($data['lantsa_rows'])) {
            $csvRows[] = [];
            $csvRows[] = ['REPORTS BY LANTSA'];
            $csvRows[] = ['Lantsa', 'Operator', 'Total Trips', 'Arrived / Completed', 'Passengers', 'Checked In', 'Passenger Revenue (PHP)', 'Cargo Items', 'Cargo Freight (PHP)', 'Gross Revenue (PHP)'];
            foreach ($data['lantsa_rows'] as $lRow) {
                $csvRows[] = [
                    $lRow['lantsa'],
                    $lRow['operator'],
                    $lRow['trip_count'],
                    $lRow['arrived_trips'],
                    $lRow['passengers'],
                    $lRow['checked_in'],
                    number_format((float) $lRow['passenger_revenue'], 2, '.', ''),
                    $lRow['cargo_items'],
                    number_format((float) $lRow['cargo_revenue'], 2, '.', ''),
                    number_format((float) $lRow['gross_revenue'], 2, '.', ''),
                ];
            }
        }

        if (! empty($data['recorded_manifests'])) {
            $csvRows[] = [];
            $csvRows[] = ['RECORDED PASSENGER DETAILS'];
            $csvRows[] = ['Trip ID', 'Lantsa', 'Reference', 'Passenger Name', 'Contact', 'Route', 'Passengers', 'Seat #', 'Total Paid (PHP)', 'Status'];
            foreach ($data['recorded_manifests'] as $pRec) {
                $csvRows[] = [
                    $pRec['trip_code'] ?? '',
                    $pRec['lantsa'] ?? '',
                    $pRec['ref'] ?? '',
                    $pRec['name'] ?? '',
                    $pRec['contact'] ?? '',
                    $pRec['route'] ?? '',
                    $pRec['passengers'] ?? 1,
                    $pRec['seat_number'] ?: '—',
                    number_format((float) ($pRec['total'] ?? 0), 2, '.', ''),
                    $pRec['status'] ?? '',
                ];
            }
        }

        if (! empty($data['recorded_cargos'])) {
            $csvRows[] = [];
            $csvRows[] = ['RECORDED CARGO DETAILS'];
            $csvRows[] = ['Trip ID', 'Lantsa', 'Tracking ID', 'Sender', 'Receiver', 'Route', 'Items', 'Qty', 'Freight (PHP)', 'Status'];
            foreach ($data['recorded_cargos'] as $cRec) {
                $csvRows[] = [
                    $cRec['trip_code'] ?? '',
                    $cRec['lantsa'] ?? '',
                    $cRec['ref'] ?? '',
                    $cRec['sender'] ?? '',
                    $cRec['receiver'] ?? '',
                    $cRec['route'] ?? '',
                    $cRec['items'] ?? '',
                    $cRec['qty'] ?? 1,
                    number_format((float) ($cRec['fee'] ?? 0), 2, '.', ''),
                    $cRec['status'] ?? '',
                ];
            }
        }

        $fileName = 'sursea-admin-'.$period.'-report.csv';

        return $this->csvDownload($fileName, $csvRows, [
            'Report' => 'SURSEA Crossing Operations & Revenue Report',
            'Period' => $data['period_label'].' ('.$data['range_label'].')',
            'Scope' => $vesselFilter !== '' ? $vesselFilter : 'All Operators',
            'Trip Scope' => $tripFilter !== '' ? $tripFilter : 'All Trips',
            'Crossings' => count($data['trip_rows']).' Crossing(s)',
            'Generated' => date('M d, Y h:i A'),
        ]);
    }
}
