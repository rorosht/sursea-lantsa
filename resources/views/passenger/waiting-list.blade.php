@extends('layouts.passenger')

@section('title', 'Waiting List - SURSEA')

@section('content')
@php $isPassenger = session('user') && (session('user')['role'] ?? '') === 'passenger'; @endphp
<div class="container page">
    <div class="wl-top">
        <div>
            <h1 class="page-title big">Waiting List</h1>
            <p class="wl-lead">The Waiting List Module lets passengers queue for a full trip, tracks their position, and automatically moves them to a confirmed reservation, with a notification, when a seat becomes available.</p>
        </div>

        @if($isPassenger && $waitlist)
            <div class="wl-banner">
                <div class="wl-banner-head">
                    <h2>{{ $waitlist['trip']['from'] }} → {{ $waitlist['trip']['to'] }}</h2>
                    <span class="badge green-dark">On Going</span>
                </div>
                <div class="wl-banner-grid">
                    <div>
                        <p>Next Arrival Time</p>
                        <strong>@include('partials.icon', ['name' => 'clock']) {{ $waitlist['trip']['arrival'] ?? '01:30 PM' }}</strong>
                    </div>
                    <div>
                        <p>Departure Time</p>
                        <strong>@include('partials.icon', ['name' => 'clock']) {{ $waitlist['trip']['departure'] }}</strong>
                    </div>
                </div>
                <div class="wl-banner-bottom">
                    <button type="button" class="btn banner-btn" data-open-modal="ticketModal">View Ticket</button>
                    <div class="capacity">
                        <p>Capacity</p>
                        <strong>{{ $waitlist['trip']['capacity_text'] ?? '0/40' }}</strong>
                    </div>
                </div>
            </div>
        @endif
    </div>

    @if(session('notice'))
        <div class="alert info">{{ session('notice') }}</div>
    @endif

    @if($errors->any())
        <div class="alert error-box wide">
            @foreach($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif

    <h2 class="section-title">On Going List</h2>

    <div class="wl-grid">
        @forelse($trips as $trip)
            <article class="wl-card">
                <div class="trip-top">
                    <h3>{{ $trip['from'] }} → {{ $trip['to'] }}</h3>
                    <span class="badge solid blue">On Going</span>
                </div>
                <p class="trip-sub">{{ $trip['lantsa'] }} · Today</p>

                <div class="trip-mid">
                    <div>
                        <span class="small-label">Next Arrival Time</span>
                        <strong class="time">@include('partials.icon', ['name' => 'clock']) {{ $trip['arrival'] }}</strong>
                    </div>
                    <div class="cap">
                        <span class="small-label">Capacity</span>
                        <span class="cap-value">{{ $trip['capacity_text'] ?? '0/40' }}</span>
                    </div>
                </div>

                <div class="trip-actions">
                    <a href="{{ route('waitlist.form', $trip['id']) }}" class="btn btn-dark btn-sm">Add to waiting list</a>
                </div>
            </article>
        @empty
            <p class="empty">No active trips available for the waiting list right now.</p>
        @endforelse
    </div>
</div>

@if($isPassenger && $waitlist)
    @include('partials.ticket', ['ticket' => $waitlist, 'open' => false])
@endif

@include('partials.footer')
@endsection
