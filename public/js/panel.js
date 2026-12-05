// 1. Search box + status filter for tables
var searchInput = document.getElementById("tableSearch");
var statusSelect = document.getElementById("tableStatus");
var tableRows = document.querySelectorAll("#filterTable tbody tr");

function filterTable() {
    var text = searchInput ? searchInput.value.toLowerCase() : "";
    var status = statusSelect ? statusSelect.value : "";

    if (searchInput) {
        searchInput.classList.toggle("has-filter", text.trim() !== "");
    }

    tableRows.forEach(function (row) {
        var textMatch = row.textContent.toLowerCase().indexOf(text) !== -1;

        var badges = row.querySelectorAll("[data-status-badge]");
        if (badges.length === 0) {
            badges = row.querySelectorAll(".badge:not(.plain)");
        }
        var statusMatch = status === "";
        badges.forEach(function (b) {
            if (b.textContent.trim() === status) {
                statusMatch = true;
            }
        });

        row.classList.toggle("hidden", !(textMatch && statusMatch));
    });
}

if (searchInput) {
    searchInput.addEventListener("input", filterTable);
    if (searchInput.value.trim() !== "") {
        filterTable();
    }
}
if (statusSelect) {
    statusSelect.addEventListener("change", filterTable);
}

// 2. Notifications: "Mark all as read" posts cleanly to server endpoint

// 3. Toggle collapsible form boxes (Schedule crossing, Add passenger, Log cargo)
document.querySelectorAll("[data-toggle-box]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        var box = document.getElementById(btn.dataset.toggleBox);
        if (box) {
            box.classList.toggle("hidden");
            if (!box.classList.contains("hidden")) {
                var firstInput = box.querySelector("input:not([type=hidden]), select");
                if (firstInput) {
                    firstInput.focus();
                }
            }
        }
    });
});

// 4. QR Ticket preview modal for Manifest, Check-in, and Cargo
var ticketModal = document.getElementById("panelTicketModal");

document.querySelectorAll("[data-preview-ticket]").forEach(function (button) {
    button.addEventListener("click", function () {
        if (!ticketModal) return;

        var type = button.dataset.previewTicket;
        var titleEl = document.getElementById("ptTitle");
        var bodyEl = document.getElementById("ptBody");
        var totalWrap = document.getElementById("ptTotalWrap");
        var totalEl = document.getElementById("ptTotal");
        var noteEl = document.getElementById("ptNote");
        var qrEl = document.getElementById("ptQr");

        var ref = button.dataset.ref || "0000-00001";

        if (type === "cargo") {
            titleEl.textContent = "Cargo Delivery Ticket";
            bodyEl.innerHTML =
                "<dt>Cargo Tracking ID:</dt><dd>" + escapeHtml(ref) + "</dd>" +
                "<dt>Sender name:</dt><dd>" + escapeHtml(button.dataset.sender) + "</dd>" +
                "<dt>Sender contact number:</dt><dd>" + escapeHtml(button.dataset.senderContact) + "</dd>" +
                "<dt>Receiver name:</dt><dd>" + escapeHtml(button.dataset.receiver) + "</dd>" +
                "<dt>Receiver contact number:</dt><dd>" + escapeHtml(button.dataset.receiverContact) + "</dd>" +
                "<dt>Cargo name:</dt><dd>" + escapeHtml(button.dataset.items) + "</dd>" +
                "<dt>Cargo quantity:</dt><dd>" + escapeHtml(button.dataset.qty) + "</dd>" +
                "<dt>Lantsa name:</dt><dd>" + escapeHtml(button.dataset.lantsa) + "</dd>" +
                "<dt>Status:</dt><dd>" + escapeHtml(button.dataset.status || "Pending") + "</dd>";
            totalWrap.classList.remove("hidden");
            totalEl.textContent = button.dataset.fee || ("₱" + ((parseInt(button.dataset.qty, 10) || 1) * 25));
            noteEl.textContent = "Please take a screenshot on this ticket for verification before delivery.";
        } else {
            titleEl.textContent = "Passenger Reservation Ticket";
            bodyEl.innerHTML =
                "<dt>Reservation reference code:</dt><dd>" + escapeHtml(ref) + "</dd>" +
                "<dt>Passenger full name:</dt><dd>" + escapeHtml(button.dataset.name) + "</dd>" +
                "<dt>Number of passengers:</dt><dd>" + escapeHtml(button.dataset.passengers) + "</dd>" +
                "<dt>Cargo quantity:</dt><dd>" + escapeHtml(button.dataset.cargo || "0") + "</dd>" +
                "<dt>Route and departure date/time:</dt><dd>" + escapeHtml(button.dataset.route) + "</dd>" +
                "<dt>Lantsa name:</dt><dd>" + escapeHtml(button.dataset.lantsa) + "</dd>" +
                "<dt>Contact Number:</dt><dd>" + escapeHtml(button.dataset.contact) + "</dd>" +
                (button.dataset.status ? "<dt>Status:</dt><dd>" + escapeHtml(button.dataset.status) + "</dd>" : "");
            totalWrap.classList.remove("hidden");
            totalEl.textContent = button.dataset.total || "150";
            noteEl.textContent = "Please take a screenshot on this ticket for verification before boarding";
        }

        drawPanelQr(qrEl, ref);
        if (typeof openAccessibleModal === "function") {
            openAccessibleModal(ticketModal, button);
        } else {
            ticketModal.classList.add("open");
        }
    });
});

