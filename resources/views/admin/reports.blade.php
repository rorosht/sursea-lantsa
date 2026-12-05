@extends('layouts.panel')

@section('title', 'Operations Reports & Revenue - SURSEA')
@section('crumb', 'Reports')

@section('content')
<div class="page-head">
    <div>
        <p class="eyebrow">ADMIN REPORTING</p>
        <h1>Operations Reports &amp; Revenue</h1>
        <p class="subtitle">Monitor {{ strtolower($reportData['period_label']) }} crossings, passenger check-ins, cargo volume, and revenue across all operators ({{ $reportData['range_label'] }}).</p>
    </div>

    <div class="head-filters">
        <div class="period-tabs" role="tablist" aria-label="Report period">
            @foreach(['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $key => $label)
                <a
                    href="{{ route('admin.reports', array_filter(['period' => $key, 'operator' => $vesselFilter])) }}"
                    @class(['period-tab', 'active' => $period === $key])
                >{{ $label }}</a>
            @endforeach
        </div>
        <a
            href="{{ route('admin.reports.export', array_filter(['period' => $period, 'operator' => $vesselFilter])) }}"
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
            <h2>Trip completion rate</h2>
            <p class="subtitle">Completed crossings vs. total scheduled trips for {{ $reportData['range_label'] }}.</p>
        </div>
        <form method="GET" action="{{ route('admin.reports') }}" class="inline-action-form">
            <input type="hidden" name="period" value="{{ $period }}">
            <select name="operator" class="input-select small-select" aria-label="Filter by operator" onchange="this.form.submit()">
                <option value="">All operators</option>
                @foreach($reportData['operators_list'] as $op)
                    <option value="{{ $op['lantsa'] }}" @selected($vesselFilter === $op['lantsa'])>{{ $op['business'] }} ({{ $op['lantsa'] }})</option>
                @endforeach
            </select>
        </form>
    </div>

    <div class="progress" role="progressbar" aria-valuenow="{{ $reportData['completion_pct'] }}" aria-valuemin="0" aria-valuemax="100">
        <span style="width: {{ $reportData['completion_pct'] }}%;"></span>
    </div>
    <div class="progress-text">
        <strong>{{ $reportData['completion_pct'] }}% completed ({{ $reportData['completed_trips'] }} of {{ $reportData['total_trips'] }})</strong>
        <span>{{ $reportData['checked_in_passengers'] }} passengers checked in · {{ $reportData['cargo_items'] }} cargo items</span>
    </div>
</section>

<section class="box">
    <div class="box-head">
        <div>
            <h2>Operations &amp; revenue by operator</h2>
            <p class="subtitle">{{ $reportData['period_label'] }} breakdown per operator and vessel.</p>
        </div>
    </div>

    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>Operator</th>
                    <th>Vessel</th>
                    <th>Trips (Done / Total)</th>
                    <th>Passengers</th>
                    <th>Passenger revenue</th>
                    <th>Cargo items</th>
                    <th>Cargo freight</th>
                    <th>Gross revenue</th>
                </tr>
            </thead>
            <tbody>
                @forelse($reportData['operator_rows'] as $row)
                    <tr>
                        <td><strong>{{ $row['operator'] }}</strong></td>
                        <td>{{ $row['lantsa'] }}</td>
                        <td>{{ $row['completed_trips'] }} / {{ $row['total_trips'] }}</td>
                        <td>{{ $row['passengers'] }}</td>
                        <td>₱{{ number_format($row['passenger_revenue']) }}</td>
                        <td>{{ $row['cargo_items'] }}</td>
                        <td>₱{{ number_format($row['cargo_revenue']) }}</td>
                        <td><strong>₱{{ number_format($row['gross_revenue']) }}</strong></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="muted">No operator activity recorded for this period.</td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="2">TOTAL ({{ count($reportData['operator_rows']) }} OPERATORS)</td>
                    <td>{{ $reportData['completed_trips'] }} / {{ $reportData['total_trips'] }}</td>
                    <td>{{ $reportData['total_passengers'] }}</td>
                    <td>₱{{ number_format($reportData['passenger_revenue']) }}</td>
                    <td>{{ $reportData['cargo_items'] }}</td>
                    <td>₱{{ number_format($reportData['cargo_revenue']) }}</td>
                    <td>₱{{ number_format($reportData['gross_revenue']) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>

<section class="box">
    <div class="box-head">
        <div>
            <h2>Route activity &amp; revenue</h2>
            <p class="subtitle">{{ $reportData['period_label'] }} performance across active routes.</p>
        </div>
    </div>

    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>Route</th>
                    <th>Completed trips</th>
                    <th>Passengers</th>
                    <th>Passenger revenue</th>
                    <th>Cargo items</th>
                    <th>Cargo freight</th>
                    <th>Gross revenue</th>
                </tr>
            </thead>
            <tbody>
                @forelse($reportData['route_rows'] as $row)
                    <tr>
                        <td><strong>{{ $row['route'] }}</strong></td>
                        <td>{{ $row['completed_trips'] }}</td>
                        <td>{{ $row['passengers'] }}</td>
                        <td>₱{{ number_format($row['passenger_revenue']) }}</td>
                        <td>{{ $row['cargo_items'] }}</td>
                        <td>₱{{ number_format($row['cargo_revenue']) }}</td>
                        <td><strong>₱{{ number_format($row['gross_revenue']) }}</strong></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="muted">No route activity recorded for this period.</td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <td>TOTAL</td>
                    <td>{{ $reportData['completed_trips'] }}</td>
                    <td>{{ $reportData['total_passengers'] }}</td>
                    <td>₱{{ number_format($reportData['passenger_revenue']) }}</td>
                    <td>{{ $reportData['cargo_items'] }}</td>
                    <td>₱{{ number_format($reportData['cargo_revenue']) }}</td>
                    <td>₱{{ number_format($reportData['gross_revenue']) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>
@endsection
