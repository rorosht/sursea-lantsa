// 1. Ticket pop-up: open trigger
document.querySelectorAll("[data-open-modal]").forEach(function (button) {
    button.addEventListener("click", function () {
        var modal = document.getElementById(button.dataset.openModal);
        if (modal) {
            if (typeof openAccessibleModal === "function") {
                openAccessibleModal(modal, button);
            } else {
                modal.classList.add("open");
            }
        }
    });
});

// 2. Render decorative QR code on passenger tickets
document.querySelectorAll(".qr").forEach(function (box) {
    drawQr(box);
});

// 3. Cargo lines: add / remove & live cargo item summary
var cargoRows = document.getElementById("cargoRows");
var cargoTemplate = document.getElementById("cargoTemplate");
var addCargoButton = document.getElementById("addCargo");
var liveCargoCountEl = document.getElementById("liveCargoCount");

function updateLiveCargoCount() {
    if (!liveCargoCountEl || !cargoRows) return;
    var total = 0;
    cargoRows.querySelectorAll(".cargo-row").forEach(function (row) {
        var nameInput = row.querySelector('input[name="cargo_name[]"]');
        var qtyInput = row.querySelector('input[name="cargo_qty[]"]');
        if (nameInput && nameInput.value.trim() === "") return;
        var val = qtyInput ? parseInt(qtyInput.value, 10) : 0;
        if (!isNaN(val) && val > 0) {
            total += val;
        }
    });
    liveCargoCountEl.textContent = total + (total === 1 ? " item" : " items");
}

function updateTrashButtons() {
    // when there is only one line, hide its trash button
    cargoRows.classList.toggle("single", cargoRows.children.length === 1);
    updateLiveCargoCount();
    if (typeof syncFareEstimate === "function") {
        syncFareEstimate();
    }
}

if (cargoRows && cargoTemplate && addCargoButton) {
    addCargoButton.addEventListener("click", function () {
        cargoRows.appendChild(cargoTemplate.content.cloneNode(true));
        updateTrashButtons();
    });

    cargoRows.addEventListener("click", function (event) {
        var trash = event.target.closest("[data-remove-row]");
        if (trash && cargoRows.children.length > 1) {
            trash.closest(".cargo-row").remove();
            updateTrashButtons();
        }
    });

    cargoRows.addEventListener("input", function (event) {
        if (event.target && (event.target.name === "cargo_qty[]" || event.target.name === "cargo_name[]")) {
            updateLiveCargoCount();
            if (typeof syncFareEstimate === "function") {
                syncFareEstimate();
            }
        }
    });

    updateTrashButtons();
}

// 3b. Live fare estimate on Seat Reservation form
var paxInput = document.getElementById("passengers");
var liveFareEl = document.getElementById("liveFareEstimate");

function syncFareEstimate() {
    if (!paxInput || !liveFareEl) return;
    var farePerPax = parseInt(liveFareEl.dataset.farePerPax || "150", 10) || 150;
    var cargoFeePerItem = parseInt(liveFareEl.dataset.cargoFeePerItem || "25", 10) || 25;
    var count = parseInt(paxInput.value, 10);
    if (isNaN(count) || count < 1) count = 1;
    var cargoTotalQty = 0;
    if (cargoRows) {
        cargoRows.querySelectorAll(".cargo-row").forEach(function (row) {
            var nameEl = row.querySelector('input[name="cargo_name[]"]');
            var qtyEl = row.querySelector('input[name="cargo_qty[]"]');
            if (nameEl && nameEl.value.trim() !== "" && qtyEl) {
                var q = parseInt(qtyEl.value, 10);
                if (!isNaN(q) && q > 0) {
                    cargoTotalQty += q;
                }
            }
        });
    }
    var total = count * farePerPax + cargoTotalQty * cargoFeePerItem;
    liveFareEl.textContent = "₱" + total.toLocaleString();
}

if (paxInput && liveFareEl) {
    paxInput.addEventListener("input", syncFareEstimate);
    syncFareEstimate();
}

