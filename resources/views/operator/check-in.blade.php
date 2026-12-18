@extends('layouts.panel')

@section('title', 'Passenger Check-in - Operator Portal')
@section('crumb', 'Check-in')

@section('content')
<div class="page-head">
    <div>
        <p class="eyebrow">OPERATOR OVERVIEW</p>
        <h1>Passenger &amp; ticket check-in</h1>
        <p class="subtitle">Scan QR tickets for Passengers, Waiting List Passengers, and Cargo before boarding {{ session('user.lantsa', 'your vessel') }}@if(session('user.business')) ({{ session('user.business') }})@endif.</p>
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

@php
    $checkedInCount = count(array_filter($manifests, fn ($m) => ($m['status'] ?? '') === 'Checked in'));
    $pendingCheckinCount = count(array_filter($manifests, fn ($m) => ! in_array($m['status'] ?? '', ['Checked in', 'Cancelled'], true)));
@endphp

<div class="stat-grid cols-3">
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Checked in</p>
            @include('partials.icon', ['name' => 'check-square'])
        </div>
        <p class="stat-number">{{ $checkedInCount }}</p>
        <p class="stat-note">Passengers today</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Waiting to check in</p>
            @include('partials.icon', ['name' => 'ticket'])
        </div>
        <p class="stat-number">{{ $pendingCheckinCount }}</p>
        <p class="stat-note">Reserved &amp; waitlist tickets</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Next departure</p>
            @include('partials.icon', ['name' => 'clock'])
        </div>
        <p class="stat-number small">{{ $nextTrip['departure'] ?? 'None' }}</p>
        <p class="stat-note">{{ $nextTrip['route'] ?? 'No scheduled trips' }}</p>
    </div>
</div>

@include('partials.qr-scanner-box', [
    'verifyAction' => route('operator.checkin.verify'),
    'lookupUrl' => route('operator.checkin.lookup'),
    'scannerTitle' => 'QR Ticket Scanner (Passengers, Waiting List & Cargo)',
    'scannerSubtitle' => 'Scan or upload a QR ticket for reserved passengers, waiting list passengers, or cargo shipments to verify and check in.'
])

