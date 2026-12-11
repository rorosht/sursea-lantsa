@extends('layouts.panel')

@section('title', 'My Vessel & Routes - SURSEA')
@section('crumb', 'My Vessel & Routes')

@section('content')
<datalist id="surseaPlacesList">
    @foreach($places as $place)
        <option value="{{ $place }}"></option>
    @endforeach
</datalist>

<div class="page-head">
    <div>
        <p class="eyebrow">OPERATOR OVERVIEW</p>
        <h1>My Vessel &amp; Routes</h1>
        <p class="subtitle">Your registered lantsa, passenger capacity, and the island routes approved by the administrator.</p>
    </div>
    <div class="action-group">
        <button type="button" class="btn btn-outline" data-toggle-box="requestRouteBox">
            @include('partials.icon', ['name' => 'plus']) Request route approval
        </button>
        <a href="{{ route('operator.module', 'trip-schedule') }}" class="btn btn-blue">Manage trip schedule</a>
    </div>
</div>

<div class="stat-grid cols-3">
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Vessel</p>
            @include('partials.icon', ['name' => 'ship'])
        </div>
        <p class="stat-number small">{{ $vesselName }}</p>
        <p class="stat-note">{{ $user['service'] ?? 'Passenger & Cargo' }} · {{ $user['seats'] ?? 40 }} seats</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Approved routes</p>
            @include('partials.icon', ['name' => 'pin'])
        </div>
        <p class="stat-number">{{ count($routes) }}</p>
        <p class="stat-note">Active island connections</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Route requests</p>
            @include('partials.icon', ['name' => 'clipboard'])
        </div>
        <p class="stat-number">{{ count($routeRequests) }}</p>
        <p class="stat-note">Submitted for admin approval</p>
    </div>
</div>

{{-- Request Route Approval Box --}}
<section class="box {{ $errors->any() && old('_form') === 'op_request_route' ? '' : 'hidden' }}" id="requestRouteBox">
    <div class="box-head">
        <div>
            <h2>Request new route approval</h2>
            <p class="subtitle">Submit a new island route for {{ $vesselName }} to the administrator for review and approval.</p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="requestRouteBox">Close</button>
    </div>

    <form method="POST" action="{{ route('operator.routes.request') }}">
        @csrf
        <input type="hidden" name="_form" value="op_request_route">
        <div class="form-two">
            <div class="form-field">
                <label for="req_origin">Origin</label>
                <input type="text" id="req_origin" name="origin" list="surseaPlacesList" value="{{ old('_form') === 'op_request_route' ? old('origin') : '' }}" placeholder="e.g. Surigao City" required>
            </div>
            <div class="form-field">
                <label for="req_destination">Destination</label>
                <input type="text" id="req_destination" name="destination" list="surseaPlacesList" value="{{ old('_form') === 'op_request_route' ? old('destination') : '' }}" placeholder="e.g. Basilisa" required>
            </div>
        </div>
        <div class="form-two">
            <div class="form-field">
                <label for="req_port">Via port / pier</label>
                <input type="text" id="req_port" name="port" value="{{ old('_form') === 'op_request_route' ? old('port') : '' }}" placeholder="e.g. Basilisa Port" required>
            </div>
            <div class="form-field">
                <label for="req_type">Lantsa service type for this route</label>
                <select id="req_type" name="type" class="input-select" style="width: 100%;" required>
                    <option value="Passenger & Cargo" @selected(old('_form') === 'op_request_route' && old('type') === 'Passenger & Cargo')>Passenger &amp; Cargo</option>
                    <option value="Passenger Only" @selected(old('_form') === 'op_request_route' && old('type') === 'Passenger Only')>Passenger Only</option>
                    <option value="Cargo Only" @selected(old('_form') === 'op_request_route' && old('type') === 'Cargo Only')>Cargo Only</option>
                </select>
            </div>
        </div>
        @php
            $reqOldType = old('_form') === 'op_request_route' ? old('type', 'Passenger & Cargo') : 'Passenger & Cargo';
            $reqFareDisabled = $reqOldType === 'Cargo Only';
            $reqCargoDisabled = $reqOldType === 'Passenger Only';
        @endphp
        <div class="form-two">
            <div class="form-field">
                <label for="req_fare">Proposed passenger fare</label>
                <input type="text" id="req_fare" name="fare" value="{{ $reqFareDisabled ? 'N/A' : (old('_form') === 'op_request_route' ? old('fare', '₱150') : '₱150') }}" @disabled($reqFareDisabled) @required(! $reqFareDisabled)>
            </div>
            <div class="form-field">
                <label for="req_cargo_fee">Proposed cargo fee</label>
                <input type="text" id="req_cargo_fee" name="cargo_fee" value="{{ $reqCargoDisabled ? 'N/A' : (old('_form') === 'op_request_route' ? old('cargo_fee', '₱25 / item') : '₱25 / item') }}" @disabled($reqCargoDisabled) @required(! $reqCargoDisabled)>
            </div>
        </div>
        <div class="form-two">
            <div class="form-field">
                <label for="req_seats">Passenger seat capacity</label>
                <input type="number" id="req_seats" name="seats" min="0" max="200" data-default-value="{{ $user['seats'] ?? 40 }}" value="{{ $reqFareDisabled ? 0 : (old('_form') === 'op_request_route' ? old('seats', $user['seats'] ?? 40) : ($user['seats'] ?? 40)) }}" @disabled($reqFareDisabled) @required(! $reqFareDisabled)>
            </div>
            <div class="form-field">
                <label for="req_cargo_capacity">Cargo capacity (items)</label>
                <input type="number" id="req_cargo_capacity" name="cargo_capacity" min="0" max="500" data-default-value="50" value="{{ $reqCargoDisabled ? 0 : (old('_form') === 'op_request_route' ? old('cargo_capacity', 50) : 50) }}" @disabled($reqCargoDisabled) @required(! $reqCargoDisabled)>
            </div>
        </div>
        <div class="form-field">
            <label for="req_notes">Operational notes / schedule frequency</label>
            <input type="text" id="req_notes" name="notes" value="{{ old('_form') === 'op_request_route' ? old('notes') : '' }}" placeholder="e.g. Daily morning & afternoon trips">
        </div>
        <button type="submit" class="btn btn-blue">Submit route request</button>
    </form>
