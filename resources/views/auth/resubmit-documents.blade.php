@extends('layouts.auth')

@section('title', 'Resubmit Operator Documents - SURSEA Lantsa Hub')

@section('content')
<aside class="auth-side">
    <p class="auth-brand">SURSEA LANTSA HUB</p>
    <h1>Update operator documents.</h1>
    <p class="auth-text">Submit corrected PDF compliance files for your operator application so the port administrator can complete your review.</p>

    <ul class="auth-steps">
        <li><span>01</span> Verify your operator credentials</li>
        <li><span>02</span> Upload corrected PDF file(s)</li>
        <li><span>03</span> Wait for admin re-review</li>
    </ul>

    <p class="auth-foot">Accepted format: PDF up to 5 MB per document.</p>
</aside>

<section class="auth-card">
    <h2>Resubmit operator requirements</h2>
    <p class="muted">Upload only the corrected PDF file(s) needed; existing valid PDFs remain on file unless replaced.</p>

    @if(!empty($resubmitPrompt['note']))
        <div class="alert info" style="margin-bottom: 14px;">
            <div>
                <strong>Administrator review note ({{ $resubmitPrompt['status'] ?? 'Needs info' }}):</strong>
                <div>{{ $resubmitPrompt['note'] }}</div>
            </div>
        </div>
    @endif

    @if($errors->any())
        <div class="alert error-box">
            @foreach($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('operator.resubmit.submit') }}" enctype="multipart/form-data">
        @csrf

        <div class="auth-grid">
            <div class="auth-field">
                <label for="resubmit_username">Operator username or email</label>
                <input
                    type="text"
                    id="resubmit_username"
                    name="username"
                    value="{{ old('username', $prefillUsername ?? '') }}"
                    placeholder="Enter username or email"
                    class="{{ $errors->has('username') ? 'is-invalid' : '' }}"
                    required
                >
                <span class="field-error">@error('username'){{ $message }}@enderror</span>
            </div>
            <div class="auth-field">
                <label for="resubmit_password">Password</label>
                <input
                    type="password"
                    id="resubmit_password"
                    name="password"
                    placeholder="••••••••••••"
                    class="{{ $errors->has('password') ? 'is-invalid' : '' }}"
                    required
                >
                <span class="field-error">@error('password'){{ $message }}@enderror</span>
            </div>
        </div>

        <span class="label" style="margin-top: 6px;">Replacement PDF documents</span>
        <div class="auth-grid auth-grid-3">
            <div class="auth-field">
                <label for="resubmit_business_permit">Business permit (PDF)</label>
                <input
                    type="file"
                    id="resubmit_business_permit"
                    name="documents[business_permit]"
                    accept=".pdf,application/pdf"
                    class="{{ $errors->has('documents.business_permit') ? 'is-invalid' : '' }}"
                >
                <span class="field-error">@error('documents.business_permit'){{ $message }}@enderror</span>
            </div>
            <div class="auth-field">
                <label for="resubmit_government_id">Government-issued ID (PDF)</label>
                <input
                    type="file"
                    id="resubmit_government_id"
                    name="documents[government_id]"
                    accept=".pdf,application/pdf"
                    class="{{ $errors->has('documents.government_id') ? 'is-invalid' : '' }}"
                >
                <span class="field-error">@error('documents.government_id'){{ $message }}@enderror</span>
            </div>
            <div class="auth-field">
                <label for="resubmit_vessel_registration">Vessel registration (PDF)</label>
                <input
                    type="file"
                    id="resubmit_vessel_registration"
                    name="documents[vessel_registration]"
                    accept=".pdf,application/pdf"
                    class="{{ $errors->has('documents.vessel_registration') ? 'is-invalid' : '' }}"
                >
                <span class="field-error">@error('documents.vessel_registration'){{ $message }}@enderror</span>
            </div>
        </div>

        <button type="submit" class="btn btn-blue btn-block" style="margin-top: 10px;">Submit updated PDF files</button>
    </form>

    <p class="switch-link switch-link-solo"><a href="{{ route('login', ['role' => 'operator']) }}">Back to Operator log in</a></p>
</section>
@endsection