// 5. Dynamic Cargo Rows (Operator Cargo & Admin Cargo)
var panelCargoRows = document.getElementById("cargoRows");
var panelCargoTemplate = document.getElementById("cargoTemplate");
var panelAddCargoBtn = document.getElementById("addCargo");

function updatePanelTrashButtons() {
    if (!panelCargoRows) return;
    panelCargoRows.classList.toggle("single", panelCargoRows.children.length === 1);
}

if (panelCargoRows && panelCargoTemplate && panelAddCargoBtn) {
    panelAddCargoBtn.addEventListener("click", function () {
        panelCargoRows.appendChild(panelCargoTemplate.content.cloneNode(true));
        updatePanelTrashButtons();
    });

    panelCargoRows.addEventListener("click", function (event) {
        var trash = event.target.closest("[data-remove-row]");
        if (trash && panelCargoRows.children.length > 1) {
            trash.closest(".cargo-row").remove();
            updatePanelTrashButtons();
        }
    });

    updatePanelTrashButtons();
}

// 6. QR Ticket Scanner (Operator Check-in & Admin Manifest)
var qrStream = null;
var startQrCamBtn = document.getElementById("startQrCamBtn");
var stopQrCamBtn = document.getElementById("stopQrCamBtn");
var qrVideo = document.getElementById("qrVideo");
var qrPlaceholder = document.getElementById("qrPlaceholder");
var qrImageInput = document.getElementById("qrImageInput");
var qrStatusBadge = document.getElementById("qrScannerStatusBadge");
var qrScannedInput = document.getElementById("qrScannedInput");
var qrTicketTypeSelect = document.getElementById("qrTicketTypeSelect");
var qrResultCode = document.getElementById("qrResultCode");
var qrResultCategory = document.getElementById("qrResultCategory");
var qrResultHolder = document.getElementById("qrResultHolder");
var qrResultRoute = document.getElementById("qrResultRoute");
var qrSimulatedFlag = document.getElementById("qrSimulatedFlag");
var qrSimName = document.getElementById("qrSimName");
var qrSimReceiver = document.getElementById("qrSimReceiver");
var qrSimRoute = document.getElementById("qrSimRoute");
var qrSimPassengers = document.getElementById("qrSimPassengers");
var qrSimCargoQty = document.getElementById("qrSimCargoQty");
var qrSimItems = document.getElementById("qrSimItems");

