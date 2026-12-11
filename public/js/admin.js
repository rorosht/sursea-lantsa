// 1. Review operator: "Approve" works only when all 3 checks are ticked
var checkBoxes = document.querySelectorAll('input[name="checks[]"]');
var approveButton = document.getElementById("approveBtn");

function updateApproveButton() {
    var allChecked = true;
    checkBoxes.forEach(function (box) {
        if (!box.checked) {
            allChecked = false;
        }
    });
    approveButton.disabled = !allChecked;
}

if (approveButton && checkBoxes.length > 0) {
    checkBoxes.forEach(function (box) {
        box.addEventListener("change", updateApproveButton);
    });
    updateApproveButton();
}

// 2. Document preview in Operator Approval Review
document.querySelectorAll("[data-doc-preview]").forEach(function (link) {
    link.addEventListener("click", function (event) {
        event.preventDefault();
        alert("Verified Document Preview:\n" + link.dataset.docPreview + "\n\nStatus: Verified by SURSEA Maritime Compliance");
    });
});

// 3. Admin Account Password Reset Modal (Settings -> Account Management)
var adminResetModal = document.getElementById("adminResetPasswordModal");
var adminResetForm = document.getElementById("adminResetPasswordForm");
var adminResetLabel = document.getElementById("adminResetAccountLabel");
var adminResetPwd = document.getElementById("admin_reset_new_password");
var adminResetConfirm = document.getElementById("admin_reset_new_password_confirmation");

if (adminResetModal && adminResetForm) {
    document.querySelectorAll("[data-admin-reset-account]").forEach(function (button) {
        button.addEventListener("click", function () {
            var resetUrl = button.getAttribute("data-reset-url") || "";
            var accountId = button.getAttribute("data-account-id") || "";
            var accountName = button.getAttribute("data-account-name") || "Account";
            adminResetForm.setAttribute("action", resetUrl);
            if (adminResetLabel) {
                adminResetLabel.textContent = accountName + " (" + accountId + ")";
            }
            if (adminResetPwd) {
                adminResetPwd.value = "";
            }
            if (adminResetConfirm) {
                adminResetConfirm.value = "";
            }
            if (typeof openAccessibleModal === "function") {
                openAccessibleModal("adminResetPasswordModal", button);
            } else {
                adminResetModal.classList.add("open");
            }
        });
    });
}

// 4. Admin Add Lantsa: disable passenger capacity on Cargo Only & cargo capacity on Passenger Only
var adminLantsaType = document.getElementById("type");
var adminLantsaSeats = document.getElementById("seats");
var adminLantsaCargo = document.getElementById("cargo_capacity");

function syncAdminLantsaCapacityFields() {
    if (!adminLantsaType || !adminLantsaSeats || !adminLantsaCargo) return;
    var val = adminLantsaType.value;

    if (val === "Cargo Only") {
        if (parseInt(adminLantsaSeats.value || "0", 10) > 0) {
            adminLantsaSeats.dataset.prevValue = adminLantsaSeats.value;
        }
        adminLantsaSeats.value = "0";
        adminLantsaSeats.disabled = true;
        adminLantsaSeats.required = false;

        adminLantsaCargo.disabled = false;
        adminLantsaCargo.required = true;
        if (parseInt(adminLantsaCargo.value || "0", 10) <= 0) {
            adminLantsaCargo.value = adminLantsaCargo.dataset.prevValue || adminLantsaCargo.dataset.defaultValue || "60";
        }
    } else if (val === "Passenger Only") {
        if (parseInt(adminLantsaCargo.value || "0", 10) > 0) {
            adminLantsaCargo.dataset.prevValue = adminLantsaCargo.value;
        }
        adminLantsaCargo.value = "0";
        adminLantsaCargo.disabled = true;
        adminLantsaCargo.required = false;

        adminLantsaSeats.disabled = false;
        adminLantsaSeats.required = true;
        if (parseInt(adminLantsaSeats.value || "0", 10) <= 0) {
            adminLantsaSeats.value = adminLantsaSeats.dataset.prevValue || adminLantsaSeats.dataset.defaultValue || "40";
        }
    } else {
        adminLantsaSeats.disabled = false;
        adminLantsaSeats.required = true;
        if (parseInt(adminLantsaSeats.value || "0", 10) <= 0) {
            adminLantsaSeats.value = adminLantsaSeats.dataset.prevValue || adminLantsaSeats.dataset.defaultValue || "40";
        }

        adminLantsaCargo.disabled = false;
        adminLantsaCargo.required = true;
        if (parseInt(adminLantsaCargo.value || "0", 10) <= 0) {
            adminLantsaCargo.value = adminLantsaCargo.dataset.prevValue || adminLantsaCargo.dataset.defaultValue || "60";
        }
    }
}

if (adminLantsaType && adminLantsaSeats && adminLantsaCargo) {
    adminLantsaType.addEventListener("change", syncAdminLantsaCapacityFields);
    syncAdminLantsaCapacityFields();
}
