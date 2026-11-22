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