var qrScannerBox = document.getElementById("qrScannerBox");
var qrLookupUrl = qrScannerBox ? qrScannerBox.dataset.lookupUrl || "" : "";
var qrScanOverlay = document.getElementById("qrScanOverlay");
var qrScanCanvas = document.createElement("canvas");
var qrScanCtx = qrScanCanvas.getContext ? qrScanCanvas.getContext("2d", { willReadFrequently: true }) : null;
var qrScanRaf = null;
var qrCamStarting = false;
var qrLastScanTime = 0;
var qrDetectorBusy = false;
var qrLookupSeq = 0;
var qrInputDebounceTimer = null;
var qrBarcodeDetector = null;
if (typeof window.BarcodeDetector === "function") {
    try {
        qrBarcodeDetector = new window.BarcodeDetector({ formats: ["qr_code"] });
    } catch (e) {
        qrBarcodeDetector = null;
    }
}

function clearSimMetaInputs() {
    if (qrSimulatedFlag) qrSimulatedFlag.value = "0";
    if (qrSimName) qrSimName.value = "";
    if (qrSimReceiver) qrSimReceiver.value = "";
    if (qrSimRoute) qrSimRoute.value = "";
    if (qrSimPassengers) qrSimPassengers.value = "1";
    if (qrSimCargoQty) qrSimCargoQty.value = "0";
    if (qrSimItems) qrSimItems.value = "";
}

function extractTicketCode(rawText) {
    var trimmed = String(rawText || "").trim();
    if (!trimmed) return "";
    var match = trimmed.match(/(?:0000|1000|2000)-\d{5,}/i);
    if (match) {
        return match[0].toUpperCase();
    }
    return trimmed.slice(0, 40);
}

function populateScannedQr(code, category, holder, route, simMeta) {
    if (qrScannedInput) qrScannedInput.value = code;
    if (qrResultCode) qrResultCode.textContent = code;
    if (qrResultCategory) {
        qrResultCategory.textContent = category || "Scanned QR Ticket";
        qrResultCategory.className = "badge blue";
    }
    if (qrResultHolder) qrResultHolder.textContent = holder || ("Reference " + code);
    if (qrResultRoute) qrResultRoute.textContent = route || "Ready for port verification";
    if (qrStatusBadge) {
        qrStatusBadge.textContent = "QR Decoded: " + code;
        qrStatusBadge.className = "badge green";
    }
    if (qrSimulatedFlag) {
        qrSimulatedFlag.value = simMeta && simMeta.simulated ? "1" : "0";
    }
    if (simMeta) {
        if (qrSimName) qrSimName.value = simMeta.name || "";
        if (qrSimReceiver) qrSimReceiver.value = simMeta.receiver || "";
        if (qrSimRoute) qrSimRoute.value = simMeta.route || "";
        if (qrSimPassengers) qrSimPassengers.value = simMeta.passengers || "1";
        if (qrSimCargoQty) qrSimCargoQty.value = simMeta.cargoQty || "0";
        if (qrSimItems) qrSimItems.value = simMeta.items || "";
    }
    if (qrTicketTypeSelect) {
        if (category && category.toLowerCase().indexOf("cargo") !== -1) {
            qrTicketTypeSelect.value = "cargo";
        } else if (category && category.toLowerCase().indexOf("waiting") !== -1) {
            qrTicketTypeSelect.value = "waitlist";
        } else {
            qrTicketTypeSelect.value = "passenger";
        }
    }
}