// 4. Home page: "+ Add Details" for cargo
var cargoToggle = document.getElementById("cargoToggle");
var cargoNote = document.getElementById("cargoNote");

if (cargoToggle && cargoNote) {
    cargoToggle.addEventListener("click", function () {
        cargoNote.classList.toggle("hidden");
        var isHidden = cargoNote.classList.contains("hidden");
        cargoToggle.textContent = isHidden ? "+ Add Details" : "− Hide Details";
        if (!isHidden) {
            cargoNote.focus();
        }
    });
}

// 5. Passenger Notifications page: category / unread filter tabs
var notifFilterBtns = document.querySelectorAll("[data-notif-filter]");
var notifCards = document.querySelectorAll("#passengerNotifList .notif-card");
var notifFilterEmpty = document.getElementById("notifFilterEmpty");

notifFilterBtns.forEach(function (btn) {
    btn.addEventListener("click", function () {
        var filter = btn.dataset.notifFilter;
        var visibleCount = 0;
        notifFilterBtns.forEach(function (other) {
            other.classList.toggle("active", other === btn);
        });
        notifCards.forEach(function (card) {
            var status = card.dataset.notifStatus;
            var type = card.dataset.notifType;
            var show =
                filter === "all" ||
                (filter === "Unread" && status === "Unread") ||
                type === filter;
            card.classList.toggle("hidden", !show);
            if (show) {
                visibleCount++;
            }
        });
        if (notifFilterEmpty) {
            notifFilterEmpty.classList.toggle("hidden", visibleCount > 0);
        }
    });
});

// 6. Passenger Profile page: module switcher tabs
var profileTabBtns = document.querySelectorAll("[data-profile-tab]");

profileTabBtns.forEach(function (btn) {
    btn.addEventListener("click", function () {
        var tabName = btn.dataset.profileTab;
        profileTabBtns.forEach(function (other) {
            other.classList.toggle("active", other === btn);
        });
        document
            .querySelectorAll(".profile-module-panel")
            .forEach(function (panel) {
                panel.classList.toggle(
                    "hidden",
                    panel.id !== "profileTab-" + tabName
                );
            });
    });
});

// 7. Passenger Profile Transactions: View Ticket modal
var txTicketModal = document.getElementById("txTicketModal");

document.querySelectorAll("[data-open-tx-ticket]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        if (!txTicketModal) return;

        var type = btn.dataset.openTxTicket;
        var ref = btn.dataset.ref || "0000-00001";
        var titleEl = document.getElementById("txModalTitle");
        var bodyEl = document.getElementById("txModalBody");
        var totalWrap = document.getElementById("txModalTotalWrap");
        var totalEl = document.getElementById("txModalTotal");
        var noteEl = document.getElementById("txModalNote");
        var qrEl = document.getElementById("txModalQr");

        if (type === "cargo") {
            titleEl.textContent = "Cargo Delivery Ticket";
            bodyEl.innerHTML =
                "<dt>Cargo Tracking ID:</dt><dd>" + escapeHtmlText(ref) + "</dd>" +
                "<dt>Sender name:</dt><dd>" + escapeHtmlText(btn.dataset.sender) + "</dd>" +
                "<dt>Sender contact number:</dt><dd>" + escapeHtmlText(btn.dataset.senderContact) + "</dd>" +
                "<dt>Receiver name:</dt><dd>" + escapeHtmlText(btn.dataset.receiver) + "</dd>" +
                "<dt>Receiver contact number:</dt><dd>" + escapeHtmlText(btn.dataset.receiverContact) + "</dd>" +
                "<dt>Cargo name:</dt><dd>" + escapeHtmlText(btn.dataset.items) + "</dd>" +
                "<dt>Cargo quantity:</dt><dd>" + escapeHtmlText(btn.dataset.qty) + "</dd>" +
                "<dt>Lantsa name:</dt><dd>" + escapeHtmlText(btn.dataset.lantsa) + "</dd>" +
                "<dt>Status:</dt><dd>" + escapeHtmlText(btn.dataset.status || "Pending") + "</dd>";
            totalWrap.classList.remove("hidden");
            totalEl.textContent = "₱" + (btn.dataset.total || ((parseInt(btn.dataset.qty, 10) || 1) * 25));
            noteEl.textContent = "Please take a screenshot on this ticket for verification before delivery.";
        } else {
            titleEl.textContent = "Passenger Reservation Ticket";
            bodyEl.innerHTML =
                "<dt>Reservation reference code:</dt><dd>" + escapeHtmlText(ref) + "</dd>" +
                "<dt>Passenger full name:</dt><dd>" + escapeHtmlText(btn.dataset.name) + "</dd>" +
                "<dt>Number of passengers:</dt><dd>" + escapeHtmlText(btn.dataset.passengers) + "</dd>" +
                "<dt>Cargo quantity:</dt><dd>" + escapeHtmlText(btn.dataset.cargo || "0") + "</dd>" +
                "<dt>Route and departure date/time:</dt><dd>" + escapeHtmlText(btn.dataset.route) + "</dd>" +
                "<dt>Lantsa name:</dt><dd>" + escapeHtmlText(btn.dataset.lantsa) + "</dd>" +
                "<dt>Contact Number:</dt><dd>" + escapeHtmlText(btn.dataset.contact) + "</dd>" +
                "<dt>Status:</dt><dd>" + escapeHtmlText(btn.dataset.status || "Reserved") + "</dd>";
            totalWrap.classList.remove("hidden");
            totalEl.textContent = btn.dataset.total || "150";
            noteEl.textContent = "Please take a screenshot on this ticket for verification before boarding";
        }

        if (qrEl) {
            qrEl.dataset.code = ref;
            drawQr(qrEl);
        }

        if (typeof openAccessibleModal === "function") {
            openAccessibleModal(txTicketModal, btn);
        } else {
            txTicketModal.classList.add("open");
        }
    });
});

