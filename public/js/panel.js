// 1. Search box + status filter for tables
var searchInput = document.getElementById("tableSearch");
var statusSelect = document.getElementById("tableStatus");
var tableRows = document.querySelectorAll("#filterTable tbody tr");

function filterTable() {
    var text = searchInput ? searchInput.value.toLowerCase() : "";
    var status = statusSelect ? statusSelect.value : "";

    tableRows.forEach(function (row) {
        var textMatch = row.textContent.toLowerCase().indexOf(text) !== -1;

        var badges = row.querySelectorAll(".badge");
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

// 2. Notifications: "Mark all as read"
var markReadButton = document.getElementById("markAllRead");

if (markReadButton) {
    markReadButton.addEventListener("click", function () {
        document
            .querySelectorAll("#filterTable .badge")
            .forEach(function (badge) {
                if (badge.textContent.trim() === "Unread") {
                    badge.textContent = "Read";
                    badge.className = "badge grey";
                }
            });
        var unreadStat = document.getElementById("unreadStatCount");
        if (unreadStat) {
            unreadStat.textContent = "0";
        }
    });
}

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
                "<dt>Lantsa name:</dt><dd>" + escapeHtml(button.dataset.lantsa) + "</dd>";
            totalWrap.classList.add("hidden");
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
                "<dt>Contact Number:</dt><dd>" + escapeHtml(button.dataset.contact) + "</dd>";
            totalWrap.classList.remove("hidden");
            totalEl.textContent = button.dataset.total || "150";
            noteEl.textContent = "Please take a screenshot on this ticket for verification before boarding";
        }

        drawPanelQr(qrEl, ref);
        ticketModal.classList.add("open");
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

function populateScannedQr(code, category, holder, route) {
    if (qrScannedInput) qrScannedInput.value = code;
    if (qrResultCode) qrResultCode.textContent = code;
    if (qrResultCategory) qrResultCategory.textContent = category || "Scanned QR Ticket";
    if (qrResultHolder) qrResultHolder.textContent = holder || ("Reference " + code);
    if (qrResultRoute) qrResultRoute.textContent = route || "Ready for port verification";
    if (qrStatusBadge) {
        qrStatusBadge.textContent = "QR Decoded: " + code;
        qrStatusBadge.className = "badge green";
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

document.querySelectorAll("[data-simulate-qr]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        populateScannedQr(
            btn.dataset.simulateQr,
            btn.dataset.qrCategory,
            btn.dataset.qrHolder,
            btn.dataset.qrRoute
        );
    });
});

document.querySelectorAll("[data-qr-type]").forEach(function (tab) {
    tab.addEventListener("click", function () {
        document.querySelectorAll("[data-qr-type]").forEach(function (other) {
            other.classList.toggle("active", other === tab);
        });
        var t = tab.dataset.qrType;
        if (t === "cargo") {
            populateScannedQr("0000-00111", "Cargo Delivery Ticket", "Robert Zabala → Earl Fermillan (9 Items)", "Dinagat → Surigao City · MV Isla Norte");
        } else if (t === "waitlist") {
            populateScannedQr("0000-00005", "Waiting List Ticket", "Pedro Lim (2 Passengers · Waitlist #1)", "San Jose → Surigao City · MV Marajaw");
        } else if (t === "passenger") {
            populateScannedQr("0000-00003", "Passenger Ticket", "Juan Reyes (3 Passengers · 2 Cargo)", "Surigao City → Dinagat · MV Isla Norte");
        } else if (qrTicketTypeSelect) {
            qrTicketTypeSelect.value = "auto";
        }
    });
});

if (startQrCamBtn && stopQrCamBtn && qrVideo) {
    startQrCamBtn.addEventListener("click", function () {
        if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
            navigator.mediaDevices
                .getUserMedia({ video: { facingMode: "environment" } })
                .then(function (stream) {
                    qrStream = stream;
                    qrVideo.srcObject = stream;
                    qrVideo.play();
                    qrVideo.classList.remove("hidden");
                    if (qrPlaceholder) qrPlaceholder.classList.add("hidden");
                    startQrCamBtn.classList.add("hidden");
                    stopQrCamBtn.classList.remove("hidden");
                    if (qrStatusBadge) {
                        qrStatusBadge.textContent = "Camera Scanning...";
                        qrStatusBadge.className = "badge blue";
                    }
                })
                .catch(function () {
                    populateScannedQr(
                        "0000-00003",
                        "Passenger Ticket (Simulated Camera Scan)",
                        "Juan Reyes (3 Passengers · 2 Cargo)",
                        "Surigao City → Dinagat · MV Isla Norte"
                    );
                });
        } else {
            populateScannedQr(
                "0000-00003",
                "Passenger Ticket (Simulated Camera Scan)",
                "Juan Reyes (3 Passengers · 2 Cargo)",
                "Surigao City → Dinagat · MV Isla Norte"
            );
        }
    });

    stopQrCamBtn.addEventListener("click", function () {
        if (qrStream) {
            qrStream.getTracks().forEach(function (track) {
                track.stop();
            });
            qrStream = null;
        }
        qrVideo.classList.add("hidden");
        if (qrPlaceholder) qrPlaceholder.classList.remove("hidden");
        stopQrCamBtn.classList.add("hidden");
        startQrCamBtn.classList.remove("hidden");
        if (qrStatusBadge) {
            qrStatusBadge.textContent = "Scanner Ready";
            qrStatusBadge.className = "badge teal";
        }
    });
}

if (qrImageInput) {
    qrImageInput.addEventListener("change", function () {
        if (qrImageInput.files && qrImageInput.files[0]) {
            var fileName = qrImageInput.files[0].name;
            var codeMatch = fileName.match(/0000-\d{5}/);
            var detectedCode = codeMatch ? codeMatch[0] : "0000-00003";
            populateScannedQr(
                detectedCode,
                "Uploaded QR Screenshot (" + fileName + ")",
                "Verified Ticket Holder",
                "Surigao City Port Terminal"
            );
        }
    });
}

// 7. Clickable Notification Rows (Admin & Operator)
document.querySelectorAll(".clickable-notif-row[data-href]").forEach(function (row) {
    row.addEventListener("click", function (event) {
        if (event.target.closest("button, a, form")) {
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