function lookupTicketByCode(code, sourceLabel) {
    var cleanCode = String(code || "").trim();
    if (!cleanCode) return;

    populateScannedQr(
        cleanCode,
        qrLookupUrl ? "Looking up ticket..." : "Scanned QR Ticket",
        "Checking reference " + cleanCode + "...",
        sourceLabel || "Ready for port verification",
        {
            simulated: false,
            name: "",
            receiver: "",
            route: "",
            passengers: "1",
            cargoQty: "0",
            items: ""
        }
    );
    clearSimMetaInputs();

    if (!qrLookupUrl || typeof window.fetch !== "function") {
        return;
    }

    var seq = ++qrLookupSeq;
    fetch(qrLookupUrl + "?ref=" + encodeURIComponent(cleanCode), {
        headers: {
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest"
        },
        credentials: "same-origin"
    })
        .then(function (resp) {
            if (!resp.ok) throw new Error("Lookup failed");
            return resp.json();
        })
        .then(function (data) {
            if (seq !== qrLookupSeq) return;
            if (data && data.found) {
                var catLabel = data.category + (data.status ? " (" + data.status + ")" : "");
                populateScannedQr(
                    data.ref || cleanCode,
                    catLabel,
                    data.holder || ("Reference " + cleanCode),
                    data.route || sourceLabel || "Ready for port verification",
                    {
                        simulated: false,
                        name: "",
                        receiver: "",
                        route: "",
                        passengers: "1",
                        cargoQty: "0",
                        items: ""
                    }
                );
                if (qrTicketTypeSelect && data.kind) {
                    qrTicketTypeSelect.value = data.kind;
                }
                var qrSeatWrap = document.getElementById("qrSeatFieldWrap");
                var qrSeatSelect = document.getElementById("qrSeatSelect");
                if (qrSeatWrap && qrSeatSelect) {
                    if (data.kind === "passenger" || data.kind === "waitlist") {
                        qrSeatSelect.innerHTML = "";
                        var blankOpt = document.createElement("option");
                        blankOpt.value = "";
                        blankOpt.textContent = "Unassigned";
                        qrSeatSelect.appendChild(blankOpt);

                        if (data.seat_number) {
                            var curOpt = document.createElement("option");
                            curOpt.value = data.seat_number;
                            curOpt.textContent = data.seat_number + " (Current)";
                            curOpt.selected = true;
                            qrSeatSelect.appendChild(curOpt);
                        }

                        var avail = Array.isArray(data.available_seats) ? data.available_seats : [];
                        avail.forEach(function (seatCode) {
                            var opt = document.createElement("option");
                            opt.value = seatCode;
                            opt.textContent = seatCode;
                            qrSeatSelect.appendChild(opt);
                        });
                        qrSeatWrap.classList.remove("hidden");
                    } else {
                        qrSeatSelect.innerHTML = '<option value="">Keep current / Unassigned</option>';
                        qrSeatWrap.classList.add("hidden");
                    }
                }
                if (qrStatusBadge) {
                    qrStatusBadge.textContent = "Verified match: " + (data.ref || cleanCode);
                    qrStatusBadge.className = "badge green";
                }
            } else {
                var qrSeatWrapReset = document.getElementById("qrSeatFieldWrap");
                var qrSeatSelectReset = document.getElementById("qrSeatSelect");
                if (qrSeatWrapReset && qrSeatSelectReset) {
                    qrSeatSelectReset.innerHTML = '<option value="">Keep current / Unassigned</option>';
                    qrSeatWrapReset.classList.add("hidden");
                }
                if (qrScannedInput) qrScannedInput.value = cleanCode;
                clearSimMetaInputs();
                if (qrResultCode) qrResultCode.textContent = cleanCode;
                if (qrResultCategory) {
                    qrResultCategory.textContent = "Record Not Found";
                    qrResultCategory.className = "badge amber";
                }
                if (qrResultHolder) {
                    qrResultHolder.textContent = (data && data.message) ? data.message : ("No matching record for " + cleanCode + ".");
                }
                if (qrResultRoute) qrResultRoute.textContent = sourceLabel || "Enter or scan a valid reference code";
                if (qrStatusBadge) {
                    qrStatusBadge.textContent = "Not found: " + cleanCode;
                    qrStatusBadge.className = "badge amber";
                }
            }
        })
        .catch(function () {
            if (seq !== qrLookupSeq) return;
            if (qrScannedInput) qrScannedInput.value = cleanCode;
            clearSimMetaInputs();
            if (qrResultCode) qrResultCode.textContent = cleanCode;
            if (qrResultCategory) {
                qrResultCategory.textContent = "Lookup Unavailable";
                qrResultCategory.className = "badge amber";
            }
            if (qrResultHolder) {
                qrResultHolder.textContent = "Could not verify online — click Confirm QR Verification to check on server.";
            }
            if (qrResultRoute) {
                qrResultRoute.textContent = sourceLabel || "Ready for port verification";
            }
            if (qrStatusBadge) {
                qrStatusBadge.textContent = "QR Decoded: " + cleanCode;
                qrStatusBadge.className = "badge green";
            }
        });
}

