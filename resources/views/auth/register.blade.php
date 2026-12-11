@extends('layouts.auth')

@section('title', 'Create Account - SURSEA Lantsa Hub')

@section('content')
@php
    $activeRole = old('role', request('role', 'passenger'));
    if (! in_array($activeRole, ['passenger', 'operator'], true)) {
        $activeRole = 'passenger';
    }

    $buttonLabels = [
        'passenger' => 'Create passenger account',
        'operator' => 'Submit operator application',
    ];

    $roleHints = [
        'passenger' => 'Passenger accounts are activated immediately for booking seats and cargo.',
        'operator' => 'Operator applications require administrator review and approval before login.',
    ];
@endphp

<aside class="auth-side">
    <p class="auth-brand">SURSEA LANTSA HUB</p>
    <h1>Your next crossing starts here.</h1>
    <p class="auth-text">Plan your island trip, reserve your seat, and keep your tickets together.</p>

    <ul class="auth-steps">
        <li><span>01</span> Explore routes and departures</li>
        <li><span>02</span> Reserve a seat or send cargo</li>
        <li><span>03</span> Keep your ticket ready to board</li>
    </ul>

    <p class="auth-foot">Connecting Surigao City and its island communities.</p>
</aside>

<section class="auth-card">
    <h2>Create your account</h2>
    <p class="muted">Register as a passenger or submit an operator business application.</p>

    @if(session('status'))
        <div class="alert success">{{ session('status') }}</div>
    @endif

    <div class="alert error-box {{ $errors->any() ? '' : 'hidden' }}" id="registerErrorBox" role="alert" aria-live="polite">
        <strong class="error-box-title">Please fix the following errors:</strong>
        <ul class="error-box-list" id="registerErrorList">
            @foreach($errors->all() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>

    <form method="POST" action="{{ route('register.submit') }}" enctype="multipart/form-data" id="registerForm" novalidate>
        @csrf
        <input type="hidden" name="role" id="roleInput" value="{{ $activeRole }}">

        {{-- Role selector for Passenger and Operator --}}
        <span class="label">Register as</span>
        <div class="role-tabs">
            <button type="button" data-role-tab="passenger" class="{{ $activeRole === 'passenger' ? 'active' : '' }}">Passenger</button>
            <button type="button" data-role-tab="operator" class="{{ $activeRole === 'operator' ? 'active' : '' }}">Operator</button>
        </div>

        {{-- Shared Account Credentials (Passenger & Operator) --}}
        <div class="auth-grid">
            <div class="auth-field">
                <label for="username">Username</label>
                <input
                    type="text"
                    id="username"
                    name="username"
                    value="{{ old('username') }}"
                    placeholder="Enter username"
                    class="{{ $errors->has('username') ? 'is-invalid' : '' }}"
                    aria-invalid="{{ $errors->has('username') ? 'true' : 'false' }}"
                    required
                >
                <span class="field-error" data-error-for="username">@error('username'){{ $message }}@enderror</span>
            </div>
            <div class="auth-field">
                <label for="email">Email address</label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    value="{{ old('email') }}"
                    placeholder="you@example.com"
                    class="{{ $errors->has('email') ? 'is-invalid' : '' }}"
                    aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}"
                    required
                >
                <span class="field-error" data-error-for="email">@error('email'){{ $message }}@enderror</span>
            </div>
        </div>

        @php
            $passwordConfirmMismatch = $errors->has('password') && stripos($errors->first('password'), 'confirmation') !== false;
        @endphp
        <div class="auth-grid">
            <div class="auth-field">
                <label for="password">Password</label>
                <input
                    type="password"
                    id="password"
                    name="password"
                    placeholder="••••••••••••"
                    class="{{ ($errors->has('password') && ! $passwordConfirmMismatch) ? 'is-invalid' : '' }}"
                    aria-invalid="{{ ($errors->has('password') && ! $passwordConfirmMismatch) ? 'true' : 'false' }}"
                    required
                >
                <span class="field-error" data-error-for="password">@if($errors->has('password') && ! $passwordConfirmMismatch){{ $errors->first('password') }}@endif</span>
            </div>
            <div class="auth-field">
                <label for="password_confirmation">Confirm password</label>
                <input
                    type="password"
                    id="password_confirmation"
                    name="password_confirmation"
                    placeholder="••••••••••••"
                    class="{{ $passwordConfirmMismatch ? 'is-invalid' : '' }}"
                    aria-invalid="{{ $passwordConfirmMismatch ? 'true' : 'false' }}"
                    required
                >
                <span class="field-error" data-error-for="password_confirmation">@if($passwordConfirmMismatch){{ $errors->first('password') }}@endif</span>
            </div>
        </div>

        <div class="auth-field">
            <label for="contact">Contact number</label>
            <input
                type="text"
                id="contact"
                name="contact"
                value="{{ old('contact') }}"
                placeholder="e.g. 09171234567 or +639171234567"
                class="{{ $errors->has('contact') ? 'is-invalid' : '' }}"
                aria-invalid="{{ $errors->has('contact') ? 'true' : 'false' }}"
                required
            >
            <span class="field-error" data-error-for="contact">@error('contact'){{ $message }}@enderror</span>
        </div>

        {{-- Operator-Only Business, Vessel & Required Documents (matches Figma) --}}
        <div id="operatorFields" class="{{ $activeRole === 'operator' ? '' : 'hidden' }}">
            <div class="auth-grid">
                <div class="auth-field">
                    <label for="business">Business name</label>
                    <input
                        type="text"
                        id="business"
                        name="business"
                        value="{{ old('business') }}"
                        placeholder="Enter transport business name"
                        class="{{ $errors->has('business') ? 'is-invalid' : '' }}"
                        aria-invalid="{{ $errors->has('business') ? 'true' : 'false' }}"
                        @if($activeRole === 'operator') required @endif
                    >
                    <span class="field-error" data-error-for="business">@error('business'){{ $message }}@enderror</span>
                </div>
                <div class="auth-field">
                    <label for="lantsa">Lantsa / Vessel name</label>
                    <input
                        type="text"
                        id="lantsa"
                        name="lantsa"
                        value="{{ old('lantsa') }}"
                        placeholder="Enter vessel name"
                        class="{{ $errors->has('lantsa') ? 'is-invalid' : '' }}"
                        aria-invalid="{{ $errors->has('lantsa') ? 'true' : 'false' }}"
                        @if($activeRole === 'operator') required @endif
                    >
                    <span class="field-error" data-error-for="lantsa">@error('lantsa'){{ $message }}@enderror</span>
                </div>
            </div>

            <span class="label" style="margin-top: 4px;">Submitted documents (PDF)</span>
            @if($activeRole === 'operator' && $errors->any())
                <p class="doc-reselect-note">Note: For security, browsers clear selected files after a form error. Please re-select your PDF documents before resubmitting.</p>
            @endif
            <div class="auth-grid auth-grid-3">
                <div class="auth-field">
                    <label for="doc_business_permit">Business permit (PDF)</label>
                    <input
                        type="file"
                        id="doc_business_permit"
                        name="documents[business_permit]"
                        accept=".pdf,application/pdf"
                        class="{{ $errors->has('documents.business_permit') ? 'is-invalid' : '' }}"
                        aria-invalid="{{ $errors->has('documents.business_permit') ? 'true' : 'false' }}"
                        @if($activeRole === 'operator') required @endif
                    >
                    <span class="field-error" data-error-for="documents.business_permit">@error('documents.business_permit'){{ $message }}@enderror</span>
                </div>
                <div class="auth-field">
                    <label for="doc_government_id">Government-issued ID (PDF)</label>
                    <input
                        type="file"
                        id="doc_government_id"
                        name="documents[government_id]"
                        accept=".pdf,application/pdf"
                        class="{{ $errors->has('documents.government_id') ? 'is-invalid' : '' }}"
                        aria-invalid="{{ $errors->has('documents.government_id') ? 'true' : 'false' }}"
                        @if($activeRole === 'operator') required @endif
                    >
                    <span class="field-error" data-error-for="documents.government_id">@error('documents.government_id'){{ $message }}@enderror</span>
                </div>
                <div class="auth-field">
                    <label for="doc_vessel_registration">Vessel registration (PDF)</label>
                    <input
                        type="file"
                        id="doc_vessel_registration"
                        name="documents[vessel_registration]"
                        accept=".pdf,application/pdf"
                        class="{{ $errors->has('documents.vessel_registration') ? 'is-invalid' : '' }}"
                        aria-invalid="{{ $errors->has('documents.vessel_registration') ? 'true' : 'false' }}"
                        @if($activeRole === 'operator') required @endif
                    >
                    <span class="field-error" data-error-for="documents.vessel_registration">@error('documents.vessel_registration'){{ $message }}@enderror</span>
                </div>
            </div>
        </div>

        <p
            class="muted small-note"
            id="roleHint"
            data-passenger-text="{{ $roleHints['passenger'] }}"
            data-operator-text="{{ $roleHints['operator'] }}"
        >{{ $roleHints[$activeRole] }}</p>

        <button
            type="submit"
            id="submitBtn"
            class="btn btn-blue btn-block"
            data-passenger-text="{{ $buttonLabels['passenger'] }}"
            data-operator-text="{{ $buttonLabels['operator'] }}"
        >{{ $buttonLabels[$activeRole] }}</button>
    </form>

    <p class="switch-link">Already have an account? <a href="{{ route('login') }}">Log in</a></p>
</section>
@endsection
