// Operator Edit Route / Edit Trip / Set Cargo Amount / Edit Cargo
function revealOperatorEditBox(box) {
    if (!box) return;
    box.classList.remove("hidden", "box-highlight");
    requestAnimationFrame(function () {
        box.classList.add("box-highlight");
    });
    setTimeout(function () {
        box.classList.remove("box-highlight");
    }, 900);
    box.scrollIntoView({ behavior: "smooth", block: "center" });
    var firstInput = box.querySelector(
        "input:not([type='hidden']):not([readonly]):not(:disabled), select:not(:disabled)"
    );
    if (firstInput) {
        firstInput.focus({ preventScroll: true });
    }
}

function syncRouteFeeFields(typeSelect, fareInput, cargoFeeInput, seatsInput, cargoCapInput) {
    if (!typeSelect || !fareInput || !cargoFeeInput) return;
    var serviceType = typeSelect.value;

    if (serviceType === "Cargo Only") {
        if (fareInput.value.trim() !== "" && fareInput.value.trim().toUpperCase() !== "N/A") {
            fareInput.dataset.prevValue = fareInput.value;
        }
        fareInput.value = "N/A";
        fareInput.disabled = true;
        fareInput.required = false;

        cargoFeeInput.disabled = false;
        cargoFeeInput.required = true;
        if (cargoFeeInput.value.trim() === "" || cargoFeeInput.value.trim().toUpperCase() === "N/A") {
            cargoFeeInput.value = cargoFeeInput.dataset.prevValue || "₱25 / item";
        }

        if (seatsInput) {
            if (parseInt(seatsInput.value || "0", 10) > 0) {
                seatsInput.dataset.prevValue = seatsInput.value;
            }
            seatsInput.value = "0";
            seatsInput.disabled = true;
            seatsInput.required = false;
        }
        if (cargoCapInput) {
            cargoCapInput.disabled = false;
            cargoCapInput.required = true;
            if (parseInt(cargoCapInput.value || "0", 10) <= 0) {
                cargoCapInput.value = cargoCapInput.dataset.prevValue || cargoCapInput.dataset.defaultValue || "50";
            }
        }
    } else if (serviceType === "Passenger Only") {
        if (cargoFeeInput.value.trim() !== "" && cargoFeeInput.value.trim().toUpperCase() !== "N/A") {
            cargoFeeInput.dataset.prevValue = cargoFeeInput.value;
        }
        cargoFeeInput.value = "N/A";
        cargoFeeInput.disabled = true;
        cargoFeeInput.required = false;

        fareInput.disabled = false;
        fareInput.required = true;
        if (fareInput.value.trim() === "" || fareInput.value.trim().toUpperCase() === "N/A") {
            fareInput.value = fareInput.dataset.prevValue || "₱150";
        }

        if (cargoCapInput) {
            if (parseInt(cargoCapInput.value || "0", 10) > 0) {
                cargoCapInput.dataset.prevValue = cargoCapInput.value;
            }
            cargoCapInput.value = "0";
            cargoCapInput.disabled = true;
            cargoCapInput.required = false;
        }
        if (seatsInput) {
            seatsInput.disabled = false;
            seatsInput.required = true;
            if (parseInt(seatsInput.value || "0", 10) <= 0) {
                seatsInput.value = seatsInput.dataset.prevValue || seatsInput.dataset.defaultValue || "40";
            }
        }
    } else {
        fareInput.disabled = false;
        fareInput.required = true;
        if (fareInput.value.trim() === "" || fareInput.value.trim().toUpperCase() === "N/A") {
            fareInput.value = fareInput.dataset.prevValue || "₱150";
        }

        cargoFeeInput.disabled = false;
        cargoFeeInput.required = true;
        if (cargoFeeInput.value.trim() === "" || cargoFeeInput.value.trim().toUpperCase() === "N/A") {
            cargoFeeInput.value = cargoFeeInput.dataset.prevValue || "₱25 / item";
        }

        if (seatsInput) {
            seatsInput.disabled = false;
            seatsInput.required = true;
            if (parseInt(seatsInput.value || "0", 10) <= 0) {
                seatsInput.value = seatsInput.dataset.prevValue || seatsInput.dataset.defaultValue || "40";
            }
        }
        if (cargoCapInput) {
            cargoCapInput.disabled = false;
            cargoCapInput.required = true;
            if (parseInt(cargoCapInput.value || "0", 10) <= 0) {
                cargoCapInput.value = cargoCapInput.dataset.prevValue || cargoCapInput.dataset.defaultValue || "50";
            }
        }
    }
}