</section>

{{-- Edit Route Box --}}
<section class="box {{ $errors->any() && old('_form') === 'op_edit_route' ? '' : 'hidden' }}" id="editOperatorRouteBox">
    <div class="box-head">
        <div>
            <h2>Edit route details</h2>
            <p class="subtitle">Update origin, destination, port assignment, fare, cargo fee, or route status.</p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="editOperatorRouteBox">Close</button>
    </div>

    <form method="POST" action="{{ route('operator.routes.update') }}">
        @csrf
        <input type="hidden" name="_form" value="op_edit_route">
        <input type="hidden" name="id" id="edit_route_id" value="{{ old('_form') === 'op_edit_route' ? old('id') : '' }}">
        <div class="form-two">
            <div class="form-field">
                <label for="edit_route_origin">Origin</label>
                <input type="text" id="edit_route_origin" name="origin" list="surseaPlacesList" value="{{ old('_form') === 'op_edit_route' ? old('origin') : '' }}" required>
            </div>
            <div class="form-field">
                <label for="edit_route_destination">Destination</label>
                <input type="text" id="edit_route_destination" name="destination" list="surseaPlacesList" value="{{ old('_form') === 'op_edit_route' ? old('destination') : '' }}" required>
            </div>
        </div>
        <div class="form-two">
            <div class="form-field">
                <label for="edit_route_port">Via port / pier</label>
                <input type="text" id="edit_route_port" name="port" value="{{ old('_form') === 'op_edit_route' ? old('port') : '' }}" required>
            </div>
            <div class="form-field">
                <label for="edit_route_status">Status</label>
                <select id="edit_route_status" name="status" class="input-select" style="width: 100%;">
                    <option value="Active" @selected(old('_form') === 'op_edit_route' && old('status') === 'Active')>Active</option>
                    <option value="Not Available" @selected(old('_form') === 'op_edit_route' && old('status') === 'Not Available')>Not Available</option>
                </select>
            </div>
        </div>
        @php
            $editOldType = old('_form') === 'op_edit_route' ? old('type', 'Passenger & Cargo') : 'Passenger & Cargo';
            $editFareDisabled = $editOldType === 'Cargo Only';
            $editCargoDisabled = $editOldType === 'Passenger Only';
        @endphp
        <div class="form-two">
            <div class="form-field">
                <label for="edit_route_fare">Passenger fare</label>
                <input type="text" id="edit_route_fare" name="fare" value="{{ $editFareDisabled ? 'N/A' : (old('_form') === 'op_edit_route' ? old('fare') : '') }}" @disabled($editFareDisabled) @required(! $editFareDisabled)>
            </div>
            <div class="form-field">
                <label for="edit_route_cargo_fee">Cargo fee</label>
                <input type="text" id="edit_route_cargo_fee" name="cargo_fee" value="{{ $editCargoDisabled ? 'N/A' : (old('_form') === 'op_edit_route' ? old('cargo_fee') : '') }}" @disabled($editCargoDisabled) @required(! $editCargoDisabled)>
            </div>
        </div>
        <div class="form-two">
            <div class="form-field">
                <label for="edit_route_seats">Passenger seat capacity</label>
                <input type="number" id="edit_route_seats" name="seats" min="0" max="200" data-default-value="{{ $user['seats'] ?? 40 }}" value="{{ $editFareDisabled ? 0 : (old('_form') === 'op_edit_route' ? old('seats', $user['seats'] ?? 40) : ($user['seats'] ?? 40)) }}" @disabled($editFareDisabled) @required(! $editFareDisabled)>
            </div>
            <div class="form-field">
                <label for="edit_route_cargo_capacity">Cargo capacity (items)</label>
                <input type="number" id="edit_route_cargo_capacity" name="cargo_capacity" min="0" max="500" data-default-value="50" value="{{ $editCargoDisabled ? 0 : (old('_form') === 'op_edit_route' ? old('cargo_capacity', 50) : 50) }}" @disabled($editCargoDisabled) @required(! $editCargoDisabled)>
            </div>
        </div>
        <div class="form-field">
            <label for="edit_route_type">Service type</label>
            <select id="edit_route_type" name="type" class="input-select" style="width: 100%;">
                <option value="Passenger & Cargo" @selected(old('_form') === 'op_edit_route' && old('type') === 'Passenger & Cargo')>Passenger &amp; Cargo</option>
                <option value="Passenger Only" @selected(old('_form') === 'op_edit_route' && old('type') === 'Passenger Only')>Passenger Only</option>
                <option value="Cargo Only" @selected(old('_form') === 'op_edit_route' && old('type') === 'Cargo Only')>Cargo Only</option>
            </select>
        </div>
        <button type="submit" class="btn btn-blue">Save route changes</button>
    </form>
