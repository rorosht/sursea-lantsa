@extends('layouts.panel')

@section('title', 'Trip Schedule - Operator Portal')
@section('crumb', 'Trip Schedule')

@section('content')
@php
    $vesselName = session('user.lantsa', 'Assigned Vessel');
    $approvedRoutes = $approvedRoutes ?? [];
    $departedCount = count(array_filter($trips, fn ($t) => in_array($t['op_status'] ?? '', ['On Going', 'Arrived', 'Completed', 'Boarding'])));
@endphp
<div class="page-head">
    <div>
        <p class="eyebrow">OPERATOR OVERVIEW</p>
        <h1>Trip schedule</h1>
        <p class="subtitle">Monitor and update today’s crossings, seat capacity, and trip availability for {{ $vesselName }}@if(session('user.business')) ({{ session('user.business') }})@endif.</p>
    </div>

    <div class="head-filters">
        <div class="lantsa-select">
            @include('partials.icon', ['name' => 'ship'])
            <div>
                <small>VESSEL &amp; BUSINESS</small>
                <strong>{{ $vesselName }}</strong>
                @if(session('user.business'))
                    <small style="display:block;text-transform:none;letter-spacing:0;color:var(--muted);">{{ session('user.business') }}</small>
                @endif
            </div>
        </div>
        <button type="button" class="btn btn-blue" data-toggle-box="opAddTripBox">
            @include('partials.icon', ['name' => 'plus']) Add trip
        </button>
    </div>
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

{{-- Add Trip Form (with dynamic Cargo-Only mode) --}}
@php
    $selectedAddRouteValue = old('_form') === 'op_add_trip' ? old('route') : null;
    $initialAddRoute = $approvedRoutes[0] ?? null;
    if ($selectedAddRouteValue) {
        foreach ($approvedRoutes as $ar) {
            if (($ar['route'].'|'.$ar['port']) === $selectedAddRouteValue) {
                $initialAddRoute = $ar;
                break;
            }
        }
    }
    $initialAddType = $initialAddRoute['type'] ?? 'Passenger & Cargo';
    $initialAddIsCargoOnly = $initialAddType === 'Cargo Only';
    $initialAddCargoFee = $initialAddRoute
        ? (is_numeric($initialAddRoute['cargo_fee'] ?? '') ? '₱'.$initialAddRoute['cargo_fee'].' / item' : ($initialAddRoute['cargo_fee'] ?? '₱25 / item'))
        : '₱25 / item';
    $initialAddStatus = old('_form') === 'op_add_trip'
        ? old('status', $initialAddIsCargoOnly ? 'Cargo Only' : 'Available')
        : ($initialAddIsCargoOnly ? 'Cargo Only' : 'Available');
