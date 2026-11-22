// 1. Dropdown Menu Controller
function closeDropdowns(exceptMenu) {
    document.querySelectorAll(".dropdown-menu.open").forEach(function (menu) {
        if (menu !== exceptMenu) {
            menu.classList.remove("open");
        }
    });
}

document.querySelectorAll("[data-dropdown-btn]").forEach(function (button) {
    button.addEventListener("click", function (event) {
        event.stopPropagation();
        var menu = document.getElementById(button.dataset.dropdownBtn);
        if (menu) {
            closeDropdowns(menu);
            menu.classList.toggle("open");
        }
    });
});

// Prevent clicks inside the dropdown from closing it unexpectedly, unless a link or submit button is clicked
document.querySelectorAll(".dropdown-menu").forEach(function (menu) {
    menu.addEventListener("click", function (event) {
        if (event.target.closest("a, button[type='submit']")) {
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
        closeDropdowns(null);
    }
});

// 2. Shared Modal Close Controller ([data-close-modal], backdrop click, Escape key)
document.querySelectorAll(".modal").forEach(function (modal) {
    modal
        .querySelectorAll("[data-close-modal]")
        .forEach(function (closeButton) {
            closeButton.addEventListener("click", function () {
                modal.classList.remove("open");
            });
        });

    modal.addEventListener("click", function (event) {
        if (event.target === modal) {
            modal.classList.remove("open");
        }
    });
});

document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") {
        document.querySelectorAll(".modal.open").forEach(function (modal) {
            modal.classList.remove("open");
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

// 4. Shared Deterministic SVG QR Renderer
function drawQr(box, codeText) {
    if (!box) return;
    var size = 25;
    var code = codeText || (box.dataset ? box.dataset.code : "") || "0";

    var seed = 1;
    for (var i = 0; i < code.length; i++) {
        seed = (seed * 31 + code.charCodeAt(i)) % 2147483647;
    }
    function nextRandom() {
        seed = (seed * 48271) % 2147483647;
        return seed;
    }

    function finderCell(x, y) {
        var corners = [
            [0, 0],
            [size - 7, 0],
            [0, size - 7],
        ];
        for (var c = 0; c < corners.length; c++) {
            var dx = x - corners[c][0];
            var dy = y - corners[c][1];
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

    var squares = "";
    for (var y = 0; y < size; y++) {
        for (var x = 0; x < size; x++) {
            var finder = finderCell(x, y);
            var black =
                finder === null ? nextRandom() % 2 === 0 : finder === "black";
            if (black) {
                squares +=
                    '<rect x="' + x + '" y="' + y + '" width="1" height="1"/>';
            }
        }
    }

    box.innerHTML =
        '<svg viewBox="0 0 ' +
        size +
        " " +
        size +
        '" shape-rendering="crispEdges" fill="#000">' +
        squares +
        "</svg>";
}

function drawPanelQr(box, codeText) {
    drawQr(box, codeText || "0000-00001");
}
