// Login / Register: Passenger, Operator, and Admin role tabs
var roleTabs = document.querySelectorAll("[data-role-tab]");

roleTabs.forEach(function (tab) {
    tab.addEventListener("click", function () {
        var role = tab.dataset.roleTab;

        roleTabs.forEach(function (other) {
            other.classList.toggle("active", other === tab);
        });
        var roleInput = document.getElementById("roleInput");
        if (roleInput) {
            roleInput.value = role;
        }

        // change the button text, e.g. "Log in as operator" / "Log in as administrator"
        var submitButton = document.getElementById("submitBtn");
        if (submitButton && submitButton.dataset[role + "Text"]) {
            submitButton.textContent = submitButton.dataset[role + "Text"];
        }

        var hint = document.getElementById("roleHint");
        if (hint && hint.dataset[role + "Text"]) {
            hint.textContent = hint.dataset[role + "Text"];
        }

        // login page: toggle register switch link vs admin notice
        var registerSwitch = document.getElementById("registerSwitch");
        if (registerSwitch) {
            registerSwitch.classList.toggle("hidden", role === "admin");
        }
        var adminLoginNote = document.getElementById("adminLoginNote");
        if (adminLoginNote) {
            adminLoginNote.classList.toggle("hidden", role !== "admin");
        }

        // register page only: show the business fields for operators
        var operatorFields = document.getElementById("operatorFields");
        if (operatorFields) {
            operatorFields.classList.toggle("hidden", role !== "operator");
        }
    });
});