</section>

<section class="box">
    <div class="box-head">
        <div>
            <h2>My approved routes</h2>
            <p class="subtitle">Manage active island routes or edit port/fare assignments for {{ $vesselName }}.</p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="requestRouteBox">
            @include('partials.icon', ['name' => 'plus']) Add request route
        </button>
    </div>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" placeholder="Search route or port">
        <select id="tableStatus" class="input-select">
            <option value="">All statuses</option>
            <option value="Active">Active</option>
            <option value="Not Available">Not Available</option>
        </select>
        <a href="{{ route('operator.module', 'trip-schedule') }}" class="input-select export-link">View trips</a>
    </div>

    <div class="table-wrap">
        <table class="data" id="filterTable">
            <thead>
                <tr>
                    <th>Route</th>
                    <th>Via port / pier</th>
                    <th>Service type</th>
                    <th>Passenger fare</th>
                    <th>Cargo fee</th>
                    <th>Capacity</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($routes as $route)
                    <tr>
                        <td><strong>{{ $route['route'] }}</strong></td>
                        <td>{{ $route['port'] }}</td>
                        <td class="nowrap"><span class="badge {{ \App\Http\Controllers\Controller::badge($route['type'] ?? 'Passenger & Cargo') }}">{{ $route['type'] ?? 'Passenger & Cargo' }}</span></td>
                        <td class="nowrap"><strong>{{ is_numeric($route['fare']) ? '₱'.$route['fare'] : $route['fare'] }}</strong></td>
                        <td class="nowrap">{{ is_numeric($route['cargo_fee']) ? '₱'.$route['cargo_fee'].' / item' : $route['cargo_fee'] }}</td>
                        <td class="nowrap">
                            @if(($route['type'] ?? '') === 'Cargo Only')
                                <small class="muted">No pax · </small>{{ $route['cargo_capacity'] ?? 50 }} cargo
                            @elseif(($route['type'] ?? '') === 'Passenger Only')
                                {{ $route['seats'] ?? 40 }} seats<small class="muted"> · No cargo</small>
                            @else
                                {{ $route['seats'] ?? 40 }} seats · {{ $route['cargo_capacity'] ?? 50 }} cargo
                            @endif
                        </td>
                        <td class="nowrap"><span class="badge {{ \App\Http\Controllers\Controller::badge($route['status']) }}">{{ $route['status'] }}</span></td>
                        <td class="nowrap">
                            <div class="action-group">
                                <a href="{{ route('operator.module', 'trip-schedule') }}" class="btn btn-outline btn-sm">Schedule</a>
                                <button
                                    type="button"
                                    class="btn btn-outline btn-sm"
                                    data-edit-op-route
                                    data-id="{{ $route['id'] }}"
                                    data-route="{{ $route['route'] }}"
                                    data-port="{{ $route['port'] }}"
                                    data-fare="{{ is_numeric($route['fare']) ? '₱'.$route['fare'] : $route['fare'] }}"
                                    data-cargo-fee="{{ is_numeric($route['cargo_fee']) ? '₱'.$route['cargo_fee'].' / item' : $route['cargo_fee'] }}"
                                    data-seats="{{ $route['seats'] ?? 40 }}"
                                    data-cargo-capacity="{{ $route['cargo_capacity'] ?? 50 }}"
                                    data-type="{{ $route['type'] ?? 'Passenger & Cargo' }}"
                                    data-status="{{ $route['status'] }}"
                                >Edit</button>
                                <form method="POST" action="{{ route('operator.routes.delete', $route['id']) }}" onsubmit="return confirm('Remove this route from your active vessel list?');">
                                    @csrf
                                    <button type="submit" class="btn btn-danger-outline btn-sm" title="Delete route">
                                        @include('partials.icon', ['name' => 'trash']) Delete
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="muted">No approved routes yet. Request a route above for administrator review.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="table-note">Showing {{ count($routes) }} routes</p>
</section>

