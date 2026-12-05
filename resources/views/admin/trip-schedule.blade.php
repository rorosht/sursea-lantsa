@extends('layouts.panel')

@section('title', 'Trip Schedule - SURSEA')
@section('crumb', 'Trip Schedule')

@section('content')
@php
    $completedCount = count(array_filter($trips, fn ($t) => $t['status'] === 'Completed'));
    $activeCount = count(array_filter($trips, fn ($t) => in_array($t['status'], ['Boarding', 'On Going'])));
    $scheduledCount = count(array_filter($trips, fn ($t) => ! in_array($t['status'], ['Completed', 'Cancelled', 'Boarding', 'On Going', 'Not Available'])));
    $activeLantsas = array_values(array_filter($lantsas, fn ($v) => ($v['status'] ?? '') !== 'Suspended'));
@endphp

<div class="page-head">
    <div>
        <p class="eyebrow">ADMIN MANAGEMENT</p>
        <h1>Trip schedule</h1>
        <p class="subtitle">Manage scheduled crossings, seat capacity, and departure status across all operators.</p>
    </div>

    <div class="head-filters">
        <button type="button" class="btn btn-blue" data-toggle-box="addTripBox">
            @include('partials.icon', ['name' => 'plus']) Schedule crossing
        </button>
        <a href="{{ route('admin.trips.export') }}" class="btn btn-outline">
            Export schedule @include('partials.icon', ['name' => 'download'])
        </a>
    </div>
</div>

<div class="stat-grid cols-4">
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Trips today</p>
            @include('partials.icon', ['name' => 'calendar'])
        </div>
        <p class="stat-number">{{ count($trips) }}</p>
        <p class="stat-note">Scheduled crossings</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Completed</p>
            @include('partials.icon', ['name' => 'check-square'])
        </div>
        <p class="stat-number">{{ $completedCount }}</p>
        <p class="stat-note">Already arrived at port</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Boarding &amp; active</p>
            @include('partials.icon', ['name' => 'ship'])
        </div>
        <p class="stat-number">{{ $activeCount }}</p>
        <p class="stat-note">Boarding or in transit</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Remaining</p>
            @include('partials.icon', ['name' => 'clock'])
        </div>
        <p class="stat-number">{{ $scheduledCount }}</p>
        <p class="stat-note">Still to depart today</p>
    </div>
</div>

{{-- Add new trip schedule form box (toggled by button) --}}
<section class="box {{ $errors->any() ? '' : 'hidden' }}" id="addTripBox">
    <div class="box-head">
        <div>
            <h2>Schedule a new crossing</h2>
            <p class="subtitle">Assign a registered lantsa, route, departure time, and seat capacity.</p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="addTripBox">Close</button>
    </div>

    <form method="POST" action="{{ route('admin.trips.store') }}">
        @csrf
        <div class="form-two">
            <div class="form-field">
                <label for="lantsa">Assigned lantsa</label>
                <select id="lantsa" name="lantsa" class="input-select" style="width: 100%;" required @disabled(count($activeLantsas) === 0)>
                    @forelse($activeLantsas as $v)
                        @php $lantsaVal = $v['lantsa'].'|'.$v['operator'].'|'.$v['seats']; @endphp
                        <option value="{{ $lantsaVal }}" @selected(old('lantsa') === $lantsaVal)>{{ $v['lantsa'] }} ({{ $v['operator'] }} · {{ $v['seats'] }} seats)</option>
                    @empty
                        <option value="">No approved vessels or routes yet</option>
                    @endforelse
                </select>
            </div>
            <div class="form-field">
                <label for="route">Approved crossing route</label>
                <select id="route" name="route" class="input-select" style="width: 100%;" required @disabled(count($activeLantsas) === 0)>
                    @php
                        $seenAdminRoutes = [];
                    @endphp
                    @forelse($activeLantsas as $v)
                        @php
                            $routeOptionValue = $v['route'].'|'.$v['port'];
                        @endphp
                        @if(! in_array($routeOptionValue, $seenAdminRoutes, true))
                            @php $seenAdminRoutes[] = $routeOptionValue; @endphp
                            <option value="{{ $routeOptionValue }}" @selected(old('route') === $routeOptionValue)>{{ $v['route'] }} ({{ $v['port'] }})</option>
                        @endif
                    @empty
                        <option value="">Approve a route in Lantsa &amp; Routes first</option>
                    @endforelse
                </select>
            </div>
        </div>

        <div class="form-two">
            <div class="form-field">
                <label for="departure">Departure time</label>
                <input type="text" id="departure" name="departure" placeholder="e.g. 02:30 PM" value="{{ old('departure', '02:30 PM') }}" required>
            </div>
            <div class="form-field">
                <label for="status">Initial trip status</label>
                <select id="status" name="status" class="input-select" style="width: 100%;" required>
                    <option value="Scheduled" @selected(old('status', 'Scheduled') === 'Scheduled')>Scheduled</option>
                    <option value="Boarding" @selected(old('status') === 'Boarding')>Boarding</option>
                    <option value="On Going" @selected(old('status') === 'On Going')>On Going</option>
                    <option value="Cargo Only" @selected(old('status') === 'Cargo Only')>Cargo Only</option>
                </select>
            </div>
        </div>

        <button type="submit" class="btn btn-blue" @disabled(count($activeLantsas) === 0)>Save trip schedule</button>
    </form>
