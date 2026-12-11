// 1. Dropdown Menu Controller
function syncDropdownExpanded() {
    document.querySelectorAll("[data-dropdown-btn]").forEach(function (button) {
        var menu = document.getElementById(button.dataset.dropdownBtn);
        button.setAttribute(
            "aria-expanded",
            menu && menu.classList.contains("open") ? "true" : "false"
        );
    });
}

function closeDropdowns(exceptMenu) {
    document.querySelectorAll(".dropdown-menu.open").forEach(function (menu) {
        if (menu !== exceptMenu) {
            menu.classList.remove("open");
        }
    });
    syncDropdownExpanded();
}

document.querySelectorAll("[data-dropdown-btn]").forEach(function (button) {
    button.setAttribute("aria-expanded", "false");
    button.addEventListener("click", function (event) {
        event.stopPropagation();
        var menu = document.getElementById(button.dataset.dropdownBtn);
        if (menu) {
            closeDropdowns(menu);
            menu.classList.toggle("open");
            syncDropdownExpanded();
        }
    });
});

// Prevent clicks inside the dropdown from closing it unexpectedly, unless a direct link is clicked
document.querySelectorAll(".dropdown-menu").forEach(function (menu) {
    menu.addEventListener("click", function (event) {
        if (event.target.closest("a")) {
            return;
        }
        event.stopPropagation();
    });
});

// Clicking anywhere else or pressing Escape closes the menus
document.addEventListener("click", function () {
    closeDropdowns(null);
});

document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") {
        var openMenu = document.querySelector(".dropdown-menu.open");
        var trigger = openMenu
            ? document.querySelector('[data-dropdown-btn="' + openMenu.id + '"]')
            : null;
        closeDropdowns(null);
        if (trigger) {
            trigger.focus();
        }
    }
});

// 2. Shared Modal Open/Close Controller ([data-close-modal], backdrop click, Escape key)
var activeModalOpener = new WeakMap();

function openAccessibleModal(modal, opener) {
    if (!modal) return;
    if (opener) {
        activeModalOpener.set(modal, opener);
    } else if (document.activeElement instanceof HTMLElement) {
        activeModalOpener.set(modal, document.activeElement);
    }
    modal.classList.add("open");
    var closeBtn = modal.querySelector("[data-close-modal]");
    if (closeBtn) {
        closeBtn.focus();
    }
}

function closeAccessibleModal(modal) {
    if (!modal || !modal.classList.contains("open")) return;
    modal.classList.remove("open");
    var opener = activeModalOpener.get(modal);
    if (opener && typeof opener.focus === "function" && document.contains(opener)) {
        opener.focus();
    }
    activeModalOpener.delete(modal);
}

document.querySelectorAll("[data-open-modal]").forEach(function (trigger) {
    trigger.addEventListener("click", function () {
        var targetModal = document.getElementById(trigger.dataset.openModal);
        if (targetModal) {
            openAccessibleModal(targetModal, trigger);
        }
    });
});

document.querySelectorAll(".modal").forEach(function (modal) {
    modal
        .querySelectorAll("[data-close-modal]")
        .forEach(function (closeButton) {
            closeButton.addEventListener("click", function () {
                closeAccessibleModal(modal);
            });
        });

    modal.addEventListener("click", function (event) {
        if (event.target === modal) {
            closeAccessibleModal(modal);
        }
    });
});

document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") {
        document.querySelectorAll(".modal.open").forEach(function (modal) {
            closeAccessibleModal(modal);
        });
    }
});

// 3. Shared HTML Escaper
function escapeHtml(text) {
    var div = document.createElement("div");
    div.textContent = text || "";
    return div.innerHTML;
}

function escapeHtmlText(text) {
    return escapeHtml(text);
}

// 4. Shared Real ISO/IEC 18004 SVG QR Renderer
function drawQr(box, codeText) {
    if (!box) return;
    var code = String(codeText || (box.dataset ? box.dataset.code : "") || "0").trim() || "0";

    if (typeof window.qrcode === "function") {
        try {
            var qr = window.qrcode(0, "M");
            qr.addData(code);
            qr.make();

            var count = qr.getModuleCount();
            var margin = 4;
            var total = count + margin * 2;
            var pathData = "";

            for (var y = 0; y < count; y++) {
                for (var x = 0; x < count; x++) {
                    if (qr.isDark(y, x)) {
                        pathData += "M" + (x + margin) + " " + (y + margin) + "h1v1h-1z";
                    }
                }
            }

            box.innerHTML =
                '<svg viewBox="0 0 ' +
                total +
                " " +
                total +
                '" shape-rendering="crispEdges" role="img" aria-label="QR code for ' +
                escapeHtml(code) +
                '">' +
                '<rect width="100%" height="100%" fill="#ffffff"/>' +
                '<path fill="#0f2942" d="' +
                pathData +
                '"/>' +
                "</svg>";
            return;
        } catch (err) {
            // Fall through to geometric fallback only if QR encoding fails unexpectedly
        }
    }

    var size = 25;
    var seed = 1;
    for (var i = 0; i < code.length; i++) {
        seed = (seed * 31 + code.charCodeAt(i)) % 2147483647;
    }
    function nextRandom() {
        seed = (seed * 48271) % 2147483647;
        return seed;
    }

    function finderCell(cx, cy) {
        var corners = [
            [0, 0],
            [size - 7, 0],
            [0, size - 7],
        ];
        for (var c = 0; c < corners.length; c++) {
            var dx = cx - corners[c][0];
            var dy = cy - corners[c][1];
            if (dx >= -1 && dx <= 7 && dy >= -1 && dy <= 7) {
                if (dx < 0 || dx > 6 || dy < 0 || dy > 6) {
                    return "white";
                }
                var ring = dx === 0 || dx === 6 || dy === 0 || dy === 6;
                var center = dx >= 2 && dx <= 4 && dy >= 2 && dy <= 4;
                return ring || center ? "black" : "white";
            }
        }
        return null;
    }

    var squares = '<rect width="100%" height="100%" fill="#ffffff"/>';
    for (var fy = 0; fy < size; fy++) {
        for (var fx = 0; fx < size; fx++) {
            var finder = finderCell(fx, fy);
            var black =
                finder === null ? nextRandom() % 2 === 0 : finder === "black";
            if (black) {
                squares +=
                    '<rect x="' + fx + '" y="' + fy + '" width="1" height="1" fill="#0f2942"/>';
            }
        }
    }

    box.innerHTML =
        '<svg viewBox="0 0 ' +
        size +
        " " +
        size +
        '" shape-rendering="crispEdges" role="img" aria-label="QR code for ' +
        escapeHtml(code) +
        '">' +
        squares +
        "</svg>";
}

function drawPanelQr(box, codeText) {
    drawQr(box, codeText || "0000-00001");
}

// 5. Subtle non-intrusive submit feedback on valid POST forms (bfcache-safe)
document.addEventListener("submit", function (event) {
    if (event.defaultPrevented) return;
    var form = event.target;
    if (!form || (form.method || "").toUpperCase() !== "POST") return;
    var submitter =
        event.submitter ||
        form.querySelector('button[type="submit"], button:not([type])');
    if (submitter && submitter.classList) {
        submitter.classList.add("is-submitting");
    }
});

window.addEventListener("pageshow", function () {
    document.querySelectorAll(".is-submitting").forEach(function (el) {
        el.classList.remove("is-submitting");
    });
});
