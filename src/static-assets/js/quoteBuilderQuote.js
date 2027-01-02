/*
 * The Quote Builder's Quote lens (project/twigIncludes/quoteBuilder/quoteLens.twig): lays out and prices the quote.
 *
 * Every change is made by the endpoint the classic project page uses for it. The server has the last word on how everything is
 * printed and what it comes to, so the lens is drawn again after each one, and everything on it is handled from the document.
 *
 * For the builder's other parts: window.quoteLens.refresh() draws it again, and "quoteBuilder:changed" is triggered on the
 * document after each change made here.
 */
$(document).ready(function () {
    if ($("#builderLens").length < 1) return;
    var project = $("#builderLens").attr("data-project");
    var closedKey = "quoteBuilderClosed-" + project;
    var closed = {};
    try { closed = JSON.parse(sessionStorage.getItem(closedKey)) || {}; } catch (e) { /* Only which headings are shut */ }

    function escapeHTML(text) {
        return $("<div>").text(text).html();
    }
    function lineData(line) {
        return JSON.parse(line.attr("data-line"));
    }
    function lineItems(lines) {
        return lines.map(function () { return $(this).attr("data-items"); }).get();
    }
    function linesUnder(section) {
        return $('.builderBucket[data-section="' + section + '"] .builderLine');
    }
    function lineOf(items) {
        return $(".builderLine").filter(function () { return $(this).attr("data-items") === items; });
    }
    function plural(count, name) {
        return count + " " + name + (count === 1 ? "" : "s");
    }
    /** The headings, as [{value, text}], with the group they are in */
    function sections() {
        return $("#builderSections .builderSection").map(function () {
            var group = $(this).closest(".builderGroup").attr("data-name");
            return { value: $(this).attr("data-section"), text: (group ? group + " › " : "") + $(this).attr("data-name") };
        }).get();
    }

    /* Drawing */
    function applyFilter() {
        var wanted = $("#builderFilter").val().trim().toLowerCase();
        $("#builderLines").toggleClass("builderFiltering", wanted !== "");
        $(".builderLine, .builderShort").each(function () {
            $(this).toggleClass("builderFilteredOut", wanted !== "" && $(this).attr("data-name").toLowerCase().indexOf(wanted) < 0);
        });
        $(".builderSection").each(function () {
            $(this).toggleClass("builderFilteredOut", wanted !== "" && $(this).find(".builderLine:not(.builderFilteredOut), .builderShort:not(.builderFilteredOut)").length < 1);
        });
        $(".builderGroup").each(function () {
            $(this).toggleClass("builderFilteredOut", wanted !== "" && $(this).find(".builderSection:not(.builderFilteredOut)").length < 1);
        });
        $(".builderKindLines").each(function () {
            $(this).prev(".builderKindName").toggleClass("builderFilteredOut", wanted !== "" && $(this).children(".builderLine:not(.builderFilteredOut)").length < 1);
        });
    }
    /** What a heading or group is called among those that are shut */
    function closedName(part) {
        return part.is(".builderGroup") ? "group" + part.attr("data-group") : part.attr("data-section");
    }
    function applyClosed() {
        var open = 0;
        $(".builderSection, .builderGroup").each(function () {
            var isClosed = closed[closedName($(this))] === true;
            if (!isClosed && !$(this).is(".builderUnplaced")) open++;
            $(this).toggleClass("builderClosed", isClosed);
            $(this).children(".builderSectionHead, .builderGroupHead").find(".builderToggle").attr("aria-expanded", isClosed ? "false" : "true").find("i").toggleClass("fa-chevron-down", !isClosed).toggleClass("fa-chevron-right", isClosed);
        });
        $("#builderCloseAll").text(open ? "Collapse all" : "Expand all").attr("data-close", open ? 1 : 0);
        try { sessionStorage.setItem(closedKey, JSON.stringify(closed)); } catch (e) { /* They open again next time */ }
    }
    /** Draws the lens again. focus is where to put the focus back: {items, field} */
    function refresh(focus) {
        $("#builderLens").addClass("builderBusy");
        ajaxcall("projects/builder/quoteLens.php", { "projects_id": project }, function (result) {
            var filter = $("#builderFilter").val();
            $("#builderLens").replaceWith(result.response.html);
            $("#builderFilter").val(filter);
            applyClosed();
            applyFilter();
            makeSortable();
            if (!focus) return;
            var line = lineOf(focus.items);
            var target = line.find('.builderValue[data-field="' + focus.field + '"]:visible');
            (target.length ? target : line.find(".builderLineMenu > .btn")).focus();
        });
    }
    /** Makes changes one after another, as [endpoint, data] or a function that is given the last response and returns one, then draws the lens again */
    function save(calls, focus) {
        $("#builderLens").addClass("builderBusy");
        (function next(last) {
            var call = calls.shift();
            if (typeof call === "function") call = call(last ? last.response : null);
            if (call) return ajaxcall(call[0], call[1], next);
            refresh(focus);
            $(document).trigger("quoteBuilder:changed");
        })();
    }
    function isBusy() {
        return $("#builderLens").hasClass("builderBusy");
    }

    /* Where lines and headings are */
    /** The call that puts lines in a section ("0" for none), with the lines there in this order, if it matters */
    function placeCall(items, section, order, quantity) {
        var data = { "projects_id": project, "projectsQuoteSections_id": section == "0" ? -1 : section };
        if (items.length) data.items = items.join(",");
        if (section != "0" && order) data.order = order.join("|");
        if (quantity) data.quantity = quantity;
        return ["projects/quote/place.php", data];
    }
    /** Puts whole lines, or this many units of one, at the end of a section */
    function moveLines(lines, section, quantity) {
        var items = lineItems(lines);
        save([placeCall(items, section, lineItems(quantity ? linesUnder(section) : linesUnder(section).not(lines)).concat(items), quantity)]);
    }
    /** Saves the order the headings and groups are in on the screen, and which headings are in which group */
    function saveArrangement() {
        var order = $("#builderSections").children().map(function () {
            if (!$(this).is(".builderGroup")) return "0:" + $(this).attr("data-section");
            return $(this).attr("data-group") + ":" + $(this).find(".builderSection").map(function () { return $(this).attr("data-section"); }).get().join(",");
        }).get().join("|");
        save([["projects/builder/arrange.php", { "projects_id": project, "order": order }]]);
    }
    /** Asks for the name of a heading or whatever message says, and calls back with it */
    function askName(title, name, callback, message) {
        bootbox.prompt({
            title: title, value: name, message: message || "E.g. Video, Audio or Lighting", maxlength: 255,
            callback: function (result) {
                if (result === null) return;
                if (result.trim() === "") return false;
                callback(result.trim());
            }
        });
    }
    /** The call that makes a heading, at the end of a group if one is given */
    function newSectionCall(name, group) {
        if (group) return ["projects/builder/newSection.php", { "projectsQuoteGroups_id": group, "projectsQuoteSections_name": name }];
        return ["projects/quote/newSection.php", { "projects_id": project, "projectsQuoteSections_name": name }];
    }
    $(document).on("click", ".builderNewSection", function () {
        askName("New heading", "", function (name) { save([newSectionCall(name)]); });
    });
    $(document).on("click", ".builderToggle", function () {
        var name = closedName($(this).closest(".builderSection, .builderGroup"));
        if (closed[name]) delete closed[name];
        else closed[name] = true;
        applyClosed();
    });
    $(document).on("click", "#builderCloseAll", function () {
        var close = $(this).attr("data-close") == "1";
        closed = {};
        if (close) $("#builderSections").find(".builderSection, .builderGroup").each(function () { closed[closedName($(this))] = true; });
        applyClosed();
    });
    $(document).on("input", "#builderFilter", applyFilter);
    function makeSortable() {
        if (!window.Sortable) return; //Without it nothing drags, but the menus still move things
        $(".builderBucket[data-section!=0], .builderKindLines, .builderUnplaced .builderBucket:not(:has(.builderLine))").each(function () {
            Sortable.create(this, {
                group: "builderLines", handle: ".builderLineGrip", draggable: ".builderLine", animation: 150,
                onEnd: function (event) {
                    var to = $(event.to).closest(".builderSection").attr("data-section");
                    var from = $(event.from).closest(".builderSection").attr("data-section");
                    if (event.from === event.to && event.oldDraggableIndex === event.newDraggableIndex) return;
                    if (to == "0" && from == "0") return refresh(); //Lines under no heading are in the order of their kinds
                    save([placeCall(to == from ? [] : [$(event.item).attr("data-items")], to, lineItems($(event.to).children(".builderLine")))]);
                }
            });
        });
        var arranged = function (event) {
            if (event.from !== event.to || event.oldDraggableIndex !== event.newDraggableIndex) saveArrangement();
        };
        //A heading can go into a group or out of one, but a group can't go in another
        Sortable.create($("#builderSections")[0], { group: "builderSections", handle: ".builderSectionGrip, .builderGroupGrip", draggable: ">.builderSection, .builderGroup", animation: 150, onEnd: arranged });
        $(".builderGroupSections").each(function () {
            Sortable.create(this, {
                group: { name: "builderSections", put: function (to, from, dragged) { return !$(dragged).is(".builderGroup") && $(dragged).is(".builderSection"); } },
                handle: ".builderSectionGrip", draggable: ".builderSection", animation: 150, onEnd: arranged
            });
        });
    }

    /* Changing lines. A value of false in a line's fields is one its units don't share: left alone, they each keep their own */
    function number(value, none, attributes) {
        return $('<input type="number" class="form-control form-control-sm" min="0" step="0.01">').attr(attributes || {}).attr("placeholder", value === false ? "Mixed" : none).val(value === false || parseFloat(value) === 0 ? "" : value);
    }
    function choice(value, options) {
        var select = $('<select class="form-control form-control-sm"></select>');
        if (value === false) select.append($("<option value=''></option>").text("Mixed - leave as they are"));
        $.each(options, function (i, option) { select.append($("<option></option>").attr("value", option[0]).text(option[1])); });
        return select.val(value === false ? "" : String(value));
    }
    /** The label and field for something that can be changed, with its value now */
    function control(name, data) {
        var value = data.fields[name], edit = data.edit, money = $("#builderLens").attr("data-money");
        switch (name) {
            case "quantity": return ["Quantity", $('<input type="number" class="form-control form-control-sm" min="1" step="1" required>').val(value)];
            case "price": return edit.kind === "equipment" ? ["Set price each (" + money + ")", number(value, "Normal rates")] : ["Price each (" + money + ")", number(value, edit.kind === "note" ? "None" : "0")];
            case "discount": return ["Discount (%)", number(value, "None", { "max": 100 })];
            case "charge": return ["Charge for", choice(value, [[0, $("#builderLens").attr("data-period")], [1, "Don't charge for it"]])];
            case "name": return ["Printed name", (value.indexOf("\n") < 0 ? $('<input type="text" class="form-control form-control-sm">') : $('<textarea class="form-control form-control-sm" rows="3"></textarea>')).attr("maxlength", 1000).prop("required", edit.kind === "note").val(value)];
            case "comment": return ["Comment", $('<input type="text" class="form-control form-control-sm">').attr("placeholder", value === false ? "Mixed" : "None").val(value === false ? "" : value)];
            case "hidden": return ["On quotes and invoices", choice(value, [[0, "Show"], [1, "Hide"]])];
            case "publishedUsed":
                var whole = $("#builderPublished").prop("checked");
                return ["Name to print", choice(whole ? 1 : value, [[1, "Published name: " + edit.published], [0, "What it is: " + edit.identity]]).prop("disabled", whole)];
        }
    }
    /** The calls that change a line's fields to these values */
    function changeCalls(line, values) {
        var data = lineData(line), edit = data.edit, calls = [];
        if (edit.kind === "payment") {
            var now = $.extend({}, data.fields, values);
            return [["projects/editPayment.php", { "formData": [
                { "name": "payments_id", "value": edit.id }, { "name": "payments_amount", "value": now.price || "0" }, { "name": "payments_quantity", "value": now.quantity },
                { "name": "payments_comment", "value": now.name }, { "name": "payments_discount", "value": now.discount || 0 }
            ] }]];
        }
        if (edit.kind === "note") {
            var note = { "projectsQuoteLines_id": edit.id };
            if (values.name !== undefined) note.projectsQuoteLines_text = values.name;
            if (values.quantity !== undefined) note.projectsQuoteLines_quantity = values.quantity;
            if (values.price !== undefined) note.projectsQuoteLines_price = values.price || "0";
            return [["projects/quote/editLine.php", note]];
        }
        var assignments = function (endpoint, change) { calls.push(["projects/assets/" + endpoint, $.extend({ "assetsAssignments": edit.assignments }, change)]); };
        if (values.quantity !== undefined) {
            calls.push(["projects/assets/setQuantity.php", { "assetsAssignments_id": edit.assignments[0], "assetsAssignments_quantity": values.quantity }]);
            //The units that are added aren't under any heading, so they are put with the others
            var section = line.attr("data-section");
            if (section != "0" && parseInt(values.quantity) > data.fields.quantity && $("#builderNewSection").length) calls.push(placeCall(["asset:" + edit.assignments[0] + ":0"], section));
        }
        if (values.discount !== undefined) assignments("setDiscount.php", { "assetsAssignments_discount": values.discount || 0 });
        if (values.price !== undefined) assignments("setPrice.php", { "assetsAssignments_customPrice": values.price || "0" });
        if (values.publishedUsed) assignments("setPublishedName.php", { "assetsAssignments_publishedName": values.publishedUsed });
        if (values.comment !== undefined) assignments("setComment.php", { "assetsAssignments_comment": values.comment.trim() });
        var shown = {};
        if (values.hidden) shown.assetsAssignments_hidden = values.hidden;
        if (values.charge) shown.assetsAssignments_excludedFromTotals = values.charge;
        if (!$.isEmptyObject(shown)) assignments("setHidden.php", shown);
        return calls;
    }
    function isValid(input) {
        var ok = input[0].checkValidity() && !(input.prop("required") && input.val().trim() === "");
        input.toggleClass("is-invalid", !ok);
        return ok;
    }

    /* A value in its place in the line */
    $(document).on("click", ".builderValue", function () {
        if (isBusy()) return;
        var button = $(this), line = button.closest(".builderLine"), name = button.attr("data-field"), data = lineData(line);
        var made = control(name, data), input = made[1].addClass("builderCellField").attr("aria-label", made[0] + ": " + line.attr("data-name"));
        var was = input.val(), done = false;
        var each = name === "price" ? $('<small class="text-muted">each</small>') : $();
        function close(focus) {
            done = true;
            input.add(each).remove();
            button.removeClass("d-none");
            if (focus) button.focus();
        }
        function commit(focus) {
            if (done) return;
            if (input.val() === was) return close(focus);
            if (!isValid(input)) return focus ? input.focus() : close(false);
            done = true;
            var values = {};
            values[name] = input.val();
            save(changeCalls(line, values), focus ? { "items": line.attr("data-items"), "field": name } : null);
        }
        button.addClass("d-none").after(input, each);
        input.on("blur", function () { commit(false); }).on("keydown", function (event) {
            if (event.key === "Enter") { event.preventDefault(); commit(true); }
            if (event.key === "Escape") { event.stopPropagation(); close(true); }
        });
        if (input.is("select")) input.on("change", function () { commit(true); });
        input.focus();
        if (input.is("input")) input.select();
    });

    /* Everything that can be changed of a line, under it */
    function closeEditor() {
        $(".builderEditor").remove();
    }
    function openEditor(line) {
        closeEditor();
        var data = lineData(line), fields = $('<div class="form-row"></div>');
        ["name", "quantity", "price", "discount", "charge", "hidden", "publishedUsed", "comment"].forEach(function (name) {
            if (data.fields[name] === undefined) return;
            var made = control(name, data), id = "builderEdit-" + name;
            fields.append($('<div class="form-group mb-2"></div>').addClass(["name", "publishedUsed", "comment"].indexOf(name) < 0 ? "col-6 col-md-3" : "col-12 col-md-6").append($('<label class="mb-1"></label>').attr("for", id).text(made[0]), made[1].attr({ "id": id, "data-field": name })));
        });
        var form = $('<form class="builderEditor" novalidate></form>').append(fields);
        if (data.edit.elsewhere) form.append($('<p class="small text-muted mb-2">Some of these units are printed in another place too. A change here applies to them all.</p>'));
        form.append('<button type="submit" class="btn btn-sm btn-primary">Save</button> <button type="button" class="btn btn-sm btn-default builderEditorCancel">Cancel</button>');
        form.find("[data-field]").each(function () { $(this).data("was", $(this).val()); });
        line.append(form);
        form.find("[data-field]:enabled").first().focus();
    }
    $(document).on("click", ".builderEditorCancel", function () {
        var line = $(this).closest(".builderLine");
        closeEditor();
        line.find(".builderLineMenu > .btn").focus();
    });
    $(document).on("submit", ".builderEditor", function (event) {
        event.preventDefault();
        var form = $(this), line = form.closest(".builderLine"), values = {}, valid = true;
        //Only what was changed is sent, so units that differ keep what each of them has
        form.find("[data-field]:enabled").each(function () {
            valid = isValid($(this)) && valid;
            if ($(this).val() !== $(this).data("was")) values[$(this).attr("data-field")] = $(this).val();
        });
        if (!valid) return form.find(".is-invalid").first().focus();
        if ($.isEmptyObject(values)) return closeEditor();
        save(changeCalls(line, values), { "items": line.attr("data-items"), "field": "" });
    });

    /* Keeping equipment on the project without printing it. Other lines have no such choice */
    function hideable(lines) {
        return lines.filter(function () { return lineData($(this)).fields.hidden !== undefined; });
    }
    /** Whether these lines are all hidden now, so are to be shown */
    function areHidden(lines) {
        return lines.filter(function () { return lineData($(this)).fields.hidden != 1; }).length < 1;
    }
    function hideLines(lines, hide, focus) {
        var assignments = [];
        lines.each(function () {
            assignments = assignments.concat(lineData($(this)).edit.assignments.filter(function (id) { return assignments.indexOf(id) < 0; }));
        });
        save([["projects/assets/setHidden.php", { "assetsAssignments": assignments, "assetsAssignments_hidden": hide ? 1 : 0 }]], focus);
    }

    /* Taking lines off the project */
    function removeLines(lines) {
        var calls = [], equipment = [], elsewhere = false, left = 0;
        lines.each(function () {
            var remove = lineData($(this)).remove;
            if (!remove) left++;
            else if (remove.kind === "equipment") {
                equipment = equipment.concat(remove.ids.filter(function (id) { return equipment.indexOf(id) < 0; }));
                elsewhere = elsewhere || remove.elsewhere;
            } else remove.ids.forEach(function (id) {
                calls.push(remove.kind === "note" ? ["projects/quote/deleteLine.php", { "projectsQuoteLines_id": id }] : ["projects/deletePayment.php", { "payments_id": id }]);
            });
        });
        if (equipment.length) calls.push(["projects/assets/unassign.php", { "assetsAssignments": equipment }]);
        var count = lines.length - left;
        if (count < 1) return bootbox.alert("None of these lines can be removed here.");
        var message = "Remove " + (lines.length === 1 ? "<b>" + escapeHTML(lines.attr("data-name")) + "</b>" : plural(count, "line")) + " from the project? The project's price changes to match.";
        if (equipment.length) message += "<br><br>Equipment comes off the project altogether, with anything linked to it, and is free for others to book." + (elsewhere ? " Some of these units are under another heading too, and those go with them." : "");
        if (left) message += "<br><br>" + plural(left, "line") + " can't be removed here, and will be left.";
        bootbox.confirm({
            title: "Remove " + (lines.length === 1 ? "line" : "lines"), message: message, buttons: { confirm: { label: "Remove", className: "btn-danger" }, cancel: { label: "Cancel", className: "btn-default" } },
            callback: function (result) { if (result) save(calls); }
        });
    }

    /* The menus */
    function menuChoice(menu, text, icon, action) {
        $('<button type="button" class="dropdown-item"></button>').text(text).prepend($("<i class='fas fa-fw mr-2' aria-hidden='true'></i>").addClass(icon)).click(action).appendTo(menu);
    }
    function divide(menu) {
        if (menu.children().length) menu.append('<div class="dropdown-divider"></div>');
    }
    /** The places lines can be moved to */
    function moveChoices(menu, lines, from) {
        var group = lines.first().closest(".builderGroup").attr("data-group");
        menu.append('<h6 class="dropdown-header">Move to…</h6>');
        sections().forEach(function (section) {
            if (section.value != from) menuChoice(menu, section.text, "fa-layer-group", function () { moveLines(lines, section.value); });
        });
        if (from != "0") menuChoice(menu, "Unplaced", "fa-inbox", function () { moveLines(lines, "0"); });
        menuChoice(menu, "New heading…", "fa-plus", function () {
            askName("New heading", "", function (name) {
                var items = lineItems(lines);
                save([newSectionCall(name, group), function (response) { return placeCall(items, response.projectsQuoteSections_id, items); }]);
            });
        });
    }
    $(document).on("show.bs.dropdown", ".builderSelectedMove", function () {
        moveChoices($(this).children(".dropdown-menu").empty(), selected(), null);
    });
    $(document).on("show.bs.dropdown", ".builderLineMenu", function () {
        var menu = $(this).children(".dropdown-menu").empty(), line = $(this).closest(".builderLine"), data = lineData(line), from = line.attr("data-section");
        if (data.edit) menuChoice(menu, "Edit…", "fa-pencil-alt", function () { openEditor(line); });
        if (data.tab && data.tab.lens) menuChoice(menu, "Edit in " + data.tab.name, "fa-users", function () {
            $("#lens-" + data.tab.lens + "-tab").tab("show");
            $("#quoteBuilderLenses")[0].scrollIntoView();
        });
        else if (data.tab) menuChoice(menu, "Edit on the " + data.tab.name + " tab", "fa-external-link-alt", function () { location.href = data.tab.url; });
        if ($("#builderNewSection").length) {
            divide(menu);
            moveChoices(menu, line, from);
            var siblings = linesUnder(from), index = siblings.index(line);
            var step = function (to) {
                var order = lineItems(siblings);
                order.splice(to, 0, order.splice(index, 1)[0]);
                save([placeCall([], from, order)], { "items": line.attr("data-items"), "field": "" });
            };
            if (from != "0" && siblings.length > 1) {
                divide(menu);
                if (index > 0) menuChoice(menu, "To the top", "fa-angle-double-up", function () { step(0); });
                if (index > 0) menuChoice(menu, "Up", "fa-arrow-up", function () { step(index - 1); });
                if (index < siblings.length - 1) menuChoice(menu, "Down", "fa-arrow-down", function () { step(index + 1); });
            }
            if (line.attr("data-kind") === "equipment" && line.attr("data-units") > 1 && (from != "0" || sections().length > 0)) {
                divide(menu);
                menuChoice(menu, "Split…", "fa-cut", function () { splitDialog(line); });
            }
        }
        if (data.remove || hideable(line).length) divide(menu);
        if (hideable(line).length) {
            var hidden = areHidden(line);
            menuChoice(menu, hidden ? "Show on quote" : "Hide on quote", hidden ? "fa-eye" : "fa-eye-slash", function () { hideLines(line, !hidden, { "items": line.attr("data-items"), "field": "" }); });
        }
        if (data.remove) {
            menuChoice(menu, "Remove from project…", "fa-trash", function () { removeLines(line); });
        }
    });
    function splitDialog(line) {
        var units = parseInt(line.attr("data-units")), from = line.attr("data-section");
        var options = sections().concat([{ value: "0", text: "Unplaced" }]).filter(function (section) { return section.value != from; }).map(function (section) {
            return '<option value="' + section.value + '">' + escapeHTML(section.text) + '</option>';
        }).join("");
        bootbox.dialog({
            title: "Split " + escapeHTML(line.attr("data-name")),
            message: '<div class="form-group"><label for="builderSplitQuantity">Units to move (of ' + units + ')</label><input type="number" class="form-control" id="builderSplitQuantity" min="1" max="' + units + '" step="1" value="' + Math.floor(units / 2) + '" required></div>' +
                '<div class="form-group"><label for="builderSplitSection">To</label><select class="form-control" id="builderSplitSection">' + options + '</select></div>',
            buttons: {
                cancel: { label: "Cancel", className: "btn-default" },
                confirm: { label: "Split", className: "btn-primary", callback: function () {
                    if (!isValid($("#builderSplitQuantity"))) return false;
                    moveLines(line, $("#builderSplitSection").val(), parseInt($("#builderSplitQuantity").val()));
                } }
            }
        });
    }
    /** Moves a heading or group past the one before or after it */
    function upAndDown(menu, part) {
        if (part.prev().length) menuChoice(menu, "Move up", "fa-arrow-up", function () { part.prev().before(part); saveArrangement(); });
        if (part.next().length) menuChoice(menu, "Move down", "fa-arrow-down", function () { part.next().after(part); saveArrangement(); });
    }
    $(document).on("show.bs.dropdown", ".builderSectionMenu", function () {
        var menu = $(this).children(".dropdown-menu").empty(), section = $(this).closest(".builderSection"), id = section.attr("data-section");
        menuChoice(menu, "Rename…", "fa-pencil-alt", function () {
            askName("Rename heading", section.attr("data-name"), function (name) {
                save([["projects/quote/editSection.php", { "projectsQuoteSections_id": id, "projectsQuoteSections_name": name }]]);
            });
        });
        menuChoice(menu, "Add note line…", "fa-comment-alt", function () { noteDialog(id); });
        upAndDown(menu, section);
        var group = section.closest(".builderGroup"), others = $(".builderGroup").not(group);
        if (group.length || others.length) {
            divide(menu);
            menu.append('<h6 class="dropdown-header">Move to group…</h6>');
            others.each(function () {
                var other = $(this);
                menuChoice(menu, other.attr("data-name"), "fa-object-group", function () { other.children(".builderGroupSections").append(section); saveArrangement(); });
            });
            if (group.length) menuChoice(menu, "Outside a group", "fa-sign-out-alt", function () { group.after(section); saveArrangement(); });
        }
        divide(menu);
        menuChoice(menu, "Delete…", "fa-trash", function () {
            bootbox.confirm({
                title: "Delete heading", message: "Delete <b>" + escapeHTML(section.attr("data-name")) + "</b>? Its lines will be unplaced, not removed.", buttons: { confirm: { label: "Delete", className: "btn-danger" }, cancel: { label: "Cancel", className: "btn-default" } },
                callback: function (result) { if (result) save([["projects/quote/deleteSection.php", { "projectsQuoteSections_id": id }]]); }
            });
        });
    });

    /* Groups of headings */
    var groupExample = "E.g. Main stage, or whatever the headings under it are for";
    function newGroupCall(name, data) {
        return ["projects/builder/newGroup.php", $.extend({ "projects_id": project, "projectsQuoteGroups_name": name }, data)];
    }
    function duplicate(group) {
        askName("Duplicate " + escapeHTML(group.attr("data-name")), group.attr("data-name") + " copy", function (name) { save([newGroupCall(name, { "copy": group.attr("data-group") })]); },
            "Makes a group with the same headings, empty. Its lines aren't copied, as that would book the equipment and crew twice.");
    }
    function newSectionIn(group) {
        askName("New heading in " + escapeHTML(group.attr("data-name")), "", function (name) { save([newSectionCall(name, group.attr("data-group"))]); });
    }
    $(document).on("click", ".builderNewGroup", function () {
        askName("New group", "", function (name) { save([newGroupCall(name)]); }, groupExample);
    });
    $(document).on("click", ".builderGroupNewSection", function () { newSectionIn($(this).closest(".builderGroup")); });
    $(document).on("click", ".builderGroupDuplicate", function () { duplicate($(this).closest(".builderGroup")); });
    $(document).on("show.bs.dropdown", ".builderGroupMenu", function () {
        var menu = $(this).children(".dropdown-menu").empty(), group = $(this).closest(".builderGroup"), id = group.attr("data-group"), name = group.attr("data-name");
        var count = group.find(".builderSection").length;
        menuChoice(menu, "Rename…", "fa-pencil-alt", function () {
            askName("Rename group", name, function (name) { save([["projects/builder/editGroup.php", { "projectsQuoteGroups_id": id, "projectsQuoteGroups_name": name }]]); }, groupExample);
        });
        menuChoice(menu, "Add heading…", "fa-plus", function () { newSectionIn(group); });
        menuChoice(menu, "Duplicate…", "fa-clone", function () { duplicate(group); });
        if (count && $("#builderTemplates").attr("data-manage") == "1") menuChoice(menu, "Save as a template…", "fa-save", function () {
            askName("Save " + escapeHTML(name) + " as a template", name, function (name) {
                save([["projects/builder/newGroupTemplate.php", { "projectsQuoteGroups_id": id, "projectsQuoteGroupTemplates_name": name }]]);
            }, "Saves the names of its headings, for everyone in your business to start groups from.");
        });
        upAndDown(menu, group);
        divide(menu);
        menuChoice(menu, "Delete…", "fa-trash", function () {
            var remove = function (sections) { save([["projects/builder/deleteGroup.php", { "projectsQuoteGroups_id": id, "deleteSections": sections }]]); };
            var buttons = { cancel: { label: "Cancel", className: "btn-default" } };
            if (count) buttons.both = { label: "Delete its headings too", className: "btn-danger", callback: function () { remove(1); } };
            buttons.group = { label: count ? "Delete the group only" : "Delete", className: count ? "btn-primary" : "btn-danger", callback: function () { remove(0); } };
            bootbox.dialog({
                title: "Delete group", buttons: buttons,
                message: "Delete <b>" + escapeHTML(name) + "</b>?" + (count ? " Its headings can stay, outside a group. If they are deleted too, their lines will be unplaced, not removed." : "")
            });
        });
    });
    $(document).on("click", ".builderTemplateUse", function () {
        var template = $(this).closest(".builderTemplate");
        askName("New group from " + escapeHTML(template.attr("data-name")), template.attr("data-name"), function (name) { save([newGroupCall(name, { "projectsQuoteGroupTemplates_id": template.attr("data-template") })]); }, groupExample);
    });
    $(document).on("click", ".builderTemplateDelete", function () {
        var template = $(this).closest(".builderTemplate");
        bootbox.confirm({
            title: "Delete template", message: "Delete the template <b>" + escapeHTML(template.attr("data-name")) + "</b> for everyone in your business? Groups made from it stay as they are.", buttons: { confirm: { label: "Delete", className: "btn-danger" }, cancel: { label: "Cancel", className: "btn-default" } },
            callback: function (result) { if (result) save([["projects/builder/deleteGroupTemplate.php", { "projectsQuoteGroupTemplates_id": template.attr("data-template") }]]); }
        });
    });

    /* Note lines */
    function noteDialog(section) {
        var options = [{ value: "-1", text: "None - at the end of the quote" }].concat(sections()).map(function (option) {
            return '<option value="' + option.value + '">' + escapeHTML(option.text) + '</option>';
        }).join("");
        var money = $("#builderLens").attr("data-money");
        bootbox.dialog({
            title: "New note line",
            message: '<div class="form-group"><label for="builderNoteText">Text</label><input type="text" class="form-control" id="builderNoteText" maxlength="1000" required></div>' +
                '<div class="form-group"><label for="builderNoteSection">Heading</label><select class="form-control" id="builderNoteSection">' + options + '</select></div>' +
                '<div class="form-row"><div class="form-group col-6"><label for="builderNoteQuantity">Quantity</label><input type="number" class="form-control" id="builderNoteQuantity" min="1" step="1" value="1" required></div>' +
                (money ? '<div class="form-group col-6"><label for="builderNotePrice">Price each (' + escapeHTML(money) + ')</label><input type="number" class="form-control" id="builderNotePrice" min="0" step="0.01" placeholder="None"></div>' : '') +
                '</div>' + (money ? '<small class="text-muted">A price is added to the project\'s equipment total. Leave it empty for a plain note.</small>' : ''),
            onShown: function () { $("#builderNoteText").focus(); },
            buttons: {
                cancel: { label: "Cancel", className: "btn-default" },
                confirm: { label: "Save", className: "btn-primary", callback: function () {
                    if ($("#builderNoteText, #builderNoteQuantity, #builderNotePrice").filter(function () { return !isValid($(this)); }).length) return false;
                    save([["projects/quote/newLine.php", {
                        "projects_id": project, "projectsQuoteLines_text": $("#builderNoteText").val(), "projectsQuoteSections_id": $("#builderNoteSection").val(),
                        "projectsQuoteLines_quantity": $("#builderNoteQuantity").val(), "projectsQuoteLines_price": $("#builderNotePrice").val() || "0"
                    }]]);
                } }
            }
        });
        $("#builderNoteSection").val(section || "-1");
    }
    $(document).on("click", "#builderNewNote", function () { noteDialog(null); });

    /* Several lines at once */
    function selected() {
        return $(".builderLine:has(.builderCheck:checked)");
    }
    function showSelected() {
        var count = selected().length;
        $("#builderSelected").toggleClass("d-none", count < 1);
        $("#builderSelectedCount").text(plural(count, "line") + " selected");
        var able = hideable(selected());
        $("#builderSelectedHide").toggleClass("d-none", able.length < 1).text(areHidden(able) ? "Show on quote" : "Hide on quote");
    }
    $(document).on("change", ".builderCheck", showSelected);
    $(document).on("click", "#builderSelectedClear", function () {
        $(".builderCheck").prop("checked", false);
        showSelected();
    });
    $(document).on("click", "#builderSelectedHide", function () {
        var able = hideable(selected());
        hideLines(able, !areHidden(able));
    });
    $(document).on("click", "#builderSelectedRemove", function () { removeLines(selected()); });
    $(document).on("click", "#builderSelectedDiscount", function () {
        var lines = selected(), able = lines.filter(function () { return lineData($(this)).fields.discount !== undefined; });
        if (able.length < 1) return bootbox.alert("None of these lines can be discounted here.");
        bootbox.prompt({
            title: "Discount " + plural(able.length, "line"), inputType: "number", min: 0, max: 100, step: 0.01, required: true,
            message: "A percentage off each line's price, in place of any it has now. 0 is no discount." + (able.length < lines.length ? "<br>" + plural(lines.length - able.length, "line") + " can't be discounted here, and will be left." : ""),
            callback: function (result) {
                if (result === null) return;
                if (result === "" || !(parseFloat(result) >= 0 && parseFloat(result) <= 100)) return false;
                var calls = [], assignments = [];
                able.each(function () {
                    var data = lineData($(this));
                    if (data.edit.kind === "equipment") assignments = assignments.concat(data.edit.assignments.filter(function (id) { return assignments.indexOf(id) < 0; }));
                    else calls = calls.concat(changeCalls($(this), { "discount": result }));
                });
                if (assignments.length) calls.push(["projects/assets/setDiscount.php", { "assetsAssignments": assignments, "assetsAssignments_discount": result }]);
                save(calls);
            }
        });
    });

    /* The whole project's settings that decide its prices and names */
    $(document).on("change", "#builderPublished", function () {
        save([["projects/changePublishedNames.php", { "projects_id": project, "projects_publishedNames": this.checked ? 1 : 0 }]]);
    });
    $(document).on("click", "#builderPeriodChange", function () {
        var button = $(this);
        function set(weeks, days) {
            save([["projects/changeProjectFinanceDurationMaths.php", { "projects_id": project, "projects_dates_finances_weeks": weeks, "projects_dates_finances_days": days }]]);
        }
        var buttons = { cancel: { label: "Cancel", className: "btn-default" } };
        if (button.attr("data-dates") != "1") buttons.dates = { label: "Use the project's dates (" + plural(parseInt(button.attr("data-calendar")), "day") + ")", className: "btn-default", callback: function () { set(-1, -1); } };
        buttons.confirm = { label: "Save", className: "btn-primary", callback: function () {
            if ($("#builderPeriodWeeks, #builderPeriodDays").filter(function () { return !isValid($(this)); }).length) return false;
            set($("#builderPeriodWeeks").val(), $("#builderPeriodDays").val());
        } };
        bootbox.dialog({
            title: "Charge for equipment",
            message: '<div class="form-row"><div class="form-group col-6"><label for="builderPeriodWeeks">Weeks</label><input type="number" class="form-control" id="builderPeriodWeeks" min="0" max="256" step="1" required></div>' +
                '<div class="form-group col-6"><label for="builderPeriodDays">Days</label><input type="number" class="form-control" id="builderPeriodDays" min="0" max="256" step="1" required></div></div>' +
                '<small class="text-muted">All the project\'s equipment is charged for this long, except what has a set price.</small>',
            buttons: buttons
        });
        $("#builderPeriodWeeks").val(button.attr("data-weeks"));
        $("#builderPeriodDays").val(button.attr("data-days"));
    });

    /* Outline and Before you send: show the lines, headings or groups something is about */
    function show(found, block) {
        $("#builderFilter").val("");
        applyFilter();
        found.each(function () {
            $(this).closest(".builderSection").add($(this).closest(".builderGroup")).each(function () { delete closed[closedName($(this))]; });
        });
        applyClosed();
        if (!found.length) return;
        found.addClass("builderFound");
        found[0].scrollIntoView({ block: block });
        setTimeout(function () { found.removeClass("builderFound"); }, 3000);
    }
    $(document).on("click", ".builderJump", function () {
        show($("#" + $(this).attr("data-target")), "start");
    });
    $(document).on("click", ".builderCheckShow", function () {
        var targets = JSON.parse($(this).attr("data-targets"));
        show($(".builderLine, .builderShort").filter(function () { return targets.indexOf($(this).attr("data-items")) >= 0; })
            .add($(".builderSection").filter(function () { return targets.indexOf("section:" + $(this).attr("data-section")) >= 0; })), "center");
    });

    applyClosed();
    makeSortable();
    window.quoteLens = { refresh: refresh, isBusy: isBusy };
});
