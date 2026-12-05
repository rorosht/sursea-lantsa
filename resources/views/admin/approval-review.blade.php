@extends('layouts.panel')

@section('title', 'Review Operator - SURSEA')
@section('crumb', 'Operator Approvals')

@section('content')
<a href="{{ route('admin.approvals') }}" class="back-link">
    @include('partials.icon', ['name' => 'arrow-left']) Operator approvals
</a>

<div class="review-title">
    <h1>Review operator</h1>
    <span class="badge {{ \App\Http\Controllers\Controller::badge($app['status']) }}">
        {{ $app['status'] === 'Pending' ? 'Pending approval' : $app['status'] }}
    </span>
</div>
<p class="subtitle">{{ $app['id'] }} · Submitted {{ $app['submitted_long'] }}</p>

<div class="review-grid">
    <div>
        <section class="box">
            <h2>Business &amp; contact</h2>
            <div class="white-card">
                <h3>{{ $app['business'] }}</h3>
                <p class="muted">Passenger and cargo operator · Surigao City</p>
            </div>
            <div class="info-grid">
                <div>
                    <small>Registered owner</small>
                    <strong>{{ $app['owner'] }}</strong>
                </div>
                <div>
                    <small>Email address</small>
                    <strong>{{ $app['email'] }}</strong>
                </div>
                <div>
                    <small>Contact number</small>
                    <strong>{{ $app['contact'] }}</strong>
                </div>
                <div>
                    <small>Business address</small>
                    <strong>{{ $app['address'] }}</strong>
                </div>
            </div>
        </section>

        <section class="box">
            <div class="box-head">
                <h2>Submitted documents</h2>
                <span class="badge {{ count($documents) >= 3 ? 'green' : 'amber' }}">
                    {{ count($documents) }} of 3 {{ $app['status'] === 'Approved' ? 'verified' : 'uploaded' }}
                </span>
            </div>
            <div class="doc-list">
                @forelse($documents as $idx => $doc)
                    <div class="doc-item">
                        <span class="doc-icon">@include('partials.icon', ['name' => 'file'])</span>
                        <div>
                            <strong>{{ $doc['name'] }}</strong>
                            <small>{{ $doc['type'] ?? 'PDF' }} · {{ $doc['size'] ?? '' }}</small>
                        </div>
                        <a href="{{ route('admin.approvals.files', [$app['id'], $idx]) }}" class="doc-view">
                            View @include('partials.icon', ['name' => 'external'])
                        </a>
                    </div>
                @empty
                    <div class="white-card" style="margin-bottom: 0;">
                        <p class="muted">No PDF files were uploaded with this application.</p>
                    </div>
                @endforelse
            </div>
        </section>
    </div>

    <div class="review-right">
        <form method="POST" action="{{ route('admin.approvals.decide', $app['id']) }}" class="box">
            @csrf
            <h2>Review checklist</h2>
            <p class="subtitle">Confirm the required checks before making a decision.</p>

            <label class="check-line">
                <input type="checkbox" name="checks[]" value="business" @checked($app['status'] === 'Approved')>
                Business details confirmed
            </label>
            <label class="check-line">
                <input type="checkbox" name="checks[]" value="identity" @checked($app['status'] === 'Approved')>
                Operator identity verified
            </label>
            <label class="check-line">
                <input type="checkbox" name="checks[]" value="vessel" @checked($app['status'] === 'Approved')>
                Vessel PDF documents verified
            </label>

            <label class="note-label" for="note">Internal note / rejection reason (optional)</label>
            <textarea id="note" name="note" rows="3" placeholder="Add a note or reason for the operator...">{{ $app['decision_note'] ?? '' }}</textarea>

            <button type="submit" name="decision" value="Approved" id="approveBtn" class="btn btn-blue btn-block">
                @include('partials.icon', ['name' => 'check']) Approve operator
            </button>
            <button type="submit" name="decision" value="Needs info" class="btn btn-outline btn-block">
                @include('partials.icon', ['name' => 'message']) Request information
            </button>
            <button type="submit" name="decision" value="Rejected" class="btn btn-outline-red btn-block">
                @include('partials.icon', ['name' => 'x']) Reject application
            </button>

            <p class="small-note">If rejected, the operator will see a rejection error message when trying to log in.</p>
        </form>

        <form method="POST" action="{{ route('admin.approvals.delete', $app['id']) }}" class="box" onsubmit="return confirm('Delete this operator application permanently?');">
            @csrf
            <h2>Remove application</h2>
            <p class="subtitle" style="margin-bottom: 12px;">Delete rejected, duplicate, or invalid operator applications from the database.</p>
            <button type="submit" class="btn btn-danger-outline btn-block">
                @include('partials.icon', ['name' => 'trash']) Delete application
            </button>
        </form>

        <section class="box">
            <h2>Application activity</h2>
            <div class="timeline">
                <div>
                    <strong>Application received</strong>
                    <small>{{ $app['submitted'] }}</small>
                </div>
                <div>
                    <strong>PDF documents uploaded</strong>
                    <small>{{ count($documents) }} file(s)</small>
                </div>
                <div>
                    <strong>{{ $app['status'] === 'Pending' ? 'Awaiting admin decision' : 'Decision: '.$app['status'] }}</strong>
                    <small>Current status</small>
                </div>
            </div>
        </section>
    </div>
</div>
@endsection
