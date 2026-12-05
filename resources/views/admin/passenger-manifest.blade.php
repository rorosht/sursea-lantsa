@extends('layouts.panel')

@section('title', 'Passenger Manifest - SURSEA')
@section('crumb', 'Passenger Manifest')

@section('content')
@php
    $activeManifests = array_filter($manifests, fn ($m) => ($m['status'] ?? '') !== 'Cancelled');
    $checkedInCount = count(array_filter($manifests, fn ($m) => $m['status'] === 'Checked in'));
    $reservedCount = count(array_filter($manifests, fn ($m) => $m['status'] === 'Reserved'));
    $waitingCount = count(array_filter($manifests, fn ($m) => $m['status'] === 'Waiting'));
    $totalActivePax = array_sum(array_column($activeManifests, 'passengers'));
@endphp

<div class="page-head">
    <div>
        <p class="eyebrow">ADMIN MANAGEMENT</p>
        <h1>Passenger manifest</h1>
        <p class="subtitle">Check the passenger list, scan QR tickets for Cargo, Passengers, and Waiting List Passengers, and manage boarding across all operators.</p>
    </div>

    <div class="head-filters">
        <button type="button" class="btn btn-blue" data-toggle-box="addManifestBox">
            @include('partials.icon', ['name' => 'plus']) Add passenger
        </button>
        <a href="{{ route('admin.manifest.export') }}" class="btn btn-outline">
            Export manifest @include('partials.icon', ['name' => 'download'])
        </a>
    </div>
</div>

<div class="stat-grid cols-4">
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Checked in</p>
            @include('partials.icon', ['name' => 'check-square'])
        </div>
        <p class="stat-number">{{ $checkedInCount }}</p>
        <p class="stat-note">Verified &amp; ready to board</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Reserved</p>
            @include('partials.icon', ['name' => 'ticket'])
        </div>
        <p class="stat-number">{{ $reservedCount }}</p>
        <p class="stat-note">Waiting to check in</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">On waiting list</p>
            @include('partials.icon', ['name' => 'waiting'])
        </div>
        <p class="stat-number">{{ $waitingCount }}</p>
        <p class="stat-note">Passengers in queue</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Total passengers</p>
            @include('partials.icon', ['name' => 'users'])
        </div>
        <p class="stat-number">{{ $totalActivePax }}</p>
        <p class="stat-note">Across today’s crossings</p>
    </div>
</div>

{{-- QR Ticket Scanner for Passengers, Waiting List Passengers, and Cargo --}}
@include('partials.qr-scanner-box', [
    'verifyAction' => route('admin.manifest.verify'),
    'lookupUrl' => route('admin.manifest.lookup'),
    'scannerTitle' => 'QR Ticket Scanner (Passengers, Waiting List & Cargo)',
    'scannerSubtitle' => 'Scan or upload a digital QR ticket for reserved passengers, waiting list passengers, or cargo shipments at Surigao Port.'
])