var reqRouteType = document.getElementById("req_type");
var reqRouteFare = document.getElementById("req_fare");
var reqRouteCargoFee = document.getElementById("req_cargo_fee");
var reqRouteSeats = document.getElementById("req_seats");
var reqRouteCargoCap = document.getElementById("req_cargo_capacity");
if (reqRouteType && reqRouteFare && reqRouteCargoFee) {
    reqRouteType.addEventListener("change", function () {
        syncRouteFeeFields(reqRouteType, reqRouteFare, reqRouteCargoFee, reqRouteSeats, reqRouteCargoCap);
    });
    syncRouteFeeFields(reqRouteType, reqRouteFare, reqRouteCargoFee, reqRouteSeats, reqRouteCargoCap);
}

var editRouteType = document.getElementById("edit_route_type");
var editRouteFare = document.getElementById("edit_route_fare");
var editRouteCargoFee = document.getElementById("edit_route_cargo_fee");
var editRouteSeats = document.getElementById("edit_route_seats");
var editRouteCargoCap = document.getElementById("edit_route_cargo_capacity");
if (editRouteType && editRouteFare && editRouteCargoFee) {
    editRouteType.addEventListener("change", function () {
        syncRouteFeeFields(editRouteType, editRouteFare, editRouteCargoFee, editRouteSeats, editRouteCargoCap);
    });
    syncRouteFeeFields(editRouteType, editRouteFare, editRouteCargoFee, editRouteSeats, editRouteCargoCap);
}

document.querySelectorAll("[data-edit-op-route]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        var box = document.getElementById("editOperatorRouteBox");
        if (!box) return;
        document.getElementById("edit_route_id").value = btn.dataset.id || "";
        var rawRoute = btn.dataset.route || "";
        var routeParts = rawRoute.split(/\s*(?:→|->|=>|–|—)\s*|\s+\bto\b\s+/i);
        if (routeParts.length < 2) {
            routeParts = rawRoute.split(/\s+-\s+/);
        }
        var originInput = document.getElementById("edit_route_origin");
        var destinationInput = document.getElementById("edit_route_destination");
        var legacyRouteInput = document.getElementById("edit_route_name");
        if (originInput && destinationInput) {
            originInput.value = (routeParts[0] || "").trim();
            destinationInput.value = (routeParts[1] || "").trim();
        } else if (legacyRouteInput) {
            legacyRouteInput.value = rawRoute;
        }
        document.getElementById("edit_route_port").value = btn.dataset.port || "";
        var fareEl = document.getElementById("edit_route_fare");
        var cargoFeeEl = document.getElementById("edit_route_cargo_fee");
        var seatsEl = document.getElementById("edit_route_seats");
        var cargoCapEl = document.getElementById("edit_route_cargo_capacity");
        var typeEl = document.getElementById("edit_route_type");
        if (fareEl) {
            delete fareEl.dataset.prevValue;
            fareEl.value = btn.dataset.fare || "";
        }
        if (cargoFeeEl) {
            delete cargoFeeEl.dataset.prevValue;
            cargoFeeEl.value = btn.dataset.cargoFee || "";
        }
        if (seatsEl) {
            delete seatsEl.dataset.prevValue;
            seatsEl.value = btn.dataset.seats || seatsEl.dataset.defaultValue || "40";
        }
        if (cargoCapEl) {
            delete cargoCapEl.dataset.prevValue;
            cargoCapEl.value = btn.dataset.cargoCapacity || cargoCapEl.dataset.defaultValue || "50";
        }
        if (typeEl) {
            typeEl.value = btn.dataset.type || "Passenger & Cargo";
        }
        document.getElementById("edit_route_status").value = btn.dataset.status || "Active";
        syncRouteFeeFields(typeEl, fareEl, cargoFeeEl, seatsEl, cargoCapEl);
        revealOperatorEditBox(box);
    });
});

