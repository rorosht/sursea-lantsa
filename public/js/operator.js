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
        document.getElementById("edit_route_fare").value = btn.dataset.fare || "";
        document.getElementById("edit_route_cargo_fee").value = btn.dataset.cargoFee || "";
        document.getElementById("edit_route_type").value = btn.dataset.type || "Passenger & Cargo";
        document.getElementById("edit_route_status").value = btn.dataset.status || "Active";
        revealOperatorEditBox(box);
    });
});

var editTripRouteSelect = document.getElementById("edit_trip_route");
if (editTripRouteSelect) {
    editTripRouteSelect.addEventListener("change", function () {
        var opt = editTripRouteSelect.options[editTripRouteSelect.selectedIndex];
        var portEl = document.getElementById("edit_trip_port");
        if (opt && opt.dataset.port && portEl) {
            portEl.value = opt.dataset.port;
        }
    });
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
