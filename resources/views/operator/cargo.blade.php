@extends('layouts.panel')

@section('title', 'Cargo Management - Operator Portal')
@section('crumb', 'Cargo')

@section('content')
<div class="page-head">
    <div>
        <p class="eyebrow">OPERATOR OVERVIEW</p>
        <h1>Cargo</h1>
        <p class="subtitle">Record, price, and monitor cargo assigned to {{ session('user.lantsa', 'your vessel') }} across each crossing.</p>
    </div>
    <button type="button" class="btn btn-blue" data-toggle-box="opAddCargoBox">
        @include('partials.icon', ['name' => 'plus']) Record cargo
    </button>
</div>

@php
    $pendingCargo = count(array_filter($cargos, fn ($c) => ($c['status'] ?? '') === 'Pending'));
    $transitCargo = count(array_filter($cargos, fn ($c) => ($c['status'] ?? '') === 'In transit'));
    $deliveredCargo = count(array_filter($cargos, fn ($c) => ($c['status'] ?? '') === 'Delivered'));
@endphp
<div class="stat-grid cols-3">
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Cargo pending</p>
            @include('partials.icon', ['name' => 'box'])
        </div>
        <p class="stat-number">{{ $pendingCargo }}</p>
        <p class="stat-note">Items awaiting check-in</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">In transit</p>
            @include('partials.icon', ['name' => 'ship'])
        </div>
        <p class="stat-number">{{ $transitCargo }}</p>
        <p class="stat-note">Already on board</p>
    </div>
    <div class="stat-card">
        <div class="stat-top">
            <p class="stat-label">Delivered</p>
            @include('partials.icon', ['name' => 'check-square'])
        </div>
        <p class="stat-number">{{ $deliveredCargo }}</p>
        <p class="stat-note">Already received</p>
    </div>
</div>

{{-- Manual Record Cargo Box --}}
<section class="box {{ $errors->any() && old('_form') === 'op_add_cargo' ? '' : 'hidden' }}" id="opAddCargoBox">
    <div class="box-head">
        <div>
            <h2>Record cargo for {{ session('user.lantsa', 'your vessel') }}</h2>
            <p class="subtitle">Log cargo packages brought by senders or passengers at the port.</p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="opAddCargoBox">Close</button>
    </div>

    <form method="POST" action="{{ route('operator.cargo.store') }}">
        @csrf
        <input type="hidden" name="_form" value="op_add_cargo">
        <div class="form-two">
            <div class="form-field">
                <label for="sender">Sender name</label>
                <input type="text" id="sender" name="sender" value="{{ old('_form') === 'op_add_cargo' ? old('sender') : '' }}" placeholder="e.g. Robert Zabala" required>
            </div>
            <div class="form-field">
                <label for="sender_contact">Sender contact number</label>
                <input type="tel" id="sender_contact" name="sender_contact" value="{{ old('_form') === 'op_add_cargo' ? old('sender_contact') : '' }}" placeholder="e.g. 09171234567" pattern="(?:\+63|63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}" title="Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567)" required>
            </div>
        </div>
        <div class="form-two">
            <div class="form-field">
                <label for="receiver">Receiver name</label>
                <input type="text" id="receiver" name="receiver" value="{{ old('_form') === 'op_add_cargo' ? old('receiver') : '' }}" placeholder="e.g. Earl Fermillan" required>
            </div>
            <div class="form-field">
                <label for="receiver_contact">Receiver contact number</label>
                <input type="tel" id="receiver_contact" name="receiver_contact" value="{{ old('_form') === 'op_add_cargo' ? old('receiver_contact') : '' }}" placeholder="e.g. 09187654321" pattern="(?:\+63|63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}" title="Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567)" required>
            </div>
        </div>
        @php
            $approvedOperatorRoutes = \App\Http\Controllers\Controller::operatorRoutes();
        @endphp
        <div class="form-two">
            <div class="form-field">
                <label for="cargo_route">Approved route</label>
                <select id="cargo_route" name="route" class="input-select" style="width: 100%;" required>
                    @forelse($approvedOperatorRoutes as $approvedRoute)
                        <option value="{{ $approvedRoute['route'] }}" @selected(old('_form') === 'op_add_cargo' && old('route') === $approvedRoute['route'])>{{ $approvedRoute['route'] }} ({{ $approvedRoute['port'] }})</option>
                    @empty
                        <option value="">No approved routes yet</option>
                    @endforelse
                </select>
            </div>
            <div class="form-field">
                <label for="cargo_fee">Total cargo amount (₱) — optional auto-calculated at ₱25/item</label>
                <input type="number" id="cargo_fee" name="fee" min="0" value="{{ old('_form') === 'op_add_cargo' ? old('fee') : '' }}" placeholder="Leave blank for ₱25 × total qty">
            </div>
        </div>

        @include('partials.panel-cargo-rows', ['listId' => 'opCargoItemsList'])

        <div style="margin-top: 16px;">
            <button type="submit" class="btn btn-blue">Save cargo entry</button>
        </div>
    </form>
