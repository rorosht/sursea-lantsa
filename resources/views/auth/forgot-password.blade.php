@extends('layouts.auth')

@section('title', 'Recover Account - SURSEA Lantsa Hub')

@section('content')
<aside class="auth-side">
    <p class="auth-brand">SURSEA LANTSA HUB</p>
    <h1>Recover your account access.</h1>
    <p class="auth-text">Verify your passenger or operator account details to set a new password securely.</p>

    <ul class="auth-steps">
        <li><span>01</span> Enter username, email, and mobile number</li>
        <li><span>02</span> Receive a single-use 60-minute reset token</li>
        <li><span>03</span> Set a fresh password and log right back in</li>
    </ul>

    <p class="auth-foot">Need offline assistance? Reach port support at {{ $supportContact ?? 'support@sursea.example' }}.</p>
</aside>

<section class="auth-card">
    <h2>Password Recovery</h2>
    <p class="muted">Enter your registered Passenger or Operator details to verify ownership.</p>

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

    <form method="POST" action="{{ route('password.email') }}">
        @csrf
        <input type="hidden" name="_form" value="forgot_password_page">

        <div class="auth-field">
            <label for="fp_username">Registered username</label>
            <input type="text" id="fp_username" name="username" value="{{ old('username') }}" placeholder="Enter your username" required>
        </div>

        <div class="auth-field">
            <label for="fp_email">Registered email address</label>
            <input type="email" id="fp_email" name="email" value="{{ old('email') }}" placeholder="Enter your registered email" required>
        </div>

        <div class="auth-field">
            <label for="fp_contact">Registered mobile number</label>
            <input type="text" id="fp_contact" name="contact" value="{{ old('contact') }}" placeholder="09171234567" required>
        </div>

        <button type="submit" class="btn btn-blue btn-block">Verify &amp; Reset Password</button>
    </form>

    <p class="switch-link">Remembered your password? <a href="{{ route('login') }}">Back to Log in</a></p>
</section>
@endsection