function decodeImageDataWithJsQr(canvas, ctx) {
    if (!canvas || !ctx || typeof window.jsQR !== "function") return null;
    if (!canvas.width || !canvas.height) return null;
    try {
        var imgData = ctx.getImageData(0, 0, canvas.width, canvas.height);
        var result = window.jsQR(imgData.data, canvas.width, canvas.height, {
            inversionAttempts: "attemptBoth"
        });
        return result && result.data ? String(result.data) : null;
    } catch (e) {
        return null;
    }
}

function scanRegionWithJsQr(sourceEl, sx, sy, sw, sh) {
    if (!qrScanCtx || sw < 8 || sh < 8) return null;
    var maxDim = 1400;
    var scale = Math.min(1, maxDim / Math.max(sw, sh));
    if (Math.max(sw, sh) < 260) {
        scale = 2;
    }
    var dw = Math.max(1, Math.round(sw * scale));
    var dh = Math.max(1, Math.round(sh * scale));
    qrScanCanvas.width = dw;
    qrScanCanvas.height = dh;
    qrScanCtx.imageSmoothingEnabled = scale <= 1;
    qrScanCtx.fillStyle = "#ffffff";
    qrScanCtx.fillRect(0, 0, dw, dh);
    qrScanCtx.drawImage(sourceEl, sx, sy, sw, sh, 0, 0, dw, dh);
    return decodeImageDataWithJsQr(qrScanCanvas, qrScanCtx);
}

function decodeImageElementQr(img) {
    var detectorPromise = qrBarcodeDetector
        ? qrBarcodeDetector
              .detect(img)
              .then(function (codes) {
                  if (codes && codes.length && codes[0].rawValue) {
                      return String(codes[0].rawValue);
                  }
                  return null;
              })
              .catch(function () {
                  return null;
              })
        : Promise.resolve(null);

    return detectorPromise.then(function (nativeText) {
        if (nativeText) return nativeText;

        var w = img.naturalWidth || img.width || 0;
        var h = img.naturalHeight || img.height || 0;
        if (!w || !h) return null;

        var regions = [
            [0, 0, w, h],
            [Math.floor(w * 0.45), Math.floor(h * 0.45), Math.ceil(w * 0.55), Math.ceil(h * 0.55)],
            [0, Math.floor(h * 0.5), w, Math.ceil(h * 0.5)],
            [Math.floor(w * 0.2), Math.floor(h * 0.2), Math.ceil(w * 0.6), Math.ceil(h * 0.6)]
        ];

        for (var i = 0; i < regions.length; i++) {
            var r = regions[i];
            var found = scanRegionWithJsQr(img, r[0], r[1], r[2], r[3]);
            if (found) return found;
        }
        return null;
    });
}

