// Operator Edit Route / Edit Trip / Set Cargo Amount / Edit Cargo
document.querySelectorAll("[data-edit-op-route]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        var box = document.getElementById("editOperatorRouteBox");
        if (!box) return;
        document.getElementById("edit_route_id").value = btn.dataset.id || "";
        var rawRoute = btn.dataset.route || "";
        var routeParts = rawRoute.split(/\s*(?:→|->|=>|–|—|\bto\b|-)\s*/i);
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
        box.classList.remove("hidden");
        box.scrollIntoView({ behavior: "smooth", block: "center" });
    });
});

document.querySelectorAll("[data-edit-op-trip]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        var box = document.getElementById("opEditTripBox");
        if (!box) return;
        document.getElementById("edit_trip_id").value = btn.dataset.id || "";
        document.getElementById("edit_trip_route").value = btn.dataset.route || "";
        document.getElementById("edit_trip_port").value = btn.dataset.port || "";
        document.getElementById("edit_trip_departure").value = btn.dataset.departure || "";
        document.getElementById("edit_trip_capacity").value = btn.dataset.capacity || "40";
        document.getElementById("edit_trip_reserved").value = btn.dataset.reserved || "0";
        document.getElementById("edit_trip_status").value = btn.dataset.status || "Available";
        box.classList.remove("hidden");
        box.scrollIntoView({ behavior: "smooth", block: "center" });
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
        box.classList.remove("hidden");
        box.scrollIntoView({ behavior: "smooth", block: "center" });
    });
});

document.querySelectorAll("[data-edit-op-cargo]").forEach(function (btn) {
    btn.addEventListener("click", function () {
        var box = document.getElementById("opEditCargoBox");
        if (!box) return;
        document.getElementById("edit_cargo_ref").value = btn.dataset.ref || "";
        document.getElementById("edit_cargo_sender").value = btn.dataset.sender || "";
        document.getElementById("edit_cargo_sender_contact").value = btn.dataset.senderContact || "";
        document.getElementById("edit_cargo_receiver").value = btn.dataset.receiver || "";
        document.getElementById("edit_cargo_receiver_contact").value = btn.dataset.receiverContact || "";
        document.getElementById("edit_cargo_items").value = btn.dataset.items || "";
        document.getElementById("edit_cargo_qty").value = btn.dataset.qty || "1";
        document.getElementById("edit_cargo_fee").value = btn.dataset.fee || "25";
        document.getElementById("edit_cargo_status").value = btn.dataset.status || "Pending";
        box.classList.remove("hidden");
        box.scrollIntoView({ behavior: "smooth", block: "center" });
    });
});
