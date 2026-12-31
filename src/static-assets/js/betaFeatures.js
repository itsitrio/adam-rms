/*
 * The buttons that turn a beta feature on and off for the person using them (see BetaFeatures.php): the account menu's
 * switches, an invitation to try one, and its own way back. A button has
 *   data-beta          the beta's id
 *   data-beta-choice   what to save: in, out or dismiss (an invitation's "Not now")
 *   data-beta-next     where to go afterwards. Without it the page loads again, but for dismiss
 */
$(document).on("click", "[data-beta-choice]", function () {
    var button = $(this);
    var choice = button.attr("data-beta-choice");
    var next = button.attr("data-beta-next");
    button.prop("disabled", true);
    ajaxcall("account/betaFeature.php", { "beta": button.attr("data-beta"), "choice": choice }, function () {
        if (choice === "dismiss") button.closest(".betaInvitation").remove();
        else if (next) window.location.href = next;
        else window.location.reload();
    });
});
