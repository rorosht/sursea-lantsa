@extends('layouts.panel')

@section('title', 'Trip Schedule - Operator Portal')
@section('crumb', 'Trip Schedule')

@section('content')
@php
    $vesselName = session('user.lantsa', 'Assigned Vessel');
    $approvedRoutes = $approvedRoutes ?? \App\Http\Controllers\Controller::operatorRoutes(true);
    $departedCount = count(array_filter($trips, fn ($t) => in_array($t['op_status'] ?? '', ['On Going', 'Completed', 'Boarding'])));
@endphp
<div class="page-head">
    <div>
        <p class="eyebrow">OPERATOR OVERVIEW</p>
        <h1>Trip schedule</h1>
        <p class="subtitle">Monitor and update today’s crossings, seat capacity, and trip availability for {{ $vesselName }}.</p>
    </div>

    <button type="button" class="btn btn-blue" data-toggle-box="opAddTripBox">
        @include('partials.icon', ['name' => 'plus']) Add trip
    </button>
</div>

<div class="stat-grid cols-3">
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
            <p class="stat-label">Departed / active</p>
            @include('partials.icon', ['name' => 'ship'])
        </div>
        <p class="stat-number">{{ $departedCount }}</p>
        <p class="stat-note">Already left the port</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Remaining</p>
            @include('partials.icon', ['name' => 'clock'])
        </div>
        <p class="stat-number">{{ max(0, count($trips) - $departedCount) }}</p>
        <p class="stat-note">Still to depart</p>
    </div>
</div>