// 8. Clickable Passenger Notification Cards
document.querySelectorAll(".clickable-notif-card[data-href]").forEach(function (card) {
    card.addEventListener("click", function (event) {
        if (event.target.closest("button, form, a")) {
            return;
        }
        var navForm = card.querySelector("form.notif-read-nav-form");
        if (navForm) {
            navForm.submit();
            return;
        }
        window.location.href = card.dataset.href;
    });
});

// 9. Waiting List Preferred Port Travel Date quick choices
var travelDateInput = document.getElementById("travel_date");
var travelDateChoiceBtns = document.querySelectorAll("[data-travel-date-choice]");
if (travelDateInput && travelDateChoiceBtns.length > 0) {
    function syncTravelDateChoiceActive() {
        var currentVal = travelDateInput.value;
        travelDateChoiceBtns.forEach(function (btn) {
            btn.classList.toggle("active", btn.dataset.travelDateChoice === currentVal);
        });
    }

    travelDateChoiceBtns.forEach(function (btn) {
        btn.addEventListener("click", function () {
            travelDateInput.value = btn.dataset.travelDateChoice || "";
            syncTravelDateChoiceActive();
        });
    });

    travelDateInput.addEventListener("change", syncTravelDateChoiceActive);
    syncTravelDateChoiceActive();
}

var travelTimeInput = document.getElementById("departure_time");
var travelTimeChoiceBtns = document.querySelectorAll("[data-travel-time-choice]");
if (travelTimeInput && travelTimeChoiceBtns.length > 0) {
    function syncTravelTimeChoiceActive() {
        var currentTime = travelTimeInput.value;
        travelTimeChoiceBtns.forEach(function (btn) {
            btn.classList.toggle("active", btn.dataset.travelTimeChoice === currentTime);
        });
    }

    travelTimeChoiceBtns.forEach(function (btn) {
        btn.addEventListener("click", function () {
            travelTimeInput.value = btn.dataset.travelTimeChoice || "";
            syncTravelTimeChoiceActive();
        });
    });

    travelTimeInput.addEventListener("change", syncTravelTimeChoiceActive);
    syncTravelTimeChoiceActive();
}