function triggerSimulateButton(btn) {
    if (!btn) return;
    if (qrInputDebounceTimer) {
        clearTimeout(qrInputDebounceTimer);
        qrInputDebounceTimer = null;
    }
    populateScannedQr(
        btn.dataset.simulateQr,
        btn.dataset.qrCategory,
        btn.dataset.qrHolder,
        btn.dataset.qrRoute,
        {
            simulated: true,
            name: btn.dataset.simName || "",
            receiver: btn.dataset.simReceiver || "",
            route: btn.dataset.simRoute || "",
            passengers: btn.dataset.simPassengers || "1",
            cargoQty: btn.dataset.simCargoQty || "0",
            items: btn.dataset.simItems || ""
        }
    );
}

if (qrScannedInput) {
    qrScannedInput.addEventListener("input", function () {
        clearSimMetaInputs();
        if (qrInputDebounceTimer) {
            clearTimeout(qrInputDebounceTimer);
        }
        var val = qrScannedInput.value.trim();
        if (/^(?:0000|1000|2000)-\d{5,}$/i.test(val)) {
            qrInputDebounceTimer = setTimeout(function () {
                lookupTicketByCode(extractTicketCode(val), "Manual Reference Entry");
            }, 350);
        }
    });
}

document.querySelectorAll("[data-simulate-qr]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        triggerSimulateButton(btn);
    });
});

document.querySelectorAll("[data-qr-type]").forEach(function (tab) {
    tab.addEventListener("click", function () {
        document.querySelectorAll("[data-qr-type]").forEach(function (other) {
            other.classList.toggle("active", other === tab);
        });
        var t = tab.dataset.qrType;
        if (qrTicketTypeSelect) {
            if (t === "cargo" || t === "waitlist" || t === "passenger") {
                qrTicketTypeSelect.value = t;
            } else {
                qrTicketTypeSelect.value = "auto";
            }
        }
    });
});

var qrCameraFrame = qrVideo ? qrVideo.closest(".qr-camera-frame") : null;

function stopQrCamera(statusText, badgeClass) {
    qrCamStarting = false;
    if (qrScanRaf !== null) {
        cancelAnimationFrame(qrScanRaf);
        qrScanRaf = null;
    }
    qrDetectorBusy = false;
    if (qrStream) {
        qrStream.getTracks().forEach(function (track) {
            track.stop();
        });
        qrStream = null;
    }
    if (qrVideo) {
        qrVideo.srcObject = null;
        qrVideo.classList.add("hidden");
    }
    if (qrScanOverlay) qrScanOverlay.classList.add("hidden");
    if (qrCameraFrame) qrCameraFrame.classList.remove("is-scanning");
    if (qrPlaceholder) qrPlaceholder.classList.remove("hidden");
    if (stopQrCamBtn) stopQrCamBtn.classList.add("hidden");
    if (startQrCamBtn) startQrCamBtn.classList.remove("hidden");
    if (qrStatusBadge && statusText) {
        qrStatusBadge.textContent = statusText;
        qrStatusBadge.className = badgeClass || "badge teal";
    }
}

function handleCameraDecoded(rawText) {
    var code = extractTicketCode(rawText);
    if (!code) return;
    stopQrCamera();
    lookupTicketByCode(code, "Live Camera Scan");
}

function scanVideoLoop(timestamp) {
    if (!qrStream || !qrVideo) return;

    if (
        qrVideo.readyState >= 2 &&
        qrVideo.videoWidth > 0 &&
        qrVideo.videoHeight > 0 &&
        timestamp - qrLastScanTime >= 120
    ) {
        qrLastScanTime = timestamp;

        if (qrScanCtx) {
            var scale = Math.min(1, 960 / qrVideo.videoWidth);
            var w = Math.max(1, Math.round(qrVideo.videoWidth * scale));
            var h = Math.max(1, Math.round(qrVideo.videoHeight * scale));
            qrScanCanvas.width = w;
            qrScanCanvas.height = h;
            qrScanCtx.drawImage(qrVideo, 0, 0, w, h);
            var jsQrText = decodeImageDataWithJsQr(qrScanCanvas, qrScanCtx);
            if (jsQrText) {
                handleCameraDecoded(jsQrText);
                return;
            }
        }

        if (qrBarcodeDetector && !qrDetectorBusy) {
            qrDetectorBusy = true;
            qrBarcodeDetector
                .detect(qrVideo)
                .then(function (codes) {
                    qrDetectorBusy = false;
                    if (qrStream && codes && codes.length && codes[0].rawValue) {
                        handleCameraDecoded(codes[0].rawValue);
                    }
                })
                .catch(function () {
                    qrDetectorBusy = false;
                });
        }
    }

    qrScanRaf = requestAnimationFrame(scanVideoLoop);
}