</section>

{{-- Set Amount Total Box --}}
<section class="box {{ $errors->any() && old('_form') === 'op_amount_cargo' ? '' : 'hidden' }}" id="opSetAmountCargoBox">
    <div class="box-head">
        <div>
            <h2>Set cargo total amount</h2>
            <p class="subtitle">Set or adjust the total freight amount (₱) for the selected cargo shipment.</p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="opSetAmountCargoBox">Close</button>
    </div>

    <form method="POST" action="{{ route('operator.cargo.amount') }}">
        @csrf
        <input type="hidden" name="_form" value="op_amount_cargo">
        <input type="hidden" name="ref" id="amount_cargo_ref" value="{{ old('_form') === 'op_amount_cargo' ? old('ref') : '' }}">
        <div class="form-two">
            <div class="form-field">
                <label for="amount_cargo_display">Cargo reference &amp; sender</label>
                <input type="text" id="amount_cargo_display" readonly>
            </div>
            <div class="form-field">
                <label for="amount_cargo_fee">Total amount (₱)</label>
                <input type="number" id="amount_cargo_fee" name="fee" min="0" value="{{ old('_form') === 'op_amount_cargo' ? old('fee') : '' }}" required>
            </div>
        </div>
        <button type="submit" class="btn btn-blue">Save total amount</button>
    </form>
</section>

