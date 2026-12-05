@php
    $scannerUser = session('user', []);
    $isOperatorScanner = ($scannerUser['role'] ?? '') === 'operator';
    $scannerVessel = $isOperatorScanner ? ($scannerUser['lantsa'] ?? 'Assigned Vessel') : null;
    $scannerManifests = \App\Http\Controllers\Controller::manifestRecords($scannerVessel);
    $scannerWaitlist = \App\Http\Controllers\Controller::waitlistRecords($scannerVessel);
    $scannerCargos = \App\Http\Controllers\Controller::cargoRecords($scannerVessel);
    $scannerTrips = \App\Http\Controllers\Controller::tripScheduleRecords($scannerVessel);
    $defaultScannerRoute = $scannerTrips[0]['route'] ?? (\App\Http\Controllers\Controller::operatorRoutes()[0]['route'] ?? 'Surigao City → Dinagat');
    $defaultScannerVessel = $scannerVessel ?: ($scannerTrips[0]['lantsa'] ?? 'MV Isla Norte');

    $firstPassenger = collect($scannerManifests)->first(fn ($m) => ! in_array($m['status'] ?? '', ['Waiting'], true));
    $firstWaitlist = $scannerWaitlist[0] ?? null;
    $firstCargo = $scannerCargos[0] ?? null;

    $simPassengerRef = $firstPassenger['ref'] ?? '0000-00003';
    $simPassengerName = $firstPassenger['name'] ?? 'Juan Reyes';
    $simPassengerPax = $firstPassenger['passengers'] ?? 3;
    $simPassengerCargo = $firstPassenger['cargo_qty'] ?? 2;
    $simPassengerRoute = $firstPassenger['route'] ?? $defaultScannerRoute;
    $simPassengerVessel = $firstPassenger['lantsa'] ?? $defaultScannerVessel;

    $simWaitlistRef = $firstWaitlist['ref'] ?? '0000-00005';
    $simWaitlistName = $firstWaitlist['name'] ?? 'Pedro Lim';
    $simWaitlistPax = $firstWaitlist['passengers'] ?? 2;
    $simWaitlistRoute = $firstWaitlist['route'] ?? $defaultScannerRoute;
    $simWaitlistVessel = $firstWaitlist['lantsa'] ?? $defaultScannerVessel;

    $simCargoRef = $firstCargo['ref'] ?? '0000-00111';
    $simCargoSender = $firstCargo['sender'] ?? 'Robert Zabala';
    $simCargoReceiver = $firstCargo['receiver'] ?? 'Earl Fermillan';
    $simCargoQty = $firstCargo['qty'] ?? 9;
    $simCargoItems = $firstCargo['items'] ?? 'Box of Goods (9)';
    $simCargoRoute = $firstCargo['route'] ?? $defaultScannerRoute;
    $simCargoVessel = $firstCargo['lantsa'] ?? $defaultScannerVessel;
@endphp

