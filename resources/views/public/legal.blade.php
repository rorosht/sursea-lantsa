@extends('layouts.passenger')

@section('title', $pageTitle.' - SURSEA')

@section('content')
<section class="container" style="padding: 40px 20px 64px; max-width: 860px;">
    <div style="margin-bottom: 24px;">
        <span class="tag">{{ $eyebrow }}</span>
        <h1 style="margin: 10px 0 8px;">{{ $pageTitle }}</h1>
        <p class="muted">Effective Date: {{ $effectiveDate }} · SURSEA Maritime Development Office, Surigao City</p>
    </div>

    <div class="box" style="background: #fff; border: 1px solid var(--border, #e2e8f0); border-radius: 14px; padding: 28px 32px; display: grid; gap: 20px;">
        @foreach($sections as $section)
            <div>
                <h2 style="font-size: 1.05rem; margin: 0 0 6px;">{{ $section['heading'] }}</h2>
                <p style="margin: 0; line-height: 1.65; color: var(--muted, #475569);">{{ $section['body'] }}</p>
            </div>
        @endforeach

        <div style="padding-top: 16px; border-top: 1px solid var(--border, #e2e8f0); display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between;">
            <span class="muted" style="font-size: 0.9rem;">Questions? Contact <strong>{{ $supportContact }}</strong></span>
            <a href="{{ route('home') }}" class="btn btn-dark">Back to Home</a>
        </div>
    </div>
</section>

@include('partials.footer')
@endsection
