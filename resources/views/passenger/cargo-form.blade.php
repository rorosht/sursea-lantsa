@extends('layouts.passenger')

@section('title', 'Cargo Reservation - SURSEA')

@section('content')
<div class="container narrow page form-page">
    <div class="form-page-head">
        <a href="{{ route('schedules') }}" class="form-back-link">@include('partials.icon', ['name' => 'arrow-left']) Back to Schedules</a>
        <p class="eyebrow">CARGO FREIGHT</p>
        <h1 class="page-title">Cargo Reservation</h1>
        <p class="form-lead">Reserve space for your cargo before your trip. Check available schedules, cargo capacity, and booking status to ensure your goods can be accommodated on your selected lantsa trip.</p>
    </div>

    @include('partials.trip-bar', ['trip' => $trip, 'arrival' => false])

    @if(session('notice'))
        <div class="alert info wide">{{ session('notice') }}</div>
    @endif

    <form class="reserve-card" method="POST" action="{{ route('cargo.store', $trip['id']) }}">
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
                <span class="section-icon-badge">@include('partials.icon', ['name' => 'user-circle'])</span>
                <div>
                    <span class="step-kicker">Step 1 · Contacts</span>
                    <h2>Sender &amp; Receiver Details</h2>
                    <p class="hint">Provide the contact details for drop-off and pickup verification.</p>
                </div>
            </div>

            <div class="contact-fieldset">
                <span class="fieldset-label">Sender Information</span>
                <div class="field-pair">
                    <div class="field">
                        <label for="sender_name">Sender Name</label>
                        <input type="text" id="sender_name" name="sender_name" value="{{ old('sender_name', session('user')['name']) }}" class="{{ $errors->has('sender_name') ? 'is-invalid' : '' }}" required>
                        <span class="field-error">@error('sender_name'){{ $message }}@enderror</span>
                    </div>
                    <div class="field">
                        <label for="sender_contact">Sender Contact Number</label>
                        <input type="tel" id="sender_contact" name="sender_contact" value="{{ old('sender_contact', session('user')['contact']) }}" placeholder="e.g. 09171234567 or +639171234567" pattern="(?:\+63|63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}" title="Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567)" class="{{ $errors->has('sender_contact') ? 'is-invalid' : '' }}" required>
                        <span class="field-error">@error('sender_contact'){{ $message }}@enderror</span>
                    </div>
                </div>
            </div>

            <div class="contact-fieldset">
                <span class="fieldset-label">Receiver Information</span>
                <div class="field-pair">
                    <div class="field">
                        <label for="receiver_name">Receiver Name</label>
                        <input type="text" id="receiver_name" name="receiver_name" value="{{ old('receiver_name') }}" placeholder="Enter receiver full name" class="{{ $errors->has('receiver_name') ? 'is-invalid' : '' }}" required>
                        <span class="field-error">@error('receiver_name'){{ $message }}@enderror</span>
                    </div>
                    <div class="field">
                        <label for="receiver_contact">Receiver Contact Number</label>
                        <input type="tel" id="receiver_contact" name="receiver_contact" value="{{ old('receiver_contact') }}" placeholder="e.g. 09171234567 or +639171234567" pattern="(?:\+63|63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}" title="Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567)" class="{{ $errors->has('receiver_contact') ? 'is-invalid' : '' }}" required>
                        <span class="field-error">@error('receiver_contact'){{ $message }}@enderror</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="reserve-col divider">
            <div class="reserve-col-head">
                <span class="section-icon-badge section-icon-teal">@include('partials.icon', ['name' => 'box'])</span>
                <div>
                    <span class="step-kicker">Step 2 · Manifest</span>
                    <h2>Cargo Delivery Details</h2>
                    <p class="hint">List each item and quantity to transport on this crossing.</p>
                </div>
            </div>

            @include('partials.cargo-rows')

            <p class="cargo-helper-note">@include('partials.icon', ['name' => 'shield']) Cargo freight fees are verified at the port counter upon drop-off.</p>
        </div>

        <div class="reserve-footer">
            <div class="summary-meta">
                @include('partials.icon', ['name' => 'ticket'])
                <span>Digital cargo tracking QR code issued immediately · <strong id="liveCargoCount">1 item</strong></span>
            </div>
            <button type="submit" class="btn btn-blue btn-lg">Reserve Cargo Delivery @include('partials.icon', ['name' => 'arrow-right'])</button>
        </div>
    </form>
</div>

@if(session('show_ticket') && session('cargo'))
    @include('partials.ticket', ['ticket' => session('cargo'), 'open' => true])
@endif
@endsection