<section class="box qr-scanner-section" id="qrScannerBox" data-lookup-url="{{ $lookupUrl ?? '' }}">
    <div class="box-head">
        <div>
            <h2 class="with-icon">@include('partials.icon', ['name' => 'ticket']) QR Ticket Scanner &amp; Verification</h2>
            <p class="subtitle">Scan digital QR tickets for <strong>Passengers</strong>, <strong>Waiting List</strong>, and <strong>Cargo Deliveries</strong> using a camera or uploaded ticket screenshot.</p>
        </div>
        <span class="badge teal" id="qrScannerStatusBadge">Scanner Ready</span>
    </div>

    <div class="qr-scanner-grid">
        {{-- Left: Camera / Image QR Scanner Viewport --}}
        <div class="qr-viewport-card">
            <div class="qr-type-tabs" role="tablist">
                <button type="button" class="qr-tab active" data-qr-type="all">All Tickets</button>
                <button type="button" class="qr-tab" data-qr-type="passenger">Passenger</button>
                <button type="button" class="qr-tab" data-qr-type="waitlist">Waiting List</button>
                <button type="button" class="qr-tab" data-qr-type="cargo">Cargo</button>
            </div>

            <div class="qr-camera-frame" id="qrCameraFrame">
                <video id="qrVideo" playsinline muted class="hidden"></video>
                <div class="qr-scan-overlay hidden" id="qrScanOverlay" aria-hidden="true">
                    <div class="qr-scan-frame">
                        <span class="qr-scan-line"></span>
                    </div>
                </div>
                <div class="qr-placeholder" id="qrPlaceholder">
                    <div class="qr-reticle">
                        <span></span><span></span><span></span><span></span>
                        @include('partials.icon', ['name' => 'ticket'])
                    </div>
                    <strong>Position QR Ticket Inside Frame</strong>
                    <small class="muted">Supports Passenger Reservation, Waiting List, and Cargo Delivery QR codes</small>
                </div>
            </div>

            <div class="qr-controls">
                <button type="button" class="btn btn-blue btn-sm" id="startQrCamBtn">
                    Start Camera Scan
                </button>
                <button type="button" class="btn btn-outline-red btn-sm hidden" id="stopQrCamBtn">
                    Stop Camera
                </button>
                <label class="btn btn-outline btn-sm qr-upload-label">
                    Upload Ticket Screenshot
                    <input type="file" id="qrImageInput" accept="image/*" class="hidden">
                </label>
            </div>

            <div class="qr-demo-bar">
                <small class="muted">Quick simulate QR scan:</small>
                <div class="action-group">
                    <button
                        type="button"
                        class="btn btn-outline btn-sm"
                        data-simulate-qr="{{ $simPassengerRef }}"
                        data-sim-kind="passenger"
                        data-qr-category="Passenger Ticket"
                        data-qr-holder="{{ $simPassengerName }} ({{ $simPassengerPax }} Passengers · {{ $simPassengerCargo }} Cargo)"
                        data-qr-route="{{ $simPassengerRoute }} · {{ $simPassengerVessel }}"
                        data-sim-name="{{ $simPassengerName }}"
                        data-sim-route="{{ $simPassengerRoute }}"
                        data-sim-passengers="{{ $simPassengerPax }}"
                        data-sim-cargo-qty="{{ $simPassengerCargo }}"
                    >Passenger QR ({{ $simPassengerRef }})</button>

                    <button
                        type="button"
                        class="btn btn-outline btn-sm"
                        data-simulate-qr="{{ $simWaitlistRef }}"
                        data-sim-kind="waitlist"
                        data-qr-category="Waiting List Ticket"
                        data-qr-holder="{{ $simWaitlistName }} ({{ $simWaitlistPax }} Passengers · Waitlist #1)"
                        data-qr-route="{{ $simWaitlistRoute }} · {{ $simWaitlistVessel }}"
                        data-sim-name="{{ $simWaitlistName }}"
                        data-sim-route="{{ $simWaitlistRoute }}"
                        data-sim-passengers="{{ $simWaitlistPax }}"
                        data-sim-cargo-qty="0"
                    >Waitlist QR ({{ $simWaitlistRef }})</button>

                    <button
                        type="button"
                        class="btn btn-outline btn-sm"
                        data-simulate-qr="{{ $simCargoRef }}"
                        data-sim-kind="cargo"
                        data-qr-category="Cargo Delivery Ticket"
                        data-qr-holder="{{ $simCargoSender }} → {{ $simCargoReceiver }} ({{ $simCargoQty }} Items)"
                        data-qr-route="{{ $simCargoRoute }} · {{ $simCargoVessel }}"
                        data-sim-name="{{ $simCargoSender }}"
                        data-sim-receiver="{{ $simCargoReceiver }}"
                        data-sim-route="{{ $simCargoRoute }}"
                        data-sim-cargo-qty="{{ $simCargoQty }}"
                        data-sim-items="{{ $simCargoItems }}"
                    >Cargo QR ({{ $simCargoRef }})</button>
                </div>
            </div>
        </div>

        {{-- Right: Decoded Ticket Result & Confirm Action --}}
        <div class="qr-result-card">
            <h3>Scanned Ticket Details</h3>
            <p class="subtitle">Scan a QR code on the left or select a ticket from the table below to verify.</p>

            <div class="white-card qr-detected-box" id="qrDetectedBox">
                <div class="box-head" style="margin-bottom: 6px;">
                    <strong id="qrResultCode">{{ $simPassengerRef }}</strong>
                    <span class="badge blue" id="qrResultCategory">Passenger Ticket</span>
                </div>
                <p id="qrResultHolder"><strong>{{ $simPassengerName }}</strong> ({{ $simPassengerPax }} Passengers · {{ $simPassengerCargo }} Cargo)</p>
                <p class="muted" id="qrResultRoute">{{ $simPassengerRoute }} · {{ $simPassengerVessel }}</p>
            </div>

            <form method="POST" action="{{ $verifyAction }}" id="qrVerifyForm">
                @csrf
                <input type="hidden" name="simulated" id="qrSimulatedFlag" value="{{ $firstPassenger ? '0' : '1' }}">
                <input type="hidden" name="sim_name" id="qrSimName" value="{{ $simPassengerName }}">
                <input type="hidden" name="sim_receiver" id="qrSimReceiver" value="">
                <input type="hidden" name="sim_route" id="qrSimRoute" value="{{ $simPassengerRoute }}">
                <input type="hidden" name="sim_passengers" id="qrSimPassengers" value="{{ $simPassengerPax }}">
                <input type="hidden" name="sim_cargo_qty" id="qrSimCargoQty" value="{{ $simPassengerCargo }}">
                <input type="hidden" name="sim_items" id="qrSimItems" value="">
                <div class="form-field">
                    <label for="qrScannedInput">Detected QR Reference / Tracking Code</label>
                    <input
                        type="text"
                        id="qrScannedInput"
                        name="ref"
                        value="{{ $simPassengerRef }}"
                        placeholder="Scan QR ticket or enter reference (e.g. {{ $simPassengerRef }} / {{ $simCargoRef }})"
                        required
                    >
                </div>

                <div class="form-field">
                    <label for="qrTicketTypeSelect">Verification Action</label>
                    <select id="qrTicketTypeSelect" name="ticket_type" class="input-select" style="width: 100%;">
                        <option value="auto">Auto-detect (Passenger / Waiting List / Cargo)</option>
                        <option value="passenger">Passenger Boarding Check-in</option>
                        <option value="waitlist">Waiting List Seat Promotion &amp; Check-in</option>
                        <option value="cargo">Cargo Loading / Verification</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-blue btn-block">
                    @include('partials.icon', ['name' => 'check']) Confirm QR Verification &amp; Check In
                </button>
            </form>
        </div>
    </div>
</section>

