/*
 * Search and filters on the list pages (Assets, Clients, Projects), with the styles in the "Search and filters"
 * section of css/responsive.css:
 *  - a [data-filter-sheet-open="id"] button opens that .filterSheet on a phone, as a dialog sliding up from the bottom
 *    of the screen. Focus moves into it and stays there; Escape, the close button or a tap outside closes it and puts
 *    focus back on the button. From 768px the sheet is always on screen, beside or under the search box.
 *  - a chip with data-filter-clear="field name" (and data-filter-value for one value of a multiple select, or
 *    data-filter-reset for the value a select goes back to) clears that filter in its form and searches again.
 *  - from 768px, ticking a box in a .filterSheet-inline, or choosing from a select with data-filter-submit there,
 *    searches straight away.
 *  - an input with data-search-split sends "a, b; c" as one value each, as the keyword box this replaced did.
 */
(function () {
    "use strict";
    var wide = window.matchMedia("(min-width: 768px)");
    var openSheet = null;

    function tabbable(container) {
        return Array.prototype.filter.call(container.querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]'
        ), function (el) {
            return el.getAttribute("tabindex") !== "-1" && el.getClientRects().length > 0;
        });
    }

    function open(sheet, opener) {
        if (wide.matches || openSheet) return;
        openSheet = sheet;
        sheet.filterSheetOpener = opener;
        sheet.setAttribute("role", "dialog");
        sheet.setAttribute("aria-modal", "true");
        sheet.classList.add("is-open");
        document.body.classList.add("filterSheet-isOpen");
        var backdrop = document.createElement("div");
        backdrop.className = "modal-backdrop fade show filterSheet-backdrop";
        backdrop.addEventListener("click", function () { close(sheet); });
        document.body.appendChild(backdrop);
        if (opener) opener.setAttribute("aria-expanded", "true");
        var first = sheet.querySelector(".filterSheet-close") || tabbable(sheet)[0];
        if (first) first.focus({ preventScroll: true });
    }

    function close(sheet, keepFocus) {
        if (openSheet !== sheet) return;
        openSheet = null;
        sheet.classList.remove("is-open");
        sheet.removeAttribute("role");
        sheet.removeAttribute("aria-modal");
        document.body.classList.remove("filterSheet-isOpen");
        Array.prototype.forEach.call(document.querySelectorAll(".filterSheet-backdrop"), function (el) { el.remove(); });
        var opener = sheet.filterSheetOpener;
        if (opener) {
            opener.setAttribute("aria-expanded", "false");
            if (!keepFocus) opener.focus({ preventScroll: true });
        }
    }

    function submit(form) {
        if (form.requestSubmit) form.requestSubmit();
        else form.submit();
    }

    function clearFilter(chip) {
        var form = document.getElementById(chip.getAttribute("data-filter-form")) || chip.closest("form");
        var name = chip.getAttribute("data-filter-clear");
        var value = chip.getAttribute("data-filter-value");
        var reset = chip.getAttribute("data-filter-reset") || "";
        Array.prototype.forEach.call(form.elements, function (field) {
            if (field.name !== name) return;
            if (field.tagName === "SELECT" && field.multiple) {
                Array.prototype.forEach.call(Array.prototype.slice.call(field.options), function (option) {
                    if (value === null || option.value === value) option.remove();
                });
            } else if (field.tagName === "SELECT") {
                field.value = reset;
            } else if (field.type === "checkbox" || field.type === "radio") {
                field.checked = false;
            } else if (field.type === "hidden") {
                field.disabled = true;
            } else {
                field.value = "";
            }
        });
        submit(form);
    }

    document.addEventListener("click", function (event) {
        var opener = event.target.closest("[data-filter-sheet-open]");
        if (opener) {
            var sheet = document.getElementById(opener.getAttribute("data-filter-sheet-open"));
            if (sheet) open(sheet, opener);
            return;
        }
        var closer = event.target.closest(".filterSheet-close");
        if (closer) {
            close(closer.closest(".filterSheet"));
            return;
        }
        var chip = event.target.closest("[data-filter-clear]");
        if (chip) clearFilter(chip);
    });

    document.addEventListener("keydown", function (event) {
        if (!openSheet) return;
        // Escape closes an open Select2 list or date picker first, and the sheet on the next press
        if (event.key === "Escape" && !document.querySelector(".select2-container--open")) {
            event.preventDefault();
            close(openSheet);
        } else if (event.key === "Tab") {
            var items = tabbable(openSheet);
            if (items.length === 0) return;
            var first = items[0], last = items[items.length - 1];
            if (!openSheet.contains(document.activeElement)) {
                event.preventDefault();
                first.focus();
            } else if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });

    // From 768px a short row of filters under the search box searches as soon as one is changed
    document.addEventListener("change", function (event) {
        if (wide.matches && (event.target.type === "checkbox" || event.target.hasAttribute("data-filter-submit")) && event.target.closest(".filterSheet-inline")) submit(event.target.form);
    });

    // Turned to landscape or made wider: the sheet becomes the sidebar, so it can't stay open as a dialog
    var onWidth = function () { if (wide.matches && openSheet) close(openSheet, true); };
    if (wide.addEventListener) wide.addEventListener("change", onWidth);
    else wide.addListener(onWidth);

    document.addEventListener("submit", function (event) {
        Array.prototype.forEach.call(event.target.querySelectorAll("input[data-search-split]"), function (input) {
            var words = input.value.split(/[,;]/).map(function (word) { return word.trim(); }).filter(function (word) { return word.length > 0; });
            if (words.length === 1) {
                input.value = words[0];
                return;
            }
            // Nothing to send for an empty box, and one value per word for several
            input.disabled = true;
            words.forEach(function (word) {
                var hidden = document.createElement("input");
                hidden.type = "hidden";
                hidden.name = input.name;
                hidden.value = word;
                hidden.setAttribute("data-search-split-word", "");
                input.form.appendChild(hidden);
            });
        });
    });

    // Back to the page from the next one: put the search box back as it was
    window.addEventListener("pageshow", function () {
        Array.prototype.forEach.call(document.querySelectorAll("input[data-search-split-word]"), function (el) { el.remove(); });
        Array.prototype.forEach.call(document.querySelectorAll("input[data-search-split]"), function (el) { el.disabled = false; });
    });
})();
