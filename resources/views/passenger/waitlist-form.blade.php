@extends('layouts.passenger')

@section('title', 'Wait List Reservation - SURSEA')

@section('content')
<div class="container narrow page form-page">
    <div class="form-page-head">
        <a href="{{ route('waiting-list') }}" class="form-back-link">@include('partials.icon', ['name' => 'arrow-left']) Back to Waiting List</a>
        <p class="eyebrow">WAITLIST QUEUE</p>
        <h1 class="page-title">Wait List Reservation</h1>
        <p class="form-lead">Enter your details to join the waitlist for your selected trip. You will be notified once a slot becomes available.</p>
    </div>

    @if(session('notice'))
        <div class="alert info">{{ session('notice') }}</div>
    @endif

    @include('partials.trip-bar', ['trip' => $trip, 'arrival' => true])

    <form class="reserve-card" method="POST" action="{{ route('waitlist.store', $trip['id']) }}">
        @csrf

        @if($errors->any())
            <div class="alert error-box wide">
                @foreach($errors->all() as $message)
                    <div>{{ $message }}</div>
                @endforeach
            </div>
        @endif

        <div class="reserve-col">
            <div class="reserve-col-head">
                <span class="section-icon-badge">@include('partials.icon', ['name' => 'users'])</span>
                <div>
                    <span class="step-kicker">Step 1 · Required</span>
                    <h2>Passenger Details</h2>
                    <p class="hint">Enter the details of the person/s who will be traveling.</p>
                </div>
            </div>

            <div class="field">
                <label for="name">Name</label>
                <input type="text" id="name" name="name" value="{{ old('name', session('user.name', '')) }}" class="{{ $errors->has('name') ? 'is-invalid' : '' }}" required>
                <span class="field-error">@error('name'){{ $message }}@enderror</span>
            </div>
            <div class="field">
                <label for="contact">Contact Number</label>
                <input type="tel" id="contact" name="contact" value="{{ old('contact', session('user.contact', '')) }}" placeholder="e.g. 09171234567 or +639171234567" pattern="(?:\+63|63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}" title="Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567)" class="{{ $errors->has('contact') ? 'is-invalid' : '' }}" required>
                <span class="field-error">@error('contact'){{ $message }}@enderror</span>
            </div>
            <div class="field">
                <label for="passengers">Number of Passengers</label>
                <input type="number" id="passengers" name="passengers" min="1" max="10" value="{{ old('passengers', 1) }}" class="{{ $errors->has('passengers') ? 'is-invalid' : '' }}" required>
                <span class="field-error">@error('passengers'){{ $message }}@enderror</span>
            </div>
            @php
                $formSelectedDate = old('travel_date', $selectedDate ?? date('Y-m-d'));
            @endphp
            <div class="field">
                <label for="travel_date">Preferred Port Travel Date</label>
                <input
                    type="date"
                    id="travel_date"
                    name="travel_date"
                    min="{{ date('Y-m-d') }}"
                    value="{{ $formSelectedDate }}"
                    class="{{ $errors->has('travel_date') ? 'is-invalid' : '' }}"
                    required
                >
                <span class="field-error">@error('travel_date'){{ $message }}@enderror</span>
            </div>
        </div>

        <div class="reserve-col divider">
            <div class="reserve-col-head">
                <span class="section-icon-badge section-icon-teal">@include('partials.icon', ['name' => 'box'])</span>
                <div>
                    <span class="step-kicker kicker-optional">Step 2 · Optional</span>
                    <h2>Cargo Details</h2>
                    <p class="hint">Add items if you are bringing luggage, sacks, or boxes.</p>
                </div>
            </div>

            @include('partials.cargo-rows')

            <p class="cargo-helper-note">@include('partials.icon', ['name' => 'shield']) Declaring cargo beforehand helps crew balance vessel load safely.</p>
        </div>

        <div class="reserve-footer">
            <div class="summary-meta">
                @include('partials.icon', ['name' => 'bell'])
                <span>You’ll receive a notification &amp; QR pass as soon as a seat opens.</span>
            </div>
            <button type="submit" class="btn btn-blue btn-lg">Join Waiting List @include('partials.icon', ['name' => 'arrow-right'])</button>
        </div>
    </form>
</div>

@if(session('show_ticket') && session('waitlist'))
    @include('partials.ticket', ['ticket' => session('waitlist'), 'open' => true])
@endif
@endsection
