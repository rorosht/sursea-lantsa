@extends('layouts.panel')

@section('title', 'Cargo Management - SURSEA')
@section('crumb', 'Cargo')

@section('content')
@php
    $pendingCount = count(array_filter($cargos, fn ($c) => $c['status'] === 'Pending'));
    $transitCount = count(array_filter($cargos, fn ($c) => $c['status'] === 'In transit'));
    $deliveredCount = count(array_filter($cargos, fn ($c) => $c['status'] === 'Delivered'));
    $failedCount = count(array_filter($cargos, fn ($c) => $c['status'] === 'Failed'));
@endphp

<div class="page-head">
    <div>
        <p class="eyebrow">ADMIN MANAGEMENT</p>
        <h1>Cargo</h1>
        <p class="subtitle">Monitor cargo registered by passengers, track loading status, and manage or remove failed cargo processes across all operators.</p>
    </div>

    <div class="head-filters">
        <button type="button" class="btn btn-blue" data-toggle-box="addCargoBox">
            @include('partials.icon', ['name' => 'plus']) Log cargo delivery
        </button>
        <a href="{{ route('admin.cargo.export') }}" class="btn btn-outline">
            Export cargo list @include('partials.icon', ['name' => 'download'])
        </a>
    </div>
</div>

<div class="stat-grid cols-4">
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Cargo registered</p>
            @include('partials.icon', ['name' => 'box'])
        </div>
        <p class="stat-number">{{ array_sum(array_map(fn ($c) => in_array($c['status'] ?? '', ['Cancelled', 'Failed'], true) ? 0 : (int) ($c['qty'] ?? 0), $cargos)) }}</p>
        <p class="stat-note">Items across the network</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Pending check-in</p>
            @include('partials.icon', ['name' => 'clock'])
        </div>
        <p class="stat-number">{{ $pendingCount }}</p>
        <p class="stat-note">Items awaiting check-in</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">In transit</p>
            @include('partials.icon', ['name' => 'ship'])
        </div>
        <p class="stat-number">{{ $transitCount }}</p>
        <p class="stat-note">Loaded on active vessels</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Delivered / Failed</p>
            @include('partials.icon', ['name' => 'check-square'])
        </div>
        <p class="stat-number">{{ $deliveredCount }}</p>
        <p class="stat-note">{{ $failedCount }} failed process(es)</p>
    </div>
</div>