{{-- Edit Cargo Box --}}
<section class="box {{ $errors->any() && old('_form') === 'op_edit_cargo' ? '' : 'hidden' }}" id="opEditCargoBox">
    <div class="box-head">
        <div>
            <h2>Edit cargo entry</h2>
            <p class="subtitle">Update sender/receiver details, items, quantity, status, or total amount.</p>
        </div>
        <button type="button" class="btn btn-outline btn-sm" data-toggle-box="opEditCargoBox">Close</button>
    </div>

    <form method="POST" action="{{ route('operator.cargo.update') }}">
        @csrf
        <input type="hidden" name="_form" value="op_edit_cargo">
        <input type="hidden" name="ref" id="edit_cargo_ref" value="{{ old('_form') === 'op_edit_cargo' ? old('ref') : '' }}">
        <div class="form-two">
            <div class="form-field">
                <label for="edit_cargo_sender">Sender name</label>
                <input type="text" id="edit_cargo_sender" name="sender" value="{{ old('_form') === 'op_edit_cargo' ? old('sender') : '' }}" required>
            </div>
            <div class="form-field">
                <label for="edit_cargo_sender_contact">Sender contact number</label>
                <input type="tel" id="edit_cargo_sender_contact" name="sender_contact" value="{{ old('_form') === 'op_edit_cargo' ? old('sender_contact') : '' }}" placeholder="e.g. 09171234567" pattern="(?:\+63|63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}" title="Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567)" required>
            </div>
        </div>
        <div class="form-two">
            <div class="form-field">
                <label for="edit_cargo_receiver">Receiver name</label>
                <input type="text" id="edit_cargo_receiver" name="receiver" value="{{ old('_form') === 'op_edit_cargo' ? old('receiver') : '' }}" required>
            </div>
            <div class="form-field">
                <label for="edit_cargo_receiver_contact">Receiver contact number</label>
                <input type="tel" id="edit_cargo_receiver_contact" name="receiver_contact" value="{{ old('_form') === 'op_edit_cargo' ? old('receiver_contact') : '' }}" placeholder="e.g. 09187654321" pattern="(?:\+63|63|0)[\s-]?9\d{2}[\s-]?\d{3}[\s-]?\d{4}" title="Enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567)" required>
            </div>
        </div>
        <div class="cargo-rows panel-cargo-rows" id="editCargoRows">
            @if(old('_form') === 'op_edit_cargo' && is_array(old('cargo_name')))
                @foreach(old('cargo_name') as $idx => $oldEditItem)
                    <div class="cargo-row">
                        <div class="form-field">
                            <label>Cargo item name</label>
                            <input type="text" name="cargo_name[]" value="{{ $oldEditItem }}" placeholder="e.g. Box, Sack, Crate" required>
                        </div>
                        <div class="form-field qty">
                            <label>Quantity</label>
                            <input type="number" name="cargo_qty[]" min="1" max="9999" value="{{ (int) (old('cargo_qty')[$idx] ?? 1) }}" required>
                        </div>
                        @if($idx > 0)
                            <button type="button" class="trash" data-remove-row aria-label="Remove cargo item">
                                @include('partials.icon', ['name' => 'trash'])
                            </button>
                        @endif
                    </div>
                @endforeach
            @endif
        </div>

        <button type="button" class="add-cargo panel-add-cargo" id="editAddCargo">
            @include('partials.icon', ['name' => 'plus-circle'])
            <span>Add Another Cargo</span>
        </button>

        <template id="editCargoTemplate">
            <div class="cargo-row">
                <div class="form-field">
                    <label>Cargo item name</label>
                    <input type="text" name="cargo_name[]" value="" placeholder="e.g. Box, Sack, Crate" required>
                </div>
                <div class="form-field qty">
                    <label>Quantity</label>
                    <input type="number" name="cargo_qty[]" min="1" max="9999" value="1" required>
                </div>
                <button type="button" class="trash" data-remove-row aria-label="Remove cargo item">
                    @include('partials.icon', ['name' => 'trash'])
                </button>
            </div>
        </template>

        <div class="form-two" style="margin-top: 16px;">
            <div class="form-field">
                <label for="edit_cargo_qty">Total quantity</label>
                <input type="number" id="edit_cargo_qty" name="qty" min="1" max="9999" value="{{ old('_form') === 'op_edit_cargo' ? old('qty') : '' }}" readonly>
            </div>
            <div class="form-field">
                <label for="edit_cargo_fee">Total amount (₱)</label>
                <input type="number" id="edit_cargo_fee" name="fee" min="0" value="{{ old('_form') === 'op_edit_cargo' ? old('fee') : '' }}" required>
            </div>
        </div>
        <div class="form-field">
            <label for="edit_cargo_status">Status</label>
            <select id="edit_cargo_status" name="status" class="input-select" style="width: 100%;" required>
                @foreach(['Pending', 'In transit', 'Delivered', 'Failed'] as $st)
                    <option value="{{ $st }}" @selected(old('_form') === 'op_edit_cargo' && old('status') === $st)>{{ $st }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="btn btn-blue">Update cargo</button>
    </form>
</section>

<section class="box">
    <h2>Cargo list</h2>

    <div class="toolbar">
        <input type="text" id="tableSearch" class="input-search" placeholder="Search tracking ID, sender, receiver, or item">
        <select id="tableStatus" class="input-select">
            <option value="">All statuses</option>
            <option value="Pending">Pending</option>
            <option value="In transit">In transit</option>
            <option value="Delivered">Delivered</option>
            <option value="Cancelled">Cancelled</option>
            <option value="Failed">Failed</option>
        </select>
        <a href="{{ route('operator.reports.export') }}" class="input-select export-link">Export report</a>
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
                    <th>Total Amount</th>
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
                                {{ $cargo['items'] }}
                            @endif
                        </td>
                        <td class="cargo-num-cell"><strong>{{ $cargo['qty'] }}</strong></td>
                        <td class="cargo-amount-cell"><strong>₱{{ number_format((int) ($cargo['fee'] ?? ($cargo['qty'] * 25))) }}</strong></td>
                        <td class="cargo-status-cell">
                            <span class="badge {{ \App\Http\Controllers\Controller::badge($cargo['status']) }}" data-status-badge>{{ $cargo['status'] }}</span>
                        </td>
                        <td class="cargo-action-cell">
                            <div class="cargo-actions">
                                @if(in_array($cargo['status'], ['Pending', 'In transit'], true))
                                    <div class="cargo-actions-row">
                                        @if($cargo['status'] === 'Pending')
                                            <form method="POST" action="{{ route('operator.cargo.status', $cargo['ref']) }}">
                                                @csrf
                                                <input type="hidden" name="status" value="In transit">
                                                <button type="submit" class="btn btn-blue btn-sm">Load</button>
                                            </form>
                                        @elseif($cargo['status'] === 'In transit')
                                            <form method="POST" action="{{ route('operator.cargo.status', $cargo['ref']) }}">
                                                @csrf
                                                <input type="hidden" name="status" value="Delivered">
                                                <button type="submit" class="btn btn-blue btn-sm">Delivered</button>
                                            </form>
                                        @endif

                                        <button
                                            type="button"
                                            class="btn btn-outline btn-sm"
                                            data-set-cargo-amount
                                            data-ref="{{ $cargo['ref'] }}"
                                            data-sender="{{ $cargo['sender'] }}"
                                            data-fee="{{ $cargo['fee'] ?? ($cargo['qty'] * 25) }}"
                                        >Set amount</button>
                                    </div>
                                @else
                                    <div class="cargo-actions-row">
                                        <button
                                            type="button"
                                            class="btn btn-outline btn-sm"
                                            data-set-cargo-amount
                                            data-ref="{{ $cargo['ref'] }}"
                                            data-sender="{{ $cargo['sender'] }}"
                                            data-fee="{{ $cargo['fee'] ?? ($cargo['qty'] * 25) }}"
                                        >Set amount</button>
                                    </div>
                                @endif

                                <div class="cargo-actions-row">
                                    <button
                                        type="button"
                                        class="btn btn-outline btn-sm"
                                        data-edit-op-cargo
                                        data-ref="{{ $cargo['ref'] }}"
                                        data-sender="{{ $cargo['sender'] }}"
                                        data-sender-contact="{{ $cargo['sender_contact'] }}"
                                        data-receiver="{{ $cargo['receiver'] }}"
                                        data-receiver-contact="{{ $cargo['receiver_contact'] }}"
                                        data-items="{{ $cargo['items'] }}"
                                        data-qty="{{ $cargo['qty'] }}"
                                        data-fee="{{ $cargo['fee'] ?? ($cargo['qty'] * 25) }}"
                                        data-status="{{ $cargo['status'] }}"
                                    >Edit</button>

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

                                    <form method="POST" action="{{ route('operator.cargo.delete', $cargo['ref']) }}" onsubmit="return confirm('Delete this cargo record?');">
                                        @csrf
                                        <button type="submit" class="btn btn-danger-outline btn-sm" title="Delete cargo">
                                            @include('partials.icon', ['name' => 'trash']) Delete
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="muted">No cargo entries recorded yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="table-note">Showing {{ count($cargos) }} {{ count($cargos) === 1 ? 'delivery' : 'deliveries' }}</p>
</section>

@include('partials.panel-ticket-modal')
@endsection
