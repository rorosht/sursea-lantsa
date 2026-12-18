@extends('layouts.panel')

@section('title', 'Waiting List - Operator Portal')
@section('crumb', 'Waiting List')

@section('content')
@php
    $waitingCount = count(array_filter($waitlist, fn ($w) => $w['status'] === 'Waiting'));
    $movedCount = count(array_filter($waitlist, fn ($w) => $w['status'] === 'Moved to seat'));
@endphp

<div class="page-head">
    <div>
        <p class="eyebrow">OPERATOR OVERVIEW</p>
        <h1>Waiting list</h1>
        <p class="subtitle">Passengers waiting for a seat on a full trip for {{ session('user.lantsa', 'your vessel') }}@if(session('user.business')) ({{ session('user.business') }})@endif.</p>
    </div>
    <div class="lantsa-select">
        @include('partials.icon', ['name' => 'ship'])
        <div>
            <small>VESSEL &amp; BUSINESS</small>
            <strong>{{ session('user.lantsa', 'Assigned Vessel') }}</strong>
            @if(session('user.business'))
                <small style="display:block;text-transform:none;letter-spacing:0;color:var(--muted);">{{ session('user.business') }}</small>
            @endif
        </div>
    </div>
</div>

<div class="stat-grid cols-3">
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">In queue</p>
            @include('partials.icon', ['name' => 'waiting'])
        </div>
        <p class="stat-number">{{ $waitingCount }}</p>
        <p class="stat-note">Passengers waiting</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Moved to seat</p>
            @include('partials.icon', ['name' => 'check-square'])
        </div>
        <p class="stat-number">{{ $movedCount }}</p>
        <p class="stat-note">Seat became available</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Full trips</p>
            @include('partials.icon', ['name' => 'ship'])
        </div>
        <p class="stat-number">{{ $fullTripsCount }}</p>
        <p class="stat-note">With an active waiting list</p>
    </div>
</div>

<section class="box">
    <h2>Waiting passengers</h2>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" placeholder="Search passenger, reference code, or route">
        <form method="GET" action="{{ route('operator.module', 'waiting-list') }}" class="inline-action-form">
            <select name="trip" class="input-select" aria-label="Filter by trip schedule" onchange="this.form.submit()">
                <option value="">All trip schedules</option>
                @foreach($tripSchedules ?? [] as $ts)
                    <option value="{{ $ts['id'] }}" @selected(($selectedTrip ?? '') === $ts['id'])>{{ $ts['id'] }} · {{ $ts['route'] }} ({{ $ts['departure'] }})</option>
                @endforeach
            </select>
        </form>
        <select id="tableStatus" class="input-select">
            <option value="">All statuses</option>
            <option value="Waiting">Waiting</option>
            <option value="Moved to seat">Moved to seat</option>
            <option value="Checked in">Checked in</option>
            <option value="Cancelled">Cancelled</option>
        </select>
        <a href="{{ route('operator.module', 'manifest') }}" class="input-select export-link">Open manifest</a>
    </div>

    <div class="table-wrap">
        <table class="data manifest-table" id="filterTable">
            <thead>
                <tr>
                    <th>Position</th>
                    <th>Passenger</th>
                    <th>Vessel / Business</th>
                    <th>Route</th>
                    <th>Departure &amp; Arrival</th>
                    <th class="manifest-num-cell">Passengers</th>
                    <th>Amount</th>
                    <th>Seat #</th>
                    <th>Cargo</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($waitlist as $row)
                    @php
                        $rowSeatMap = $seatMaps[$row['trip_code'] ?? ''] ?? null;
                        $availableSeats = $rowSeatMap['available'] ?? [];
                    @endphp
                    <tr>
                        <td class="nowrap"><strong>{{ ($row['position'] ?? '—') === '—' ? '—' : '#'.$row['position'] }}</strong></td>
                        <td class="manifest-party-cell">
                            <strong>{{ $row['name'] }}</strong>
                            <small class="muted">Ref {{ $row['ref'] }} · {{ $row['contact'] }}</small>
                        </td>
                        <td class="manifest-party-cell">
                            <strong>{{ $row['lantsa'] ?: session('user.lantsa', '—') }}</strong>
                            <small class="muted">{{ $row['business'] ?: session('user.business', '') }}</small>
                        </td>
                        <td class="manifest-route-cell">{{ $row['route'] }}</td>
                        <td class="nowrap">
                            <strong>Port date: {{ $row['date'] ?? 'Today' }}</strong>
                            <br>
                            <small class="muted">Dep: {{ $row['departure'] ?? '—' }}@if(!empty($row['arrival'])) · Arr: {{ $row['arrival'] }}@endif</small>
                        </td>
                        <td class="manifest-num-cell"><strong>{{ $row['passengers'] }}</strong></td>
                        <td class="nowrap"><strong>₱{{ number_format((float) ($row['total'] ?? 0)) }}</strong></td>
                        <td class="nowrap">
                            @if($row['status'] !== 'Cancelled')
                                <form method="POST" action="{{ route('operator.seats.assign') }}" class="inline-action-form">
                                    @csrf
                                    <input type="hidden" name="ref" value="{{ $row['ref'] }}">
                                    <select name="seat_number" class="input-select compact-select seat-select" aria-label="Assign seat" onchange="this.form.submit()">
                                        <option value="">None</option>
                                        @if(!empty($row['seat_number']))
                                            <option value="{{ $row['seat_number'] }}" selected>{{ $row['seat_number'] }}</option>
                                        @endif
                                        @foreach($availableSeats as $seatOpt)
                                            <option value="{{ $seatOpt }}">{{ $seatOpt }}</option>
                                        @endforeach
                                    </select>
                                </form>
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                        <td class="manifest-cargo-cell">
                            @include('partials.cargo-chips', ['raw' => $row['cargo_desc'] ?? '', 'qty' => $row['cargo_qty'] ?? 0])
                        </td>
                        <td class="nowrap">
                            <span class="badge {{ \App\Http\Controllers\Controller::badge($row['status']) }}">{{ $row['status'] }}</span>
                        </td>
                        <td>
                            <div class="action-group">
                                @if($row['status'] === 'Waiting')
                                    <form method="POST" action="{{ route('operator.waitlist.promote', $row['ref']) }}">
                                        @csrf
                                        @if(!empty($row['seat_number']))
                                            <input type="hidden" name="seat_number" value="{{ $row['seat_number'] }}">
                                        @endif
                                        <button type="submit" class="btn btn-blue btn-sm">Move to seat</button>
                                    </form>
                                @elseif($row['status'] === 'Moved to seat')
                                    <span class="muted">Seat assigned</span>
                                @elseif($row['status'] === 'Checked in')
                                    <span class="muted">Checked in</span>
                                @elseif($row['status'] === 'Cancelled')
                                    <span class="muted">Cancelled</span>
                                @else
                                    <span class="muted">{{ $row['status'] }}</span>
                                @endif

                                @if($row['status'] !== 'Waiting')
                                    <form method="POST" action="{{ route('operator.waitlist.delete', $row['ref']) }}" onsubmit="return confirm('Remove this waiting list entry?');">
                                        @csrf
                                        <button type="submit" class="btn btn-danger-outline btn-sm" title="Delete waiting list entry">
                                            @include('partials.icon', ['name' => 'trash']) Delete
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="muted">No passengers on the waiting list.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="table-note">Showing {{ count($waitlist) }} passengers</p>
</section>
@endsection
