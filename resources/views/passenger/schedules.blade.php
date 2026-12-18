@extends('layouts.passenger')

@section('title', 'Schedules - SURSEA')

@section('content')
@php $isPassenger = session('user') && (session('user')['role'] ?? '') === 'passenger'; @endphp
<div class="container page">

    <div class="schedule-top">
        <div>
            <p class="eyebrow">FIND A LANTSA</p>
            <h1 class="page-title big">Where are you headed?</h1>
            <p class="lead">Browse practical schedules and reserve a seat for your next crossing.</p>
        </div>

        {{-- Shows only for a logged-in passenger who reserved a seat or cargo --}}
        @if($isPassenger && $reservation)
            @php
                $resStatus = $reservation['status'] ?? 'Reserved';
                $resTripStatus = $reservation['trip']['status'] ?? '';
                $resBadgeText = in_array($resTripStatus, ['Boarding', 'On Going', 'Completed', 'Cancelled'], true)
                    ? $resTripStatus
                    : $resStatus;
            @endphp
            <div class="reserve-banner">
                <div class="reserve-banner-head">
                    <p>Reservation Schedule</p>
                    <span class="badge {{ \App\Http\Controllers\Controller::badge($resBadgeText) }}">{{ $resBadgeText }}</span>
                </div>
                <h3>{{ $reservation['trip']['from'] }} → {{ $reservation['trip']['to'] }}</h3>
                <p class="banner-label">Departure &amp; Arrival Time</p>
                <div class="banner-bottom">
                    <strong>@include('partials.icon', ['name' => 'clock']) Dep: {{ $reservation['trip']['departure'] }}@if(!empty($reservation['trip']['arrival'])) · Arr: {{ $reservation['trip']['arrival'] }}@endif</strong>
                    <div class="action-group">
                        <button type="button" class="btn banner-btn" data-open-modal="ticketModal">View Ticket</button>
                        @if($resStatus !== 'Checked in')
                            <form method="POST" action="{{ route('seat.cancel') }}" onsubmit="return confirm('Cancel your active seat reservation?');">
                                @csrf
                                <button type="submit" class="btn banner-btn-cancel">Cancel</button>
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        @elseif($isPassenger && !empty($cargoReservation))
            <div class="reserve-banner">
                <div class="reserve-banner-head">
                    <p>Cargo Reservation</p>
                    <span class="badge {{ \App\Http\Controllers\Controller::badge($cargoReservation['status']) }}">{{ $cargoReservation['status'] }}</span>
                </div>
                <h3>{{ $cargoReservation['from'] }} → {{ $cargoReservation['to'] }}</h3>
                <p class="banner-label">{{ $cargoReservation['lantsa'] }} · {{ $cargoReservation['qty'] }} item(s)</p>
                <div class="banner-bottom">
                    <strong>@include('partials.icon', ['name' => 'clock']) Dep: {{ $cargoReservation['departure'] }}@if(!empty($cargoReservation['arrival'])) · Arr: {{ $cargoReservation['arrival'] }}@endif</strong>
                    <div class="action-group">
                        <button type="button" class="btn banner-btn" data-open-modal="ticketModal">View Ticket</button>
                        @if($cargoReservation['status'] === 'Pending')
                            <form method="POST" action="{{ route('cargo.cancel') }}" onsubmit="return confirm('Cancel your pending cargo reservation?');">
                                @csrf
                                <button type="submit" class="btn banner-btn-cancel">Cancel</button>
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        @endif
    </div>

    @if($errors->any())
        <div class="alert error-box wide">
            @foreach($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif

    {{-- Search bar --}}
    @php
        $placeSuggestions = $places ?? [];
        if (! in_array('Surigao City Port', $placeSuggestions, true)) {
            array_unshift($placeSuggestions, 'Surigao City Port');
        }
    @endphp
    <datalist id="schedulePlacesList">
        @foreach($placeSuggestions as $place)
            <option value="{{ $place }}"></option>
        @endforeach
    </datalist>

    <form class="filter-bar" method="GET" action="{{ route('schedules') }}">
        <label class="filter-field">
            <span>FROM</span>
            <input
                type="text"
                name="from"
                list="schedulePlacesList"
                value="{{ $from === 'all' ? '' : $from }}"
                placeholder="All origins (e.g. Surigao City or Surigao City Port)"
                autocomplete="off"
            >
        </label>
        <label class="filter-field">
            <span>TO</span>
            <input
                type="text"
                name="to"
                list="schedulePlacesList"
                value="{{ $to === 'all' ? '' : $to }}"
                placeholder="All destinations (e.g. Dinagat, Siargao)"
                autocomplete="off"
            >
        </label>
        <button type="submit" class="btn btn-dark search-trips">@include('partials.icon', ['name' => 'search']) Search trips</button>
    </form>

    <div class="section-head-row">
        <h2 class="section-title">Today’s trips</h2>
        <span class="section-count-pill">{{ count($trips) }} {{ count($trips) === 1 ? 'trip' : 'trips' }}</span>
    </div>

    <div class="trip-grid">
        @forelse($trips as $trip)
            @php
                $statusSlug = strtolower(str_replace(' ', '-', $trip['status'] ?? 'scheduled'));
                $isCargoOnly = ! empty($trip['cargo_only']);
                $isFull = ! $isCargoOnly && (($trip['status'] ?? '') === 'Full' || (int) ($trip['left'] ?? 0) < 1);
                $isClosed = ! empty($trip['departed']) || in_array($trip['status'] ?? '', \App\Http\Controllers\Controller::CLOSED_TRIP_STATUSES, true);
            @endphp
            <article class="trip-card trip-status-{{ $statusSlug }}">
                <div class="trip-card-head">
                    <div class="trip-route-wrap">
                        <span class="vessel-chip">@include('partials.icon', ['name' => 'ship']) {{ $trip['lantsa'] }}</span>
                        <h3>{{ $trip['from'] }} → {{ $trip['to'] }}</h3>
                    </div>
                    <div class="badges">
                        @if($trip['departed'])
                            <span class="badge solid blue">Departed</span>
                        @endif
                        <span class="badge solid {{ \App\Http\Controllers\Controller::badge($trip['status']) }}">{{ $trip['status'] }}</span>
                    </div>
                </div>

                <div class="trip-meta-strip">
                    <div class="trip-meta-item">
                        <span class="meta-icon">@include('partials.icon', ['name' => 'clock'])</span>
                        <div>
                            <span class="small-label">Departure &amp; Arrival</span>
                            <strong class="time">Dep: {{ $trip['departure'] }}</strong>
                            @if(!empty($trip['arrival']))
                                <small class="muted" style="display:block;font-size:0.76rem;">Arr: {{ $trip['arrival'] }}</small>
                            @endif
                        </div>
                    </div>
                    <div class="trip-meta-item">
                        <span class="meta-icon meta-icon-teal">@include('partials.icon', ['name' => 'armchair'])</span>
                        <div>
                            <span class="small-label">Seat Availability</span>
                            @if($isCargoOnly)
                                <strong class="seats-value">Cargo only</strong>
                            @elseif($isFull)
                                <strong class="seats-value is-full">0 / {{ $trip['seats'] }} seats (Full)</strong>
                            @else
                                <strong class="seats-value">{{ $trip['left'] }} / {{ $trip['seats'] }} seats left</strong>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="trip-actions {{ ($isFull || $isClosed || $isCargoOnly) ? 'single-action' : '' }}">
                    @if($isClosed)
                        <span class="btn btn-outline btn-block" aria-disabled="true">Booking Closed ({{ $trip['status'] }})</span>
                    @elseif($isCargoOnly)
                        <a href="{{ route('cargo.form', $trip['id']) }}" class="btn btn-blue btn-block">@include('partials.icon', ['name' => 'box']) Deliver Cargo</a>
                    @elseif($isFull)
                        <a href="{{ route('waitlist.form', $trip['id']) }}" class="btn btn-dark btn-block">@include('partials.icon', ['name' => 'clock']) Join Waiting List</a>
                    @else
                        <a href="{{ route('seat.form', $trip['id']) }}" class="btn btn-blue">@include('partials.icon', ['name' => 'ticket']) Reserve Seat</a>
                        <a href="{{ route('cargo.form', $trip['id']) }}" class="btn btn-outline">@include('partials.icon', ['name' => 'box']) Deliver Cargo</a>
                    @endif
                </div>
            </article>
        @empty
            <p class="empty">No trips found for that search. Clear the origin or destination field to see all trips.</p>
        @endforelse
    </div>
</div>

@if($isPassenger && $reservation)
    @include('partials.ticket', ['ticket' => $reservation, 'open' => (bool) session('show_ticket') || request()->boolean('ticket')])
@elseif($isPassenger && !empty($cargoReservation))
    @include('partials.ticket', ['ticket' => $cargoReservation, 'open' => (bool) session('show_ticket') || request()->boolean('ticket')])
@endif

@include('partials.footer')
@endsection
