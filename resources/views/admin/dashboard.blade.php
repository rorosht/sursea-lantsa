@extends('layouts.panel')

@section('title', 'Admin Dashboard - SURSEA')
@section('crumb', 'Dashboard')

@section('content')
<div class="page-head">
    <div>
        <p class="eyebrow">ADMIN OVERVIEW</p>
        <h1>Operations at a glance</h1>
        <p class="subtitle">Manage operators, crossings, and island connections.</p>
    </div>

    <form method="GET" action="{{ route('admin.dashboard') }}" class="head-filters">
        <select name="route" class="pill-select cream" aria-label="Filter dashboard by route" onchange="this.form.submit()">
            <option value="all" @selected(($selectedRoute ?? 'all') === 'all')>All routes</option>
            @foreach($availableRoutes ?? [] as $routeOption)
                <option value="{{ $routeOption }}" @selected(($selectedRoute ?? 'all') === $routeOption)>{{ $routeOption }}</option>
            @endforeach
        </select>
        <select name="period" class="pill-select outline" aria-label="Filter dashboard by period" onchange="this.form.submit()">
            <option value="daily" @selected(($selectedPeriod ?? 'daily') === 'daily')>Today</option>
            <option value="weekly" @selected(($selectedPeriod ?? 'daily') === 'weekly')>This week</option>
            <option value="monthly" @selected(($selectedPeriod ?? 'daily') === 'monthly')>This month</option>
        </select>
    </form>
</div>

<div class="stat-grid cols-4">
    <div class="stat-card">
        <div class="stat-top"><p class="stat-label">Pending Approvals</p>@include('partials.icon', ['name' => 'shield'])</div>
        <p class="stat-number">{{ $pending }}</p>
        <p class="stat-note">Applications to review</p>
    </div>
    <div class="stat-card">
        <div class="stat-top"><p class="stat-label">Active Operators</p>@include('partials.icon', ['name' => 'users'])</div>
        <p class="stat-number">{{ $activeOperatorsCount }}</p>
        <p class="stat-note">Approved businesses</p>
    </div>
    <div class="stat-card">
        <div class="stat-top"><p class="stat-label">Active Lantsas</p>@include('partials.icon', ['name' => 'ship'])</div>
        <p class="stat-number">{{ $activeLantsasCount }}</p>
        <p class="stat-note">Registered vessels</p>
    </div>
    <div class="stat-card">
        <div class="stat-top"><p class="stat-label">Trips Today</p>@include('partials.icon', ['name' => 'calendar'])</div>
        <p class="stat-number">{{ $tripsTodayCount }}</p>
        <p class="stat-note">Across all operators</p>
    </div>
</div>

{{-- Operator approvals --}}
<section class="box">
    <div class="box-head">
        <div>
            <h2>Operator approvals</h2>
            <p class="subtitle">Review new businesses before they go live.</p>
        </div>
        <a href="{{ route('admin.approvals') }}" class="link-arrow">View all ({{ $totalApplications }}) @include('partials.icon', ['name' => 'arrow-right'])</a>
    </div>

    @include('admin.approval-table', ['applications' => $applications])
</section>

{{-- Bottom row --}}
<div class="two-col">
    <section class="box">
        <div class="box-head">
            <h2>Lantsa &amp; Routes</h2>
            <a href="{{ route('admin.module', 'lantsa-routes') }}" class="link-arrow" aria-label="Open Lantsa and Routes">@include('partials.icon', ['name' => 'arrow-right'])</a>
        </div>
        <div class="lantsa-list">
            @forelse($lantsas as $lantsa)
                <div class="lantsa-item">
                    <div>
                        <strong>{{ $lantsa[0] }}@if(!empty($lantsa[3])) <span class="muted" style="font-weight:500;">· {{ $lantsa[3] }}</span>@endif</strong>
                        <small>{{ $lantsa[1] }}</small>
                    </div>
                    <span class="badge {{ \App\Http\Controllers\Controller::badge($lantsa[2]) }}">{{ $lantsa[2] }}</span>
                </div>
            @empty
                <p class="muted">No vessels registered yet.</p>
            @endforelse
        </div>
    </section>

    <section class="box daily-box">
        <h2>{{ $periodLabel ?? 'Daily report' }}</h2>
        <p class="subtitle">A snapshot of {{ ($selectedRoute ?? 'all') === 'all' ? 'all' : $selectedRoute }} crossings.</p>
        <dl class="daily-list">
            @foreach($report as $label => $value)
                <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
            @endforeach
        </dl>
        <a href="{{ route('admin.reports.export', ['period' => $selectedPeriod ?? 'daily']) }}" class="btn btn-blue btn-block">Export report @include('partials.icon', ['name' => 'download'])</a>
    </section>
</div>
@endsection