function syncTripFormServiceMode(cfg) {
    if (!cfg || !cfg.routeSelect || !cfg.statusSelect) return;
    var opt = cfg.routeSelect.options[cfg.routeSelect.selectedIndex];
    if (!opt) return;

    var serviceType = opt.dataset.type || "Passenger & Cargo";
    var isCargoOnly = serviceType === "Cargo Only";
    var isPassengerOnly = serviceType === "Passenger Only";

    if (cfg.cargoModeFieldWrap) {
        cfg.cargoModeFieldWrap.classList.toggle("hidden", !isCargoOnly);
    }
    if (cfg.subtitleEl && cfg.defaultSubtitleText && cfg.cargoSubtitleText) {
        cfg.subtitleEl.textContent = isCargoOnly ? cfg.cargoSubtitleText : cfg.defaultSubtitleText;
    }

    (cfg.seatWraps || []).forEach(function (wrap) {
        if (wrap) wrap.classList.toggle("hidden", isCargoOnly);
    });
    (cfg.seatInputs || []).forEach(function (inp) {
        if (!inp) return;
        inp.disabled = isCargoOnly;
        inp.required = !isCargoOnly;
    });

    if (cfg.capacityInput && !isCargoOnly) {
        var currentCap = parseInt(cfg.capacityInput.value || "0", 10);
        if (opt.dataset.seats && cfg === addTripConfig && (!cfg.capacityInput.dataset.userEdited || currentCap <= 0)) {
            cfg.capacityInput.value = opt.dataset.seats;
        } else if (!currentCap || currentCap <= 0) {
            cfg.capacityInput.value = opt.dataset.seats || cfg.capacityInput.dataset.defaultSeats || "40";
        }
    }

    var passengerOnlyStatuses = ["Available", "Almost Full", "Full"];
    Array.from(cfg.statusSelect.options).forEach(function (statusOpt) {
        var hideOption =
            (isCargoOnly && passengerOnlyStatuses.indexOf(statusOpt.value) !== -1) ||
            (isPassengerOnly && statusOpt.value === "Cargo Only");
        statusOpt.hidden = hideOption;
        statusOpt.disabled = hideOption;
    });

    var currentStatus = cfg.statusSelect.value;
    if (isCargoOnly && passengerOnlyStatuses.indexOf(currentStatus) !== -1) {
        cfg.statusSelect.value = "Cargo Only";
    } else if (!isCargoOnly && currentStatus === "Cargo Only") {
        cfg.statusSelect.value = "Available";
    }

    if (cfg.submitBtn && cfg.defaultSubmitText && cfg.cargoSubmitText) {
        cfg.submitBtn.textContent = isCargoOnly ? cfg.cargoSubmitText : cfg.defaultSubmitText;
    }
}

var addTripConfig = {
    routeSelect: document.getElementById("route"),
    statusSelect: document.getElementById("status"),
    seatWraps: [document.getElementById("addSeatCapacityWrap")],
    seatInputs: [document.getElementById("capacity")],
    capacityInput: document.getElementById("capacity"),
    cargoModeFieldWrap: document.getElementById("addCargoModeFieldWrap"),
    subtitleEl: document.getElementById("addTripSubtitle"),
    defaultSubtitleText: "Schedule a departure on one of your administrator-approved routes with seat capacity and status.",
    cargoSubtitleText: "Schedule a Cargo-Only crossing (no passenger seats accepted on this route).",
    submitBtn: document.getElementById("addTripSubmitBtn"),
    defaultSubmitText: "Save crossing",
    cargoSubmitText: "Save cargo crossing",
};

if (addTripConfig.capacityInput) {
    addTripConfig.capacityInput.addEventListener("input", function () {
        addTripConfig.capacityInput.dataset.userEdited = "1";
    });
}

if (addTripConfig.routeSelect && addTripConfig.statusSelect) {
    addTripConfig.routeSelect.addEventListener("change", function () {
        syncTripFormServiceMode(addTripConfig);
    });
    syncTripFormServiceMode(addTripConfig);
}

var editTripConfig = {
    routeSelect: document.getElementById("edit_trip_route"),
    statusSelect: document.getElementById("edit_trip_status"),
    seatWraps: [document.getElementById("editSeatFieldsWrap")],
    seatInputs: [
        document.getElementById("edit_trip_capacity"),
        document.getElementById("edit_trip_reserved"),
    ],
    capacityInput: document.getElementById("edit_trip_capacity"),
    submitBtn: document.getElementById("editTripSubmitBtn"),
    defaultSubmitText: "Update trip",
    cargoSubmitText: "Update cargo trip",
};