// 10. Passenger Seat Reservation: Clickable Seat Picker
var seatPickerRoot = document.querySelector("[data-seat-picker]");
if (seatPickerRoot) {
    var seatReserveForm = document.getElementById("seatReserveForm");
    var seatPaxInput = document.getElementById("passengers");
    var selectedSeatsInput = document.getElementById("selectedSeatsInput");
    var seatCountBadge = document.getElementById("seatSelectionCount");
    var seatSelectedList = document.getElementById("seatSelectedList");
    var seatPickerError = document.getElementById("seatPickerError");
    var seatButtons = Array.prototype.slice.call(
        seatPickerRoot.querySelectorAll(".seat-btn[data-seat-code]")
    );
    var selectedSeats = [];

    function getRequiredSeats() {
        var val = seatPaxInput ? parseInt(seatPaxInput.value, 10) : 1;
        return isNaN(val) || val < 1 ? 1 : val;
    }

    function syncSeatPickerUi() {
        var required = getRequiredSeats();
        while (selectedSeats.length > required) {
            selectedSeats.pop();
        }

        seatButtons.forEach(function (btn) {
            var code = btn.dataset.seatCode;
            var isSelected = selectedSeats.indexOf(code) !== -1;
            btn.classList.toggle("is-selected", isSelected);
            btn.setAttribute("aria-pressed", isSelected ? "true" : "false");
        });

        if (selectedSeatsInput) {
            selectedSeatsInput.value = selectedSeats.join(", ");
        }
        if (seatCountBadge) {
            seatCountBadge.textContent =
                "Selected: " + selectedSeats.length + " / " + required;
            seatCountBadge.classList.toggle(
                "is-complete",
                selectedSeats.length === required
            );
        }
        if (seatSelectedList) {
            seatSelectedList.textContent =
                selectedSeats.length > 0
                    ? "Seats: " + selectedSeats.join(", ")
                    : "None selected";
        }
        if (seatPickerError && selectedSeats.length === required) {
            seatPickerError.textContent = "";
        }
    }

    // Restore old() selections after a server validation bounce
    if (selectedSeatsInput && selectedSeatsInput.value.trim() !== "") {
        selectedSeatsInput.value
            .split(",")
            .map(function (s) {
                return s.trim().toUpperCase();
            })
            .filter(Boolean)
            .forEach(function (code) {
                var btn = seatButtons.find(function (b) {
                    return b.dataset.seatCode === code && !b.disabled;
                });
                if (btn && selectedSeats.indexOf(code) === -1) {
                    selectedSeats.push(code);
                }
            });
    }

    seatButtons.forEach(function (btn) {
        if (btn.disabled) return;
        btn.addEventListener("click", function () {
            var code = btn.dataset.seatCode;
            var idx = selectedSeats.indexOf(code);
            var required = getRequiredSeats();

            if (idx !== -1) {
                selectedSeats.splice(idx, 1);
                if (seatPickerError) seatPickerError.textContent = "";
            } else if (selectedSeats.length < required) {
                selectedSeats.push(code);
                if (seatPickerError) seatPickerError.textContent = "";
            } else if (required === 1) {
                selectedSeats = [code];
                if (seatPickerError) seatPickerError.textContent = "";
            } else if (seatPickerError) {
                seatPickerError.textContent =
                    "You already selected " +
                    required +
                    " seats. Click a selected seat to change it, or increase Number of Passengers.";
            }

            syncSeatPickerUi();
        });
    });

    if (seatPaxInput) {
        seatPaxInput.addEventListener("input", syncSeatPickerUi);
        seatPaxInput.addEventListener("change", syncSeatPickerUi);
    }

    if (seatReserveForm) {
        seatReserveForm.addEventListener("submit", function (event) {
            var required = getRequiredSeats();
            if (selectedSeats.length !== required) {
                event.preventDefault();
                if (seatPickerError) {
                    seatPickerError.textContent =
                        "Please select " +
                        required +
                        " preferred " +
                        (required === 1 ? "seat" : "seats") +
                        " before reserving.";
                }
                seatPickerRoot.scrollIntoView({
                    behavior: "smooth",
                    block: "center",
                });
            }
        });
    }

    syncSeatPickerUi();
}
