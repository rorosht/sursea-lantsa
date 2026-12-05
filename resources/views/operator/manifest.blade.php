@extends('layouts.panel')

@section('title', 'Passenger Manifest - Operator Portal')
@section('crumb', 'Passenger Manifest')

@section('content')
<div class="page-head">
    <div>
        <p class="eyebrow">OPERATOR OVERVIEW</p>
        <h1>Passenger manifest</h1>
        <p class="subtitle">The official passenger and baggage/cargo manifest of {{ session('user.lantsa', 'your vessel') }} across today’s crossings.</p>
    </div>
    <a href="{{ route('operator.manifest.export') }}" class="btn btn-blue">
        Export manifest @include('partials.icon', ['name' => 'download'])
    </a>
</div>

@php
    $activeManifests = array_filter($manifests, fn ($m) => ($m['status'] ?? '') !== 'Cancelled');
    $totalPax = array_sum(array_column($activeManifests, 'passengers'));
    $checkedInPax = array_sum(array_map(fn ($m) => ($m['status'] ?? '') === 'Checked in' ? (int) ($m['passengers'] ?? 0) : 0, $activeManifests));
    $reservedPax = max(0, $totalPax - $checkedInPax);
@endphp
<div class="stat-grid cols-3">
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Passengers</p>
            @include('partials.icon', ['name' => 'users'])
        </div>
        <p class="stat-number">{{ $totalPax }}</p>
        <p class="stat-note">Across today’s trips</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Checked in</p>
            @include('partials.icon', ['name' => 'check-square'])
        </div>
        <p class="stat-number">{{ $checkedInPax }}</p>
        <p class="stat-note">Ready to board</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Reserved</p>
            @include('partials.icon', ['name' => 'ticket'])
        </div>
        <p class="stat-number">{{ $reservedPax }}</p>
        <p class="stat-note">Not yet checked in</p>
    </div>
</div>

<section class="box">
    <h2>Passenger list</h2>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" placeholder="Search passenger, contact, cargo, or reference code">
        <select id="tableStatus" class="input-select">
            <option value="">All statuses</option>
            <option value="Checked in">Checked in</option>
            <option value="Reserved">Reserved</option>
            <option value="Waiting">Waiting</option>
            <option value="Moved to seat">Moved to seat</option>
            <option value="Cancelled">Cancelled</option>
        </select>
        <a href="{{ route('operator.manifest.export') }}" class="input-select export-link">Export list</a>
    </div>

    <div class="table-wrap">
        <table class="data manifest-table" id="filterTable">
            <thead>
                <tr>
                    <th>Reference</th>
                    <th>Passenger</th>
                    <th>Route</th>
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
                            @if(!empty($row['departure']) || !empty($row['date']))
                                <br><small class="muted">{{ $row['departure'] ?? '' }}@if(!empty($row['departure']) && !empty($row['date'])) · @endif{{ $row['date'] ?? '' }}</small>
                            @endif
                        </td>
                        <td class="manifest-num-cell"><strong>{{ $row['passengers'] }}</strong></td>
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
                                >View ticket</button>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="muted">No passengers on the manifest yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="table-note">Showing {{ count($manifests) }} passengers</p>
</section>

@include('partials.panel-ticket-modal')
@endsection
