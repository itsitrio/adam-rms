/*
 * The Asset Dispatch tab of a project (project/project_assetsBoard.twig).
 *
 * The page has a section for each of a business's statuses, holding a row for each asset at it. This shows the
 * sections of one part of the journey at a time (in the warehouse, out on the job, back in the warehouse), as a
 * board of columns or as a list, and moves rows between them: one at a time with the row's button, by dragging on
 * the board, several at once with the tick boxes, or by scanning or typing a tag.
 */
(function () {
    "use strict";
    var config = window.assetDispatchConfig;
    if (!config) return;

    var VIEW_KEY = "assetDispatch-view";
    var phone = window.matchMedia("(max-width: 767.98px)");
    var Toast = Swal.mixin({ toast: true, position: "top-end", showConfirmButton: false, timer: 3000 });
    var panes = [];

    // Each business's statuses in order. Ids and flags come from the database as strings, so they are compared as numbers
    var statuses = {};
    $.each(config.statuses, function (instance, byId) {
        var all = $.map(byId, function (status) { return status; });
        all.sort(function (a, b) {
            return (Number(a.assetsAssignmentsStatus_order) - Number(b.assetsAssignmentsStatus_order)) || (Number(a.assetsAssignmentsStatus_id) - Number(b.assetsAssignmentsStatus_id));
        });
        // A deleted status isn't somewhere an asset can be moved to
        statuses[instance] = { byId: {}, active: [] };
        $.each(all, function (i, status) {
            statuses[instance].byId[Number(status.assetsAssignmentsStatus_id)] = status;
            if (!Number(status.assetsAssignmentsStatus_deleted)) statuses[instance].active.push(Number(status.assetsAssignmentsStatus_id));
        });
    });

    /** Send a change, asking first where it skips the status that sends gear out or the asset is held. fail() gets the error, or null if they said no */
    function post(path, data, ok, fail) {
        $.ajax({
            url: config.rootUrl + "/api/" + path,
            type: "POST",
            data: data,
            cache: false,
            success: function (result) {
                if (result.result) return ok(result);
                if (skipConfirm(result.error, function (wentOut) { post(path, $.extend({}, data, { wentOut: wentOut }), ok, fail); }, function () { fail(null); })) return;
                if (holdConfirm(result.error, function () { post(path, $.extend({}, data, { holdOverride: 1 }), ok, fail); }, function () { fail(null); })) return;
                fail(result.error || {});
            },
            error: function () {
                bootbox.alert("Sorry we couldn't connect to the internet - please check your connection");
                fail(null);
            }
        });
    }

    function Pane(element) {
        var pane = this;
        var root = $(element);
        var instance = String(root.attr("data-instance"));
        var known = statuses[instance] || { byId: {}, active: [] };
        var stages = root.find(".dispatch-stage");
        var phase = 0;
        var stage = ""; // The one status the list is showing, or "" for all of this part's

        pane.root = root;
        pane.instance = instance;

        function nameOf(statusId) {
            var status = known.byId[Number(statusId)];
            return status ? status.assetsAssignmentsStatus_name : "";
        }
        function phaseOf(statusId) {
            var status = known.byId[Number(statusId)];
            return status ? Number(status.phase) : 0;
        }
        /** The status after this one, or the first if this one has been deleted; false at the end */
        function nextOf(statusId) {
            var position = known.active.indexOf(Number(statusId));
            if (position === -1) return known.active.length > 0 ? known.active[0] : false;
            return position === known.active.length - 1 ? false : known.active[position + 1];
        }
        function listFor(statusId) {
            return root.find('.assetDispatchAssetList[data-statusid="' + Number(statusId) + '"]');
        }
        function rowsOf(list) {
            return $(list).children(".assetDispatchAssetList-card").not(".ui-sortable-placeholder");
        }
        function view() {
            if (phone.matches) return "list";
            var saved = null;
            try { saved = localStorage.getItem(VIEW_KEY); } catch (e) { /* No storage: the board */ }
            return saved === "list" ? "list" : "board";
        }
        /** Put each row in the section of the status it has */
        function place(rows) {
            rows.each(function () {
                var list = listFor($(this).attr("data-currentstatus"));
                if (list.length > 0 && !$(this).parent().is(list)) $(this).appendTo(list);
            });
        }
        function selected() {
            return root.find(".dispatch-check:checked").closest(".assetDispatchAssetList-card");
        }

        pane.refresh = function () {
            var mode = view();
            var term = $.trim(root.find(".dispatch-search").val() || "").toLowerCase();
            var counts = {};
            var shown = 0;
            root.attr("data-view", mode);
            root.find(".dispatch-view").each(function () {
                var on = $(this).attr("data-view") === mode;
                $(this).toggleClass("active", on).attr("aria-pressed", on ? "true" : "false");
            });
            if (mode !== "list" || (stage !== "" && phaseOf(stage) !== phase)) stage = "";

            // The first status of the next part of the journey is shown beside the board, to send assets on to
            var gate = stages.filter(function () {
                return Number($(this).attr("data-phase")) === phase + 1 && known.active.indexOf(Number($(this).attr("data-statusid"))) !== -1;
            }).first();

            var found = {}; // Rows of each section the search hasn't hidden
            var inPhase = 0;
            stages.each(function () {
                var section = $(this), statusId = section.attr("data-statusid"), rows = rowsOf(section.find(".assetDispatchAssetList"));
                var next = nextOf(statusId), position = known.active.indexOf(Number(statusId));
                rows.each(function () {
                    var row = $(this);
                    var hide = term !== "" && row.find(".dispatch-tag, .dispatch-name").text().toLowerCase().indexOf(term) === -1;
                    row.prop("hidden", hide);
                    row.find(".dispatch-statusName").text(nameOf(statusId));
                    row.find(".dispatch-progress > span").css("width", (position < 1 || known.active.length < 2 ? 0 : Math.round(position / (known.active.length - 1) * 100)) + "%");
                    var button = row.find(".assetDispatchAssetList-statusNextButton");
                    button.prop("hidden", next === false).data("nextstatus", next);
                    if (next !== false) {
                        // A filled button is a step into the next part of the journey
                        var crosses = phaseOf(next) !== phaseOf(statusId);
                        button.toggleClass("btn-primary", crosses).toggleClass("btn-default", !crosses).attr("title", "Move to " + nameOf(next));
                        button.find(".dispatch-nextLabel").text(nameOf(next));
                    }
                });
                found[statusId] = rows.filter(function () { return !this.hidden; }).length;
                var sectionPhase = Number(section.attr("data-phase"));
                counts[sectionPhase] = (counts[sectionPhase] || 0) + rows.length;
                if (sectionPhase === phase) inPhase += found[statusId];
                section.find(".dispatch-stageCount").text(rows.length);
                root.find('.dispatch-chip[data-statusid="' + statusId + '"] .dispatch-chipCount').text(rows.length);
            });
            stages.each(function () {
                var section = $(this), statusId = section.attr("data-statusid"), here = Number(section.attr("data-phase")) === phase;
                var isGate = mode === "board" && section.is(gate);
                // On the board a status with nothing in it is a strip, unless the whole part is empty
                var isRail = mode === "board" && here && found[statusId] === 0 && inPhase > 0;
                var show = mode === "board" ? (here || isGate) : (here && found[statusId] > 0 && (stage === "" || String(stage) === String(statusId)));
                section.prop("hidden", !show).toggleClass("is-gate", isGate).toggleClass("is-rail", isRail);
                section.find(".dispatch-gate").prop("hidden", !isGate);
                if (show && !isGate) shown += found[statusId];
                // Nothing stays ticked where it can't be seen
                if (!show || isGate) section.find(".dispatch-check").prop("checked", false);
            });
            root.find(".assetDispatchAssetList-card[hidden] .dispatch-check").prop("checked", false);

            root.find(".dispatch-phase").each(function () {
                var on = Number($(this).attr("data-phase")) === phase;
                $(this).toggleClass("active", on).attr("aria-pressed", on ? "true" : "false");
                $(this).find(".dispatch-phaseCount").text(counts[Number($(this).attr("data-phase"))] || 0);
            });
            root.find(".dispatch-chip").each(function () {
                var id = $(this).attr("data-statusid");
                var on = String(id) === String(stage);
                $(this).prop("hidden", id !== "" && Number($(this).attr("data-phase")) !== phase).attr("aria-pressed", on ? "true" : "false");
                if (id === "") $(this).find(".dispatch-chipCount").text(counts[phase] || 0);
            });
            root.find(".dispatch-none").prop("hidden", shown > 0);
            root.find(".dispatch-shownCount").text(shown);
            root.find(".dispatch-selectAll").prop("disabled", shown === 0);

            var ticked = selected();
            root.find(".assetDispatchAssetList-card").each(function () {
                $(this).toggleClass("is-selected", $(this).find(".dispatch-check").prop("checked") === true);
            });
            root.find(".dispatch-bar").toggleClass("is-selecting", ticked.length > 0);
            root.find(".dispatch-barIdle").prop("hidden", ticked.length > 0);
            root.find(".dispatch-barSelected").prop("hidden", ticked.length === 0);
            root.find(".dispatch-selectedCount").text(ticked.length + " selected");
            root.find(".dispatch-bulkMove").text("Move " + ticked.length + (ticked.length === 1 ? " asset" : " assets"));
            root.find(".dispatch-checkAll").prop("checked", shown > 0 && ticked.length === shown).prop("indeterminate", ticked.length > 0 && ticked.length < shown);

            if (config.canEdit) root.find(".assetDispatchAssetList.ui-sortable").sortable(mode === "board" ? "enable" : "disable");
            pane.progress();
        };

        /** How far the project has got towards the status scans are moving assets to, in the scan dialog */
        pane.progress = function () {
            var target = known.active.indexOf(Number(root.find(".dispatch-target").val()));
            var rows = root.find(".assetDispatchAssetList-card").not(".ui-sortable-placeholder");
            if (target === -1 || !root.is(":visible")) return;
            var there = rows.filter(function () { return known.active.indexOf(Number($(this).attr("data-currentstatus"))) >= target; }).length;
            $("#dispatchScanProgress").text(there + " of " + rows.length + " at " + nameOf(known.active[target]) + (target < known.active.length - 1 ? " or further along" : ""));
        };

        /** When the selection changes, offer the step after the status the ticked assets are all at */
        function suggestTarget() {
            var from = {};
            selected().each(function () { from[$(this).attr("data-currentstatus")] = true; });
            var keys = Object.keys(from);
            if (keys.length !== 1) return;
            var next = nextOf(keys[0]);
            if (next !== false) root.find(".dispatch-bulkTarget").val(String(next));
        }

        /** Give rows a status. Each is moved once the server has agreed, and put back where it was if it hasn't */
        pane.move = function (rows, statusId, done) {
            var ids = rows.map(function () { return Number($(this).attr("data-assignment")); }).get();
            if (ids.length === 0 || !statusId) return;
            post("projects/assets/setStatus.php", { assetsAssignments_id: ids.length === 1 ? ids[0] : ids, assetsAssignments_status: statusId }, function () {
                rows.attr("data-currentstatus", statusId).find(".dispatch-check").prop("checked", false);
                place(rows);
                pane.refresh();
                Toast.fire({ type: "success", title: (ids.length === 1 ? "Moved to " : ids.length + " assets moved to ") + nameOf(statusId) });
                if (typeof done === "function") done();
            }, function (error) {
                place(rows);
                pane.refresh();
                if (error) Toast.fire({ type: "error", title: error.message || "That couldn't be changed" });
            });
        };

        /** A line under the scan box, and in the scan dialog, saying what a scan did */
        function log(kind, text, undo) {
            function entry() {
                var line = $("<div>").addClass("alert alert-" + kind).append($("<span>").text(text));
                if (typeof undo === "function") {
                    $("<button>").attr("type", "button").addClass("btn btn-sm btn-default dispatch-undo").text("Undo").appendTo(line).on("click", function () {
                        $(".dispatch-undo").filter(function () { return $(this).data("entry") === id; }).closest(".alert").remove();
                        undo();
                    }).data("entry", id);
                }
                return line;
            }
            var id = Date.now() + Math.random();
            root.find(".dispatch-scanResult").empty().append(entry());
            $("#dispatchScanLog").prepend(entry());
        }

        var lastScan = { value: null, at: 0 };
        var assigning = false;
        /** A tag that was typed, or a barcode that was scanned: give its asset the status the scan box says */
        pane.scan = function (value, type) {
            var typed = !type || type === "UNKNOWN";
            var target = root.find(".dispatch-target").val();
            value = $.trim(value);
            if (value === "" || !target) return;
            // A camera reads the same barcode many times while it is in view
            if (!typed && lastScan.value === value && Date.now() - lastScan.at < 2500) return;
            lastScan = { value: value, at: Date.now() };
            var data = { text: value, assetsAssignments_status: target, projects_id: config.project };

            function moved(result) {
                var rows = root.find('.assetDispatchAssetList-card[data-asset="' + Number(result.response.assets_id) + '"]');
                if (rows.length === 0) return location.reload(); // On the project, but not on the page yet
                var before = rows.first().attr("data-currentstatus");
                var label = $.trim(rows.first().find(".dispatch-tag").text()) + " " + $.trim(rows.first().find(".dispatch-name").text());
                rows.attr("data-currentstatus", target);
                place(rows);
                pane.refresh();
                if (String(before) === String(target)) log("info", label + " was already at " + nameOf(target));
                else log("success", label + " is now " + nameOf(target), known.active.indexOf(Number(before)) === -1 ? null : function () { pane.move(rows, before); });
            }
            function refused(error) {
                if (error === null) return; // They were asked, and said no
                if (error.code === "NOTASSIGNED" && error.assets_id && config.canAssign) return offerToAdd(error.assets_id);
                log("danger", value + ": " + (error.message || "No asset on this project has that tag or barcode"));
            }
            function byBarcode() {
                post("projects/assets/setStatusBarcode.php", $.extend({ instances_id: instance }, data, typed ? {} : { type: type }), moved, refused);
            }
            // It isn't on the project: picking straight from the shelves, it can be added and given the status in one go
            function offerToAdd(assetId) {
                if (assigning) return;
                assigning = true;
                bootbox.confirm({
                    title: "Add asset to project?",
                    message: "This asset is not currently assigned to this project. Would you like to add it to the project and set its status?",
                    callback: function (confirmed) {
                        if (!confirmed) {
                            assigning = false;
                            log("warning", value + ": not on this project, and not added");
                            return;
                        }
                        post("projects/assets/assign.php", { projects_id: config.project, assets_id: assetId }, function () {
                            // The page is loaded again either way, to show the asset that has been added
                            post("projects/assets/setStatusBarcode.php", $.extend({ instances_id: instance }, data, typed ? {} : { type: type }), function () { location.reload(); }, function () { location.reload(); });
                        }, function (error) {
                            assigning = false;
                            if (error) log("danger", value + ": " + (error.message || "Could not add the asset to the project"));
                        });
                    }
                });
            }
            // Something typed is a tag first, then a barcode a handheld scanner typed
            if (typed) post("projects/assets/setStatusByTag.php", data, moved, function (error) {
                if (error && error.code === "NOTFOUND") byBarcode();
                else refused(error);
            });
            else byBarcode();
        };

        root.on("click", ".dispatch-phase", function () {
            phase = Number($(this).attr("data-phase"));
            stage = "";
            pane.refresh();
        });
        root.on("click", ".dispatch-gate", function () {
            phase = Number($(this).closest(".dispatch-stage").attr("data-phase"));
            stage = "";
            pane.refresh();
        });
        root.on("click", ".dispatch-chip", function () {
            stage = $(this).attr("data-statusid");
            pane.refresh();
        });
        root.on("click", ".dispatch-view", function () {
            try { localStorage.setItem(VIEW_KEY, $(this).attr("data-view")); } catch (e) { /* No storage: it lasts until the page is left */ }
            $.each(panes, function (i, other) { other.refresh(); });
        });
        root.on("input", ".dispatch-search", function () { pane.refresh(); });
        root.on("change", ".dispatch-check", function () {
            suggestTarget();
            pane.refresh();
        });
        root.on("change", ".dispatch-checkAll", function () {
            root.find(".dispatch-stage:not([hidden]):not(.is-gate) .assetDispatchAssetList-card:not([hidden]) .dispatch-check").prop("checked", this.checked);
            suggestTarget();
            pane.refresh();
        });
        root.on("click", ".dispatch-selectAll", function () {
            root.find(".dispatch-stage:not([hidden]):not(.is-gate) .assetDispatchAssetList-card:not([hidden]) .dispatch-check").prop("checked", true);
            suggestTarget();
            pane.refresh();
        });
        root.on("click", ".dispatch-clear", function () {
            root.find(".dispatch-check").prop("checked", false);
            pane.refresh();
        });
        root.on("click", ".dispatch-bulkMove", function () {
            pane.move(selected(), root.find(".dispatch-bulkTarget").val());
        });
        root.on("click", ".assetDispatchAssetList-statusNextButton", function () {
            pane.move($(this).closest(".assetDispatchAssetList-card"), $(this).data("nextstatus"));
        });
        root.on("submit", ".dispatch-scan", function (event) {
            event.preventDefault();
            var input = root.find(".dispatch-scanInput");
            pane.scan(input.val());
            input.val("").trigger("focus");
        });
        root.on("change", ".dispatch-target", function () {
            $("#dispatchScanTarget").val($(this).val());
            pane.progress();
        });
        root.on("click", ".dispatch-camera", function () {
            var target = root.find(".dispatch-target");
            $("#dispatchScanTarget").html(target.html()).val(target.val()).data("pane", pane);
            $("#dispatchScanLog").empty();
            pane.progress();
            $("#dispatchScanModal").modal("show");
        });

        if (config.canEdit) {
            root.find(".assetDispatchAssetList").each(function () {
                // Cards can be dragged out of a deleted status but not into one, and only between this business's statuses
                $(this).sortable({
                    connectWith: ".assetDispatchAssetList[data-instance='" + instance + "']:not([data-deleted='true'])",
                    items: "> .assetDispatchAssetList-card",
                    cancel: "a,button,input",
                    update: function (event, ui) {
                        // Called for the list the card left and the one it joined: only the second is a change
                        if (!ui.item.parent().is(this)) return;
                        var statusId = this.getAttribute("data-statusid");
                        if (String(ui.item.attr("data-currentstatus")) !== String(statusId)) pane.move(ui.item, statusId);
                    }
                });
            });
        }

        // Open on the first part of the journey that has assets in it
        var firstWithAssets = null;
        stages.each(function () {
            if (firstWithAssets === null && rowsOf($(this).find(".assetDispatchAssetList")).length > 0) firstWithAssets = Number($(this).attr("data-phase"));
        });
        phase = firstWithAssets || 0;
        pane.refresh();
    }

    $(function () {
        $(".dispatch").each(function () { panes.push(new Pane(this)); });

        function refreshAll() {
            $.each(panes, function (i, pane) { pane.refresh(); });
        }
        if (phone.addEventListener) phone.addEventListener("change", refreshAll);
        else if (phone.addListener) phone.addListener(refreshAll);

        // Which business's assets were open last time
        var saved = null;
        try { saved = localStorage.getItem("activeTab-board"); } catch (e) { /* No storage */ }
        if (saved) $("a.assetsBoardToggle").filter(function () { return this.getAttribute("href") === "#" + saved; }).tab("show");
        $("a.assetsBoardToggle").on("click", function () {
            try { localStorage.setItem("activeTab-board", this.getAttribute("aria-controls")); } catch (e) { /* No storage */ }
        }).on("shown.bs.tab", refreshAll);

        /** The business whose assets are showing */
        function shownPane() {
            var found = null;
            $.each(panes, function (i, pane) { if (found === null && pane.root.is(":visible")) found = pane; });
            return found;
        }
        // Called by the barcode scanner in the scan dialog (assets/widgets/barcodeScanner.twig)
        window.dispatchBarcodeScanned = function (value, type) {
            var pane = $("#dispatchScanTarget").data("pane") || shownPane();
            if (pane) pane.scan(value, type);
        };
        $("#dispatchScanTarget").on("change", function () {
            var pane = $(this).data("pane");
            if (pane) pane.root.find(".dispatch-target").val($(this).val()).trigger("change");
        });
        $("#dispatchScanModal").on("shown.bs.modal", function () {
            $("#barcodeScanTextInputDispatch").trigger("focus");
        });
    });
})();