{{-- Log new cargo delivery form box with dynamic multi-row cargo items + quantity + aligned delete icon --}}
<section class="box {{ $errors->any() && old('_form') === 'admin_add_cargo' ? '' : 'hidden' }}" id="addCargoBox">
    <div class="box-head">
        <div>
            <h2>Log a cargo delivery</h2>
            <p class="subtitle">Record cargo assigned to a lantsa crossing with multiple cargo items and quantities.</p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="addCargoBox">Close</button>
    </div>

    <form method="POST" action="{{ route('admin.cargo.store') }}">
        @csrf
        <input type="hidden" name="_form" value="admin_add_cargo">
        <div class="form-two">
            <div class="form-field">
                <label for="sender">Sender name</label>
                <input type="text" id="sender" name="sender" value="{{ old('sender') }}" placeholder="e.g. Robert Zabala" required>
            </div>
            <div class="form-field">
                <label for="sender_contact">Sender contact number</label>
                <input type="tel" id="sender_contact" name="sender_contact" value="{{ old('sender_contact') }}" placeholder="e.g. 09171234567" pattern="(?:\+63|63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}" title="Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567)" required>
            </div>
        </div>

        <div class="form-two">
            <div class="form-field">
                <label for="receiver">Receiver name</label>
                <input type="text" id="receiver" name="receiver" value="{{ old('receiver') }}" placeholder="e.g. Earl Fermillan" required>
            </div>
            <div class="form-field">
                <label for="receiver_contact">Receiver contact number</label>
                <input type="tel" id="receiver_contact" name="receiver_contact" value="{{ old('receiver_contact') }}" placeholder="e.g. 09187654321" pattern="(?:\+63|63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}" title="Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567)" required>
            </div>
        </div>

        @php
            $cargoVessels = [];
            foreach (\App\Http\Controllers\Controller::lantsaRecords() as $v) {
                if (($v['status'] ?? '') === 'Active' && ! in_array($v['lantsa'], $cargoVessels, true)) {
                    $cargoVessels[] = $v['lantsa'];
                }
            }
            if (empty($cargoVessels)) {
                $cargoVessels = ['MV Isla Norte', 'MV Marajaw', 'M/B Nonoc Express', 'M/B Alona Waves', 'M/B Island Voyager'];
            }

            $cargoRoutes = [];
            foreach (\App\Http\Controllers\Controller::tripScheduleRecords() as $t) {
                if (! empty($t['route']) && ! in_array($t['route'], $cargoRoutes, true)) {
                    $cargoRoutes[] = $t['route'];
                }
            }
            foreach (\App\Http\Controllers\Controller::lantsaRecords() as $v) {
                if (! empty($v['route']) && ! in_array($v['route'], $cargoRoutes, true)) {
                    $cargoRoutes[] = $v['route'];
                }
            }
            if (empty($cargoRoutes)) {
                $cargoRoutes = [
                    'Dinagat → Surigao City',
                    'Surigao City → Dinagat',
                    'Surigao City → Cabungaan',
                    'Surigao City → Cagdianao',
                    'Libjo → Surigao City',
                ];
            }
        @endphp

        <div class="form-two">
            <div class="form-field">
                <label for="lantsa">Assigned lantsa</label>
                <select id="lantsa" name="lantsa" class="input-select" style="width: 100%;" required>
                    @foreach($cargoVessels as $vesselOpt)
                        <option value="{{ $vesselOpt }}" @selected(old('lantsa') === $vesselOpt)>{{ $vesselOpt }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-field">
                <label for="route">Crossing route</label>
                <select id="route" name="route" class="input-select" style="width: 100%;" required>
                    @foreach($cargoRoutes as $routeOpt)
                        <option value="{{ $routeOpt }}" @selected(old('route') === $routeOpt)>{{ $routeOpt }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        @include('partials.panel-cargo-rows', ['listId' => 'adminCargoItemsList'])

        <div style="margin-top: 16px;">
            <button type="submit" class="btn btn-blue">Register cargo</button>
        </div>
    </form>
</section>

<section class="box">
    <div class="box-head">
        <div>
            <h2>Cargo deliveries</h2>
            <p class="subtitle">Track declared cargo items from port check-in to destination delivery, or delete failed cargo processes.</p>
        </div>
    </div>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" placeholder="Search tracking ID, sender, receiver, item, or lantsa">
        <select id="tableStatus" class="input-select">
            <option value="">All statuses</option>
            <option value="Pending">Pending</option>
            <option value="In transit">In transit</option>
            <option value="Delivered">Delivered</option>
            <option value="Cancelled">Cancelled</option>
            <option value="Failed">Failed</option>
        </select>
        <a href="{{ route('admin.cargo.export') }}" class="input-select export-link">Export list</a>
    </div>

    <div class="table-wrap">
        <table class="data cargo-table" id="filterTable">
            <thead>
                <tr>
                    <th>Tracking ID</th>
                    <th>Sender</th>
                    <th>Receiver</th>
                    <th>Items</th>
                    <th class="cargo-num-cell">Qty</th>
                    <th>Lantsa</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($cargos as $cargo)
                    @php
                        $cargoItemLabels = [];
                        foreach (explode(',', (string) ($cargo['items'] ?? '')) as $rawItem) {
                            $trimmedItem = trim($rawItem);
                            if ($trimmedItem !== '') {
                                $cargoItemLabels[] = $trimmedItem;
                            }
                        }
                    @endphp
                    <tr>
                        <td class="cargo-ref-cell"><strong>{{ $cargo['ref'] }}</strong></td>
                        <td class="cargo-party-cell">
                            <strong>{{ $cargo['sender'] }}</strong>
                            <small class="muted">{{ $cargo['sender_contact'] }}</small>
                        </td>
                        <td class="cargo-party-cell">
                            <strong>{{ $cargo['receiver'] }}</strong>
                            <small class="muted">{{ $cargo['receiver_contact'] }}</small>
                        </td>
                        <td class="cargo-items-cell">
                            @if(count($cargoItemLabels) > 0)
                                <div class="cargo-items-list">
                                    @foreach($cargoItemLabels as $itemLabel)
                                        <span class="cargo-item-chip">{{ $itemLabel }}</span>
                                    @endforeach
                                </div>
                            @else
                                <strong>{{ $cargo['items'] }}</strong>
                            @endif
                            <small class="cargo-items-meta">{{ $cargo['route'] }} · ₱{{ $cargo['fee'] }}</small>
                        </td>
                        <td class="cargo-num-cell"><strong>{{ $cargo['qty'] }}</strong></td>
                        <td class="cargo-vessel-cell">{{ $cargo['lantsa'] }}</td>
                        <td class="cargo-status-cell">
                            <span class="badge {{ \App\Http\Controllers\Controller::badge($cargo['status']) }}" data-status-badge>{{ $cargo['status'] }}</span>
                        </td>
                        <td class="cargo-action-cell">
                            <div class="cargo-actions">
                                @if($cargo['status'] === 'Pending')
                                    <div class="cargo-actions-row">
                                        <form method="POST" action="{{ route('admin.cargo.status', $cargo['ref']) }}">
                                            @csrf
                                            <input type="hidden" name="status" value="In transit">
                                            <button type="submit" class="btn btn-blue btn-sm">Load cargo</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.cargo.status', $cargo['ref']) }}">
                                            @csrf
                                            <input type="hidden" name="status" value="Failed">
                                            <button type="submit" class="btn btn-outline-red btn-sm">Mark failed</button>
                                        </form>
                                    </div>
                                @elseif($cargo['status'] === 'In transit')
                                    <div class="cargo-actions-row">
                                        <form method="POST" action="{{ route('admin.cargo.status', $cargo['ref']) }}">
                                            @csrf
                                            <input type="hidden" name="status" value="Delivered">
                                            <button type="submit" class="btn btn-blue btn-sm">Mark delivered</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.cargo.status', $cargo['ref']) }}">
                                            @csrf
                                            <input type="hidden" name="status" value="Failed">
                                            <button type="submit" class="btn btn-outline-red btn-sm">Mark failed</button>
                                        </form>
                                    </div>
                                @endif

                                <div class="cargo-actions-row">
                                    <button
                                        type="button"
                                        class="btn btn-outline btn-sm"
                                        data-preview-ticket="cargo"
                                        data-ref="{{ $cargo['ref'] }}"
                                        data-sender="{{ $cargo['sender'] }}"
                                        data-sender-contact="{{ $cargo['sender_contact'] }}"
                                        data-receiver="{{ $cargo['receiver'] }}"
                                        data-receiver-contact="{{ $cargo['receiver_contact'] }}"
                                        data-items="{{ $cargo['items'] }}"
                                        data-qty="{{ $cargo['qty'] }}"
                                        data-lantsa="{{ $cargo['lantsa'] }}"
                                        data-fee="₱{{ number_format((int) ($cargo['fee'] ?? ($cargo['qty'] * 25))) }}"
                                        data-status="{{ $cargo['status'] }}"
                                    >Ticket</button>

                                    <form method="POST" action="{{ route('admin.cargo.delete', $cargo['ref']) }}" onsubmit="return confirm('Delete this cargo process record?');">
                                        @csrf
                                        <button type="submit" class="btn btn-danger-outline btn-sm" title="Delete failed or cancelled cargo process">
                                            @include('partials.icon', ['name' => 'trash']) Delete
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="muted">No cargo deliveries logged yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="table-note">Showing {{ count($cargos) }} {{ count($cargos) === 1 ? 'delivery' : 'deliveries' }}</p>
</section>

<section class="box cream">
    <h2>Cargo weight &amp; vessel safety monitoring</h2>
    <p class="subtitle big-text">Agricultural produce, market bags, and commercial boxes must be declared prior to departure so operators and port officers can keep each outrigger within safe load limits.</p>
</section>

@include('partials.panel-ticket-modal')
@endsection
