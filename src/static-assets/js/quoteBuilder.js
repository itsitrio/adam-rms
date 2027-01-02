/* The Quote Builder (project/project_builder.twig): which lens is open is kept in the address, so a reload or a link opens it again */
$(document).ready(function () {
    var lenses = $("#quoteBuilderLenses a");
    lenses.filter(function () { return location.hash !== "" && $(this).attr("href") === location.hash; }).tab("show");
    //The Gear and Crew lenses load the page again after a change, but the Quote lens only draws itself again, which leaves them as they were
    var quoteChanged = false;
    $(document).on("quoteBuilder:changed", function () { quoteChanged = true; });
    lenses.on("shown.bs.tab", function (event) {
        history.replaceState(null, "", event.target.hash);
        if (quoteChanged && event.target.hash !== "#quote") location.reload();
    });
});
