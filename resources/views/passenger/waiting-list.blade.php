 @extends('layouts.passenger')

@section('title', 'Waiting List - SURSEA')

@section('content')
@php $isPassenger = session('user') && (session('user')['role'] ?? '') === 'passenger'; @endphp
<div class="container page">
    <div class="wl-top">
        <div>
            <p class="eyebrow">QUEUE &amp; STANDBY</p>
            <h1 class="page-title big">Waiting List</h1>
            <p class="wl-lead">The Waiting List Module lets passengers queue for a full trip, tracks their position, and automatically moves them to a confirmed reservation, with a notification, when a seat becomes available.</p>
        </div>

        @if($isPassenger && $waitlist)
            @php
                $wlRawStatus = (string) ($waitlist['status'] ?? 'Waiting');
                $wlDisplayStatus = in_array($wlRawStatus, ['Moved to seat', 'Checked in'], true)
                    ? $wlRawStatus
                    : ($waitlist['trip']['status'] ?? $wlRawStatus);
            @endphp
            <div class="wl-banner">
                <div class="wl-banner-head">
                    <h2>{{ $waitlist['trip']['from'] }} → {{ $waitlist['trip']['to'] }}</h2>
                    <span class="badge {{ \App\Http\Controllers\Controller::badge($wlDisplayStatus) }}">{{ $wlDisplayStatus }}</span>
                </div>
                <div class="wl-banner-grid">
                    <div>
                        <p>Port Travel Date</p>
                        <strong>@include('partials.icon', ['name' => 'calendar']) {{ $waitlist['date'] ?? ($waitlist['trip']['date_long'] ?? 'Today') }}</strong>
                    </div>
                    <div>
                        <p>Departure · Arrival</p>
                        <strong>@include('partials.icon', ['name' => 'clock']) {{ $waitlist['departure'] ?? $waitlist['trip']['departure'] }}@if(!empty($waitlist['trip']['arrival'])) · {{ $waitlist['trip']['arrival'] }}@endif</strong>
                    </div>
                </div>
                <div class="wl-banner-bottom">
                    <div class="action-group">
                        <button type="button" class="btn banner-btn" data-open-modal="ticketModal">View Ticket</button>
                        @if($wlRawStatus !== 'Checked in')
                            <form method="POST" action="{{ route('waitlist.cancel') }}" onsubmit="return confirm('Cancel your waiting list entry?');">
                                @csrf
                                <button type="submit" class="btn banner-btn-cancel">Cancel</button>
                            </form>
                        @else
                            <button type="button" class="btn banner-btn-cancel" disabled title="Checked-in tickets cannot be cancelled" style="opacity: 0.55; cursor: not-allowed;">Cancel</button>
                        @endif
                    </div>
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

    <div class="section-head-row">
        <h2 class="section-title">On Going List</h2>
        <span class="section-count-pill">{{ count($trips) }} {{ count($trips) === 1 ? 'trip' : 'trips' }} active · {{ $selectedDateLabel }}</span>
    </div>

    <div class="wl-grid">
        @forelse($trips as $trip)
            <article class="wl-card">
                <div class="trip-card-head">
                    <div class="trip-route-wrap">
                        <span class="vessel-chip">@include('partials.icon', ['name' => 'ship']) {{ $trip['lantsa'] }} · {{ $selectedDateLabel }}</span>
                        <h3>{{ $trip['from'] }} → {{ $trip['to'] }}</h3>
                    </div>
                    <span class="badge solid {{ \App\Http\Controllers\Controller::badge($trip['status']) }}">{{ $trip['status'] }}</span>
                </div>

                <div class="trip-meta-strip">
                    <div class="trip-meta-item">
                        <span class="meta-icon">@include('partials.icon', ['name' => 'clock'])</span>
                        <div>
                            <span class="small-label">Departure &amp; Arrival</span>
                            <strong class="time">{{ $selectedDateLabel }} · {{ $trip['departure'] }}</strong>
                            @if(!empty($trip['arrival']))
                                <small class="muted">ETA {{ $trip['arrival'] }}</small>
                            @endif
                        </div>
                    </div>
                    <div class="trip-meta-item">
                        <span class="meta-icon meta-icon-teal">@include('partials.icon', ['name' => 'users'])</span>
                        <div class="cap-block">
                            <span class="small-label">Capacity</span>
                            <strong class="cap-value">{{ $trip['capacity_text'] ?? '0/40' }}</strong>
                        </div>
                    </div>
                </div>

                <div class="trip-actions single-action">
                    <a href="{{ route('waitlist.form', ['trip' => $trip['id'], 'date' => $selectedDate]) }}" class="btn btn-blue btn-block">@include('partials.icon', ['name' => 'clock']) Add to waiting list @include('partials.icon', ['name' => 'arrow-right'])</a>
                </div>
            </article>
        @empty
            <p class="empty">No active trips available for the waiting list right now.</p>
        @endforelse
    </div>
</div>

@if($isPassenger && $waitlist)
    @include('partials.ticket', ['ticket' => $waitlist, 'open' => (bool) session('show_ticket') || request()->boolean('ticket')])
@endif

@include('partials.footer')
@endsection