var editTripRouteSelect = editTripConfig.routeSelect;
if (editTripRouteSelect) {
    editTripRouteSelect.addEventListener("change", function () {
        var opt = editTripRouteSelect.options[editTripRouteSelect.selectedIndex];
        var portEl = document.getElementById("edit_trip_port");
        if (opt && opt.dataset.port && portEl) {
            portEl.value = opt.dataset.port;
        }
        syncTripFormServiceMode(editTripConfig);
    });
    syncTripFormServiceMode(editTripConfig);
}

document.querySelectorAll("[data-edit-op-trip]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        var box = document.getElementById("opEditTripBox");
        if (!box) return;
        document.getElementById("edit_trip_id").value = btn.dataset.id || "";
        var routeVal = btn.dataset.route || "";
        var routeEl = document.getElementById("edit_trip_route");
        if (routeEl) {
            if (routeEl.tagName === "SELECT" && routeVal !== "") {
                var exists = Array.from(routeEl.options).some(function (o) {
                    return o.value === routeVal;
                });
                if (!exists) {
                    var fallbackOpt = document.createElement("option");
                    fallbackOpt.value = routeVal;
                    fallbackOpt.textContent = routeVal;
                    fallbackOpt.dataset.port = btn.dataset.port || "";
                    fallbackOpt.dataset.type =
                        btn.dataset.status === "Cargo Only" || parseInt(btn.dataset.capacity || "0", 10) === 0
                            ? "Cargo Only"
                            : "Passenger & Cargo";
                    routeEl.appendChild(fallbackOpt);
                }
            }
            routeEl.value = routeVal;
        }
        document.getElementById("edit_trip_port").value = btn.dataset.port || "";
        document.getElementById("edit_trip_departure").value = btn.dataset.departure || "";
        var arrivalEl = document.getElementById("edit_trip_arrival");
        if (arrivalEl) {
            arrivalEl.value = btn.dataset.arrival || "";
        }
        document.getElementById("edit_trip_capacity").value = btn.dataset.capacity || "40";
        document.getElementById("edit_trip_reserved").value = btn.dataset.reserved || "0";
        document.getElementById("edit_trip_status").value = btn.dataset.status || "Available";
        syncTripFormServiceMode(editTripConfig);
        revealOperatorEditBox(box);
    });
});

document.querySelectorAll("[data-set-cargo-amount]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        var box = document.getElementById("opSetAmountCargoBox");
        if (!box) return;
        document.getElementById("amount_cargo_ref").value = btn.dataset.ref || "";
        document.getElementById("amount_cargo_display").value =
            (btn.dataset.ref || "") + " · " + (btn.dataset.sender || "");
        document.getElementById("amount_cargo_fee").value = btn.dataset.fee || "50";
        revealOperatorEditBox(box);
    });
});

function parseCargoItemPairs(itemsText, fallbackQty) {
    var raw = (itemsText || "").trim();
    if (!raw) {
        return [{ name: "", qty: Math.max(1, parseInt(fallbackQty, 10) || 1) }];
    }
    var parts = raw.split(",");
    var parsed = [];
    parts.forEach(function (segment) {
        var text = segment.trim();
        if (!text) return;
        var match = text.match(/^(.*?)\s*\((\d+)\)$/);
        if (match && match[1].trim() !== "") {
            parsed.push({
                name: match[1].trim(),
                qty: Math.max(1, parseInt(match[2], 10) || 1),
            });
        } else {
            parsed.push({
                name: text,
                qty: 1,
            });
        }
    });
    if (parsed.length === 0) {
        parsed.push({ name: raw, qty: Math.max(1, parseInt(fallbackQty, 10) || 1) });
    }
    if (parsed.length === 1 && !/\(\d+\)$/.test(raw) && fallbackQty) {
        parsed[0].qty = Math.max(1, parseInt(fallbackQty, 10) || 1);
    }
    return parsed;
}

function createEditCargoRow(name, qty) {
    var template = document.getElementById("editCargoTemplate");
    if (!template) return null;
    var fragment = template.content.cloneNode(true);
    var row = fragment.querySelector(".cargo-row");
    if (!row) return null;
    var nameInput = row.querySelector('input[name="cargo_name[]"]');
    var qtyInput = row.querySelector('input[name="cargo_qty[]"]');
    if (nameInput) nameInput.value = name || "";
    if (qtyInput) qtyInput.value = String(Math.max(1, parseInt(qty, 10) || 1));
    return fragment;
}

