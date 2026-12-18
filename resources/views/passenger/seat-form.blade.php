@extends('layouts.passenger')

@section('title', 'Seat Reservation - SURSEA')

@section('content')
<div class="container narrow page form-page">
    <div class="form-page-head">
        <a href="{{ route('schedules') }}" class="form-back-link">@include('partials.icon', ['name' => 'arrow-left']) Back to Schedules</a>
        <p class="eyebrow">SEAT BOOKING</p>
        <h1 class="page-title">Seat Reservation</h1>
        <p class="form-lead">Book your seat and optional cargo space for a safe and convenient crossing with Surigao’s lantsa services.</p>
    </div>

    @if(session('notice'))
        <div class="alert info">{{ session('notice') }}</div>
    @endif

    @include('partials.trip-bar', ['trip' => $trip, 'arrival' => false])

    <form class="reserve-card" id="seatReserveForm" method="POST" action="{{ route('seat.store', $trip['id']) }}">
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
                <input type="text" id="name" name="name" value="{{ old('name', session('user')['name']) }}" class="{{ $errors->has('name') ? 'is-invalid' : '' }}" required>
                <span class="field-error">@error('name'){{ $message }}@enderror</span>
            </div>
            <div class="field">
                <label for="contact">Contact Number</label>
                <input type="tel" id="contact" name="contact" value="{{ old('contact', session('user')['contact']) }}" placeholder="e.g. 09171234567 or +639171234567" pattern="(?:\+63|63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}" title="Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567)" class="{{ $errors->has('contact') ? 'is-invalid' : '' }}" required>
                <span class="field-error">@error('contact'){{ $message }}@enderror</span>
            </div>
            <div class="field">
                <label for="passengers" class="label-with-pill">
                    <span>Number of Passengers</span>
                    <span class="seats-left-pill">{{ $trip['left'] }} seats left</span>
                </label>
                <input type="number" id="passengers" name="passengers" min="1" max="{{ $trip['left'] }}" value="{{ old('passengers', 1) }}" class="{{ $errors->has('passengers') ? 'is-invalid' : '' }}" required>
                <span class="field-error">@error('passengers'){{ $message }}@enderror</span>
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

        @if(!empty($seatMap) && count($seatMap['all'] ?? []) > 0)
        <div class="reserve-seat-section wide" id="passengerSeatPicker" data-seat-picker>
            <div class="reserve-seat-head">
                <div class="reserve-col-head" style="margin-bottom: 0;">
                    <span class="section-icon-badge">@include('partials.icon', ['name' => 'armchair'])</span>
                    <div>
                        <span class="step-kicker">Step 3 · Required</span>
                        <h2>Select Preferred Seat(s)</h2>
                        <p class="hint">Click available seat number buttons below to choose your preferred seat(s) on {{ $trip['lantsa'] }}.</p>
                    </div>
                </div>
                <div class="seat-selection-status">
                    <span class="seats-left-pill" id="seatSelectionCount">Selected: 0 / {{ old('passengers', 1) }}</span>
                    <span class="seat-selected-list" id="seatSelectedList">None selected</span>
                </div>
            </div>

            <input type="hidden" id="selectedSeatsInput" name="seat_number" value="{{ old('seat_number', '') }}">
            <span class="field-error" id="seatPickerError">@error('seat_number'){{ $message }}@enderror</span>

            <div class="seat-picker-legend">
                <span><i class="seat-dot available"></i> Available ({{ count($seatMap['available'] ?? []) }})</span>
                <span><i class="seat-dot selected"></i> Your Choice</span>
                <span><i class="seat-dot occupied"></i> Occupied ({{ count($seatMap['occupied'] ?? []) }})</span>
            </div>

            <div class="seat-picker-hull">
                <div class="seat-picker-side">
                    <p class="seat-picker-side-title">Left Side</p>
                    <div class="seat-picker-grid" style="grid-template-columns: repeat({{ max(1, (int) ($seatMap['left_cols'] ?? 4)) }}, minmax(46px, 1fr));">
                        @foreach($seatMap['left'] as $row)
                            @foreach($row as $seatCode)
                                @php $isOcc = isset($seatMap['occupied'][$seatCode]); @endphp
                                <button
                                    type="button"
                                    class="seat-btn {{ $isOcc ? 'is-occupied' : 'is-available' }}"
                                    data-seat-code="{{ $seatCode }}"
                                    aria-pressed="false"
                                    @disabled($isOcc)
                                    title="{{ $isOcc ? $seatCode.' — Occupied' : 'Select seat '.$seatCode }}"
                                >
                                    <strong>{{ $seatCode }}</strong>
                                </button>
                            @endforeach
                        @endforeach
                    </div>
                </div>

                <div class="seat-picker-aisle" aria-hidden="true"><span>AISLE</span></div>

                <div class="seat-picker-side">
                    <p class="seat-picker-side-title">Right Side</p>
                    <div class="seat-picker-grid" style="grid-template-columns: repeat({{ max(1, (int) ($seatMap['right_cols'] ?? 4)) }}, minmax(46px, 1fr));">
                        @foreach($seatMap['right'] as $row)
                            @foreach($row as $seatCode)
                                @php $isOcc = isset($seatMap['occupied'][$seatCode]); @endphp
                                <button
                                    type="button"
                                    class="seat-btn {{ $isOcc ? 'is-occupied' : 'is-available' }}"
                                    data-seat-code="{{ $seatCode }}"
                                    aria-pressed="false"
                                    @disabled($isOcc)
                                    title="{{ $isOcc ? $seatCode.' — Occupied' : 'Select seat '.$seatCode }}"
                                >
                                    <strong>{{ $seatCode }}</strong>
                                </button>
                            @endforeach
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
        @endif

        <div class="reserve-footer">
            <div class="summary-meta">
                @include('partials.icon', ['name' => 'ticket'])
                <span>Instant QR boarding ticket · Est. fare <strong id="liveFareEstimate" data-fare-per-pax="150" data-cargo-fee-per-item="{{ $trip['cargo_fee'] ?? 25 }}">₱150</strong></span>
            </div>
            <button type="submit" class="btn btn-blue btn-lg">Reserve Seat Now @include('partials.icon', ['name' => 'arrow-right'])</button>
        </div>
    </form>
</div>

@if(session('show_ticket') && session('reservation'))
    @include('partials.ticket', ['ticket' => session('reservation'), 'open' => true])
@endif
@endsection
