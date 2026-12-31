/* The Quote Builder (project/project_builder.twig): which lens is open is kept in the address, so a reload or a link opens it again */
$(document).ready(function () {
    var lenses = $("#quoteBuilderLenses a");
    lenses.filter(function () { return location.hash !== "" && $(this).attr("href") === location.hash; }).tab("show");
    lenses.on("shown.bs.tab", function (event) {
        history.replaceState(null, "", event.target.hash);
    });
});
