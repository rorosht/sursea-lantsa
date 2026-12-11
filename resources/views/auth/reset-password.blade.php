@extends('layouts.auth')

@section('title', 'Set New Password - SURSEA Lantsa Hub')

@section('content')
<aside class="auth-side">
    <p class="auth-brand">SURSEA LANTSA HUB</p>
    <h1>Choose a new password.</h1>
    <p class="auth-text">Your identity has been verified. Create a strong new password for your SURSEA account.</p>

    <ul class="auth-steps">
        <li><span>01</span> Account ownership verified</li>
        <li><span>02</span> Enter a password with at least 6 characters</li>
        <li><span>03</span> Older sessions and tokens will be signed out</li>
    </ul>

    <p class="auth-foot">Connecting Surigao City and its island communities.</p>
</aside>

<section class="auth-card">
    <h2>Set New Password</h2>
    <p class="muted">Updating password for <strong>{{ $email }}</strong>.</p>

    @if(session('status'))
        <div class="alert success">{{ session('status') }}</div>
    @endif

    @if($errors->any())
        <div class="alert error-box">
            @foreach($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <input type="hidden" name="email" value="{{ old('email', $email) }}">

        <div class="auth-field">
            <label for="reset_password">New password</label>
            <input type="password" id="reset_password" name="password" placeholder="At least 6 characters" minlength="6" required>
        </div>

        <div class="auth-field">
            <label for="reset_password_confirmation">Confirm new password</label>
            <input type="password" id="reset_password_confirmation" name="password_confirmation" placeholder="Re-enter your new password" minlength="6" required>
        </div>

        <button type="submit" class="btn btn-blue btn-block">Save New Password</button>
    </form>

    <p class="switch-link switch-link-solo"><a href="{{ route('login') }}">Back to Log in</a></p>
</section>
@endsection
