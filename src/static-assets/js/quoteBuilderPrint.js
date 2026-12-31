/* Print or send, in the Quote Builder (project/project_builderPrint.twig) */
var pdfPreviewTimer;
/** Makes the document again with the options as they are now. invoiceGenerateOptions.twig calls it too */
function pdfPreviewRefresh() {
    clearTimeout(pdfPreviewTimer);
    pdfPreviewTimer = setTimeout(function () {
        var form = $("#pdfGenerate"), frame = $("#pdfPreviewFrame");
        //replace(), so that Back leaves the page rather than going through the previews
        if (frame.is(":visible")) frame[0].contentWindow.location.replace(form.attr("action") + "?" + form.serialize() + "&preview=1");
    }, 400);
}
$(document).ready(function () {
    var form = $("#pdfGenerate"), type = form.find('input[name="type"]').val(), generate = form.find('button[name="upload"]');

    /** The same revision can only be made again if it would say the same, which depends on whether it has the sub-projects too */
    function numbering(choose) {
        var select = $("#pdfNumberingSelect"), subProjects = form.find('input[name="subProjects"]').prop("checked") ? "1" : "0";
        if (!select.length) return;
        var same = select.attr("data-same") === "1" && subProjects === select.attr("data-same-subprojects");
        select.find('option[value="same"]').prop("disabled", !same);
        if (choose || (!same && select.val() !== "new")) select.val(same ? "same" : "revise");
    }
    /** Part of a quote can't have the quote's number */
    function oneGroup() {
        var part = !!$("#pdfOnlyGroup").val() && type === "quote";
        generate.prop("disabled", part);
        $("#pdfNumberingSelect").prop("disabled", part);
    }
    numbering(true);
    oneGroup();
    if (typeof pdfInvoiceReset === "function") pdfInvoiceReset(); //Closes what an invoice bills, and ticks its sections if there are several
    form.on("change", 'input[name="subProjects"]', function () { numbering(false); });
    $("#pdfOnlyGroup").change(oneGroup);
    form.on("change", 'input[type="checkbox"], select', pdfPreviewRefresh);
    pdfPreviewRefresh();
    //Without room for both, one button swaps the options for the preview. Most Android browsers can't show a PDF in a page
    $("#builderPrintPreview").toggleClass("d-none", navigator.pdfViewerEnabled === false).click(function () {
        var previewing = form.toggleClass("builderPrintPreviewing").hasClass("builderPrintPreviewing");
        $(this).text(previewing ? "Options" : "Preview").attr("aria-pressed", previewing ? "true" : "false");
        window.scrollTo(0, 0);
        if (previewing) pdfPreviewRefresh();
    });
    var resized;
    $(window).on("resize", function () { //The preview isn't made while there is no room to show it
        clearTimeout(resized);
        resized = setTimeout(function () { if ($("#pdfPreviewFrame").is(":visible") && $("#pdfPreviewFrame")[0].contentWindow.location.href === "about:blank") pdfPreviewRefresh(); }, 300);
    });
    form.submit(function (e) {
        //The document's tab closes itself when it's done, and then the numbers here are out of date
        if (e.originalEvent && e.originalEvent.submitter && e.originalEvent.submitter.name === "upload") $(window).one("focus", function () { location.reload(); });
    });

    /** The options that defaults are kept for: what's offered, and not what is chosen for one document only */
    function options() {
        var chosen = {};
        form.find('.builderPrintGroups input[type="checkbox"]:enabled').not('#pdfGroupOptions input, [name="subProjects"], [name="lockDueDate"]').each(function () { chosen[this.name] = this.checked; });
        return chosen;
    }
    $("#pdfSaveMyDefaults").click(function () {
        ajaxcall("projects/documentDefaults.php", { defaultsType: type, defaults: options() }, function () {
            $("#pdfSaveMyDefaults").text("Saved as my default");
            $("#pdfClearMyDefaults").addClass("d-block").removeClass("d-none");
        }, false);
    });
    $("#pdfClearMyDefaults").click(function () {
        ajaxcall("projects/documentDefaults.php", { defaultsType: type, defaultsReset: 1 }, function () { location.reload(); }, false);
    });
    $("#pdfSaveDefaults").click(function () {
        ajaxcall("instances/editInstanceDocuments.php", { defaultsType: type, defaults: options() }, function () { $("#pdfSaveDefaults").text("Saved as the default for everyone"); }, false);
    });

    //The call sheet's notes save themselves, and it can't be made until they have
    var notesTimer;
    $("#callSheetNotes:not([readonly])").on("input", function () {
        var buttons = form.find('button[type="submit"]').prop("disabled", true), notes = $(this).val();
        $("#callSheetNotesState").text("Saving...");
        clearTimeout(notesTimer);
        notesTimer = setTimeout(function () {
            ajaxcall("projects/changeCallSheetNotes.php", { projects_id: form.data("project"), projects_callSheetNotes: notes }, function () {
                if ($("#callSheetNotes").val() !== notes) return; //Typed more since, which is saved next
                $("#callSheetNotesState").text("Saved for this project's next call sheet.");
                buttons.prop("disabled", false);
                pdfPreviewRefresh();
            }, false);
        }, 600);
    });
});
