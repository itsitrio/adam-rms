/*
 * The Quote Builder's "Add equipment" panel (project/twigIncludes/quoteBuilder/addPanel.twig): a column beside the Quote lens where
 * there is room, and a modal everywhere else. Equipment is put on the project by api/projects/builder/addEquipment.php, then under
 * its heading by the classic endpoint for that. Any .builderAddEquipment button opens it.
 *
 * It also has what the lines for what the project is short of do, in the Quote and Gear lenses (shortMenu.twig).
 */
$(document).ready(function () {
    var panel = $("#builderAdd"), modal = $("#builderAddModal"), wrapper = $("#builderWithAdd"), column = $("#builderAddColumn");
    if (panel.length < 1) return;
    var project = panel.attr("data-project"), find = $("#builderAddFind"), results = $("#builderAddResults"), heading = $("#builderAddHeading"), status = $("#builderAddStatus");
    var hasLines = find.length > 0; //If not, it only says why nothing can be added
    var roomFor = window.matchMedia("(min-width: 1200px)"), roomy = window.matchMedia("(min-width: 1600px)");
    var openKey = "quoteBuilderAddOpen";
    var page = 1, asked = 0, busy = false, loaded = false, changed = false;
    var opened = {}, picked = {}; //Asset types whose assets are listed, and those that are ticked, as {type: {asset id: true}}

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
        if (!quietly && !nextPage) opened = $.extend({}, picked);
        (function next() {
            post("projects/builder/equipment.php", { "projects_id": project, "search": find.val(), "page": wanted, "open": Object.keys(opened).join(",") }, function (response, error) {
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
                show(results.children(".builderAddItem"), !quietly);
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

    /* Choosing assets by their tags */
    function idsPicked(item) {
        return Object.keys(picked[item.attr("data-type")] || {});
    }
    /** Shows what can be added of some results: what is ticked, or if there is nothing, a quantity, and what to do if that is more than is free */
    function offer(items) {
        items.each(function () {
            var item = $(this), count = idsPicked(item).length, free = parseInt(item.attr("data-free")), quantity = item.find(".builderAddQuantity"), wanted = parseInt(quantity.val());
            item.find(".builderAddQuantity, .builderAddSubmit").toggleClass("d-none", count > 0);
            item.find(".builderAddPicked").toggleClass("d-none", count < 1).text("Add " + count + " chosen");
            var isShort = count < 1 && quantity[0].checkValidity() && wanted > free;
            item.find(".builderAddShort").toggleClass("d-none", !isShort).text(free > 0 ? "Add the " + free + " free and note " + (wanted - free) + " short" : (wanted > 1 ? "Note all " + wanted : "Note 1") + " as short");
        });
    }
    /** Ticks what was ticked before in results that have just been listed. isNew also ticks those whose tag was searched for */
    function show(items, isNew) {
        items.each(function () {
            var type = $(this).attr("data-type");
            if ($(this).find(".builderAddToggle[aria-expanded=true]").length) opened[type] = true;
            $(this).find(".builderAddUnit").each(function () {
                var chosen = !this.disabled && ((picked[type] || {})[this.value] || (isNew && $(this).is("[data-found]")));
                this.checked = !!chosen;
                pick(type, this.value, chosen);
            });
        });
        offer(items);
    }
    function pick(type, asset, chosen) {
        if (chosen) (picked[type] = picked[type] || {})[asset] = true;
        else if (picked[type]) {
            delete picked[type][asset];
            if ($.isEmptyObject(picked[type])) delete picked[type];
        }
    }
    results.on("change", ".builderAddUnit", function () {
        var item = $(this).closest(".builderAddItem");
        pick(item.attr("data-type"), this.value, this.checked);
        offer(item);
    });
    results.on("click", ".builderAddToggle", function () {
        var toggle = $(this), item = toggle.closest(".builderAddItem"), type = item.attr("data-type"), open = toggle.attr("aria-expanded") !== "true";
        toggle.attr("aria-expanded", open ? "true" : "false").children("i").toggleClass("fa-chevron-down", open).toggleClass("fa-chevron-right", !open);
        item.children(".builderAddUnits").remove();
        if (!open) return delete opened[type];
        opened[type] = true;
        post("projects/builder/equipment.php", { "projects_id": project, "assetTypes_id": type, "open": type }, function (response, error) {
            if (!response) return say(error, true);
            if (toggle.attr("aria-expanded") !== "true" || item.children(".builderAddUnits").length) return; //Closed again since
            item.find(".builderAddPicked").before($("<div>").html(response.html).find(".builderAddUnits"));
            show(item);
        });
    });

    /* Scanning, which searches for what was scanned */
    var scanner = $("#builderAddScanModal"), scannerTemplate = $("#builderAddScannerTemplate");
    $("#builderAddScan").click(function () { scanner.modal("show"); });
    scanner.on("shown.bs.modal", function () {
        if (scannerTemplate.length) $("#builderAddScanner").html(scannerTemplate.html());
        scannerTemplate = $();
        if (roomFor.matches) $("#barcodeScanTextInputBuilderAdd").focus();
    }).on("hidden.bs.modal", function () {
        if (modal.is(".show")) $("body").addClass("modal-open"); //The panel is still open under it, and scrolls
    });
    window.builderAddScanned = function (value) {
        scanner.modal("hide");
        clearTimeout(typing);
        find.val(value);
        say("");
        search();
    };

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
    /**
     * Puts equipment on the project and under a heading, then calls back with what to say, whether that is an error, and whether
     * anything was changed. what is {type, name, picked (ids) or quantity, short (whether to note what isn't free)}. order is where in
     * the heading it goes: the lines there, with null for this one
     */
    function assign(what, section, order, callback) {
        post("projects/builder/addEquipment.php", {
            "projects_id": project, "assetTypes_id": what.type, "quantity": what.quantity, "assets_ids": (what.picked || []).join(","), "projectsQuoteSections_id": section, "noteShort": what.short ? 1 : 0
        }, function (added, error) {
            if (!added) return callback(error, true);
            var keys = added.assignments.map(function (id) { return "asset:" + id + ":0"; });
            var calls = [], all = keys.concat(added.more.map(function (more) { return "asset:" + more.id + ":0"; }));
            var place = function (items, units) {
                if (section != "0" && heading.length) calls.push(["projects/quote/place.php", { "projects_id": project, "projectsQuoteSections_id": section, "items": items.join(","), "quantity": units }]);
            };
            if (keys.length) place(keys, added.units);
            added.more.forEach(function (more) {
                calls.push(["projects/assets/setQuantity.php", { "assetsAssignments_id": more.id, "assetsAssignments_quantity": more.quantity }]);
            });
            added.settle.forEach(function (demand) { //Now that those are on the project too
                calls.push(["projects/builder/editDemand.php", { "projectsQuoteDemand_id": demand.id, "projectsQuoteDemand_quantity": demand.quantity }]);
            });
            added.more.forEach(function (more) { place(["asset:" + more.id + ":0"], more.units); });
            if (order && calls.length && calls[calls.length - 1][0] === "projects/quote/place.php") calls[calls.length - 1][1].order = order.map(function (line) { return line === null ? all.join(",") : line; }).join("|");
            (function next() {
                var call = calls.shift();
                if (call) return post(call[0], call[1], function (response, error) {
                    if (response) next();
                    else callback(error, true, true);
                });
                var extra = added.units + added.more.reduce(function (sum, more) { return sum + more.units; }, 0) - added.added;
                var to = section != "0" ? heading.find("option").filter(function () { return this.value == section; }).text() : "", said = [];
                if (added.added) said.push("Added " + added.added + "x " + what.name + (to ? " to " + to : "") + (added.tags.length ? ": " + added.tags.join(", ") : "") + ".");
                if (extra > 0) said.push(extra + " linked asset" + (extra === 1 ? "" : "s") + " came too.");
                if (added.failed) said.push(added.failed + " linked asset" + (added.failed === 1 ? " isn't" : "s aren't") + " free, so " + (added.failed === 1 ? "it wasn't" : "they weren't") + " added.");
                if (added.short) said.push(added.added ? "Noted " + added.short + " short." : "Noted " + added.short + "x " + what.name + " as short" + (to ? " under " + to : "") + ".");
                callback(said.join(" "), false, true);
            })();
        });
    }
    /** Adds what is chosen of a result: the assets that are ticked, or else its quantity */
    function add(item, section, order, noteShort) {
        var quantity = item.find(".builderAddQuantity"), name = item.attr("data-name"), type = item.attr("data-type"), wanted = parseInt(quantity.val()), free = parseInt(item.attr("data-free")), chosen = idsPicked(item);
        if (busy) return;
        if (!chosen.length && (!quantity[0].checkValidity() || (wanted > free && !noteShort))) {
            quantity.addClass("is-invalid");
            return say(wanted > free ? (free > 0 ? "Only " + free + " free of " + name : "None free of " + name) : "Enter how many to add", true);
        }
        busy = true;
        clearTimeout(typing);
        panel.addClass("builderAddBusy");
        say("Adding…");
        assign({ type: type, name: name, picked: chosen, quantity: chosen.length || wanted, short: noteShort }, section, order, function (text, isError, hasChanged) {
            if (hasChanged) delete picked[type];
            done(text, isError, hasChanged);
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
    results.on("input", ".builderAddQuantity", function () {
        $(this).removeClass("is-invalid");
        offer($(this).closest(".builderAddItem"));
    });
    results.on("click", ".builderAddShort", function () { add($(this).closest(".builderAddItem"), heading.val() || "0", null, true); });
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

    /* What the project is short of */
    var saidKey = "quoteBuilderSaid"; //What to say once the page has loaded again
    function toast(text, isError) {
        Swal.fire({ toast: true, position: "top-end", type: isError ? "error" : "success", text: text, showConfirmButton: false, timer: 8000 });
    }
    /** Says what a change to a line did, and draws what it changed */
    function changedShort(text, isError, hasChanged) {
        busy = false;
        if ($("#gear").is(".active") && hasChanged) { //Which is only drawn with the page
            try { sessionStorage.setItem(saidKey, JSON.stringify([text, isError])); } catch (e) { /* It isn't said */ }
            return location.reload();
        }
        toast(text, isError);
        if (loaded) search(null, true);
        if (window.quoteLens) window.quoteLens.refresh();
        if (hasChanged) $(document).trigger("quoteBuilder:changed");
    }
    try {
        var said = JSON.parse(sessionStorage.getItem(saidKey));
        sessionStorage.removeItem(saidKey);
        if (said) toast(said[0], said[1]);
    } catch (e) { /* Nothing to say */ }
    function shortLine(button) {
        return $(button).closest(".builderShortButtons");
    }
    function setShort(line, quantity, text) {
        if (busy) return;
        busy = true;
        post("projects/builder/editDemand.php", { "projectsQuoteDemand_id": line.attr("data-short"), "projectsQuoteDemand_quantity": quantity }, function (response, error) { changedShort(response ? text : error, !response, !!response); });
    }
    $(document).on("click", ".builderShortAdd", function () {
        var line = shortLine(this);
        if (busy) return;
        busy = true;
        $(this).prop("disabled", true);
        assign({ type: line.attr("data-type"), name: line.attr("data-name"), quantity: Math.min(line.attr("data-free"), line.attr("data-quantity")) }, line.attr("data-section"), null, changedShort);
    });
    $(document).on("click", ".builderShortChange", function () {
        var line = shortLine(this);
        bootbox.prompt({
            title: "How many are short", message: $("<div>").text("Units of " + line.attr("data-name") + " this project still wants, beyond those already on it").html(), inputType: "number", min: 1, step: 1, required: true, value: line.attr("data-quantity"),
            callback: function (quantity) {
                if (quantity === null) return;
                if (!/^[1-9]\d*$/.test(quantity)) return false;
                setShort(line, quantity, "Now " + quantity + " short of " + line.attr("data-name") + ".");
            }
        });
    });
    $(document).on("click", ".builderShortDismiss", function () {
        var line = shortLine(this);
        setShort(line, 0, line.attr("data-name") + " is no longer noted as short.");
    });
    $(document).on("click", ".builderShortFind", function () {
        var line = shortLine(this);
        open();
        if (!hasLines) return;
        clearTimeout(typing);
        find.val(line.attr("data-name").replace(" - ", " "));
        heading.val(line.attr("data-section"));
        if (heading.val() === null) heading.val("0");
        picked[line.attr("data-type")] = picked[line.attr("data-type")] || {}; //So that it is open
        search();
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
