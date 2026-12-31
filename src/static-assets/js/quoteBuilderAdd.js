/*
 * The Quote Builder's "Add equipment" panel (project/twigIncludes/quoteBuilder/addPanel.twig): a column beside the Quote lens where
 * there is room, and a modal everywhere else. Equipment is put on the project by api/projects/builder/addEquipment.php, then under
 * its heading by the classic endpoint for that. Any .builderAddEquipment button opens it.
 */
$(document).ready(function () {
    var panel = $("#builderAdd"), modal = $("#builderAddModal"), wrapper = $("#builderWithAdd"), column = $("#builderAddColumn");
    if (panel.length < 1) return;
    var project = panel.attr("data-project"), find = $("#builderAddFind"), results = $("#builderAddResults"), heading = $("#builderAddHeading"), status = $("#builderAddStatus");
    var hasLines = find.length > 0; //If not, it only says why nothing can be added
    var roomFor = window.matchMedia("(min-width: 1200px)"), roomy = window.matchMedia("(min-width: 1600px)");
    var openKey = "quoteBuilderAddOpen";
    var page = 1, asked = 0, busy = false, loaded = false, changed = false;

    /** Calls back with the response, or with null and what went wrong */
    function post(path, data, callback) {
        $.ajax({
            url: panel.attr("data-api") + path, type: "POST", data: data, cache: false,
            success: function (result) {
                if (result && result.result) return callback(result.response || {});
                callback(null, (result && result.error && result.error.message) || "Something went wrong");
            },
            error: function () { callback(null, "Sorry, we couldn't connect. Please check your connection"); }
        });
    }
    function say(text, isError) {
        status.text(text).toggleClass("text-danger", !!isError);
    }

    /* The list */
    /** Finds what the search says. quietly leaves what is there until it has the new list */
    function search(nextPage, quietly) {
        if (!hasLines) return;
        var request = ++asked;
        loaded = true;
        //After a change, everything that had been listed is listed again
        var wanted = nextPage || 1, last = quietly ? page : wanted, html = "";
        if (!quietly) panel.addClass("builderAddBusy");
        (function next() {
            post("projects/builder/equipment.php", { "projects_id": project, "search": find.val(), "page": wanted }, function (response, error) {
                if (request !== asked) return; //They have typed something else since
                if (!response) {
                    panel.toggleClass("builderAddBusy", busy);
                    return say(error, true);
                }
                html += response.html;
                if (wanted < last && response.more) { wanted++; return next(); }
                page = wanted;
                if (nextPage) results.append(html);
                else results.html(html);
                $("#builderAddMore").toggleClass("d-none", !response.more);
                panel.toggleClass("builderAddBusy", busy);
            });
        })();
    }
    var typing;
    find.on("input", function () {
        clearTimeout(typing);
        typing = setTimeout(function () { say(""); search(); }, 250);
    });
    $("#builderAddMore").click(function () { search(page + 1); });

    /* Which heading it goes under: those on the Quote lens now */
    function fillHeadings() {
        var chosen = heading.val() || "0";
        heading.empty().append($("<option value='0'></option>").text("Unplaced"));
        $("#builderSections .builderSection").each(function () {
            var group = $(this).closest(".builderGroup").attr("data-name");
            heading.append($("<option></option>").attr("value", $(this).attr("data-section")).text((group ? group + " › " : "") + $(this).attr("data-name")));
        });
        heading.val(chosen);
        if (heading.val() === null) heading.val("0");
    }
    fillHeadings();
    if (wrapper.length) new MutationObserver(fillHeadings).observe(wrapper[0], { childList: true }); //The lens is replaced each time it is drawn

    /* Adding */
    /** order is where in the heading it was dropped: the lines there, with null for this one */
    function add(item, section, order) {
        var quantity = item.find(".builderAddQuantity"), name = item.attr("data-name"), wanted = parseInt(quantity.val());
        if (busy) return;
        if (!quantity[0].checkValidity()) {
            quantity.addClass("is-invalid");
            return say(wanted > quantity.attr("max") ? "Only " + quantity.attr("max") + " free of " + name : "Enter how many to add", true);
        }
        busy = true;
        clearTimeout(typing);
        panel.addClass("builderAddBusy");
        say("Adding…");
        post("projects/builder/addEquipment.php", { "projects_id": project, "assetTypes_id": item.attr("data-type"), "quantity": wanted }, function (added, error) {
            if (!added) return done(error, true);
            var keys = added.assignments.map(function (id) { return "asset:" + id + ":0"; });
            var calls = [], all = keys.concat(added.more.map(function (more) { return "asset:" + more.id + ":0"; }));
            var place = function (items, units) {
                if (section != "0") calls.push(["projects/quote/place.php", { "projects_id": project, "projectsQuoteSections_id": section, "items": items.join(","), "quantity": units }]);
            };
            if (keys.length) place(keys, added.units);
            added.more.forEach(function (more) {
                calls.push(["projects/assets/setQuantity.php", { "assetsAssignments_id": more.id, "assetsAssignments_quantity": more.quantity }]);
                place(["asset:" + more.id + ":0"], more.units);
            });
            if (section != "0" && order) calls[calls.length - 1][1].order = order.map(function (line) { return line === null ? all.join(",") : line; }).join("|");
            (function next() {
                var call = calls.shift();
                if (call) return post(call[0], call[1], function (response, error) {
                    if (response) next();
                    else done(error, true, true);
                });
                var extra = added.units + added.more.reduce(function (sum, more) { return sum + more.units; }, 0) - wanted;
                done("Added " + wanted + "x " + name + (section != "0" ? " to " + heading.find("option").filter(function () { return this.value == section; }).text() : "") + "." +
                    (extra > 0 ? " " + extra + " linked asset" + (extra === 1 ? "" : "s") + " came too." : "") +
                    (added.failed ? " " + added.failed + " linked asset" + (added.failed === 1 ? " isn't" : "s aren't") + " free, so " + (added.failed === 1 ? "it wasn't" : "they weren't") + " added." : ""), false, true);
            })();
        });
    }
    function done(text, isError, hasChanged) {
        busy = false;
        panel.removeClass("builderAddBusy");
        say(text, isError);
        search(null, true); //What is free may have changed whether or not it was added
        if (!hasChanged) return;
        if (window.quoteLens) window.quoteLens.refresh();
        $(document).trigger("quoteBuilder:changed");
    }
    results.on("submit", ".builderAddItem", function (event) {
        event.preventDefault();
        add($(this), heading.val() || "0");
    });
    results.on("input", ".builderAddQuantity", function () { $(this).removeClass("is-invalid"); });
    if (hasLines && heading.length && window.Sortable) Sortable.create(results[0], {
        group: { name: "builderLines", pull: "clone", put: false }, sort: false, handle: ".builderAddGrip", draggable: ".builderAddItem", animation: 150,
        onEnd: function (event) {
            if (event.from === event.to) return;
            var item = $(event.item), section = $(event.to).closest(".builderSection").attr("data-section");
            var order = $(event.to).children(".builderLine, .builderAddItem").map(function () { return $(this).is(item) ? "" : $(this).attr("data-items"); }).get();
            item.remove(); //A copy of it is still in the list
            add(item, section, order.map(function (line) { return line || null; }));
        }
    });

    /* Where it is */
    function inColumn() { return panel.parent().is(column); }
    function remember(open) {
        try { localStorage.setItem(openKey, open ? 1 : 0); } catch (e) { /* It opens as usual next time */ }
    }
    function toColumn() {
        column.append(panel);
        wrapper.addClass("builderAddOpen");
        if (!loaded) search();
    }
    function toModal() {
        $("#builderAddModalContent").append(panel);
        wrapper.removeClass("builderAddOpen");
    }
    function open() {
        if (roomFor.matches && $("#quote").is(".active")) {
            toColumn();
            remember(true);
            find.focus();
        } else modal.modal("show");
    }
    modal.on("show.bs.modal", function () {
        toModal();
        if (!loaded) search();
    }).on("shown.bs.modal", function () {
        if (roomFor.matches) find.focus(); //On a phone that would cover the list with its keyboard
    }).on("hidden.bs.modal", function () {
        if (changed && $("#gear").is(".active")) location.reload(); //The Gear lens is only drawn with the page
        else startColumn();
    });
    function startColumn() {
        var remembered = null;
        try { remembered = localStorage.getItem(openKey); } catch (e) { /* As if never opened */ }
        if (roomFor.matches && (remembered === null ? roomy.matches : remembered === "1")) toColumn();
        else if (inColumn()) toModal();
    }
    $("#builderAddClose").click(function () {
        if (!inColumn()) return modal.modal("hide");
        toModal();
        remember(false);
        $("#quote .builderAddEquipment").focus();
    });
    $(document).on("click", ".builderAddEquipment", open);
    //Beside the heading's other choices, which quoteBuilderQuote.js has just filled its menu with
    $(document).on("show.bs.dropdown", ".builderSectionMenu", function () {
        if (!heading.length) return;
        var section = $(this).closest(".builderSection").attr("data-section");
        $('<button type="button" class="dropdown-item"><i class="fas fa-fw fa-plus mr-2" aria-hidden="true"></i>Add equipment…</button>').click(function () {
            heading.val(section);
            open();
        }).prependTo($(this).children(".dropdown-menu"));
    });
    roomFor.addListener(function () { if (!modal.is(".show")) startColumn(); });
    startColumn();

    $(document).on("quoteBuilder:changed", function () { changed = true; });
    $("#lens-gear-tab").on("shown.bs.tab", function () { if (changed) location.reload(); });
});
