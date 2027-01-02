/*
 * The Quote Builder's Gear lens (project/twigIncludes/quoteBuilder/gearLens.twig): opens lines up to their assets, and changes
 * the assets with the endpoints the classic Assets List uses (project/project_assets.twig)
 */
$(document).ready(function () {
    var lens = $("#builderGear"), table = $("#builderGearTable");
    var project = lens.data("project"), headings = lens.data("headings"), statuses = lens.data("statuses");
    var reload = function () { location.reload(); };

    // The lines left open stay open after a change, which loads the page again
    var storageKey = "quoteBuilderGear" + project, open = [];
    try { open = JSON.parse(sessionStorage.getItem(storageKey)) || []; } catch (error) { /* They start closed */ }
    function toggle(type, show) {
        var key = type.data("type");
        type.find(".builderGearToggle").attr("aria-expanded", show ? "true" : "false");
        table.find("[data-of='" + key + "']").toggleClass("d-none", !show);
        open = $.grep(open, function (other) { return other !== key; });
        if (show) open.push(key);
    }
    function toggled() {
        var types = table.find("[data-type]"), all = types.find("[aria-expanded=false]").length === 0;
        $("#builderGearExpand").toggle(types.length > 0).text(all ? "Collapse all" : "Expand all").attr("aria-expanded", all ? "true" : "false");
        try { sessionStorage.setItem(storageKey, JSON.stringify(open)); } catch (error) { /* Not remembered */ }
    }
    table.find("[data-type]").each(function () { toggle($(this), $.inArray($(this).data("type"), open) > -1); });
    toggled();
    table.on("click", ".builderGearToggle", function () {
        toggle($(this).closest("tr"), $(this).attr("aria-expanded") === "false");
        toggled();
    });
    $("#builderGearExpand").click(function () {
        var show = $(this).attr("aria-expanded") === "false";
        table.find("[data-type]").each(function () { toggle($(this), show); });
        toggled();
    });

    // Choosing assets
    var checks = table.find(".builderGearCheck");
    function mark(box, of) {
        var chosen = of.filter(":checked").length;
        box.prop({checked: of.length > 0 && chosen === of.length, indeterminate: chosen > 0 && chosen < of.length});
    }
    function assetsOf(type) { return table.find("[data-of='" + type.data("type") + "'] .builderGearCheck"); }
    function chosen() { return checks.filter(":checked"); }
    function ids(boxes) { return boxes.map(function () { return this.value; }).get(); }
    function selected() {
        var count = chosen().length;
        table.find("[data-type]").each(function () { mark($(this).find(".builderGearTypeCheck"), assetsOf($(this))); });
        mark($("#builderGearAll"), checks);
        $("#builderGearSelected").text(count ? count + " selected" : "None selected");
        $("#builderGearBar [data-gear-action]:not([data-always])").prop("disabled", count === 0);
    }
    checks.on("change", selected);
    table.find(".builderGearTypeCheck").on("change", function () {
        assetsOf($(this).closest("tr")).prop("checked", this.checked);
        selected();
    });
    $("#builderGearAll").on("change", function () {
        checks.prop("checked", this.checked);
        selected();
    });
    selected();

    function field(label, id, options, hint) {
        var select = $("<select>", {"class": "form-control", id: id}).append($.map(options, function (option) { return $("<option>", {value: option[0], text: option[1]})[0]; }));
        return $("<div>", {"class": "form-group"}).append($("<label>", {"for": id, text: label}), select, hint ? $("<small>", {"class": "form-text text-muted", text: hint}) : null);
    }
    function dialog(title, form, save) {
        bootbox.dialog({title: title, message: form, buttons: {
            cancel: {label: "Cancel", className: "btn-default"},
            confirm: {label: "Save", className: "btn-primary", callback: save}
        }});
    }
    function remove(assignments) {
        bootbox.confirm({
            message: "Remove " + (assignments.length === 1 ? "this asset" : "these " + assignments.length + " assets") + " from the project, with anything linked to " + (assignments.length === 1 ? "it" : "them") + "? This changes what the client is charged.",
            buttons: {cancel: {label: "Cancel", className: "btn-default"}, confirm: {label: "Remove", className: "btn-danger"}},
            callback: function (yes) { if (yes) ajaxcall("projects/assets/unassign.php", {assetsAssignments: assignments}, reload); }
        });
    }

    var actions = {
        status: function (boxes) {
            bootbox.prompt({
                title: boxes.length ? "Set status of the selected assets" : "Set status of every asset on this project",
                inputType: "select",
                inputOptions: statuses,
                callback: function (status) {
                    if (status) ajaxcall("projects/assets/setStatus.php", $.extend({assetsAssignments_status: status}, boxes.length ? {assetsAssignments_id: ids(boxes)} : {projects_id: project}), reload);
                }
            });
        },
        comment: function (boxes) {
            var first = String(boxes.first().attr("data-comment")), same = boxes.filter(function () { return $(this).attr("data-comment") === first; }).length === boxes.length;
            bootbox.prompt({
                title: "Comment",
                message: "This replaces any comment the selected assets have on this project. Leave it blank to remove their comments.",
                inputType: "text",
                value: same ? first : "",
                callback: function (comment) {
                    if (comment === null) return;
                    var save = function () { ajaxcall("projects/assets/setComment.php", {assetsAssignments: ids(boxes), assetsAssignments_comment: comment.trim()}, reload); };
                    // A bare number is more likely meant for the price or discount buttons beside this one
                    if (/^\s*\d+(\.\d+)?\s*%?\s*$/.test(comment) && !(same && comment === first)) bootbox.confirm({
                        title: "Save as a comment?",
                        message: $("<div>").text("\"" + comment.trim() + "\" will be shown beside each selected asset. It won't change their price."),
                        buttons: {confirm: {label: "Save comment"}, cancel: {label: "Cancel"}},
                        callback: function (yes) { if (yes) save(); }
                    });
                    else save();
                }
            });
        },
        price: function (boxes) {
            bootbox.prompt({
                title: "Custom price",
                message: "What each unit of the selected assets is charged at, whatever the length of the project. Enter 0 to go back to their day and week rates.",
                inputType: "number", min: 0, step: 0.01,
                callback: function (price) { if (price) ajaxcall("projects/assets/setPrice.php", {assetsAssignments: ids(boxes), assetsAssignments_customPrice: price}, reload); }
            });
        },
        discount: function (boxes) {
            bootbox.prompt({
                title: "Discount",
                message: "The percentage to take off the selected assets: 20 charges 80% of the price, 100 makes them free and 0 is full price.",
                inputType: "number", min: 0, max: 100, step: 1,
                callback: function (discount) { if (discount) ajaxcall("projects/assets/setDiscount.php", {assetsAssignments: ids(boxes), assetsAssignments_discount: discount}, reload); }
            });
        },
        heading: function (boxes) {
            if (!headings.length) return bootbox.alert("This quote has no headings yet. Add one to the quote first.");
            if (boxes.length > 1 || boxes.data("quantity") < 2) return bootbox.prompt({
                title: "Quote heading",
                message: "Print every unit of the selected assets under this heading",
                inputType: "select",
                inputOptions: headings.concat([{value: "-1", text: "No heading - print under the asset's category"}]),
                callback: function (heading) { if (heading) ajaxcall("projects/quote/allocate.php", {assetsAssignments: ids(boxes), projectsQuoteSections_id: heading}, reload); }
            });
            // One assignment of several units can be split between headings
            var allocations = boxes.data("allocations") || {};
            var form = $("<div>").append($("<p>").text("The project has " + boxes.data("quantity") + " units of this. Enter how many to print under each heading. Any left over are printed under the asset's category."));
            $.each(headings, function (index, heading) {
                form.append($("<div>", {"class": "form-group row"}).append(
                    $("<label>", {"class": "col-8 col-form-label", "for": "builderGearAllocation" + heading.value, text: heading.text}),
                    $("<div>", {"class": "col-4"}).append($("<input>", {type: "number", "class": "form-control builderGearAllocation", id: "builderGearAllocation" + heading.value, min: 0, step: 1, "data-heading": heading.value, value: allocations[heading.value] || 0}))
                ));
            });
            dialog("Split between quote headings", form, function () {
                var split = {};
                form.find(".builderGearAllocation").each(function () { split[$(this).data("heading")] = $(this).val() || 0; });
                ajaxcall("projects/quote/allocate.php", {assetsAssignments_id: boxes.val(), allocations: split}, reload);
            });
        },
        hide: function (boxes) {
            var form = $("<div>").append($("<p>").text("Hidden assets are left off quotes and invoices, but are still on delivery notes and everywhere else in the project."));
            if (lens.data("canlayout")) form.append(field("On quotes and invoices", "builderGearHidden", [["", "Leave as they are"], ["1", "Hide"], ["0", "Show"]]));
            if (lens.data("canprice")) form.append(field("In the project's totals", "builderGearExcluded", [["", "Leave as they are"], ["1", "Leave out - don't charge for them"], ["0", "Include - charge for them"]], "Their weight and value still count."));
            dialog("Hide from quote", form, function () {
                var data = {}, hidden = form.find("#builderGearHidden").val(), excluded = form.find("#builderGearExcluded").val();
                if (hidden) data.assetsAssignments_hidden = hidden;
                if (excluded) data.assetsAssignments_excludedFromTotals = excluded;
                if (hidden || excluded) ajaxcall("projects/assets/setHidden.php", $.extend(data, {assetsAssignments: ids(boxes)}), reload);
            });
        },
        published: function (boxes) {
            var form = $("<div>").append(
                $("<p>").text("Documents can show an asset by its published name instead of its make, model and tag. Assets without one are always shown as they are."),
                field("For this whole project", "builderGearPublishedProject", [["1", "Use published names for every asset"], ["0", "Only for the assets chosen"]])
            );
            form.find("#builderGearPublishedProject").val(String(lens.data("publishednames")));
            if (boxes.length) form.append(field("For the " + boxes.length + " selected", "builderGearPublished", [["", "Leave as they are"], ["1", "Use published names"], ["0", "Show what they are"]], "When the whole project uses published names, every asset does."));
            else form.append($("<p>", {"class": "text-muted", text: "To choose assets one by one, select them first."}));
            dialog("Published names", form, function () {
                var whole = form.find("#builderGearPublishedProject").val(), chosen = form.find("#builderGearPublished").val();
                var save = function () {
                    if (chosen) ajaxcall("projects/assets/setPublishedName.php", {assetsAssignments: ids(boxes), assetsAssignments_publishedName: chosen}, reload);
                    else reload();
                };
                if (whole !== String(lens.data("publishednames"))) ajaxcall("projects/changePublishedNames.php", {projects_id: project, projects_publishedNames: whole}, save);
                else if (chosen) save();
            });
        },
        remove: function (boxes) { remove(ids(boxes)); }
    };
    $("#builderGearBar").on("click", "[data-gear-action]", function () { actions[$(this).data("gear-action")](chosen()); });

    // One asset
    function assignmentOf(button) { return $(button).closest("tr").data("assignment"); }
    table.on("click", ".builderGearRemove", function () { remove([assignmentOf(this)]); });
    table.on("click", ".builderGearQuantity", function () {
        var assignment = assignmentOf(this);
        bootbox.prompt({
            title: "Units needed",
            message: "How many units does this project need? The business has " + $(this).data("held") + " in total.",
            inputType: "number", min: 1, step: 1, value: $(this).data("quantity"),
            callback: function (quantity) { if (quantity) ajaxcall("projects/assets/setQuantity.php", {assetsAssignments_id: assignment, assetsAssignments_quantity: quantity}, reload); }
        });
    });
    table.on("click", ".builderGearSwap", function () {
        var assignment = assignmentOf(this);
        ajaxcall("assets/substitutions.php", {assetsAssignments_id: assignment}, function (found) {
            if (!found.response) return bootbox.alert("No other asset of this type is free to swap it for.");
            bootbox.prompt({
                title: "Swap asset",
                message: "Swap it for:",
                inputType: "select",
                inputOptions: $.map(found.response, function (asset) { return {value: asset.assets_id, text: asset.assets_tag + (asset.asset_definableFields_1 ? " (" + asset.asset_definableFields_1 + ")" : "")}; }),
                callback: function (asset) { if (asset) ajaxcall("projects/assets/swap.php", {assetsAssignments_id: assignment, assets_id: asset}, reload); }
            });
        });
    });
});
