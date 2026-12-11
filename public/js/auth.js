// Login / Register: Passenger, Operator, and Admin role tabs
var roleTabs = document.querySelectorAll("[data-role-tab]");

function syncRoleTabAria() {
    roleTabs.forEach(function (tab) {
        tab.setAttribute("aria-pressed", tab.classList.contains("active") ? "true" : "false");
    });
}
syncRoleTabAria();

function setRegisterFieldError(inputEl, errorKey, message) {
    if (inputEl) {
        if (message) {
            inputEl.classList.add("is-invalid");
            inputEl.setAttribute("aria-invalid", "true");
        } else {
            inputEl.classList.remove("is-invalid");
            inputEl.setAttribute("aria-invalid", "false");
        }
    }

    var errorSpan = document.querySelector('[data-error-for="' + errorKey + '"]');
    if (errorSpan) {
        errorSpan.textContent = message || "";
    }
}

roleTabs.forEach(function (tab) {
    tab.addEventListener("click", function () {
        var role = tab.dataset.roleTab;

        roleTabs.forEach(function (other) {
            other.classList.toggle("active", other === tab);
        });
        syncRoleTabAria();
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

        // register page only: show the business fields for operators and sync required state
        var operatorFields = document.getElementById("operatorFields");
        if (operatorFields) {
            var isOperator = role === "operator";
            operatorFields.classList.toggle("hidden", !isOperator);

            var businessInput = document.getElementById("business");
            var lantsaInput = document.getElementById("lantsa");
            var docBusiness = document.getElementById("doc_business_permit");
            var docGov = document.getElementById("doc_government_id");
            var docVessel = document.getElementById("doc_vessel_registration");
            if (businessInput) {
                businessInput.required = isOperator;
            }
            if (lantsaInput) {
                lantsaInput.required = isOperator;
            }
            if (docBusiness) docBusiness.required = isOperator;
            if (docGov) docGov.required = isOperator;
            if (docVessel) docVessel.required = isOperator;

            if (!isOperator) {
                setRegisterFieldError(businessInput, "business", "");
                setRegisterFieldError(lantsaInput, "lantsa", "");
                setRegisterFieldError(docBusiness, "documents.business_permit", "");
                setRegisterFieldError(docGov, "documents.government_id", "");
                setRegisterFieldError(docVessel, "documents.vessel_registration", "");
            }
        }
    });
});