function syncEditCargoTotals(autoUpdateFee) {
    var rowsContainer = document.getElementById("editCargoRows");
    var totalQtyInput = document.getElementById("edit_cargo_qty");
    var feeInput = document.getElementById("edit_cargo_fee");
    if (!rowsContainer) return;

    rowsContainer.classList.toggle("single", rowsContainer.children.length === 1);

    var totalQty = 0;
    rowsContainer.querySelectorAll('input[name="cargo_qty[]"]').forEach(function (input) {
        var q = parseInt(input.value, 10);
        if (!isNaN(q) && q > 0) {
            totalQty += q;
        }
    });
    if (totalQty < 1) totalQty = 1;

    if (totalQtyInput) {
        totalQtyInput.value = String(totalQty);
    }
    if (autoUpdateFee && feeInput && feeInput.dataset.manualFee !== "1") {
        feeInput.value = String(totalQty * 25);
    }
}

var editCargoRowsEl = document.getElementById("editCargoRows");
var editAddCargoBtn = document.getElementById("editAddCargo");
var editCargoFeeEl = document.getElementById("edit_cargo_fee");

if (editCargoFeeEl) {
    editCargoFeeEl.addEventListener("input", function () {
        editCargoFeeEl.dataset.manualFee = "1";
    });
}

if (editAddCargoBtn && editCargoRowsEl) {
    editAddCargoBtn.addEventListener("click", function () {
        var rowFragment = createEditCargoRow("", 1);
        if (!rowFragment) return;
        editCargoRowsEl.appendChild(rowFragment);
        var addedRows = editCargoRowsEl.querySelectorAll(".cargo-row");
        var lastRow = addedRows[addedRows.length - 1];
        if (lastRow) {
            var nameField = lastRow.querySelector('input[name="cargo_name[]"]');
            if (nameField) nameField.focus();
        }
        syncEditCargoTotals(true);
    });
}

if (editCargoRowsEl) {
    editCargoRowsEl.addEventListener("click", function (event) {
        var trash = event.target.closest("[data-remove-row]");
        if (trash && editCargoRowsEl.children.length > 1) {
            trash.closest(".cargo-row").remove();
            syncEditCargoTotals(true);
        }
    });

    editCargoRowsEl.addEventListener("input", function (event) {
        if (event.target && event.target.name === "cargo_qty[]") {
            syncEditCargoTotals(true);
        }
    });
}

document.querySelectorAll("[data-edit-op-cargo]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        var box = document.getElementById("opEditCargoBox");
        if (!box) return;
        document.getElementById("edit_cargo_ref").value = btn.dataset.ref || "";
        document.getElementById("edit_cargo_sender").value = btn.dataset.sender || "";
        document.getElementById("edit_cargo_sender_contact").value = btn.dataset.senderContact || "";
        document.getElementById("edit_cargo_receiver").value = btn.dataset.receiver || "";
        document.getElementById("edit_cargo_receiver_contact").value = btn.dataset.receiverContact || "";
        var feeInput = document.getElementById("edit_cargo_fee");
        var rawFee = parseInt(btn.dataset.fee, 10);
        var rawQty = Math.max(1, parseInt(btn.dataset.qty, 10) || 1);
        if (feeInput) {
            feeInput.value = !isNaN(rawFee) ? String(rawFee) : String(rawQty * 25);
            feeInput.dataset.manualFee = (!isNaN(rawFee) && rawFee !== rawQty * 25) ? "1" : "0";
        }
        document.getElementById("edit_cargo_status").value = btn.dataset.status || "Pending";

        if (editCargoRowsEl) {
            editCargoRowsEl.innerHTML = "";
            var parsedPairs = parseCargoItemPairs(btn.dataset.items || "", btn.dataset.qty || "1");
            parsedPairs.forEach(function (pair) {
                var rowFragment = createEditCargoRow(pair.name, pair.qty);
                if (rowFragment) {
                    editCargoRowsEl.appendChild(rowFragment);
                }
            });
            syncEditCargoTotals(false);
        }

        revealOperatorEditBox(box);
    });
});
