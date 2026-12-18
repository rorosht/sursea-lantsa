@extends('layouts.panel')

@section('title', 'Operations Reports & Revenue - SURSEA')
@section('crumb', 'Reports')

@section('content')
<div class="page-head">
    <div>
        <p class="eyebrow">ADMIN REPORTING</p>
        <h1>Operations Reports &amp; Revenue</h1>
        <p class="subtitle">Monitor {{ strtolower($reportData['period_label']) }} crossings, passenger bookings, cargo volume, and revenue across all operators ({{ $reportData['range_label'] }}).</p>
    </div>

    <div class="head-filters">
        <div class="period-tabs" role="tablist" aria-label="Report period">
            @foreach(['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $key => $label)
                <a
                    href="{{ route('admin.reports', array_filter(['period' => $key, 'date' => $dateFilter ?? '', 'operator' => $vesselFilter, 'trip' => $tripFilter ?? ''])) }}"
                    @class(['period-tab', 'active' => $period === $key])
                >{{ $label }}</a>
            @endforeach
        </div>
        <form method="GET" action="{{ route('admin.reports') }}" class="inline-action-form">
            <input type="hidden" name="period" value="{{ $period }}">
            @if($vesselFilter !== '')
                <input type="hidden" name="operator" value="{{ $vesselFilter }}">
            @endif
            @if(!empty($tripFilter))
                <input type="hidden" name="trip" value="{{ $tripFilter }}">
            @endif
            <input
                type="date"
                name="date"
                value="{{ $dateFilter ?? date('Y-m-d') }}"
                class="input-select report-date-input"
                aria-label="Filter reports by date"
                onchange="this.form.submit()"
            >
        </form>
        <form method="GET" action="{{ route('admin.reports') }}" class="inline-action-form">
            <input type="hidden" name="period" value="{{ $period }}">
            <input type="hidden" name="date" value="{{ $dateFilter ?? date('Y-m-d') }}">
            @if(!empty($tripFilter))
                <input type="hidden" name="trip" value="{{ $tripFilter }}">
            @endif
            <select name="operator" class="input-select small-select" aria-label="Filter by operator" onchange="this.form.submit()">
                <option value="">All operators / lantsas</option>
                @foreach($reportData['operators_list'] as $op)
                    <option value="{{ $op['lantsa'] }}" @selected($vesselFilter === $op['lantsa'])>{{ $op['business'] }} ({{ $op['lantsa'] }})</option>
                @endforeach
            </select>
        </form>
        <form method="GET" action="{{ route('admin.reports') }}" class="inline-action-form">
            <input type="hidden" name="period" value="{{ $period }}">
            <input type="hidden" name="date" value="{{ $dateFilter ?? date('Y-m-d') }}">
            @if($vesselFilter !== '')
                <input type="hidden" name="operator" value="{{ $vesselFilter }}">
            @endif
            <select name="trip" class="input-select small-select" aria-label="Filter by trip" onchange="this.form.submit()">
                <option value="">All trips</option>
                @foreach($reportData['trips_list'] ?? [] as $tr)
                    <option value="{{ $tr['code'] }}" @selected(($tripFilter ?? '') === $tr['code'])>{{ $tr['code'] }} · {{ $tr['lantsa'] }} ({{ $tr['departure'] }}@if(!empty($tr['date'])) · {{ $tr['date'] }}@endif)</option>
                @endforeach
            </select>
        </form>
        <a
            href="{{ route('admin.reports.export', array_filter(['period' => $period, 'date' => $dateFilter ?? '', 'operator' => $vesselFilter, 'trip' => $tripFilter ?? ''])) }}"
            class="btn btn-blue"
        >
            Export {{ strtolower($reportData['period_label']) }} CSV @include('partials.icon', ['name' => 'download'])
        </a>
    </div>
</div>

<div class="stat-grid cols-3">
    <div class="stat-card tone-teal">
        <div class="stat-top">
            <p class="stat-label">Total gross revenue</p>
            @include('partials.icon', ['name' => 'chart'])
        </div>
        <p class="stat-number">₱{{ number_format($reportData['gross_revenue']) }}</p>
        <p class="stat-note">{{ $reportData['period_label'] }} passenger fares + cargo freight</p>
    </div>
    <div class="stat-card tone-green">
        <div class="stat-top">
            <p class="stat-label">Passenger revenue</p>
            @include('partials.icon', ['name' => 'users'])
        </div>
        <p class="stat-number">₱{{ number_format($reportData['passenger_revenue']) }}</p>
        <p class="stat-note"><strong>{{ $reportData['total_passengers'] }}</strong> booked · {{ $reportData['checked_in_passengers'] }} checked in</p>
    </div>
    <div class="stat-card tone-blue">
        <div class="stat-top">
            <p class="stat-label">Cargo freight revenue</p>
            @include('partials.icon', ['name' => 'box'])
        </div>
        <p class="stat-number">₱{{ number_format($reportData['cargo_revenue']) }}</p>
        <p class="stat-note"><strong>{{ $reportData['cargo_items'] }}</strong> cargo items registered</p>
    </div>
</div>

<section class="box">
    <div class="box-head">
        <div>
            <h2>Crossing Operations &amp; Revenue Report</h2>
            <p class="subtitle">{{ $reportData['period_label'] }} crossing-by-crossing breakdown across operators, vessels, and routes ({{ $reportData['range_label'] }}).</p>
        </div>
        <span class="badge teal">{{ count($reportData['trip_rows']) }} {{ count($reportData['trip_rows']) === 1 ? 'crossing' : 'crossings' }}</span>
    </div>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" placeholder="Search trip ID, operator, vessel, or route" aria-label="Search report crossings">
        <select id="tableStatus" class="input-select" aria-label="Filter by trip status">
            <option value="">All statuses</option>
            <option value="Available">Available</option>
            <option value="Almost Full">Almost Full</option>
            <option value="Full">Full</option>
            <option value="Boarding">Boarding</option>
            <option value="On Going">On Going</option>
            <option value="Arrived">Arrived</option>
            <option value="Completed">Completed</option>
            <option value="Cargo Only">Cargo Only</option>
            <option value="Cancelled">Cancelled</option>
        </select>
    </div>

    <div class="table-wrap">
        <table class="data" id="filterTable">
            <thead>
                <tr>
                    <th>Trip ID</th>
                    <th>Date &amp; Schedule</th>
                    <th>Vessel &amp; Business</th>
                    <th>Route</th>
                    <th>Passengers</th>
                    <th>Passenger revenue</th>
                    <th>Cargo items</th>
                    <th>Cargo freight</th>
                    <th>Gross revenue</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($reportData['trip_rows'] as $row)
                    <tr>
                        <td class="nowrap"><strong>{{ $row['code'] }}</strong></td>
                        <td class="nowrap">
                            <strong>Dep: {{ $row['departure'] }}</strong>
                            @if(!empty($row['arrival']) && $row['arrival'] !== '—')
                                <br><small class="muted">Arr: {{ $row['arrival'] }}</small>
                            @endif
                            @if(!empty($row['date']))
                                <br><small class="muted">{{ $row['date'] }}</small>
                            @endif
                        </td>
                        <td>
                            <strong>{{ $row['operator'] ?? 'Operator' }}</strong>
                            <br><small class="muted">{{ $row['lantsa'] ?? 'Unassigned Vessel' }}</small>
                        </td>
                        <td><strong>{{ $row['route'] }}</strong></td>
                        <td class="nowrap">
                            {{ $row['passengers'] }}
                            @if((int) ($row['capacity'] ?? 0) > 0)
                                <small class="muted">/ {{ $row['capacity'] }}</small>
                            @endif
                        </td>
                        <td class="nowrap">₱{{ number_format($row['passenger_revenue']) }}</td>
                        <td class="nowrap">
                            {{ $row['cargo_items'] }}
                            @if((int) ($row['cargo_capacity'] ?? 0) > 0)
                                <small class="muted">/ {{ $row['cargo_capacity'] }}</small>
                            @endif
                        </td>
                        <td class="nowrap">₱{{ number_format($row['cargo_revenue']) }}</td>
                        <td class="nowrap"><strong>₱{{ number_format($row['gross_revenue']) }}</strong></td>
                        <td class="nowrap">
                            <span class="badge {{ \App\Http\Controllers\Controller::badge($row['status']) }}">{{ $row['status'] }}</span>
                            @if(!empty($row['arrived_at']))
                                <br><small class="muted">{{ $row['arrived_at'] }}</small>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="10" class="muted">No crossing operations or revenue recorded for this period.</td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="4">TOTAL ({{ count($reportData['trip_rows']) }} CROSSINGS)</td>
                    <td class="nowrap">{{ $reportData['total_passengers'] }}</td>
                    <td class="nowrap">₱{{ number_format($reportData['passenger_revenue']) }}</td>
                    <td class="nowrap">{{ $reportData['cargo_items'] }}</td>
                    <td class="nowrap">₱{{ number_format($reportData['cargo_revenue']) }}</td>
                    <td class="nowrap">₱{{ number_format($reportData['gross_revenue']) }}</td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>

<section class="box">
    <div class="box-head">
        <div>
            <h2>Reports by Lantsa</h2>
            <p class="subtitle">{{ $reportData['period_label'] }} totals grouped by lantsa vessel and operator ({{ $reportData['range_label'] }}).</p>
        </div>
        <span class="badge teal">{{ count($reportData['lantsa_rows'] ?? []) }} {{ count($reportData['lantsa_rows'] ?? []) === 1 ? 'lantsa' : 'lantsas' }}</span>
    </div>

    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>Lantsa</th>
                    <th>Operator</th>
                    <th>Trips</th>
                    <th>Arrived / Completed</th>
                    <th>Passengers</th>
                    <th>Passenger revenue</th>
                    <th>Cargo items</th>
                    <th>Cargo freight</th>
                    <th>Gross revenue</th>
                </tr>
            </thead>
            <tbody>
                @forelse($reportData['lantsa_rows'] ?? [] as $lRow)
                    <tr>
                        <td class="nowrap"><strong>{{ $lRow['lantsa'] }}</strong></td>
                        <td>{{ $lRow['operator'] }}</td>
                        <td class="nowrap">{{ $lRow['trip_count'] }}</td>
                        <td class="nowrap">{{ $lRow['arrived_trips'] }}</td>
                        <td class="nowrap">{{ $lRow['passengers'] }} <small class="muted">({{ $lRow['checked_in'] }} checked in)</small></td>
                        <td class="nowrap">₱{{ number_format($lRow['passenger_revenue']) }}</td>
                        <td class="nowrap">{{ $lRow['cargo_items'] }}</td>
                        <td class="nowrap">₱{{ number_format($lRow['cargo_revenue']) }}</td>
                        <td class="nowrap"><strong>₱{{ number_format($lRow['gross_revenue']) }}</strong></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="muted">No lantsa activity recorded for this period.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

@if(!empty($reportData['recorded_manifests']) || !empty($reportData['recorded_cargos']))
<section class="box">
    <div class="box-head">
        <div>
            <h2>Recorded Passenger &amp; Cargo Manifest Details</h2>
            <p class="subtitle">Itemized records captured per trip (including trips marked Arrived).</p>
        </div>
    </div>

    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>Trip ID</th>
                    <th>Date &amp; Schedule</th>
                    <th>Vessel &amp; Business</th>
                    <th>Ref / Tracking</th>
                    <th>Type</th>
                    <th>Passenger / Sender</th>
                    <th>Details</th>
                    <th>Amount</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach($reportData['recorded_manifests'] ?? [] as $pm)
                    <tr>
                        <td class="nowrap"><strong>{{ $pm['trip_code'] ?? '—' }}</strong></td>
                        <td class="nowrap">
                            <strong>{{ $pm['date'] ?? $reportData['range_label'] }}</strong>
                            @if(!empty($pm['departure']) || !empty($pm['arrival']))
                                <br><small class="muted">Dep: {{ $pm['departure'] ?? '—' }}@if(!empty($pm['arrival']) && $pm['arrival'] !== '—') · Arr: {{ $pm['arrival'] }}@endif</small>
                            @endif
                        </td>
                        <td class="nowrap">
                            <strong>{{ $pm['lantsa'] ?? '—' }}</strong>
                            @if(!empty($pm['operator']))
                                <br><small class="muted">{{ $pm['operator'] }}</small>
                            @endif
                        </td>
                        <td class="nowrap"><strong>{{ $pm['ref'] ?? '' }}</strong></td>
                        <td class="nowrap"><span class="badge blue">Passenger</span></td>
                        <td>{{ $pm['name'] ?? '' }} <small class="muted">({{ $pm['contact'] ?? '' }})</small></td>
                        <td>{{ $pm['passengers'] ?? 1 }} pax @if(!empty($pm['seat_number'])) · Seat {{ $pm['seat_number'] }} @endif</td>
                        <td class="nowrap"><strong>₱{{ number_format((float) ($pm['total'] ?? 0)) }}</strong></td>
                        <td class="nowrap"><span class="badge {{ \App\Http\Controllers\Controller::badge($pm['status'] ?? 'Reserved') }}">{{ $pm['status'] ?? 'Reserved' }}</span></td>
                    </tr>
                @endforeach
                @foreach($reportData['recorded_cargos'] ?? [] as $cm)
                    <tr>
                        <td class="nowrap"><strong>{{ $cm['trip_code'] ?? '—' }}</strong></td>
                        <td class="nowrap">
                            <strong>{{ $cm['date'] ?? $reportData['range_label'] }}</strong>
                            @if(!empty($cm['departure']) || !empty($cm['arrival']))
                                <br><small class="muted">Dep: {{ $cm['departure'] ?? '—' }}@if(!empty($cm['arrival']) && $cm['arrival'] !== '—') · Arr: {{ $cm['arrival'] }}@endif</small>
                            @endif
                        </td>
                        <td class="nowrap">
                            <strong>{{ $cm['lantsa'] ?? '—' }}</strong>
                            @if(!empty($cm['operator']))
                                <br><small class="muted">{{ $cm['operator'] }}</small>
                            @endif
                        </td>
                        <td class="nowrap"><strong>{{ $cm['ref'] ?? '' }}</strong></td>
                        <td class="nowrap"><span class="badge amber">Cargo</span></td>
                        <td>{{ $cm['sender'] ?? '' }} → {{ $cm['receiver'] ?? '' }}</td>
                        <td>{{ $cm['qty'] ?? 1 }} items ({{ $cm['items'] ?? '' }})</td>
                        <td class="nowrap"><strong>₱{{ number_format((float) ($cm['fee'] ?? 0)) }}</strong></td>
                        <td class="nowrap"><span class="badge {{ \App\Http\Controllers\Controller::badge($cm['status'] ?? 'Pending') }}">{{ $cm['status'] ?? 'Pending' }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
@endif
@endsection