// Registration form client-side validation & instant inline error clearing
var registerForm = document.getElementById("registerForm");
if (registerForm) {
    var errorBox = document.getElementById("registerErrorBox");
    var errorList = document.getElementById("registerErrorList");

    var fieldPairs = [
        { id: "username", key: "username", eventName: "input" },
        { id: "email", key: "email", eventName: "input" },
        { id: "password", key: "password", eventName: "input" },
        { id: "password_confirmation", key: "password_confirmation", eventName: "input" },
        { id: "contact", key: "contact", eventName: "input" },
        { id: "business", key: "business", eventName: "input" },
        { id: "lantsa", key: "lantsa", eventName: "input" },
        { id: "doc_business_permit", key: "documents.business_permit", eventName: "change" },
        { id: "doc_government_id", key: "documents.government_id", eventName: "change" },
        { id: "doc_vessel_registration", key: "documents.vessel_registration", eventName: "change" }
    ];

    fieldPairs.forEach(function (pair) {
        var el = document.getElementById(pair.id);
        if (el) {
            el.addEventListener(pair.eventName, function () {
                setRegisterFieldError(el, pair.key, "");
            });
        }
    });

    registerForm.addEventListener("submit", function (event) {
        var errors = [];
        var firstInvalid = null;

        function addError(inputEl, errorKey, message) {
            setRegisterFieldError(inputEl, errorKey, message);
            errors.push(message);
            if (!firstInvalid && inputEl) {
                firstInvalid = inputEl;
            }
        }

        // Reset previous field errors
        fieldPairs.forEach(function (pair) {
            setRegisterFieldError(document.getElementById(pair.id), pair.key, "");
        });

        var roleInput = document.getElementById("roleInput");
        var activeRole = roleInput ? roleInput.value : "passenger";

        var usernameEl = document.getElementById("username");
        var usernameVal = usernameEl ? usernameEl.value.trim() : "";
        if (usernameEl) usernameEl.value = usernameVal;
        if (!usernameVal) {
            addError(usernameEl, "username", "Please enter a username.");
        } else if (usernameVal.length < 3) {
            addError(usernameEl, "username", "Username must be at least 3 characters.");
        } else if (usernameVal.length > 50) {
            addError(usernameEl, "username", "Username must not exceed 50 characters.");
        } else if (!/^[A-Za-z0-9._-]+$/.test(usernameVal)) {
            addError(usernameEl, "username", "Username may only contain letters, numbers, dots, underscores, and hyphens.");
        }

        var emailEl = document.getElementById("email");
        var emailVal = emailEl ? emailEl.value.trim() : "";
        if (emailEl) emailEl.value = emailVal;
        if (!emailVal) {
            addError(emailEl, "email", "Please enter your email address.");
        } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailVal)) {
            addError(emailEl, "email", "Please enter a valid email address.");
        }

        var passwordEl = document.getElementById("password");
        var passwordVal = passwordEl ? passwordEl.value : "";
        if (!passwordVal) {
            addError(passwordEl, "password", "Please enter a password.");
        } else if (passwordVal.length < 6) {
            addError(passwordEl, "password", "Your password must be at least 6 characters.");
        }

        var confirmEl = document.getElementById("password_confirmation");
        var confirmVal = confirmEl ? confirmEl.value : "";
        if (!confirmVal) {
            addError(confirmEl, "password_confirmation", "Please confirm your password.");
        } else if (passwordVal && confirmVal !== passwordVal) {
            addError(confirmEl, "password_confirmation", "Password confirmation does not match.");
        }

        var contactEl = document.getElementById("contact");
        var contactVal = contactEl ? contactEl.value.trim().replace(/[\s-]+/g, "") : "";
        if (contactEl) contactEl.value = contactVal;
        if (!contactVal) {
            addError(contactEl, "contact", "Please enter your contact number.");
        } else if (!/^(?:\+63|63|0)9\d{9}$/.test(contactVal)) {
            addError(contactEl, "contact", "Please enter a valid Philippine mobile number (e.g. 09171234567 or +639171234567).");
        }

        if (activeRole === "operator") {
            var businessEl = document.getElementById("business");
            var businessVal = businessEl ? businessEl.value.trim() : "";
            if (businessEl) businessEl.value = businessVal;
            if (!businessVal) {
                addError(businessEl, "business", "Business name is required when applying as an operator.");
            }

            var lantsaEl = document.getElementById("lantsa");
            var lantsaVal = lantsaEl ? lantsaEl.value.trim() : "";
            if (lantsaEl) lantsaEl.value = lantsaVal;
            if (!lantsaVal) {
                addError(lantsaEl, "lantsa", "Lantsa / vessel name is required when applying as an operator.");
            }

            var docInputs = [
                { id: "doc_business_permit", key: "documents.business_permit", label: "Business permit" },
                { id: "doc_government_id", key: "documents.government_id", label: "Government-issued ID" },
                { id: "doc_vessel_registration", key: "documents.vessel_registration", label: "Vessel registration" }
            ];

            docInputs.forEach(function (doc) {
                var fileInput = document.getElementById(doc.id);
                if (!fileInput || !fileInput.files || fileInput.files.length === 0) {
                    addError(fileInput, doc.key, doc.label + " (PDF) is required when applying as an operator.");
                } else {
                    var file = fileInput.files[0];
                    var fileNameLower = (file.name || "").toLowerCase();
                    var isPdf = file.type === "application/pdf" || fileNameLower.slice(-4) === ".pdf";
                    if (!isPdf) {
                        addError(fileInput, doc.key, doc.label + " must be a valid PDF file.");
                    } else if (file.size > 5 * 1024 * 1024) {
                        addError(fileInput, doc.key, doc.label + " must not exceed 5 MB.");
                    }
                }
            });
        }

        if (errors.length > 0) {
            event.preventDefault();
            if (errorBox && errorList) {
                errorList.innerHTML = "";
                errors.forEach(function (msg) {
                    var li = document.createElement("li");
                    li.textContent = msg;
                    errorList.appendChild(li);
                });
                errorBox.classList.remove("hidden");
            }
            if (firstInvalid) {
                firstInvalid.focus();
            }
        } else if (errorBox) {
            errorBox.classList.add("hidden");
        }
    });
}
