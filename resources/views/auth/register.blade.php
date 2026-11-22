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

    @if($errors->any())
        <div class="alert error-box">
            @foreach($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('register.submit') }}" enctype="multipart/form-data">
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
                <input type="text" id="username" name="username" value="{{ old('username') }}" placeholder="Enter username" required>
            </div>
            <div class="auth-field">
                <label for="email">Email address</label>
                <input type="email" id="email" name="email" value="{{ old('email') }}" placeholder="you@example.com" required>
            </div>
        </div>

        <div class="auth-grid">
            <div class="auth-field">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" placeholder="••••••••••••" required>
            </div>
            <div class="auth-field">
                <label for="password_confirmation">Confirm password</label>
                <input type="password" id="password_confirmation" name="password_confirmation" placeholder="••••••••••••" required>
            </div>
        </div>

        <div class="auth-field">
            <label for="contact">Contact number</label>
            <input type="text" id="contact" name="contact" value="{{ old('contact') }}" placeholder="Enter mobile number" required>
        </div>

        {{-- Operator-Only Business, Vessel & Required Documents (matches Figma) --}}
        <div id="operatorFields" class="{{ $activeRole === 'operator' ? '' : 'hidden' }}">
            <div class="auth-grid">
                <div class="auth-field">
                    <label for="business">Business name</label>
                    <input type="text" id="business" name="business" value="{{ old('business') }}" placeholder="Enter transport business name">
                </div>
                <div class="auth-field">
                    <label for="lantsa">Lantsa / Vessel name</label>
                    <input type="text" id="lantsa" name="lantsa" value="{{ old('lantsa') }}" placeholder="Enter vessel name">
                </div>
            </div>

            <span class="label" style="margin-top: 4px;">Submitted documents (PDF)</span>
            <div class="auth-grid auth-grid-3">
                <div class="auth-field">
                    <label for="doc_business_permit">Business permit (PDF)</label>
                    <input type="file" id="doc_business_permit" name="documents[business_permit]" accept=".pdf,application/pdf">
                </div>
                <div class="auth-field">
                    <label for="doc_government_id">Government-issued ID (PDF)</label>
                    <input type="file" id="doc_government_id" name="documents[government_id]" accept=".pdf,application/pdf">
                </div>
                <div class="auth-field">
                    <label for="doc_vessel_registration">Vessel registration (PDF)</label>
                    <input type="file" id="doc_vessel_registration" name="documents[vessel_registration]" accept=".pdf,application/pdf">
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