if (startQrCamBtn && stopQrCamBtn && qrVideo) {
    startQrCamBtn.addEventListener("click", function () {
        if (qrCamStarting || qrStream) return;
        if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
            qrCamStarting = true;
            if (qrStatusBadge) {
                qrStatusBadge.textContent = "Starting camera...";
                qrStatusBadge.className = "badge blue";
            }
            navigator.mediaDevices
                .getUserMedia({
                    video: {
                        facingMode: { ideal: "environment" },
                        width: { ideal: 1280 },
                        height: { ideal: 720 }
                    }
                })
                .then(function (stream) {
                    if (qrStream) {
                        qrStream.getTracks().forEach(function (track) {
                            track.stop();
                        });
                    }
                    qrCamStarting = false;
                    qrStream = stream;
                    qrVideo.srcObject = stream;
                    var playPromise = qrVideo.play();
                    if (playPromise && typeof playPromise.catch === "function") {
                        playPromise.catch(function () {
                            stopQrCamera("Camera blocked — tap Start Camera or upload screenshot", "badge amber");
                        });
                    }
                    qrVideo.classList.remove("hidden");
                    if (qrScanOverlay) qrScanOverlay.classList.remove("hidden");
                    if (qrCameraFrame) qrCameraFrame.classList.add("is-scanning");
                    if (qrPlaceholder) qrPlaceholder.classList.add("hidden");
                    startQrCamBtn.classList.add("hidden");
                    stopQrCamBtn.classList.remove("hidden");
                    if (qrStatusBadge) {
                        qrStatusBadge.textContent = "Camera Scanning...";
                        qrStatusBadge.className = "badge blue";
                    }
                    qrLastScanTime = 0;
                    qrScanRaf = requestAnimationFrame(scanVideoLoop);
                })
                .catch(function () {
                    stopQrCamera("Camera unavailable — upload screenshot or type code", "badge amber");
                });
        } else {
            stopQrCamera("Camera unavailable — upload screenshot or type code", "badge amber");
        }
    });

    stopQrCamBtn.addEventListener("click", function () {
        stopQrCamera("Scanner Ready", "badge teal");
    });

    window.addEventListener("pagehide", function () {
        if (qrStream) {
            stopQrCamera();
        }
    });
}