{{-- Add Trip Form (with capacity and status) --}}
<section class="box {{ $errors->any() && old('_form') === 'op_add_trip' ? '' : 'hidden' }}" id="opAddTripBox">
    <div class="box-head">
        <div>
            <h2>Add crossing for {{ $vesselName }}</h2>
            <p class="subtitle">Schedule a departure on one of your administrator-approved routes with seat capacity and status.</p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="opAddTripBox">Close</button>
    </div>

    <form method="POST" action="{{ route('operator.trips.store') }}">
        @csrf
        <input type="hidden" name="_form" value="op_add_trip">
        <div class="form-two">
            <div class="form-field">
                <label for="route">Approved route</label>
                <select id="route" name="route" class="input-select" style="width: 100%;" required @disabled(count($approvedRoutes) === 0)>
                    @forelse($approvedRoutes as $approvedRoute)
                        @php $routeVal = $approvedRoute['route'].'|'.$approvedRoute['port']; @endphp
                        <option value="{{ $routeVal }}" @selected(old('route') === $routeVal)>
                            {{ $approvedRoute['route'] }} ({{ $approvedRoute['port'] }})
                        </option>
                    @empty
                        <option value="">No approved routes yet — request a route in My Vessel &amp; Routes first</option>
                    @endforelse
                </select>
                @if(count($approvedRoutes) === 0)
                    <small class="muted" style="display: block; margin-top: 6px;">
                        Need a route? <a href="{{ route('operator.module', 'vessel-routes') }}">Request route approval in My Vessel &amp; Routes</a>.
                    </small>
                @endif
            </div>
            <div class="form-field">
                <label for="departure">Departure time</label>
                <input type="text" id="departure" name="departure" value="{{ old('_form') === 'op_add_trip' ? old('departure', '04:30 PM') : '04:30 PM' }}" required>
            </div>
        </div>
        <div class="form-two">
            <div class="form-field">
                <label for="capacity">Seat capacity</label>
                <input type="number" id="capacity" name="capacity" min="0" max="200" value="{{ old('_form') === 'op_add_trip' ? old('capacity', session('user.seats', 40)) : session('user.seats', 40) }}" required>
            </div>
            <div class="form-field">
                <label for="status">Trip status</label>
                    <select id="status" name="status" class="input-select" style="width: 100%;" required>
                    @foreach(['Available', 'Almost Full', 'Full', 'Cargo Only', 'Boarding', 'On Going', 'Scheduled', 'Completed', 'Cancelled', 'Not Available'] as $st)
                        <option value="{{ $st }}" @selected((old('_form') === 'op_add_trip' ? old('status', 'Available') : 'Available') === $st)>{{ $st }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <button type="submit" class="btn btn-blue" @disabled(count($approvedRoutes) === 0)>Save crossing</button>
    </form>
</section>

{{-- Edit Trip Form --}}
<section class="box {{ $errors->any() && old('_form') === 'op_edit_trip' ? '' : 'hidden' }}" id="opEditTripBox">
    <div class="box-head">
        <div>
            <h2>Edit trip schedule</h2>
            <p class="subtitle">Update departure time, route, seat capacity, or status for this crossing.</p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="opEditTripBox">Close</button>
    </div>

    <form method="POST" action="{{ route('operator.trips.update') }}">
        @csrf
        <input type="hidden" name="_form" value="op_edit_trip">
        <input type="hidden" name="id" id="edit_trip_id" value="{{ old('id') }}">
        <div class="form-two">
            <div class="form-field">
                <label for="edit_trip_route">Route</label>
                <input type="text" id="edit_trip_route" name="route" value="{{ old('_form') === 'op_edit_trip' ? old('route') : '' }}" required>
            </div>
            <div class="form-field">
                <label for="edit_trip_port">Port / pier</label>
                <input type="text" id="edit_trip_port" name="port" value="{{ old('_form') === 'op_edit_trip' ? old('port') : '' }}" required>
            </div>
        </div>
        <div class="form-two">
            <div class="form-field">
                <label for="edit_trip_departure">Departure time</label>
                <input type="text" id="edit_trip_departure" name="departure" value="{{ old('_form') === 'op_edit_trip' ? old('departure') : '' }}" required>
            </div>
            <div class="form-field">
                <label for="edit_trip_capacity">Seat capacity</label>
                <input type="number" id="edit_trip_capacity" name="capacity" min="0" max="200" value="{{ old('_form') === 'op_edit_trip' ? old('capacity') : '' }}" required>
            </div>
        </div>
        <div class="form-two">
            <div class="form-field">
                <label for="edit_trip_reserved">Reserved seats</label>
                <input type="number" id="edit_trip_reserved" name="reserved" min="0" max="200" value="{{ old('_form') === 'op_edit_trip' ? old('reserved') : '' }}" required>
            </div>
            <div class="form-field">
                <label for="edit_trip_status">Trip status</label>
                <select id="edit_trip_status" name="status" class="input-select" style="width: 100%;" required>
                    @foreach(['Available', 'Almost Full', 'Full', 'Cargo Only', 'Boarding', 'On Going', 'Scheduled', 'Completed', 'Cancelled', 'Not Available'] as $st)
                        <option value="{{ $st }}" @selected(old('_form') === 'op_edit_trip' && old('status') === $st)>{{ $st }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <button type="submit" class="btn btn-blue">Update trip</button>
    </form>
</section>

<section class="box">
    <h2>Today’s crossings</h2>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" placeholder="Search route or departure time">
        <select id="tableStatus" class="input-select">
            <option value="">All statuses</option>
            <option value="Available">Available</option>
            <option value="Almost Full">Almost Full</option>
            <option value="Full">Full</option>
            <option value="Cargo Only">Cargo Only</option>
            <option value="Boarding">Boarding</option>
            <option value="On Going">On Going</option>
            <option value="Scheduled">Scheduled</option>
            <option value="Completed">Completed</option>
            <option value="Cancelled">Cancelled</option>
            <option value="Not Available">Not Available</option>
        </select>
        <a href="{{ route('operator.module', 'manifest') }}" class="input-select export-link">View manifest</a>
    </div>

    <div class="table-wrap">
        <table class="data" id="filterTable">
            <thead>
                <tr>
                    <th>Departure</th>
                    <th>Route</th>
                    <th>Seats reserved</th>
                    <th>Seats left</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($trips as $trip)
                    <tr>
                        <td><strong>{{ $trip['departure'] }}</strong></td>
                        <td>
                            <strong>{{ $trip['route'] }}</strong>
                            <br>
                            <small class="muted">{{ $trip['port'] }}</small>
                        </td>
                        <td>{{ $trip['reserved'] }} / {{ $trip['capacity'] }}</td>
                        <td class="{{ in_array($trip['seats_left'], ['Full', '2 left', 'Not Available']) ? 'warn-text' : '' }}">
                            <strong>{{ $trip['seats_left'] }}</strong>
                        </td>
                        <td>
                            <span class="badge {{ \App\Http\Controllers\Controller::badge($trip['op_status']) }}">{{ $trip['op_status'] }}</span>
                        </td>
                        <td>
                            <div class="action-group">
                                <form method="POST" action="{{ route('operator.trips.status', $trip['id']) }}" class="inline-action-form">
                                    @csrf
                                    <select name="status" class="input-select compact-select" aria-label="Change status" onchange="this.form.submit()">
                                        @foreach(['Available', 'Almost Full', 'Full', 'Cargo Only', 'Boarding', 'On Going', 'Scheduled', 'Completed', 'Cancelled', 'Not Available'] as $st)
                                            <option value="{{ $st }}" @selected($trip['op_status'] === $st)>{{ $st }}</option>
                                        @endforeach
                                    </select>
                                </form>

                                <button
                                    type="button"
                                    class="btn btn-outline btn-sm"
                                    data-edit-op-trip
                                    data-id="{{ $trip['id'] }}"
                                    data-route="{{ $trip['route'] }}"
                                    data-port="{{ $trip['port'] }}"
                                    data-departure="{{ $trip['departure'] }}"
                                    data-capacity="{{ $trip['capacity'] }}"
                                    data-reserved="{{ $trip['reserved'] }}"
                                    data-status="{{ $trip['op_status'] }}"
                                >Edit</button>

                                <form method="POST" action="{{ route('operator.trips.delete', $trip['id']) }}" onsubmit="return confirm('Delete this trip schedule?');">
                                    @csrf
                                    <button type="submit" class="btn btn-danger-outline btn-sm" title="Delete trip">
                                        @include('partials.icon', ['name' => 'trash']) Delete
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="muted">No trips scheduled yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="table-note">Showing {{ count($trips) }} trips</p>
</section>
@endsection
