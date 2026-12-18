@extends('layouts.panel')

@section('title', 'Passenger Manifest - Operator Portal')
@section('crumb', 'Passenger Manifest')

@section('content')
<div class="page-head">
    <div>
        <p class="eyebrow">OPERATOR OVERVIEW</p>
        <h1>Passenger manifest</h1>
        <p class="subtitle">The official passenger and baggage/cargo manifest of {{ session('user.lantsa', 'your vessel') }}@if(session('user.business')) ({{ session('user.business') }})@endif across today’s crossings.</p>
    </div>
    <div class="head-filters">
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
        <a href="{{ route('operator.manifest.export') }}" class="btn btn-blue">
            Export manifest @include('partials.icon', ['name' => 'download'])
        </a>
    </div>
</div>

@php
    $activeManifests = array_filter($manifests, fn ($m) => ($m['status'] ?? '') !== 'Cancelled');
    $totalPax = array_sum(array_column($activeManifests, 'passengers'));
    $checkedInPax = array_sum(array_map(fn ($m) => ($m['status'] ?? '') === 'Checked in' ? (int) ($m['passengers'] ?? 0) : 0, $activeManifests));
    $reservedPax = max(0, $totalPax - $checkedInPax);
@endphp
<div class="stat-grid cols-3">
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Passengers</p>
            @include('partials.icon', ['name' => 'users'])
        </div>
        <p class="stat-number">{{ $totalPax }}</p>
        <p class="stat-note">Across today’s trips</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Checked in</p>
            @include('partials.icon', ['name' => 'check-square'])
        </div>
        <p class="stat-number">{{ $checkedInPax }}</p>
        <p class="stat-note">Ready to board</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Reserved</p>
            @include('partials.icon', ['name' => 'ticket'])
        </div>
        <p class="stat-number">{{ $reservedPax }}</p>
        <p class="stat-note">Not yet checked in</p>
    </div>
</div>

<section class="box">
    <h2>Passenger list</h2>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" placeholder="Search passenger, contact, cargo, or reference code">
        <form method="GET" action="{{ route('operator.module', 'manifest') }}" class="inline-action-form">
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
        <a href="{{ route('operator.manifest.export') }}" class="input-select export-link">Export list</a>
    </div>

    <div class="table-wrap">
        <table class="data manifest-table" id="filterTable">
            <thead>
                <tr>
                    <th>Reference</th>
                    <th>Passenger</th>
                    <th>Vessel / Business</th>
                    <th>Route &amp; Schedule</th>
                    <th class="manifest-num-cell">Passengers</th>
                    <th>Amount</th>
                    <th>Cargo</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($manifests as $row)
                    <tr>
                        <td class="manifest-ref-cell">
                            <strong>{{ $row['ref'] }}</strong>
                            @if(!empty($row['seat_number']))
                                <br><span class="badge teal">Seat {{ $row['seat_number'] }}</span>
                            @endif
                        </td>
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
                        <td class="manifest-cargo-cell">
                            @include('partials.cargo-chips', ['raw' => $row['cargo_desc'] ?? '', 'qty' => $row['cargo_qty'] ?? 0])
                        </td>
                        <td class="manifest-status-cell">
                            <span class="badge {{ \App\Http\Controllers\Controller::badge($row['status']) }}" data-status-badge>{{ $row['status'] }}</span>
                        </td>
                        <td class="manifest-action-cell">
                            <div class="action-group">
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
                                >View ticket</button>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="muted">No passengers on the manifest yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="table-note">Showing {{ count($manifests) }} passengers</p>
</section>

@include('partials.panel-ticket-modal')
@endsection
