@extends('layouts.auth')

@section('title', 'Log In - SURSEA Lantsa Hub')

@section('content')
@php
    $activeRole = old('role', request('role', 'passenger'));
    if (! in_array($activeRole, ['passenger', 'operator'], true)) {
        $activeRole = 'passenger';
    }

    $buttonLabels = [
        'passenger' => 'Log in as passenger',
        'operator' => 'Log in as operator',
    ];

    $roleHints = [
        'passenger' => 'Access your reservations, tickets, and trip updates.',
        'operator' => 'Manage your lantsa trips, manifests, check-ins, and cargo.',
    ];

    $isRecoverySubmit = old('_form') === 'forgot_password';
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
    <h2>Welcome back</h2>
    <p class="muted">Choose how you use SURSEA.</p>

    @if(session('status'))
        <div class="alert success">{{ session('status') }}</div>
    @endif

    @if($errors->any() && ! $isRecoverySubmit)
        <div class="alert error-box">
            @foreach($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif

    @if(session('resubmit_prompt'))
        <div class="alert info" style="margin-bottom: 14px;">
            <div>
                <strong>Need to fix your operator PDF requirements?</strong>
                <div style="margin-top: 6px;">
                    <a href="{{ route('operator.resubmit', ['username' => session('resubmit_prompt.username')]) }}" class="btn btn-blue btn-sm">Upload corrected PDF documents</a>
                </div>
            </div>
        </div>
    @endif

    <form method="POST" action="{{ route('login.submit') }}">
        @csrf
        <input type="hidden" name="role" id="roleInput" value="{{ $activeRole }}">

        <span class="label">Log in as</span>
        <div class="role-tabs">
            <button type="button" data-role-tab="passenger" class="{{ $activeRole === 'passenger' ? 'active' : '' }}">Passenger</button>
            <button type="button" data-role-tab="operator" class="{{ $activeRole === 'operator' ? 'active' : '' }}">Operator</button>
        </div>

        <div class="auth-field">
            <label for="username">Username or email</label>
            <input type="text" id="username" name="username" value="{{ old('username') }}" placeholder="Enter username or email" required>
        </div>

        <div class="auth-field">
            <label for="password">Password</label>
            <input type="password" id="password" name="password" placeholder="••••••••••••" required>
        </div>

        <button type="button" class="forgot" data-open-modal="forgotPasswordModal" style="background: none; border: none; padding: 0; cursor: pointer; font: inherit;">Forgot password?</button>

        <button
            type="submit"
            id="submitBtn"
            class="btn btn-blue btn-block"
            data-passenger-text="{{ $buttonLabels['passenger'] }}"
            data-operator-text="{{ $buttonLabels['operator'] }}"
        >{{ $buttonLabels[$activeRole] }}</button>

        <p
            class="muted small-note"
            id="roleHint"
            data-passenger-text="{{ $roleHints['passenger'] }}"
            data-operator-text="{{ $roleHints['operator'] }}"
        >{{ $roleHints[$activeRole] }}</p>
    </form>

    <div class="switch-links-row">
        <p class="switch-link">Don’t have an account? <a href="{{ route('register') }}">Register</a></p>
        <p class="switch-link switch-link-solo"><a href="{{ route('operator.resubmit') }}">Replace operator files?</a></p>
    </div>
</section>

<div class="modal @if($isRecoverySubmit && $errors->any()) open @endif" id="forgotPasswordModal" role="dialog" aria-modal="true" aria-labelledby="forgotPasswordTitle">
    <div class="modal-card" style="max-width: 480px; background: #fff; border-radius: 14px; padding: 24px 26px; position: relative; box-shadow: 0 20px 50px rgba(15, 41, 66, 0.25);">
        <button type="button" class="modal-close" data-close-modal aria-label="Close password recovery dialog" style="position: absolute; top: 14px; right: 14px; background: none; border: none; cursor: pointer;">
            @include('partials.icon', ['name' => 'x'])
        </button>
        <h2 id="forgotPasswordTitle" style="margin: 0 0 8px; font-size: 1.2rem;">Password Recovery</h2>
        <p class="muted" style="margin: 0 0 14px; line-height: 1.55;">
            Passengers &amp; Operators: verify your registered account details below to reset your password right away.
        </p>

        @if($isRecoverySubmit && $errors->any())
            <div class="alert error-box" style="margin-bottom: 14px;">
                @foreach($errors->all() as $message)
                    <div>{{ $message }}</div>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('password.email') }}" style="margin-bottom: 14px;">
            @csrf
            <input type="hidden" name="_form" value="forgot_password">

            <div class="auth-field">
                <label for="recovery_username">Registered username</label>
                <input type="text" id="recovery_username" name="username" value="{{ $isRecoverySubmit ? old('username') : '' }}" placeholder="Enter your username" required>
            </div>

            <div class="auth-field">
                <label for="recovery_email">Registered email address</label>
                <input type="email" id="recovery_email" name="email" value="{{ $isRecoverySubmit ? old('email') : '' }}" placeholder="Enter your registered email" required>
            </div>

            <div class="auth-field">
                <label for="recovery_contact">Registered mobile number</label>
                <input type="text" id="recovery_contact" name="contact" value="{{ $isRecoverySubmit ? old('contact') : '' }}" placeholder="09171234567" required>
            </div>

            <button type="submit" class="btn btn-blue btn-block">Verify &amp; Reset Password</button>
        </form>

        <p class="muted small-note" style="margin: 0; line-height: 1.5;">
            Don’t have your registered details on file? Contact port support at <strong>{{ $supportContact ?? 'support@sursea.example' }}</strong> so an administrator can reset your account, or open the
            <a href="{{ route('password.request') }}">dedicated recovery page</a>.
        </p>
    </div>
</div>
@endsection
