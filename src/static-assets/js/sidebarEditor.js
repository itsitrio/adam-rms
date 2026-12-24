/*
 * The sidebar: opening a section that starts collapsed, and the editor "Edit sidebar" turns the menu into.
 *
 * The editor is drawn from api/account/sidebarLayout.php (the user's layout in full, and every link with whether they
 * may see it) and saves back to it, or to api/instances/sidebarDefault.php as a default for the business. What a
 * layout is, and how it is checked, is in common/libs/Sidebar/Sidebar.php. Links are dragged (SortableJS, loaded when
 * editing starts) or moved with their arrows from the keyboard.
 *
 * Where the sidebar slides in over the page (under 992px wide) the editor takes the menu's place in it. On a wider
 * screen it takes the whole window instead ("wide"): the sections side by side, and what is hidden, the list of
 * projects and the phone's bottom bar in a column that stays in view. Both are the same elements, laid out by the
 * styles in assets/template.twig. In the sidebar it is kept short: one section shows its links at a time, the others
 * are folded to their heading, and what is hidden and the other choices are folded at the end.
 */
(function () {
    "use strict";

    /* Sections that start as only their heading */
    function setSection(header, open) {
        header.attr("aria-expanded", open ? "true" : "false");
        $('.nav-sidebar [data-in-section="' + header.attr("data-section") + '"]').toggleClass("d-none", !open);
    }
    $(function () {
        $(".sidebarSectionToggle").each(function () {
            //The section the page being shown is in starts open
            var items = $('.nav-sidebar [data-in-section="' + $(this).attr("data-section") + '"]');
            if (items.find(".nav-link.active").length > 0) setSection($(this), true);
        });
    });
    $(document).on("click", ".sidebarSectionToggle", function () {
        setSection($(this), $(this).attr("aria-expanded") !== "true");
    }).on("keydown", ".sidebarSectionToggle", function (event) {
        if (event.key !== "Enter" && event.key !== " ") return;
        event.preventDefault();
        setSection($(this), $(this).attr("aria-expanded") !== "true");
    });

    /* The editor */
    var SORTABLE = {
        src: "https://cdnjs.cloudflare.com/ajax/libs/Sortable/1.15.6/Sortable.min.js",
        integrity: "sha512-csIng5zcB+XpulRUa+ev1zKo7zRNGpEaVfNB9On1no9KYTEY/rLGAEEpvgdw6nim1WdTuihZY1eqZ31K7/fZjw==",
    };
    var data = null; //What api/account/sidebarLayout.php gave
    var sortables = [];
    var wide = false; //Whether the editor has the whole window

    function loadSortable(then) {
        if (window.Sortable) return then();
        var script = document.createElement("script");
        script.src = SORTABLE.src;
        script.integrity = SORTABLE.integrity;
        script.crossOrigin = "anonymous";
        script.referrerPolicy = "no-referrer";
        script.onload = then;
        script.onerror = then; //Without it nothing drags, but the arrows still move things
        document.head.appendChild(script);
    }

    function iconButton(className, icon, label) {
        return $('<button type="button" class="btn btn-xs sidebarEditorButton"></button>').addClass(className).attr({"aria-label": label, "title": label})
            .append($('<i aria-hidden="true"></i>').addClass(icon));
    }

    /** One link's row. `item` is {link: key} or {custom: {...}} */
    function itemRow(item) {
        var custom = item.custom || null;
        var link = custom || data.links[item.link];
        var row = $('<li class="sidebarEditorItem"></li>');
        if (custom) row.data("custom", $.extend({}, custom)).attr("data-custom", "1");
        else row.attr({"data-link": item.link, "data-home": link.section});
        //A link they may not open keeps its place, out of sight, for the day they may
        if (!custom && !link.permitted) row.addClass("d-none");
        row.append($('<span class="sidebarEditorHandle" aria-hidden="true"><i class="fas fa-grip-vertical"></i></span>'));
        row.append($('<i class="sidebarEditorItemIcon" aria-hidden="true"></i>').addClass(link.icon));
        row.append($('<span class="sidebarEditorItemName"></span>').text(link.name).attr("title", link.name));
        if (custom) row.append(iconButton("sidebarEditorItemEdit", "fas fa-pencil-alt", "Change " + link.name));
        row.append(iconButton("sidebarEditorItemUp", "fas fa-arrow-up", "Move " + link.name + " up"));
        row.append(iconButton("sidebarEditorItemDown", "fas fa-arrow-down", "Move " + link.name + " down"));
        if (custom) row.append(iconButton("sidebarEditorItemDelete", "fas fa-trash", "Delete " + link.name));
        else {
            row.append(iconButton("sidebarEditorItemHide", "fas fa-eye-slash", "Hide " + link.name));
            row.append(iconButton("sidebarEditorItemShow", "fas fa-eye", "Show " + link.name));
        }
        return row;
    }
    function setCustom(row, custom) {
        row.data("custom", custom);
        row.find(".sidebarEditorItemIcon").attr("class", "sidebarEditorItemIcon " + custom.icon);
        row.find(".sidebarEditorItemName").text(custom.name).attr("title", custom.name);
        row.find(".sidebarEditorItemEdit").attr({"aria-label": "Change " + custom.name, "title": "Change " + custom.name});
        row.find(".sidebarEditorItemUp").attr({"aria-label": "Move " + custom.name + " up", "title": "Move " + custom.name + " up"});
        row.find(".sidebarEditorItemDown").attr({"aria-label": "Move " + custom.name + " down", "title": "Move " + custom.name + " down"});
        row.find(".sidebarEditorItemDelete").attr({"aria-label": "Delete " + custom.name, "title": "Delete " + custom.name});
    }

    function sectionBlock(section) {
        var block = $('<div class="sidebarEditorSection"></div>').attr("data-id", section.id || "");
        var head = $('<div class="sidebarEditorSectionHead"></div>');
        head.append($('<span class="sidebarEditorSectionHandle" aria-hidden="true"><i class="fas fa-grip-vertical"></i></span>'));
        head.append($('<input type="text" class="form-control form-control-sm sidebarEditorSectionName" placeholder="No heading" aria-label="Section heading">').attr("maxlength", data.maxNameLength).val(section.name || ""));
        //In the sidebar a section is folded to this line, with how many links it has, until it is opened
        head.append('<span class="sidebarEditorSectionCount" aria-hidden="true"></span>');
        head.append(iconButton("sidebarEditorSectionFold", "fas fa-angle-down", "Show this section's links").attr("aria-expanded", "true"));
        var tools = $('<span class="sidebarEditorSectionTools"></span>');
        tools.append(iconButton("sidebarEditorSectionCollapse", "fas fa-compress-alt", "Start collapsed").attr("aria-pressed", section.collapsed ? "true" : "false"));
        //Side by side, the section before is to the left
        tools.append(iconButton("sidebarEditorSectionUp", wide ? "fas fa-arrow-left" : "fas fa-arrow-up", wide ? "Move section left" : "Move section up"));
        tools.append(iconButton("sidebarEditorSectionDown", wide ? "fas fa-arrow-right" : "fas fa-arrow-down", wide ? "Move section right" : "Move section down"));
        tools.append(iconButton("sidebarEditorSectionRemove", "fas fa-times", "Remove section"));
        head.append(tools);
        var items = $('<ul class="sidebarEditorItems list-unstyled"></ul>');
        (section.items || []).forEach(function (item) { items.append(itemRow(item)); });
        return block.append(head).append(items);
    }

    function foldSection(block, folded) {
        block.toggleClass("sidebarEditorFolded", folded).find(".sidebarEditorSectionFold").attr("aria-expanded", folded ? "false" : "true");
    }
    /** In the sidebar, shows a section's links and folds the others. With the whole window every section is open */
    function openSection(block) {
        if (wide || block.length < 1) return;
        $("#sidebarEditorSections .sidebarEditorSection").not(block).each(function () { foldSection($(this), true); });
        foldSection(block, false);
    }

    /** A heading with what is under it. In the sidebar it starts folded and its heading opens it */
    function group(id, title, body) {
        var block = $('<div class="sidebarEditorGroup"></div>').attr("id", id);
        var name = $('<span class="sidebarEditorGroupName"></span>').text(title);
        if (wide) block.append($('<div class="sidebarEditorTitle"></div>').append(name));
        else block.addClass("sidebarEditorFolded").append($('<button type="button" class="sidebarEditorTitle sidebarEditorGroupToggle" aria-expanded="false"></button>').append(name).append('<i class="fas fa-angle-down" aria-hidden="true"></i>'));
        return block.append($('<div class="sidebarEditorGroupBody"></div>').append(body));
    }

    function makeSortable(list, hidden) {
        if (!window.Sortable) return;
        sortables.push(Sortable.create(list, {
            group: {name: "sidebarItems", put: hidden ? function (to, from, dragged) { return !dragged.hasAttribute("data-custom"); } : true},
            handle: ".sidebarEditorHandle",
            draggable: ".sidebarEditorItem",
            animation: 150,
            //While a link is dragged, a folded section and what is hidden can be dropped on (see the styles)
            onStart: function () { $("#sidebarEditor").addClass("sidebarEditorDragging"); },
            onEnd: function (event) {
                $("#sidebarEditor").removeClass("sidebarEditorDragging");
                openSection($(event.item).closest(".sidebarEditorSection"));
                refresh();
            },
        }));
    }

    /** The arrows at the ends, the empty messages, and what the bottom bar's menus can still offer */
    function refresh() {
        var editor = $("#sidebarEditor");
        var sections = editor.find(".sidebarEditorSection");
        sections.find(".sidebarEditorSectionUp, .sidebarEditorSectionDown").prop("disabled", false);
        sections.first().find(".sidebarEditorSectionUp").prop("disabled", true);
        sections.last().find(".sidebarEditorSectionDown").prop("disabled", true);
        sections.find(".sidebarEditorSectionRemove").prop("disabled", sections.length < 2);
        var rows = $("#sidebarEditorSections .sidebarEditorItem:not(.d-none)");
        rows.find(".sidebarEditorItemUp, .sidebarEditorItemDown").prop("disabled", false);
        rows.first().find(".sidebarEditorItemUp").prop("disabled", true);
        rows.last().find(".sidebarEditorItemDown").prop("disabled", true);
        sections.each(function () { $(this).find(".sidebarEditorSectionCount").text($(this).find(".sidebarEditorItem:not(.d-none)").length); });
        var hidden = $("#sidebarEditorHidden .sidebarEditorItem:not(.d-none)").length;
        $("#sidebarEditorHiddenNone").toggle(hidden === 0);
        $("#sidebarEditorHiddenGroup .sidebarEditorGroupName").text("Hidden" + (hidden > 0 ? " (" + hidden + ")" : ""));
        $("#sidebarEditorProjects").toggle($('#sidebarEditorSections [data-link="projectList"]:not(.d-none)').length > 0);
    }

    function customLinkDialog(custom, done) {
        var form = $('<form id="sidebarLinkForm"></form>');
        form.append('<div class="form-group"><label for="sidebarLinkName">Name</label><input type="text" class="form-control" id="sidebarLinkName" required></div>');
        form.append('<div class="form-group"><label for="sidebarLinkUrl">Address</label><input type="text" class="form-control" id="sidebarLinkUrl" required placeholder="/assets.php?q=truss or https://example.com" inputmode="url" autocapitalize="off" autocomplete="off" spellcheck="false"><small class="form-text text-muted">A page here, copied from the address bar, or any web address.</small><div class="invalid-feedback">Start with / for a page here, or with https:// for another site.</div></div>');
        var icons = $('<div class="form-group"><span class="d-block mb-1" id="sidebarLinkIconLabel">Icon</span><div class="d-flex flex-wrap" role="radiogroup" aria-labelledby="sidebarLinkIconLabel" id="sidebarLinkIcons"></div></div>');
        var chosen = custom ? custom.icon : data.icons[0];
        var offered = data.icons.indexOf(chosen) === -1 ? [chosen].concat(data.icons) : data.icons;
        offered.forEach(function (icon) {
            var name = icon.replace(/^fa[srb] fa-/, "").replace(/-alt$/, "").replace(/-/g, " ");
            icons.find("#sidebarLinkIcons").append($('<button type="button" class="btn btn-default m-1 sidebarLinkIcon" role="radio"></button>')
                .attr({"data-icon": icon, "aria-label": name, "title": name, "aria-checked": icon === chosen ? "true" : "false"}).toggleClass("active", icon === chosen)
                .append($('<i aria-hidden="true"></i>').addClass(icon)));
        });
        form.append(icons);
        form.append('<div class="custom-control custom-checkbox"><input type="checkbox" class="custom-control-input" id="sidebarLinkNewTab"><label class="custom-control-label" for="sidebarLinkNewTab">Open in a new tab</label></div>');
        form.find("#sidebarLinkName").attr("maxlength", data.maxNameLength).val(custom ? custom.name : "");
        form.find("#sidebarLinkUrl").val(custom ? custom.url : "");
        form.find("#sidebarLinkNewTab").prop("checked", custom ? custom.newTab : false);
        form.on("click", ".sidebarLinkIcon", function () {
            form.find(".sidebarLinkIcon").removeClass("active").attr("aria-checked", "false");
            $(this).addClass("active").attr("aria-checked", "true");
        });
        function submit() {
            var name = $.trim(form.find("#sidebarLinkName").val());
            var url = $.trim(form.find("#sidebarLinkUrl").val());
            //A page of this site pasted whole is kept as its path, so it still works if the site's address changes
            var root = (window.sidebarEditorRoot || "").replace(/\/$/, "");
            if (root && url.indexOf(root + "/") === 0) url = url.slice(root.length);
            var good = /^\/(?!\/)\S*$/.test(url) || /^https?:\/\/[^\/\s]\S*$/i.test(url);
            form.find("#sidebarLinkName").toggleClass("is-invalid", name === "");
            form.find("#sidebarLinkUrl").toggleClass("is-invalid", !good);
            if (name === "" || !good) return false;
            done({"name": name, "url": url, "icon": form.find(".sidebarLinkIcon.active").attr("data-icon") || data.icons[0], "newTab": form.find("#sidebarLinkNewTab").prop("checked")});
            return true;
        }
        var dialog = bootbox.dialog({
            title: custom ? "Change link" : "Add a link",
            message: form,
            buttons: {
                cancel: {label: "Cancel", className: "btn-default"},
                confirm: {label: custom ? "Change link" : "Add link", className: "btn-primary", callback: submit},
            },
        });
        form.on("submit", function (event) {
            event.preventDefault();
            if (submit()) dialog.modal("hide");
        });
        dialog.on("shown.bs.modal", function () { form.find("#sidebarLinkName").focus(); });
    }

    function defaultDialog() {
        var body = $('<div></div>');
        body.append("<p>The sidebar you're editing becomes the sidebar for people who haven't arranged their own. Anyone who has keeps theirs. Each person only sees the links they're allowed to.</p>");
        var select = $('<select class="form-control" id="sidebarDefaultFor"></select>');
        var has = function (id) { return (data.defaults || []).indexOf(String(id)) !== -1; };
        select.append($("<option></option>").val("").text("Everyone in the business" + (has("") ? " (has a default)" : "")));
        (data.roles || []).forEach(function (role) {
            select.append($("<option></option>").val(role.instancePositions_id).text("Only the role " + role.instancePositions_displayName + (has(role.instancePositions_id) ? " (has a default)" : "")));
        });
        body.append($('<div class="form-group"><label for="sidebarDefaultFor">Who it\'s for</label></div>').append(select));
        body.append('<p class="text-muted mb-0">A role\'s default is used before the one for everyone.</p>');
        bootbox.dialog({
            title: "Save as default for the business",
            message: body,
            buttons: {
                cancel: {label: "Cancel", className: "btn-default"},
                remove: {label: "Remove this default", className: "btn-outline-danger", callback: function () {
                    ajaxcall("instances/sidebarDefault.php", {"remove": 1, "instancePositions_id": select.val()}, function () {
                        data.defaults = (data.defaults || []).filter(function (id) { return id !== String(select.val()); });
                        bootbox.alert("Removed. People without their own sidebar now see the next default.");
                    }, false);
                }},
                confirm: {label: "Save as default", className: "btn-primary", callback: function () {
                    ajaxcall("instances/sidebarDefault.php", {"layout": JSON.stringify(layout()), "instancePositions_id": select.val()}, function () {
                        if (!has(select.val())) (data.defaults = data.defaults || []).push(String(select.val()));
                        bootbox.alert("Saved. People who haven't arranged their own sidebar now see this one.");
                    }, false);
                }},
            },
        });
    }

    /** The layout as the editor shows it */
    function layout() {
        var sections = $("#sidebarEditorSections .sidebarEditorSection").map(function () {
            var block = $(this);
            return {
                "id": block.attr("data-id") || null,
                "name": $.trim(block.find(".sidebarEditorSectionName").val()) || null,
                "collapsed": block.find(".sidebarEditorSectionCollapse").attr("aria-pressed") === "true",
                "items": block.find(".sidebarEditorItem").map(function () {
                    return $(this).attr("data-custom") ? {"custom": $(this).data("custom")} : {"link": $(this).attr("data-link")};
                }).get(),
            };
        }).get();
        var bottomBar = [];
        $(".sidebarEditorBottomBar").each(function () {
            if ($(this).val() && bottomBar.indexOf($(this).val()) === -1) bottomBar.push($(this).val());
        });
        return {
            "sections": sections,
            "hidden": $("#sidebarEditorHidden .sidebarEditorItem").map(function () { return $(this).attr("data-link"); }).get(),
            "projects": {"show": $("#sidebarEditorProjectsShow").val(), "limit": parseInt($("#sidebarEditorProjectsLimit").val(), 10) || 0},
            "bottomBar": bottomBar,
        };
    }

    function close() {
        sortables.forEach(function (sortable) { sortable.destroy(); });
        sortables = [];
        $("#sidebarEditor").remove();
        $(".main-sidebar nav, #sidebarEditBar").removeClass("d-none");
        $("body").removeClass("sidebarEditing sidebarEditingWide");
        $("#sidebarEditButton").focus();
    }

    function open() {
        wide = window.matchMedia("(min-width: 992px)").matches;
        var editor = $('<div id="sidebarEditor"></div>').toggleClass("sidebarEditorWide", wide);
        var top = $('<div class="sidebarEditorTop"></div>');
        top.append('<h2 class="sidebarEditorHeading">Edit sidebar</h2>');
        top.append('<div class="sidebarEditorActions d-flex mb-2"><button type="button" class="btn btn-sm btn-primary flex-fill mr-1" id="sidebarEditorSave">Save</button><button type="button" class="btn btn-sm btn-outline-light flex-fill" id="sidebarEditorCancel">Cancel</button></div>');
        top.append('<p class="sidebarEditorHelp">Drag a link or a section by its dots, or use its arrows. Hiding a link only tidies it away: it doesn\'t change what anyone can open.</p>');
        //A sidebar to start from fills the editor (see the handler); it is back on "Start from" each time
        var preset = $('<select class="form-control form-control-sm" id="sidebarEditorPreset" aria-label="Start from a ready-made sidebar"><option value="">Start from…</option></select>');
        Object.keys(data.presets || {}).forEach(function (key) { preset.append($("<option></option>").val(key).text(data.presets[key].name)); });
        top.append($('<div class="sidebarEditorPreset"></div>').append(preset));
        editor.append(top);

        var board = $('<div class="sidebarEditorBoard"></div>');
        var sections = $('<div id="sidebarEditorSections"></div>');
        data.layout.sections.forEach(function (section) { sections.append(sectionBlock(section)); });
        board.append(sections);
        board.append('<div class="sidebarEditorAdd d-flex mb-3"><button type="button" class="btn btn-sm btn-outline-light flex-fill mr-1" id="sidebarEditorAddLink"><i class="fas fa-plus" aria-hidden="true"></i> Link</button><button type="button" class="btn btn-sm btn-outline-light flex-fill" id="sidebarEditorAddSection"><i class="fas fa-plus" aria-hidden="true"></i> Section</button></div>');
        editor.append(board);

        var side = $('<div class="sidebarEditorSide"></div>');
        var hidden = $('<ul class="sidebarEditorItems list-unstyled" id="sidebarEditorHidden"></ul>');
        data.layout.hidden.forEach(function (key) { hidden.append(itemRow({"link": key})); });
        side.append(group("sidebarEditorHiddenGroup", "Hidden", [hidden, $('<p class="sidebarEditorHelp" id="sidebarEditorHiddenNone">Nothing is hidden.</p>')]));

        var projects = $('<div></div>');
        projects.append('<div class="form-group mb-2"><label for="sidebarEditorProjectsShow">Show</label><select class="form-control form-control-sm" id="sidebarEditorProjectsShow"><option value="all">Every project</option><option value="mine">Only ones I manage or crew</option></select></div>');
        projects.append($('<div class="form-group mb-3"><label for="sidebarEditorProjectsLimit">At most</label><input type="number" class="form-control form-control-sm" id="sidebarEditorProjectsLimit" min="1" step="1" placeholder="All of them" inputmode="numeric"></div>'));
        projects.find("#sidebarEditorProjectsShow").val(data.layout.projects.show);
        projects.find("#sidebarEditorProjectsLimit").attr("max", data.maxProjectsLimit).val(data.layout.projects.limit > 0 ? data.layout.projects.limit : "");
        side.append(group("sidebarEditorProjects", "List of projects", projects));

        var bar = $('<div></div>');
        for (var place = 0; place < data.bottomBarSize; place++) {
            var select = $('<select class="form-control form-control-sm mb-1 sidebarEditorBottomBar"></select>').attr("aria-label", "Bottom bar, place " + (place + 1));
            select.append('<option value="">Nothing</option>');
            Object.keys(data.links).forEach(function (key) {
                var link = data.links[key];
                //One they chose and may no longer open stays chosen, so saving something else doesn't lose it
                if (link.bottomBar && (link.permitted || data.layout.bottomBar.indexOf(key) !== -1)) select.append($("<option></option>").val(key).text(link.name));
            });
            select.val(data.layout.bottomBar[place] || "");
            bar.append(select);
        }
        bar.append('<p class="sidebarEditorHelp">More, which opens this menu, is always last.</p>');
        side.append(group("sidebarEditorBottomBarGroup", "Bottom bar on phones", bar));

        var foot = $('<div class="sidebarEditorFoot mb-4"></div>');
        if (data.source === "own") foot.append('<button type="button" class="btn btn-sm btn-block btn-outline-light" id="sidebarEditorReset">Reset to default</button>');
        if (data.canSetDefault) foot.append('<button type="button" class="btn btn-sm btn-block btn-outline-light" id="sidebarEditorDefault">Save as default for the business</button>');
        side.append(foot);
        editor.append(side);

        $(".main-sidebar nav, #sidebarEditBar").addClass("d-none");
        if (wide) $("body").append(editor);
        else $(".main-sidebar nav").after(editor);
        $("body").addClass("sidebarEditing").toggleClass("sidebarEditingWide", wide);
        makeSortable(document.getElementById("sidebarEditorHidden"), true);
        sections.find(".sidebarEditorItems").each(function () { makeSortable(this, false); });
        if (window.Sortable) sortables.push(Sortable.create(sections[0], {handle: ".sidebarEditorSectionHandle", draggable: ".sidebarEditorSection", animation: 150, onEnd: refresh}));
        openSection(sections.children().first());
        //The button that opens the editor is at the sidebar's end, so the sidebar may be scrolled down to it: start at the top
        if (!wide) editor.parents().each(function () { if (this.scrollTop) this.scrollTop = 0; });
        refresh();
        $("#sidebarEditorSave").focus();
    }

    $(document).on("click", "#sidebarEditButton", function () {
        var button = $(this).prop("disabled", true);
        ajaxcall("account/sidebarLayout.php", {}, function (result) {
            data = result.response;
            loadSortable(function () {
                button.prop("disabled", false);
                open();
            });
        }, false);
    }).on("click", "#sidebarEditorCancel", close).on("click", "#sidebarEditorSave", function () {
        $(this).prop("disabled", true);
        ajaxcall("account/sidebarLayout.php", {"layout": JSON.stringify(layout())}, function () { location.reload(); });
    }).on("click", "#sidebarEditorReset", function () {
        bootbox.confirm({
            title: "Reset your sidebar?",
            message: "Your sidebar goes back to your business's default, and your own arrangement, with any links you added, is removed.",
            buttons: {confirm: {label: "Reset", className: "btn-primary"}, cancel: {label: "Keep mine", className: "btn-default"}},
            callback: function (result) {
                if (result) ajaxcall("account/sidebarLayout.php", {"reset": 1}, function () { location.reload(); });
            },
        });
    }).on("click", "#sidebarEditorDefault", defaultDialog)
    .on("change", "#sidebarEditorPreset", function () {
        //The editor is drawn again from the chosen sidebar, with the links of their own kept at the end of its first section. Nothing is saved until Save
        var chosen = data.presets[$(this).val()];
        if (!chosen) return;
        var own = layout().sections.reduce(function (found, section) { return found.concat(section.items.filter(function (item) { return item.custom; })); }, []);
        var sections = chosen.layout.sections.map(function (section, index) { return $.extend({}, section, {"items": index === 0 ? section.items.concat(own) : section.items}); });
        data.layout = $.extend({}, chosen.layout, {"sections": sections});
        sortables.forEach(function (sortable) { sortable.destroy(); });
        sortables = [];
        $("#sidebarEditor").remove();
        open();
        $("#sidebarEditorPreset").focus();
    })
    .on("click", "#sidebarEditorAddSection", function () {
        var block = sectionBlock({"id": null, "name": "", "collapsed": false, "items": []});
        $("#sidebarEditorSections").append(block);
        makeSortable(block.find(".sidebarEditorItems")[0], false);
        openSection(block);
        refresh();
        block.find(".sidebarEditorSectionName").attr("placeholder", "New section").focus();
    }).on("click", "#sidebarEditorAddLink", function () {
        customLinkDialog(null, function (custom) {
            var row = itemRow({"custom": custom});
            $("#sidebarEditorSections .sidebarEditorItems").first().append(row);
            openSection(row.closest(".sidebarEditorSection"));
            refresh();
            row.find(".sidebarEditorItemUp").focus();
        });
    }).on("click", ".sidebarEditorItemEdit", function () {
        var row = $(this).closest(".sidebarEditorItem");
        customLinkDialog(row.data("custom"), function (custom) { setCustom(row, custom); });
    }).on("click", ".sidebarEditorItemDelete", function () {
        $(this).closest(".sidebarEditorItem").remove();
        refresh();
    }).on("click", ".sidebarEditorItemHide", function () {
        $("#sidebarEditorHidden").append($(this).closest(".sidebarEditorItem"));
        refresh();
    }).on("click", ".sidebarEditorItemShow", function () {
        //Back to the section it came with, or the last one if that has gone
        var row = $(this).closest(".sidebarEditorItem");
        var home = $('#sidebarEditorSections .sidebarEditorSection[data-id="' + row.attr("data-home") + '"]');
        if (home.length < 1) home = $("#sidebarEditorSections .sidebarEditorSection").last();
        home.find(".sidebarEditorItems").append(row);
        openSection(home);
        refresh();
        row.find(".sidebarEditorItemHide").focus();
    }).on("click", ".sidebarEditorItemUp, .sidebarEditorItemDown", function () {
        //Past the end of its section, a link goes into the next one
        var up = $(this).hasClass("sidebarEditorItemUp");
        var row = $(this).closest(".sidebarEditorItem");
        var beside = up ? row.prevAll(".sidebarEditorItem:not(.d-none)").first() : row.nextAll(".sidebarEditorItem:not(.d-none)").first();
        if (beside.length > 0) up ? row.insertBefore(beside) : row.insertAfter(beside);
        else {
            var section = row.closest(".sidebarEditorSection");
            var other = up ? section.prev(".sidebarEditorSection") : section.next(".sidebarEditorSection");
            if (other.length < 1) return;
            up ? other.find(".sidebarEditorItems").append(row) : other.find(".sidebarEditorItems").prepend(row);
            openSection(other);
        }
        refresh();
        var again = row.find(up ? ".sidebarEditorItemUp" : ".sidebarEditorItemDown");
        (again.prop("disabled") ? row.find(up ? ".sidebarEditorItemDown" : ".sidebarEditorItemUp") : again).focus();
    }).on("click", ".sidebarEditorSectionUp, .sidebarEditorSectionDown", function () {
        var up = $(this).hasClass("sidebarEditorSectionUp");
        var section = $(this).closest(".sidebarEditorSection");
        up ? section.insertBefore(section.prev(".sidebarEditorSection")) : section.insertAfter(section.next(".sidebarEditorSection"));
        refresh();
        var again = section.find(up ? ".sidebarEditorSectionUp" : ".sidebarEditorSectionDown");
        (again.prop("disabled") ? section.find(up ? ".sidebarEditorSectionDown" : ".sidebarEditorSectionUp") : again).focus();
    }).on("click", ".sidebarEditorSectionFold", function () {
        var section = $(this).closest(".sidebarEditorSection");
        if (section.hasClass("sidebarEditorFolded")) openSection(section);
        else foldSection(section, true);
    }).on("click", ".sidebarEditorGroupToggle", function () {
        $(this).attr("aria-expanded", $(this).closest(".sidebarEditorGroup").toggleClass("sidebarEditorFolded").hasClass("sidebarEditorFolded") ? "false" : "true");
    }).on("click", ".sidebarEditorSectionCollapse", function () {
        $(this).attr("aria-pressed", $(this).attr("aria-pressed") === "true" ? "false" : "true");
    }).on("click", ".sidebarEditorSectionRemove", function () {
        //Its links join the section above (or below, for the first): removing a heading loses nothing
        var section = $(this).closest(".sidebarEditorSection");
        var above = section.prev(".sidebarEditorSection");
        if (above.length > 0) above.find(".sidebarEditorItems").append(section.find(".sidebarEditorItem"));
        else section.next(".sidebarEditorSection").find(".sidebarEditorItems").prepend(section.find(".sidebarEditorItem"));
        section.remove();
        refresh();
        $("#sidebarEditorAddSection").focus();
    });
})();
