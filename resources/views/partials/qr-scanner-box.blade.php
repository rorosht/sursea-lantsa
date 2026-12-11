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
        </div>

        {{-- Right: Decoded Ticket Result & Confirm Action --}}
        <div class="qr-result-card">
            <h3>Scanned Ticket Details</h3>
            <p class="subtitle">Scan a QR code on the left or select a ticket from the table below to verify.</p>

            <div class="white-card qr-detected-box" id="qrDetectedBox">
                <div class="box-head" style="margin-bottom: 6px;">
                    <strong id="qrResultCode">No ticket scanned yet</strong>
                    <span class="badge grey" id="qrResultCategory">Waiting for scan</span>
                </div>
                <p id="qrResultHolder" class="muted">Scan a QR code on the left or enter a reference code below to view ticket details.</p>
            </div>

            <form method="POST" action="{{ $verifyAction }}" id="qrVerifyForm">
                @csrf
                <input type="hidden" name="simulated" id="qrSimulatedFlag" value="0">
                <input type="hidden" name="sim_name" id="qrSimName" value="">
                <input type="hidden" name="sim_receiver" id="qrSimReceiver" value="">
                <input type="hidden" name="sim_route" id="qrSimRoute" value="">
                <input type="hidden" name="sim_passengers" id="qrSimPassengers" value="">
                <input type="hidden" name="sim_cargo_qty" id="qrSimCargoQty" value="">
                <input type="hidden" name="sim_items" id="qrSimItems" value="">
                <div class="form-field">
                    <label for="qrScannedInput">Detected QR Reference / Tracking Code</label>
                    <input
                        type="text"
                        id="qrScannedInput"
                        name="ref"
                        value=""
                        placeholder="Scan QR ticket or enter reference code (e.g. 1000-00099)"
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

                <div class="form-field hidden" id="qrSeatFieldWrap">
                    <label for="qrSeatSelect">Assign Seat Number</label>
                    <select id="qrSeatSelect" name="seat_number" class="input-select" style="width: 100%;">
                        <option value="">Keep current / Unassigned</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-blue btn-block">
                    @include('partials.icon', ['name' => 'check']) Confirm QR Verification &amp; Check In
                </button>
            </form>
        </div>
    </div>
</section>