if (qrImageInput) {
    qrImageInput.addEventListener("change", function () {
        if (!qrImageInput.files || !qrImageInput.files[0]) return;
        var file = qrImageInput.files[0];
        var fileName = file.name || "ticket-image";

        if (qrStatusBadge) {
            qrStatusBadge.textContent = "Decoding image...";
            qrStatusBadge.className = "badge blue";
        }

        var objectUrl = URL.createObjectURL(file);
        var img = new Image();

        img.onload = function () {
            decodeImageElementQr(img).then(function (rawText) {
                URL.revokeObjectURL(objectUrl);
                qrImageInput.value = "";

                if (rawText) {
                    var decodedCode = extractTicketCode(rawText);
                    if (decodedCode) {
                        lookupTicketByCode(decodedCode, "Uploaded QR Screenshot (" + fileName + ")");
                        return;
                    }
                }

                var codeMatch = fileName.match(/(?:0000|1000|2000)-\d{5,}/);
                if (codeMatch) {
                    lookupTicketByCode(codeMatch[0], "Uploaded File (" + fileName + ")");
                    return;
                }

                if (qrScannedInput) qrScannedInput.value = "";
                clearSimMetaInputs();
                if (qrResultCode) qrResultCode.textContent = "No QR Found";
                if (qrResultCategory) {
                    qrResultCategory.textContent = "Scan Failed";
                    qrResultCategory.className = "badge red";
                }
                if (qrResultHolder) {
                    qrResultHolder.textContent = "Could not detect a readable QR code in " + fileName + ".";
                }
                if (qrResultRoute) {
                    qrResultRoute.textContent = "Try a clearer screenshot or enter the reference code manually.";
                }
                if (qrStatusBadge) {
                    qrStatusBadge.textContent = "No QR code detected in image";
                    qrStatusBadge.className = "badge red";
                }
            });
        };

        img.onerror = function () {
            URL.revokeObjectURL(objectUrl);
            qrImageInput.value = "";
            if (qrScannedInput) qrScannedInput.value = "";
            clearSimMetaInputs();
            if (qrStatusBadge) {
                qrStatusBadge.textContent = "Could not read image file";
                qrStatusBadge.className = "badge red";
            }
        };

        img.src = objectUrl;
    });
}

// 7. Clickable Notification Rows (Admin & Operator)
document.querySelectorAll(".clickable-notif-row[data-href]").forEach(function (row) {
    row.addEventListener("click", function (event) {
        if (event.target.closest("button, form")) {
            return;
        }
        var navForm = row.querySelector("form.notif-read-nav-form");
        if (navForm) {
            event.preventDefault();
            navForm.submit();
            return;
        }
        if (event.target.closest("a")) {
            return;
        }
        window.location.href = row.dataset.href;
    });
});

// 8. Module Switcher Tabs (Operator Profile, Admin Profile, Settings)
var panelTabs = document.querySelectorAll("[data-panel-tab]");

panelTabs.forEach(function (tab) {
    tab.addEventListener("click", function () {
        var targetId = tab.dataset.panelTab;
        panelTabs.forEach(function (other) {
            other.classList.toggle("active", other === tab);
        });
        document.querySelectorAll(".panel-tab-pane").forEach(function (pane) {
            pane.classList.toggle("active", pane.id === targetId);
        });
    });
});

// 9. Responsive Mobile Sidebar Drawer (Admin & Operator)
var sidebarToggleBtn = document.getElementById("sidebarToggle");
var sidebarCloseBtn = document.getElementById("sidebarClose");
var sidebarBackdropEl = document.getElementById("sidebarBackdrop");
var panelSidebarEl = document.getElementById("panelSidebar");

function setSidebarOpen(isOpen) {
    document.body.classList.toggle("sidebar-open", isOpen);
    if (sidebarToggleBtn) {
        sidebarToggleBtn.setAttribute("aria-expanded", isOpen ? "true" : "false");
    }
}

if (sidebarToggleBtn) {
    sidebarToggleBtn.addEventListener("click", function () {
        setSidebarOpen(!document.body.classList.contains("sidebar-open"));
    });
}
if (sidebarCloseBtn) {
    sidebarCloseBtn.addEventListener("click", function () {
        setSidebarOpen(false);
    });
}
if (sidebarBackdropEl) {
    sidebarBackdropEl.addEventListener("click", function () {
        setSidebarOpen(false);
    });
}
if (panelSidebarEl) {
    panelSidebarEl.querySelectorAll("a.side-link").forEach(function (link) {
        link.addEventListener("click", function () {
            if (window.innerWidth <= 1000) {
                setSidebarOpen(false);
            }
        });
    });
}
document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && document.body.classList.contains("sidebar-open")) {
        setSidebarOpen(false);
    }
});
window.addEventListener("resize", function () {
    if (window.innerWidth > 1000 && document.body.classList.contains("sidebar-open")) {
        setSidebarOpen(false);
    }
});