<section class="box">
    <div class="box-head">
        <div>
            <h2>Route approval requests</h2>
            <p class="subtitle">Track route requests submitted to the system administrator.</p>
        </div>
    </div>

    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th>Request ID</th>
                    <th>Proposed route</th>
                    <th>Via port / pier</th>
                    <th>Service type</th>
                    <th>Proposed fare</th>
                    <th>Capacity</th>
                    <th>Requested at</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse($routeRequests as $req)
                    <tr>
                        <td class="nowrap"><strong>{{ $req['id'] }}</strong></td>
                        <td><strong>{{ $req['route'] }}</strong></td>
                        <td>{{ $req['port'] }}</td>
                        <td class="nowrap"><span class="badge {{ \App\Http\Controllers\Controller::badge($req['type'] ?? 'Passenger & Cargo') }}">{{ $req['type'] ?? 'Passenger & Cargo' }}</span></td>
                        <td class="nowrap">{{ is_numeric($req['fare']) ? '₱'.$req['fare'] : $req['fare'] }} · {{ is_numeric($req['cargo_fee']) ? '₱'.$req['cargo_fee'].' / item' : $req['cargo_fee'] }}</td>
                        <td class="nowrap">
                            @if(($req['type'] ?? '') === 'Cargo Only')
                                {{ $req['cargo_capacity'] ?? 50 }} cargo items
                            @elseif(($req['type'] ?? '') === 'Passenger Only')
                                {{ $req['seats'] ?? 40 }} seats
                            @else
                                {{ $req['seats'] ?? 40 }} seats · {{ $req['cargo_capacity'] ?? 50 }} cargo
                            @endif
                        </td>
                        <td class="nowrap">{{ $req['submitted'] ?? $req['requested_at'] ?? 'Today' }}</td>
                        <td class="nowrap"><span class="badge {{ \App\Http\Controllers\Controller::badge($req['status']) }}">{{ $req['status'] }}</span></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="muted">No pending route requests. Approved routes are automatically moved to your approved routes table above.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