@endphp
<section class="box {{ $errors->any() && old('_form') === 'op_add_trip' ? '' : 'hidden' }}" id="opAddTripBox">
    <div class="box-head">
        <div>
            <h2>Add crossing for {{ $vesselName }}</h2>
            <p class="subtitle" id="addTripSubtitle">
                {{ $initialAddIsCargoOnly ? 'Schedule a Cargo-Only crossing (no passenger seats accepted on this route).' : 'Schedule a departure on one of your administrator-approved routes with seat capacity and status.' }}
            </p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="opAddTripBox">Close</button>
    </div>

    <form method="POST" action="{{ route('operator.trips.store') }}">
        @csrf
        <input type="hidden" name="_form" value="op_add_trip">
        <div class="form-field">
            <label for="route">Approved route</label>
            <select id="route" name="route" class="input-select" style="width: 100%;" required @disabled(count($approvedRoutes) === 0)>
                @forelse($approvedRoutes as $approvedRoute)
                    @php
                        $routeVal = $approvedRoute['route'].'|'.$approvedRoute['port'];
                        $arType = $approvedRoute['type'] ?? 'Passenger & Cargo';
                        $arCargoFee = is_numeric($approvedRoute['cargo_fee'] ?? '') ? '₱'.$approvedRoute['cargo_fee'].' / item' : ($approvedRoute['cargo_fee'] ?? '₱25 / item');
                        $arSeats = $arType === 'Cargo Only' ? 0 : (int) ($approvedRoute['seats'] ?? session('user.seats', 40));
                    @endphp
                    <option
                        value="{{ $routeVal }}"
                        data-type="{{ $arType }}"
                        data-cargo-fee="{{ $arCargoFee }}"
                        data-seats="{{ $arSeats }}"
                        @selected(old('route') === $routeVal)
                    >
                        {{ $approvedRoute['route'] }} ({{ $approvedRoute['port'] }}) · {{ $arType }}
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


        <div class="form-two">
            <div class="form-field">
                <label for="departure">Departure time</label>
                <input type="text" id="departure" name="departure" placeholder="e.g. 04:30 PM" value="{{ old('_form') === 'op_add_trip' ? old('departure', '04:30 PM') : '04:30 PM' }}" required>
            </div>
            <div class="form-field">
                <label for="arrival">Arrival time</label>
                <input type="text" id="arrival" name="arrival" placeholder="e.g. 06:00 PM" value="{{ old('_form') === 'op_add_trip' ? old('arrival', '06:00 PM') : '06:00 PM' }}" required>
            </div>
        </div>
        <div class="form-two">
            <div class="form-field {{ $initialAddIsCargoOnly ? 'hidden' : '' }}" id="addSeatCapacityWrap">
                <label for="capacity">Seat capacity</label>
                <input
                    type="number"
                    id="capacity"
                    name="capacity"
                    min="0"
                    max="200"
                    data-default-seats="{{ session('user.seats', 40) }}"
                    value="{{ old('_form') === 'op_add_trip' ? old('capacity', session('user.seats', 40)) : session('user.seats', 40) }}"
                    @disabled($initialAddIsCargoOnly)
                    @required(! $initialAddIsCargoOnly)
                >
            </div>
            <div class="form-field {{ $initialAddIsCargoOnly ? '' : 'hidden' }}" id="addCargoModeFieldWrap">
                <label for="addCargoCapacityDisplay">Service capacity</label>
                <input type="text" id="addCargoCapacityDisplay" value="Cargo Only (No passenger seats)" disabled readonly>
            </div>
            <div class="form-field">
                <label for="status">Trip status</label>
                <select id="status" name="status" class="input-select" style="width: 100%;" required>
                    @foreach(['Available', 'Almost Full', 'Full', 'Cargo Only', 'Boarding', 'On Going', 'Scheduled', 'Arrived', 'Completed', 'Cancelled', 'Not Available'] as $st)
                        <option value="{{ $st }}" @selected($initialAddStatus === $st)>{{ $st }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <button type="submit" id="addTripSubmitBtn" class="btn btn-blue" @disabled(count($approvedRoutes) === 0)>{{ $initialAddIsCargoOnly ? 'Save cargo crossing' : 'Save crossing' }}</button>
    </form>
</section>

{{-- Edit Trip Form --}}
<section class="box {{ $errors->any() && old('_form') === 'op_edit_trip' ? '' : 'hidden' }}" id="opEditTripBox">
    <div class="box-head">
        <div>
            <h2>Edit trip schedule</h2>
            <p class="subtitle">Update route, departure &amp; arrival time, seat capacity, or status for this crossing.</p>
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
                <select id="edit_trip_route" name="route" class="input-select" style="width: 100%;" required>
                    @foreach($approvedRoutes as $approvedRoute)
                        @php
                            $editArType = $approvedRoute['type'] ?? 'Passenger & Cargo';
                            $editArCargoFee = is_numeric($approvedRoute['cargo_fee'] ?? '') ? '₱'.$approvedRoute['cargo_fee'].' / item' : ($approvedRoute['cargo_fee'] ?? '₱25 / item');
                        @endphp
                        <option
                            value="{{ $approvedRoute['route'] }}"
                            data-port="{{ $approvedRoute['port'] }}"
                            data-type="{{ $editArType }}"
                            data-cargo-fee="{{ $editArCargoFee }}"
                            @selected(old('_form') === 'op_edit_trip' && old('route') === $approvedRoute['route'])
                        >
                            {{ $approvedRoute['route'] }} ({{ $approvedRoute['port'] }}) · {{ $editArType }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="form-field">
                <label for="edit_trip_port">Port / pier</label>
                <input type="text" id="edit_trip_port" name="port" value="{{ old('_form') === 'op_edit_trip' ? old('port') : '' }}" required>
            </div>
        </div>


        <div class="form-two">
            <div class="form-field">
                <label for="edit_trip_departure">Departure time</label>
                <input type="text" id="edit_trip_departure" name="departure" placeholder="e.g. 03:00 PM" value="{{ old('_form') === 'op_edit_trip' ? old('departure') : '' }}" required>
            </div>
            <div class="form-field">
                <label for="edit_trip_arrival">Arrival time</label>
                <input type="text" id="edit_trip_arrival" name="arrival" placeholder="e.g. 04:30 PM" value="{{ old('_form') === 'op_edit_trip' ? old('arrival') : '' }}" required>
            </div>
        </div>
        <div class="form-two" id="editSeatFieldsWrap">
            <div class="form-field">
                <label for="edit_trip_capacity">Seat capacity</label>
                <input type="number" id="edit_trip_capacity" name="capacity" min="0" max="200" data-default-seats="{{ session('user.seats', 40) }}" value="{{ old('_form') === 'op_edit_trip' ? old('capacity') : '' }}" required>
            </div>
            <div class="form-field">
                <label for="edit_trip_reserved">Reserved seats</label>
                <input type="number" id="edit_trip_reserved" name="reserved" min="0" max="200" value="{{ old('_form') === 'op_edit_trip' ? old('reserved') : '' }}" required>
            </div>
        </div>
        <div class="form-field">
            <label for="edit_trip_status">Trip status</label>
            <select id="edit_trip_status" name="status" class="input-select" style="width: 100%;" required>
                @foreach(['Available', 'Almost Full', 'Full', 'Cargo Only', 'Boarding', 'On Going', 'Scheduled', 'Arrived', 'Completed', 'Cancelled', 'Not Available'] as $st)
                    <option value="{{ $st }}" @selected(old('_form') === 'op_edit_trip' && old('status') === $st)>{{ $st }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" id="editTripSubmitBtn" class="btn btn-blue">Update trip</button>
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
            <option value="Arrived">Arrived</option>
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
                    <th>Vessel / Business</th>
                    <th>Departure &amp; Arrival</th>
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
                        <td>
                            <strong>{{ $trip['lantsa'] ?? $vesselName }}</strong>
                            @if(!empty($trip['operator']) || session('user.business'))
                                <br><small class="muted">{{ $trip['operator'] ?: session('user.business') }}</small>
                            @endif
                        </td>
                        <td class="nowrap">
                            <strong>Dep: {{ $trip['departure'] }}</strong>
                            <br>
                            <small class="muted">Arr: {{ $trip['arrival'] ?? '—' }}@if(!empty($trip['date'])) · {{ $trip['date'] }}@endif</small>
                        </td>
                        <td>
                            <strong>{{ $trip['route'] }}</strong>
                            <br>
                            <small class="muted">{{ $trip['port'] }}</small>
                        </td>
                        <td class="nowrap">{{ $trip['reserved'] }} / {{ $trip['capacity'] }}</td>
                        <td class="nowrap {{ in_array($trip['seats_left'], ['Full', '2 left', 'Not Available']) ? 'warn-text' : '' }}">
                            <strong>{{ $trip['seats_left'] }}</strong>
                        </td>
                        <td class="nowrap">
                            <span class="badge {{ \App\Http\Controllers\Controller::badge($trip['op_status']) }}">{{ $trip['op_status'] }}</span>
                        </td>
                        <td>
                            <div class="action-group">
                                <form method="POST" action="{{ route('operator.trips.status', $trip['id']) }}" class="inline-action-form">
                                    @csrf
                                    <select name="status" class="input-select compact-select" aria-label="Change status" onchange="this.form.submit()">
                                        @foreach(['Available', 'Almost Full', 'Full', 'Cargo Only', 'Boarding', 'On Going', 'Scheduled', 'Arrived', 'Completed', 'Cancelled', 'Not Available'] as $st)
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
                                    data-arrival="{{ $trip['arrival'] ?? '' }}"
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
                        <td colspan="7" class="muted">No trips scheduled yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="table-note">Showing {{ count($trips) }} trips</p>
</section>

{{-- Lantsa Seat Layout & Numbering --}}
@if($activeSeatMap)
<section class="box" id="seatLayoutBox">
    <div class="box-head">
        <div>
            <h2>Lantsa seat layout &amp; numbering</h2>
            <p class="subtitle">Adjust left and right side rows/columns for {{ $vesselName }} and view live seat assignments for each crossing.</p>
        </div>
        <form method="GET" action="{{ route('operator.module', 'trip-schedule') }}">
            <select name="trip" class="input-select small-select" aria-label="Select trip for seat layout" onchange="this.form.submit()">
                @foreach($trips as $t)
                    <option value="{{ $t['id'] }}" @selected($activeSeatTrip === $t['id'])>{{ $t['id'] }} · {{ $t['route'] }} ({{ $t['departure'] }})</option>
                @endforeach
            </select>
        </form>
    </div>

    <form method="POST" action="{{ route('operator.trips.seat-layout', $activeSeatMap['trip_code']) }}" class="seat-layout-form">
        @csrf
        <div class="seat-dim-grid">
            <div class="form-field">
                <label for="left_rows">Left side rows</label>
                <input type="number" id="left_rows" name="left_rows" min="1" max="20" value="{{ $activeSeatMap['left_rows'] }}" required>
            </div>
            <div class="form-field">
                <label for="left_cols">Left side columns</label>
                <input type="number" id="left_cols" name="left_cols" min="1" max="10" value="{{ $activeSeatMap['left_cols'] }}" required>
            </div>
            <div class="form-field">
                <label for="right_rows">Right side rows</label>
                <input type="number" id="right_rows" name="right_rows" min="1" max="20" value="{{ $activeSeatMap['right_rows'] }}" required>
            </div>
            <div class="form-field">
                <label for="right_cols">Right side columns</label>
                <input type="number" id="right_cols" name="right_cols" min="1" max="10" value="{{ $activeSeatMap['right_cols'] }}" required>
            </div>
            <div class="form-field seat-dim-submit">
                <button type="submit" class="btn btn-blue">Update seat layout</button>
            </div>
        </div>
    </form>

    <div class="seat-map-legend">
        <span><i class="seat-dot available"></i> Available ({{ count($activeSeatMap['available']) }})</span>
        <span><i class="seat-dot occupied"></i> Assigned ({{ count($activeSeatMap['occupied']) }})</span>
        <span class="muted">Total layout capacity: <strong>{{ count($activeSeatMap['all']) }} seats</strong></span>
    </div>

    @if(count($activeSeatMap['all']) === 0)
        <p class="muted" style="margin-top: 8px;">Cargo Only crossing — no passenger seats configured on this trip.</p>
    @else
    <div class="seat-map-hull">
        <div class="seat-side">
            <p class="seat-side-title">Left Side</p>
            <div class="seat-grid" style="grid-template-columns: repeat({{ max(1, $activeSeatMap['left_cols']) }}, minmax(46px, 1fr));">
                @foreach($activeSeatMap['left'] as $row)
                    @foreach($row as $seatCode)
                        @php $occ = $activeSeatMap['occupied'][$seatCode] ?? null; @endphp
                        <div class="seat-cell {{ $occ ? 'is-occupied' : 'is-available' }}" title="{{ $occ ? $seatCode.' — '.$occ['name'].' ('.$occ['ref'].', '.$occ['status'].')' : $seatCode.' — Available' }}">
                            <strong>{{ $seatCode }}</strong>
                            @if($occ)<small>{{ \Illuminate\Support\Str::limit($occ['name'], 8, '') }}</small>@endif
                        </div>
                    @endforeach
                @endforeach
            </div>
        </div>

        <div class="seat-aisle" aria-hidden="true"><span>AISLE</span></div>

        <div class="seat-side">
            <p class="seat-side-title">Right Side   </p>
            <div class="seat-grid" style="grid-template-columns: repeat({{ max(1, $activeSeatMap['right_cols']) }}, minmax(46px, 1fr));">
                @foreach($activeSeatMap['right'] as $row)
                    @foreach($row as $seatCode)
                        @php $occ = $activeSeatMap['occupied'][$seatCode] ?? null; @endphp
                        <div class="seat-cell {{ $occ ? 'is-occupied' : 'is-available' }}" title="{{ $occ ? $seatCode.' — '.$occ['name'].' ('.$occ['ref'].', '.$occ['status'].')' : $seatCode.' — Available' }}">
                            <strong>{{ $seatCode }}</strong>
                            @if($occ)<small>{{ \Illuminate\Support\Str::limit($occ['name'], 8, '') }}</small>@endif
                        </div>
                    @endforeach
                @endforeach
            </div>
        </div>
    </div>
    @endif
</section>
@endif
@endsection
