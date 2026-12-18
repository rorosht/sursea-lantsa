@extends('layouts.panel')

@section('title', 'Operations Reports & Revenue - SURSEA')
@section('crumb', 'Operations Reports & Revenue')

@section('content')
<div class="page-head">
    <div>
        <p class="eyebrow">OPERATOR OVERVIEW</p>
        <h1>Operations Reports &amp; Revenue</h1>
        <p class="subtitle">{{ $breakdown['period_label'] }} gross revenue, passenger fare collections, cargo freight, trips, and transaction logs for {{ $vesselName }}@if(!empty($businessName)) ({{ $businessName }})@endif ({{ $breakdown['range_label'] }}).</p>
    </div>

    <div class="head-filters">
        <div class="period-tabs" role="tablist" aria-label="Report period">
            @foreach(['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $key => $label)
                <a
                    href="{{ route('operator.module', array_filter(['module' => 'reports', 'period' => $key, 'date' => $dateFilter ?? '', 'trip' => $tripFilter ?? ''])) }}"
                    @class(['period-tab', 'active' => $period === $key])
                >{{ $label }}</a>
            @endforeach
        </div>
        <form method="GET" action="{{ route('operator.module', 'reports') }}" class="inline-action-form">
            <input type="hidden" name="period" value="{{ $period }}">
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
        <form method="GET" action="{{ route('operator.module', 'reports') }}" class="inline-action-form">
            <input type="hidden" name="period" value="{{ $period }}">
            <input type="hidden" name="date" value="{{ $dateFilter ?? date('Y-m-d') }}">
            <select name="trip" class="input-select small-select" aria-label="Filter by trip" onchange="this.form.submit()">
                <option value="">All trips</option>
                @foreach($breakdown['trips_list'] ?? [] as $tr)
                    <option value="{{ $tr['code'] }}" @selected(($tripFilter ?? '') === $tr['code'])>{{ $tr['code'] }} · {{ $tr['route'] }} ({{ $tr['departure'] }}@if(!empty($tr['date'])) · {{ $tr['date'] }}@endif)</option>
                @endforeach
            </select>
        </form>
        <a href="{{ route('operator.reports.export', array_filter(['period' => $period, 'date' => $dateFilter ?? '', 'trip' => $tripFilter ?? ''])) }}" class="btn btn-blue">
            Export {{ strtolower($breakdown['period_label']) }} CSV @include('partials.icon', ['name' => 'download'])
        </a>
    </div>
</div>

<div class="stat-grid cols-3">
    <div class="stat-card tone-teal">
        <div class="stat-top">
            <p class="stat-label">Total gross revenue</p>
            @include('partials.icon', ['name' => 'chart'])
        </div>
        <p class="stat-number">₱{{ number_format($breakdown['gross_revenue']) }}</p>
        <p class="stat-note">Passenger fares + cargo freight ({{ strtolower($breakdown['period_label']) }})</p>
    </div>
    <div class="stat-card tone-green">
        <div class="stat-top">
            <p class="stat-label">Passengers revenue</p>
            @include('partials.icon', ['name' => 'users'])
        </div>
        <p class="stat-number">₱{{ number_format($breakdown['passenger_revenue']) }}</p>
        <p class="stat-note"><strong>{{ $breakdown['total_passengers'] }} total passengers</strong> · ₱150 / seat</p>
    </div>
    <div class="stat-card tone-blue">
        <div class="stat-top">
            <p class="stat-label">Total cargo freight</p>
            @include('partials.icon', ['name' => 'box'])
        </div>
        <p class="stat-number">₱{{ number_format($breakdown['cargo_revenue']) }}</p>
        <p class="stat-note"><strong>{{ $breakdown['total_cargo_items'] }} / {{ $breakdown['total_cargo_capacity'] }} items capacity</strong></p>
    </div>
</div>

{{-- Trips & Revenue Table --}}
<section class="box">
    <div class="box-head">
        <div>
            <h2>Trips &amp; route revenue</h2>
            <p class="subtitle">Scheduled crossings, passenger occupancy, cargo volume, and gross revenue per trip ({{ $breakdown['range_label'] }}).</p>
        </div>
        <form method="GET" action="{{ route('operator.module', 'reports') }}">
            <input type="hidden" name="date" value="{{ $dateFilter ?? date('Y-m-d') }}">
            @if(!empty($tripFilter))
                <input type="hidden" name="trip" value="{{ $tripFilter }}">
            @endif
            <select name="period" class="input-select small-select" aria-label="Filter period" onchange="this.form.submit()">
                <option value="daily" @selected($period === 'daily')>Daily · {{ $vesselName }}</option>
                <option value="weekly" @selected($period === 'weekly')>Weekly · {{ $vesselName }}</option>
                <option value="monthly" @selected($period === 'monthly')>Monthly · {{ $vesselName }}</option>
            </select>
        </form>
    </div>

    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>Trip ID</th>
                    <th>Date</th>
                    <th>Vessel / Business</th>
                    <th>Departure &amp; Arrival</th>
                    <th>Route</th>
                    <th>Passengers</th>
                    <th>Passenger revenue</th>
                    <th>Cargo items</th>
                    <th>Cargo freight</th>
                    <th>Trip gross</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($breakdown['trip_rows'] as $t)
                    <tr>
                        <td class="nowrap"><strong>{{ $t['code'] ?? '—' }}</strong></td>
                        <td class="nowrap">{{ $t['date'] ?? $breakdown['range_label'] }}</td>
                        <td>
                            <strong>{{ $t['lantsa'] ?? $vesselName }}</strong>
                            @if(!empty($t['operator']) || !empty($businessName))
                                <br><small class="muted">{{ $t['operator'] ?: $businessName }}</small>
                            @endif
                        </td>
                        <td class="nowrap">
                            <strong>Dep: {{ $t['departure'] }}</strong>
                            @if(!empty($t['arrival']) && $t['arrival'] !== '—')
                                <br><small class="muted">Arr: {{ $t['arrival'] }}</small>
                            @endif
                        </td>
                        <td><strong>{{ $t['route'] }}</strong></td>
                        <td class="nowrap">{{ $t['passengers'] }} / {{ $t['capacity'] }}</td>
                        <td class="nowrap">₱{{ number_format($t['passenger_revenue']) }}</td>
                        <td class="nowrap">{{ $t['cargo_items'] }} / {{ $t['cargo_capacity'] ?? 50 }}</td>
                        <td class="nowrap">₱{{ number_format($t['cargo_revenue']) }}</td>
                        <td class="nowrap"><strong>₱{{ number_format($t['gross_revenue']) }}</strong></td>
                        <td>
                            <span class="badge {{ \App\Http\Controllers\Controller::badge($t['status']) }}">{{ $t['status'] }}</span>
                            @if(!empty($t['arrived_at']))
                                <br><small class="muted">{{ $t['arrived_at'] }}</small>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="muted">No trips recorded for this period.</td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="5">TOTAL ({{ count($breakdown['trip_rows']) }} TRIPS)</td>
                    <td class="nowrap">{{ $breakdown['total_passengers'] }} / {{ $breakdown['total_seat_capacity'] }} seats</td>
                    <td class="nowrap">₱{{ number_format($breakdown['passenger_revenue']) }}</td>
                    <td class="nowrap">{{ $breakdown['total_cargo_items'] }} / {{ $breakdown['total_cargo_capacity'] }} items</td>
                    <td class="nowrap">₱{{ number_format($breakdown['cargo_revenue']) }}</td>
                    <td class="nowrap">₱{{ number_format($breakdown['gross_revenue']) }}</td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>

{{-- Transactions List Table --}}
<section class="box">
    <div class="box-head">
        <div>
            <h2>Transactions list</h2>
            <p class="subtitle">Recorded passenger seat bookings and cargo freight collections for {{ $vesselName }} ({{ $breakdown['range_label'] }}).</p>
        </div>
    </div>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" placeholder="Search reference, customer name, or route">
        <select id="tableStatus" class="input-select">
            <option value="">All types &amp; statuses</option>
            <option value="Passenger Seat">Passenger Seat</option>
            <option value="Cargo Freight">Cargo Freight</option>
            <option value="Checked in">Checked in</option>
            <option value="Reserved">Reserved</option>
            <option value="Delivered">Delivered</option>
        </select>
        <a href="{{ route('operator.reports.export', array_filter(['period' => $period, 'date' => $dateFilter ?? '', 'trip' => $tripFilter ?? ''])) }}" class="input-select export-link">Export CSV</a>
    </div>

    <div class="table-wrap">
        <table class="data manifest-table" id="filterTable">
            <thead>
                <tr>
                    <th>Ref ID</th>
                    <th>Date &amp; Schedule</th>
                    <th>Type</th>
                    <th>Vessel / Business</th>
                    <th>Customer / Sender</th>
                    <th>Route</th>
                    <th>Details</th>
                    <th>Amount</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach($manifests as $m)
                    <tr>
                        <td class="nowrap">
                            <strong>{{ $m['ref'] }}</strong>
                            @if(!empty($m['trip_code']))
                                <br><small class="muted">{{ $m['trip_code'] }}</small>
                            @endif
                        </td>
                        <td class="nowrap">
                            <strong>{{ $m['date'] ?? $breakdown['range_label'] }}</strong>
                            @if(!empty($m['departure']) || !empty($m['arrival']))
                                <br><small class="muted">Dep: {{ $m['departure'] ?? '—' }}@if(!empty($m['arrival'])) · Arr: {{ $m['arrival'] }}@endif</small>
                            @endif
                        </td>
                        <td class="nowrap"><span class="badge blue">Passenger Seat</span></td>
                        <td class="manifest-party-cell">
                            <strong>{{ $m['lantsa'] ?? $vesselName }}</strong>
                            @if(!empty($m['business']) || !empty($businessName))
                                <small class="muted">{{ $m['business'] ?: $businessName }}</small>
                            @endif
                        </td>
                        <td class="manifest-party-cell">
                            <strong>{{ $m['name'] }}</strong>
                            <small class="muted">{{ $m['contact'] }}</small>
                        </td>
                        <td class="manifest-route-cell">{{ $m['route'] }}</td>
                        <td class="manifest-cargo-cell">
                            <small class="muted" style="display: block; margin-bottom: 4px;">{{ $m['passengers'] }} {{ (int) $m['passengers'] === 1 ? 'passenger' : 'passengers' }}@if(!empty($m['seat_number'])) · Seat {{ $m['seat_number'] }}@endif</small>
                            @include('partials.cargo-chips', ['raw' => ($m['cargo_desc'] ?? '') === 'No cargo' ? '' : ($m['cargo_desc'] ?? ''), 'qty' => 0])
                        </td>
                        <td class="nowrap"><strong>₱{{ number_format((float) $m['total']) }}</strong></td>
                        <td class="nowrap"><span class="badge {{ \App\Http\Controllers\Controller::badge($m['status']) }}">{{ $m['status'] }}</span></td>
                    </tr>
                @endforeach
                @foreach($cargos as $c)
                    <tr>
                        <td class="nowrap">
                            <strong>{{ $c['ref'] }}</strong>
                            @if(!empty($c['trip_code']))
                                <br><small class="muted">{{ $c['trip_code'] }}</small>
                            @endif
                        </td>
                        <td class="nowrap">
                            <strong>{{ $c['date'] ?? $breakdown['range_label'] }}</strong>
                            @if(!empty($c['departure']) || !empty($c['arrival']))
                                <br><small class="muted">Dep: {{ $c['departure'] ?? '—' }}@if(!empty($c['arrival'])) · Arr: {{ $c['arrival'] }}@endif</small>
                            @endif
                        </td>
                        <td class="nowrap"><span class="badge amber">Cargo Freight</span></td>
                        <td class="manifest-party-cell">
                            <strong>{{ $c['lantsa'] ?? $vesselName }}</strong>
                            @if(!empty($c['business']) || !empty($businessName))
                                <small class="muted">{{ $c['business'] ?: $businessName }}</small>
                            @endif
                        </td>
                        <td class="manifest-party-cell">
                            <strong>{{ $c['sender'] }} → {{ $c['receiver'] }}</strong>
                            <small class="muted">{{ $c['sender_contact'] }}</small>
                        </td>
                        <td class="manifest-route-cell">{{ $c['route'] }}</td>
                        <td class="manifest-cargo-cell">
                            <small class="muted" style="display: block; margin-bottom: 4px;">{{ $c['qty'] }} {{ (int) $c['qty'] === 1 ? 'item' : 'items' }}</small>
                            @include('partials.cargo-chips', ['raw' => $c['items'] ?? '', 'qty' => $c['qty'] ?? 0])
                        </td>
                        <td class="nowrap"><strong>₱{{ number_format((float) ($c['fee'] ?? ($c['qty'] * 25))) }}</strong></td>
                        <td class="nowrap"><span class="badge {{ \App\Http\Controllers\Controller::badge($c['status']) }}">{{ $c['status'] }}</span></td>
                    </tr>
                @endforeach
                @if(empty($manifests) && empty($cargos))
                    <tr>
                        <td colspan="9" class="muted">No transactions recorded for this period.</td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>
</section>
@endsection
