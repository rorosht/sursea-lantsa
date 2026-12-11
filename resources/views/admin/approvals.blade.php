@extends('layouts.panel')

@section('title', 'Operator & Route Approvals - SURSEA')
@section('crumb', 'Operator Approvals')

@section('content')
<a href="{{ route('admin.dashboard') }}" class="back-link">
    @include('partials.icon', ['name' => 'arrow-left']) Back to dashboard
</a>

<div class="review-title">
    <h1>Operator &amp; Route Approvals</h1>
    <span class="badge amber">{{ $pending }} operator · {{ $pendingRouteReqs }} route pending</span>
</div>
<p class="subtitle">Review new operator business registrations and approve or reject route requests submitted by active operators.</p>

<section class="box" style="margin-top: 22px;">
    <div class="box-head">
        <div>
            <h2>Operator business applications</h2>
            <p class="subtitle">Review new businesses, verify permits, or reject/delete invalid applications before they go live.</p>
        </div>
    </div>

    @include('admin.approval-table', ['applications' => $applications])
</section>
@endsection