</section>

<section class="box">
    <div class="box-head">
        <div>
            <h2>Today’s crossings</h2>
            <p class="subtitle">Monitor live seat availability, boarding progress, and departure status.</p>
        </div>
        <a href="{{ route('admin.module', 'passenger-manifest') }}" class="link-arrow">
            Open passenger manifest @include('partials.icon', ['name' => 'arrow-right'])
        </a>
    </div>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" placeholder="Search route, lantsa, operator, or departure time">
        <select id="tableStatus" class="input-select">
            <option value="">All statuses</option>
            <option value="Available">Available</option>
            <option value="Almost Full">Almost Full</option>
            <option value="Full">Full</option>
            <option value="Cargo Only">Cargo Only</option>
            <option value="Completed">Completed</option>
            <option value="On Going">On Going</option>
            <option value="Boarding">Boarding</option>
            <option value="Scheduled">Scheduled</option>
            <option value="Cancelled">Cancelled</option>
            <option value="Not Available">Not Available</option>
        </select>
        <a href="{{ route('admin.trips.export') }}" class="input-select export-link">Export list</a>
    </div>

    <div class="table-wrap">
        <table class="data" id="filterTable">
            <thead>
                <tr>
                    <th>Departure</th>
                    <th>Route</th>
                    <th>Lantsa &amp; operator</th>
                    <th>Seat capacity</th>
                    <th>Seats left</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($trips as $trip)
                    <tr>
                        <td>
                            <strong>{{ $trip['departure'] }}</strong>
                            <br>
                            <small class="muted">{{ $trip['date'] }}</small>
                        </td>
                        <td>
                            <strong>{{ $trip['route'] }}</strong>
                            <br>
                            <small class="muted">{{ $trip['port'] }}</small>
                        </td>
                        <td>
                            <strong>{{ $trip['lantsa'] }}</strong>
                            <br>
                            <small class="muted">{{ $trip['operator'] }}</small>
                        </td>
                        <td>
                            <strong>{{ $trip['reserved'] }} / {{ $trip['capacity'] }}</strong>
                            <br>
                            <small class="muted">{{ $trip['cargo_count'] }} cargo items</small>
                        </td>
                        <td>
                            <strong class="{{ $trip['seats_left'] === 'Full' ? 'warn-text' : '' }}">{{ $trip['seats_left'] }}</strong>
                        </td>
                        <td>
                            <span class="badge {{ \App\Http\Controllers\Controller::badge($trip['status']) }}">{{ $trip['status'] }}</span>
                        </td>
                        <td>
                            <form method="POST" action="{{ route('admin.trips.status', $trip['id']) }}" class="inline-action-form">
                                @csrf
                                <select name="status" class="input-select compact-select" aria-label="Change trip status" onchange="this.form.submit()">
                                    @foreach(['Available', 'Almost Full', 'Full', 'Cargo Only', 'Scheduled', 'Boarding', 'On Going', 'Completed', 'Cancelled', 'Not Available'] as $st)
                                        <option value="{{ $st }}" @selected($trip['status'] === $st)>{{ $st }}</option>
                                    @endforeach
                                </select>
                                <a href="{{ route('admin.module', 'passenger-manifest') }}?search={{ urlencode($trip['lantsa']) }}" class="btn btn-outline btn-sm">Manifest</a>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="muted">No trips scheduled yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="table-note">Showing {{ count($trips) }} trips</p>
</section>

@php
    $pct = count($trips) > 0 ? round(($completedCount / count($trips)) * 100, 1) : 0;
@endphp
<section class="box cream">
    <h2>Trip completion &amp; seat capacity monitoring</h2>
    <p class="subtitle">{{ $completedCount }} completed of {{ count($trips) }} scheduled crossings · Seat availability updates automatically as passengers reserve online</p>
    <div class="progress">
        <span style="width: {{ $pct }}%"></span>
    </div>
    <div class="progress-text">
        <strong>{{ $pct }}% completed</strong>
        <span>{{ max(0, count($trips) - $completedCount) }} trips remaining · Coast Guard monitored</span>
    </div>
</section>
@endsection

