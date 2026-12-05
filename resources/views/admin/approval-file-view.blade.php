@extends('layouts.panel')

@section('title', 'Check Operator Files - '.$app['business'].' - SURSEA')
@section('crumb', 'Check Operator Files')

@section('content')
<div style="display: flex; align-items: center; gap: 18px; flex-wrap: wrap; margin-bottom: 14px;">
    <a href="{{ route('admin.approvals.show', $app['id']) }}" class="back-link" style="margin-bottom: 0;">
        @include('partials.icon', ['name' => 'arrow-left']) Back to operator review
    </a>
    <span class="muted">·</span>
    <a href="{{ route('admin.approvals') }}" class="back-link" style="margin-bottom: 0;">
        All operator approvals
    </a>
</div>

<div class="review-title">
    <h1>Submitted PDF Files · {{ $app['business'] }}</h1>
    <span class="badge {{ \App\Http\Controllers\Controller::badge($app['status']) }}">
        {{ $app['status'] === 'Pending' ? 'Pending approval' : $app['status'] }}
    </span>
</div>
<p class="subtitle">
    {{ $app['id'] }} · Owner: <strong>{{ $app['owner'] }}</strong> ({{ $app['email'] }}) · Vessel: <strong>{{ $app['lantsa'] }}</strong>
</p>

<div class="review-grid" style="margin-top: 22px;">
    <div>
        @if($activeDoc)
            <section class="box">
                <div class="box-head">
                    <div>
                        <h2 class="with-icon">
                            @include('partials.icon', ['name' => 'file'])
                            {{ $activeDoc['name'] }}
                        </h2>
                        <p class="subtitle">
                            {{ $activeDoc['type'] ?? 'PDF' }} · {{ $activeDoc['size'] ?? '' }} · Uploaded {{ $activeDoc['uploaded_at'] ?? 'Today' }}
                        </p>
                    </div>
                    <div class="action-group">
                        <a href="{{ route('admin.approvals.file-stream', [$app['id'], $activeIndex]) }}" target="_blank" rel="noopener" class="btn btn-outline btn-sm">
                            Open in new tab @include('partials.icon', ['name' => 'external'])
                        </a>
                        <a href="{{ route('admin.approvals.file-stream', [$app['id'], $activeIndex, 'download' => 1]) }}" class="btn btn-blue btn-sm">
                            @include('partials.icon', ['name' => 'download']) Download PDF
                        </a>
                    </div>
                </div>

                <div style="background: #1e293b; border-radius: 10px; overflow: hidden; border: 1px solid #cbd5e1;">
                    <iframe
                        src="{{ route('admin.approvals.file-stream', [$app['id'], $activeIndex]) }}"
                        title="{{ $activeDoc['name'] }}"
                        style="width: 100%; height: 680px; border: none; display: block; background: #fff;"
                    ></iframe>
                </div>
            </section>
        @else
            <section class="box">
                <h2>No PDF files uploaded</h2>
                <p class="subtitle">This operator application does not have any uploaded PDF documents attached.</p>
            </section>
        @endif
    </div>

    <div class="review-right">
        <section class="box">
            <div class="box-head" style="margin-bottom: 12px;">
                <h2>Uploaded files ({{ count($documents) }})</h2>
            </div>
            <div class="doc-list">
                @forelse($documents as $idx => $doc)
                    <a
                        href="{{ route('admin.approvals.files', [$app['id'], $idx]) }}"
                        class="doc-item"
                        style="text-decoration: none; border: 2px solid {{ $idx === $activeIndex ? 'var(--blue)' : 'transparent' }};"
                    >
                        <span class="doc-icon">@include('partials.icon', ['name' => 'file'])</span>
                        <div>
                            <strong>{{ $doc['name'] }}</strong>
                            <small>{{ $doc['type'] ?? 'PDF' }} · {{ $doc['size'] ?? '' }}</small>
                        </div>
                        <span class="badge {{ $idx === $activeIndex ? 'blue' : 'grey' }}">
                            {{ $idx === $activeIndex ? 'Viewing' : 'Open' }}
                        </span>
                    </a>
                @empty
                    <p class="muted" style="font-size: 0.85rem;">No PDF documents uploaded.</p>
                @endforelse
            </div>
        </section>

        <form method="POST" action="{{ route('admin.approvals.decide', $app['id']) }}" class="box">
            @csrf
            <h2>Application decision</h2>
            <p class="subtitle">Approve or reject this operator after checking their submitted PDF documents.</p>

            <label class="note-label" for="note">Admin note / reason (optional)</label>
            <textarea id="note" name="note" rows="3" placeholder="Add a note or rejection reason...">{{ $app['decision_note'] ?? '' }}</textarea>

            @if($app['status'] === 'Approved')
                <div class="alert success" style="margin-bottom: 10px;">This operator application is already approved.</div>
            @else
                <a href="{{ route('admin.approvals.show', $app['id']) }}" class="btn btn-blue btn-block">
                    @include('partials.icon', ['name' => 'check']) Complete Verification Checklist
                </a>
            @endif
            <button type="submit" name="decision" value="Needs info" class="btn btn-outline btn-block" @disabled($app['status'] === 'Approved')>
                @include('partials.icon', ['name' => 'message']) Request information
            </button>
            <button type="submit" name="decision" value="Rejected" class="btn btn-outline-red btn-block" @disabled($app['status'] === 'Approved')>
                @include('partials.icon', ['name' => 'x']) Reject application
            </button>
        </form>
    </div>
</div>
@endsection