{{-- Add walk-in / manual passenger entry form box --}}
<section class="box {{ $errors->any() && old('_form') === 'admin_add_manifest' ? '' : 'hidden' }}" id="addManifestBox">
    <div class="box-head">
        <div>
            <h2>Add passenger to manifest</h2>
            <p class="subtitle">Log a walk-in passenger or manual port reservation onto an active crossing.</p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="addManifestBox">Close</button>
    </div>

    <form method="POST" action="{{ route('admin.manifest.store') }}">
        @csrf
        <input type="hidden" name="_form" value="admin_add_manifest">
        <div class="form-two">
            <div class="form-field">
                <label for="name">Passenger full name</label>
                <input type="text" id="name" name="name" value="{{ old('name') }}" placeholder="e.g. Juan Dela Cruz" required>
            </div>
            <div class="form-field">
                <label for="contact">Contact number</label>
                <input type="tel" id="contact" name="contact" value="{{ old('contact') }}" placeholder="e.g. 09171234567" pattern="(?:\+63|63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}" title="Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567)" required>
            </div>
        </div>

        @php
            $manifestVessels = [];
            foreach (\App\Http\Controllers\Controller::lantsaRecords() as $v) {
                if (($v['status'] ?? '') === 'Active' && ! in_array($v['lantsa'], $manifestVessels, true)) {
                    $manifestVessels[] = $v['lantsa'];
                }
            }
            if (empty($manifestVessels)) {
                $manifestVessels = ['MV Isla Norte', 'MV Marajaw', 'M/B Nonoc Express', 'M/B Alona Waves', 'M/B Island Voyager'];
            }

            $manifestRoutes = [];
            foreach (\App\Http\Controllers\Controller::tripScheduleRecords() as $t) {
                if (! empty($t['route']) && ! in_array($t['route'], $manifestRoutes, true)) {
                    $manifestRoutes[] = $t['route'];
                }
            }
            foreach (\App\Http\Controllers\Controller::lantsaRecords() as $v) {
                if (! empty($v['route']) && ! in_array($v['route'], $manifestRoutes, true)) {
                    $manifestRoutes[] = $v['route'];
                }
            }
            if (empty($manifestRoutes)) {
                $manifestRoutes = [
                    'Surigao City → Dinagat',
                    'Dinagat → Surigao City',
                    'Surigao City → Cabungaan',
                    'Surigao City → Cagdianao',
                    'Surigao City → Del Carmen',
                    'Libjo → Surigao City',
                    'San Jose → Surigao City',
                ];
            }
        @endphp

        <div class="form-two">
            <div class="form-field">
                <label for="route">Crossing route</label>
                <select id="route" name="route" class="input-select" style="width: 100%;" required>
                    @foreach($manifestRoutes as $routeOpt)
                        <option value="{{ $routeOpt }}" @selected(old('route') === $routeOpt)>{{ $routeOpt }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-field">
                <label for="lantsa">Assigned lantsa</label>
                <select id="lantsa" name="lantsa" class="input-select" style="width: 100%;" required>
                    @foreach($manifestVessels as $vesselOpt)
                        <option value="{{ $vesselOpt }}" @selected(old('lantsa') === $vesselOpt)>{{ $vesselOpt }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="form-two">
            <div class="form-field">
                <label for="passengers">Number of passengers</label>
                <input type="number" id="passengers" name="passengers" min="1" max="20" value="{{ old('passengers', 1) }}" required>
            </div>
            <div class="form-field">
                <label for="status">Boarding status</label>
                <select id="status" name="status" class="input-select" style="width: 100%;" required>
                    <option value="Checked in" @selected(old('status', 'Checked in') === 'Checked in')>Checked in</option>
                    <option value="Reserved" @selected(old('status') === 'Reserved')>Reserved</option>
                    <option value="Waiting" @selected(old('status') === 'Waiting')>Waiting</option>
                </select>
            </div>
        </div>

        <button type="submit" class="btn btn-blue">Add to manifest</button>
    </form>
</section>

<section class="box">
    <div class="box-head">
        <div>
            <h2>Passenger list</h2>
            <p class="subtitle">Official manifest records across all scheduled crossings.</p>
        </div>
    </div>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" value="{{ request('search') }}" placeholder="Search passenger, reference code, route, or lantsa">
        <select id="tableStatus" class="input-select">
            <option value="">All statuses</option>
            <option value="Checked in">Checked in</option>
            <option value="Reserved">Reserved</option>
            <option value="Waiting">Waiting</option>
            <option value="Moved to seat">Moved to seat</option>
            <option value="Cancelled">Cancelled</option>
        </select>
        <a href="{{ route('admin.manifest.export') }}" class="input-select export-link">Export list</a>
    </div>

    <div class="table-wrap">
        <table class="data manifest-table" id="filterTable">
            <thead>
                <tr>
                    <th>Reference</th>
                    <th>Passenger</th>
                    <th>Route</th>
                    <th>Lantsa</th>
                    <th class="manifest-num-cell">Passengers</th>
                    <th>Cargo</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($manifests as $row)
                    @php
                        $paxCargoLabels = [];
                        if (($row['cargo_qty'] ?? 0) > 0) {
                            foreach (explode(',', (string) ($row['cargo_desc'] ?? '')) as $rawCargoLabel) {
                                $trimmedCargoLabel = trim($rawCargoLabel);
                                if ($trimmedCargoLabel !== '' && strtolower($trimmedCargoLabel) !== 'none') {
                                    $paxCargoLabels[] = $trimmedCargoLabel;
                                }
                            }
                            if (empty($paxCargoLabels)) {
                                $paxCargoLabels[] = $row['cargo_qty'].' item(s)';
                            }
                        }
                    @endphp
                    <tr>
                        <td class="manifest-ref-cell"><strong>{{ $row['ref'] }}</strong></td>
                        <td class="manifest-party-cell">
                            <strong>{{ $row['name'] }}</strong>
                            <small class="muted">{{ $row['contact'] }}</small>
                        </td>
                        <td class="manifest-route-cell">
                            <strong>{{ $row['route'] }}</strong>
                            <br>
                            <small class="muted">{{ $row['departure'] }} · {{ $row['date'] }}</small>
                        </td>
                        <td>{{ $row['lantsa'] }}</td>
                        <td class="manifest-num-cell">
                            <strong>{{ $row['passengers'] }}</strong>
                            <br><small class="muted">₱{{ $row['total'] }}</small>
                        </td>
                        <td class="manifest-cargo-cell">
                            @if(count($paxCargoLabels) > 0)
                                <div class="cargo-items-list">
                                    @foreach($paxCargoLabels as $cargoLabel)
                                        <span class="cargo-item-chip">{{ $cargoLabel }}</span>
                                    @endforeach
                                </div>
                            @else
                                <span class="muted">None</span>
                            @endif
                        </td>
                        <td class="manifest-status-cell">
                            <span class="badge {{ \App\Http\Controllers\Controller::badge($row['status']) }}" data-status-badge>{{ $row['status'] }}</span>
                        </td>
                        <td class="manifest-action-cell">
                            <div class="action-group">
                                @if(in_array($row['status'], ['Reserved', 'Moved to seat'], true))
                                    <form method="POST" action="{{ route('admin.manifest.status', $row['ref']) }}">
                                        @csrf
                                        <input type="hidden" name="status" value="Checked in">
                                        <button type="submit" class="btn btn-blue btn-sm">Check in</button>
                                    </form>
                                @elseif($row['status'] === 'Waiting')
                                    <form method="POST" action="{{ route('admin.manifest.status', $row['ref']) }}">
                                        @csrf
                                        <input type="hidden" name="status" value="Moved to seat">
                                        <button type="submit" class="btn btn-blue btn-sm">Move to seat</button>
                                    </form>
                                @endif

                                <button
                                    type="button"
                                    class="btn btn-outline btn-sm"
                                    data-preview-ticket="passenger"
                                    data-ref="{{ $row['ref'] }}"
                                    data-name="{{ $row['name'] }}"
                                    data-passengers="{{ $row['passengers'] }}"
                                    data-cargo="{{ $row['cargo_qty'] }}"
                                    data-route="{{ $row['route'] }}, {{ $row['date'] }}, {{ $row['departure'] }}"
                                    data-lantsa="{{ $row['lantsa'] }}"
                                    data-contact="{{ $row['contact'] }}"
                                    data-total="{{ $row['total'] }}"
                                    data-status="{{ $row['status'] }}"
                                >Ticket</button>

                                <form method="POST" action="{{ route('admin.manifest.delete', $row['ref']) }}" onsubmit="return confirm('Delete this manifest record?');">
                                    @csrf
                                    <button type="submit" class="btn btn-danger-outline btn-sm" title="Delete manifest record">
                                        @include('partials.icon', ['name' => 'trash']) Delete
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="muted">No passenger manifest entries yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="table-note">Showing {{ count($manifests) }} records</p>
</section>

<section class="box cream">
    <h2>Port boarding &amp; Coast Guard manifest compliance</h2>
    <p class="subtitle big-text">All passengers must present a valid reservation reference code or digital QR ticket at Surigao Port check-in before boarding. Waitlisted passengers are automatically notified when a seat becomes available.</p>
</section>

@include('partials.panel-ticket-modal')
@endsection
