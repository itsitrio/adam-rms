<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

//Only what was sent is changed, so the settings page and the generate PDF form can each save their own part
$settings = documentSettingsFromInput(documentSettingsStored(), $_POST);
if (!is_array($settings)) finish(false, ["code" => "PARAM-ERROR", "message" => $settings]);

//The tick boxes to start with when generating one type of document
if (isset($_POST['defaultsType'])) {
    $settings['defaults'] = documentDefaultsFromInput($settings['defaults'], $_POST);
    if ($settings['defaults'] === false) finish(false, ["code" => "PARAM-ERROR", "message" => "Document type not recognised"]);
}

$DBLIB->where("instances_id", $AUTH->data['instance']["instances_id"]);
$result = $DBLIB->update("instances", ["instances_config_documents" => json_encode($settings)]);
if (!$result) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not update document settings"]);

$bCMS->auditLog("EDIT-INSTANCE-DOCUMENTS", "instances", json_encode($settings), $AUTH->data['users_userid'], null, null, $AUTH->data['instance']["instances_id"]);
finish(true);

/** @OA\Post(
 *     path="/instances/editInstanceDocuments.php", 
 *     summary="Edit Document Settings", 
 *     description="Edit a business's settings for generated documents (quotes, invoices, delivery notes, change orders, call sheets and purchase orders). Only the parameters sent are changed.  
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
", 
 *     operationId="editInstanceDocuments", 
 *     tags={"instances"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="pageSize",
 *         in="query",
 *         description="A4 or LETTER",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="headerText",
 *         in="query",
 *         description="Text for the left of the page header, in place of the business's name",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="footerText",
 *         in="query",
 *         description="Text for the right of the page footer",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="firstPage",
 *         in="query",
 *         description="Whether the page header and footer are shown on the first page too",
 *         required="false", 
 *         @OA\Schema(
 *             type="boolean"), 
 *         ), 
 *     @OA\Parameter(name="showCrewNames", in="query", description="Whether quotes and invoices print the names of crew who are charged for, unless their entry says otherwise", required="false", @OA\Schema(type="boolean")),
 *     @OA\Parameter(name="showSupplierNames", in="query", description="Whether quotes and invoices print who supplies subrental and sales lines", required="false", @OA\Schema(type="boolean")),
 *     @OA\Parameter(
 *         name="startMuted",
 *         in="query",
 *         description="Whether new crew and finance lines start muted: true or false",
 *         required="false", 
 *         @OA\Schema(
 *             type="boolean"), 
 *         ), 
 *     @OA\Parameter(
 *         name="deliveryNoteFooter",
 *         in="query",
 *         description="Text for the end of a delivery note",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="poTerms",
 *         in="query",
 *         description="Terms and instructions for the end of every purchase order. changeOrderTerms and callSheetFooter are the same for change orders and call sheets. Also poSignature and poVendorSignature (the labels of lines for the business and the vendor to sign on, empty for none)",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="poEmailMessage",
 *         in="query",
 *         description="What the email that sends a purchase order says, with placeholders such as {number}. Also poEmailSubject and, for a request for a quote, poQuoteEmailSubject and poQuoteEmailMessage. Empty for the default",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="poConfirmLink",
 *         in="query",
 *         description="Whether that email has a link where the vendor can confirm the purchase order without logging in",
 *         required="false", 
 *         @OA\Schema(
 *             type="boolean"), 
 *         ), 
 *     @OA\Parameter(name="budgetAlertPercent", in="query", description="How far over its plan a project's cost can go before it is flagged, as a percentage. Also poDraftDays: how many days old a draft purchase order is before the dashboard counts it", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="account_laborCost", in="query", description="The account code for labor in the accounting export. One for each category: account_equipmentRevenue, account_salesRevenue, account_subrentalRevenue, account_laborRevenue, account_deposits, account_paymentsReceived, account_laborCost, account_subrentalCost, account_serviceCost, account_goodsCost, account_expenses, account_salesTax, account_shipping, account_vendorPayments, account_vendorCredits and account_vendorDiscounts", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="billToleranceAmount", in="query", description="How much more than what was received a vendor's bill can be before it is pointed out, as a decimal. Also billTolerancePercent: whichever is more counts", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="billsAutoApprove", in="query", description="Whether vendor bills that match what was ordered and received are approved automatically. Also billsNotOwnApproval (bills can't be approved by who entered them), billsBlockPaperwork (vendors with missing paperwork can't be paid) and poAutoClose (purchase orders close when they are received, billed and paid)", required="false", @OA\Schema(type="boolean")),
 *     @OA\Parameter(
 *         name="name_invoice",
 *         in="query",
 *         description="What invoices are called (also name_quote, name_deliveryNote, name_changeOrder and name_callSheet). Empty for the default",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="intro_invoice",
 *         in="query",
 *         description="Text for the start of an invoice (also intro_quote and intro_deliveryNote). cover_ (text for the cover page), signature_ (the label of a signature line at the end, empty for none) and reference_ (the reference to print, where {prefix} and {number} are the document's, {project} is the project's number and {version} the document's version) work the same way",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="layout",
 *         in="query",
 *         description="current, ruled, accent or soft",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="prefix_invoice",
 *         in="query",
 *         description="What is printed before the number of an invoice (also prefix_quote, prefix_deliveryNote, prefix_changeOrder, and prefix_poLabor, prefix_poSubrental, prefix_poService and prefix_poGoods for the types of purchase order), up to 20 characters. Can be empty",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="logoAlign",
 *         in="query",
 *         description="left, center or right. Also logoSize (small, medium or large), accentColour (#RRGGBB, or empty), dateFormat and timeFormat (PHP date formats from the lists the settings page offers, or empty to write them as the business's region does)",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="label_reference",
 *         in="query",
 *         description="Wording to use in place of Our Reference. Each label on the documents has one, listed on the settings page. Empty for the default",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="defaultsType",
 *         in="query",
 *         description="invoice, quote or deliveryNote - the type of document the defaults parameter is for",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="defaults",
 *         in="query",
 *         description="The options to tick by default when generating that type of document, as option name => true/false",
 *         required="false", 
 *         @OA\Schema(
 *             type="object"), 
 *         ), 
 *     @OA\Parameter(
 *         name="defaultsReset",
 *         in="query",
 *         description="Forget the defaults saved for that type of document first",
 *         required="false", 
 *         @OA\Schema(
 *             type="boolean"), 
 *         ), 
 *     @OA\Parameter(
 *         name="mailPaymentsTo",
 *         in="query",
 *         description="Where invoices say to mail payments: empty for nowhere, main for the business's main address, or the ID of one of its other addresses (see instances/addresses)",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