<section class="box">
    <h2>Reservations to verify</h2>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" placeholder="Search reference code or passenger">
        <form method="GET" action="{{ route('operator.module', 'check-in') }}" class="inline-action-form">
            <select name="trip" class="input-select" aria-label="Filter by trip schedule" onchange="this.form.submit()">
                <option value="">All trip schedules</option>
                @foreach($tripSchedules ?? [] as $ts)
                    <option value="{{ $ts['id'] }}" @selected(($selectedTrip ?? '') === $ts['id'])>{{ $ts['id'] }} · {{ $ts['route'] }} ({{ $ts['departure'] }})</option>
                @endforeach
            </select>
        </form>
        <select id="tableStatus" class="input-select">
            <option value="">All statuses</option>
            <option value="Checked in">Checked in</option>
            <option value="Reserved">Reserved</option>
            <option value="Waiting">Waiting</option>
            <option value="Moved to seat">Moved to seat</option>
            <option value="Cancelled">Cancelled</option>
        </select>
        <a href="{{ route('operator.module', 'manifest') }}" class="input-select export-link">Full manifest</a>
    </div>

    <div class="table-wrap">
        <table class="data manifest-table" id="filterTable">
            <thead>
                <tr>
                    <th>Position</th>
                    <th>Reference</th>
                    <th>Passenger</th>
                    <th>Vessel / Business</th>
                    <th>Route &amp; Schedule</th>
                    <th class="manifest-num-cell">Passengers</th>
                    <th>Amount</th>
                    <th>Seat #</th>
                    <th>Cargo</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($manifests as $row)
                    @php
                        $rowSeatMap = $seatMaps[$row['trip_code'] ?? ''] ?? null;
                        $availableSeats = $rowSeatMap['available'] ?? [];
                    @endphp
                    <tr>
                        <td class="nowrap"><strong>{{ ($row['position'] ?? '—') === '—' ? '—' : '#'.$row['position'] }}</strong></td>
                        <td class="manifest-ref-cell"><strong>{{ $row['ref'] }}</strong></td>
                        <td class="manifest-party-cell">
                            <strong>{{ $row['name'] }}</strong>
                            <small class="muted">{{ $row['contact'] }}</small>
                        </td>
                        <td class="manifest-party-cell">
                            <strong>{{ $row['lantsa'] ?: session('user.lantsa', '—') }}</strong>
                            <small class="muted">{{ $row['business'] ?: session('user.business', '') }}</small>
                        </td>
                        <td class="manifest-route-cell">
                            <strong>{{ $row['route'] }}</strong>
                            @if(!empty($row['departure']) || !empty($row['arrival']) || !empty($row['date']))
                                <br><small class="muted">Dep: {{ $row['departure'] ?? '—' }}@if(!empty($row['arrival'])) · Arr: {{ $row['arrival'] }}@endif @if(!empty($row['date'])) · {{ $row['date'] }}@endif</small>
                            @endif
                        </td>
                        <td class="manifest-num-cell"><strong>{{ $row['passengers'] }}</strong></td>
                        <td class="nowrap"><strong>₱{{ number_format((float) ($row['total'] ?? 0)) }}</strong></td>
                        <td class="nowrap">
                            @if($row['status'] !== 'Cancelled' && !empty($row['seat_number']))
                                <span class="badge teal">{{ $row['seat_number'] }}</span>
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                        <td class="manifest-cargo-cell">
                            @include('partials.cargo-chips', ['raw' => $row['cargo_desc'] ?? '', 'qty' => $row['cargo_qty'] ?? 0])
                        </td>
                        <td class="manifest-status-cell">
                            <span class="badge {{ \App\Http\Controllers\Controller::badge($row['status']) }}" data-status-badge>{{ $row['status'] }}</span>
                        </td>
                        <td class="manifest-action-cell">
                            <div class="action-group">
                                @if(! in_array($row['status'], ['Checked in', 'Cancelled'], true))
                                    <form method="POST" action="{{ route('operator.checkin.verify') }}">
                                        @csrf
                                        <input type="hidden" name="ref" value="{{ $row['ref'] }}">
                                        <input type="hidden" name="ticket_type" value="passenger">
                                        <button type="submit" class="btn btn-blue btn-sm">Check in</button>
                                    </form>
                                @endif

                                <button
                                    type="button"
                                    class="btn btn-outline btn-sm"
                                    data-preview-ticket="passenger"
                                    data-ref="{{ $row['ref'] }}"
                                    data-name="{{ $row['name'] }}"
                                    data-passengers="{{ $row['passengers'] }}"
                                    data-seat="{{ $row['seat_number'] ?? '' }}"
                                    data-cargo="{{ $row['cargo_qty'] }}"
                                    data-route="{{ $row['route'] }}, {{ $row['date'] }}, Dep: {{ $row['departure'] }}@if(!empty($row['arrival'])), Arr: {{ $row['arrival'] }}@endif"
                                    data-lantsa="{{ $row['lantsa'] }}"
                                    data-contact="{{ $row['contact'] }}"
                                    data-total="{{ $row['total'] }}"
                                    data-status="{{ $row['status'] }}"
                                >Ticket</button>

                                <form method="POST" action="{{ route('operator.checkin.delete', $row['ref']) }}" onsubmit="return confirm('Delete this reservation check-in record?');">
                                    @csrf
                                    <button type="submit" class="btn btn-danger-outline btn-sm" title="Delete reservation">
                                        @include('partials.icon', ['name' => 'trash']) Delete
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="muted">No reservations to verify yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="table-note">Showing {{ count($manifests) }} reservations</p>
</section>

@include('partials.panel-ticket-modal')
@endsection
