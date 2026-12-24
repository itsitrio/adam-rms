<?php
require_once __DIR__ . '/../common/headSecure.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_GET['id'])) die($TWIG->render('404.twig', $PAGEDATA));
//The document settings page can preview a made-up project, which is only in the database until this page has been made
$isSample = $_GET['id'] === "sample";
if ($isSample) {
    if (!isset($_GET['preview']) or !$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));
    require_once __DIR__ . '/../common/libs/Documents/sampleDocuments.php';
    unset($_POST['id'], $_POST['formData']); //data.php would take these over the ID
    $_GET = array_replace($_GET, sampleOptions($_GET['type'] ?? ""), ["id" => sampleProject()]);
}
$QUOTE_OMIT_HIDDEN_ASSIGNMENTS = (!isset($_GET['type']) or $_GET['type'] != "deliveryNote"); //Hidden assignments are left off quotes and invoices, but delivery notes list everything
//Lines the project shows by their published name are, unless the document is asked for with what they really are
$QUOTE_PUBLISHED_NAMES = (!empty($_GET['publishedNames']) ? (!empty($_GET['mergePublishedNames']) ? "merge" : "show") : false);
require_once __DIR__ . '/../api/projects/data.php'; //Where most of the data comes from
if ($isSample) sampleProjectDocuments($PAGEDATA['project'], $PAGEDATA['FINANCIALS']);
require_once __DIR__ . '/../common/libs/bCMS/quoteLayout.php';

$PAGEDATA['GET'] = $_GET;
$PAGEDATA['GET']['generate'] = true;
//A link from before "addresses" was split into its own options for each contact detail prints them all, as it did
if (!empty($_GET['addresses']) and !array_intersect_key($_GET, array_flip(DOCUMENT_ADDRESS_OPTIONS))) $PAGEDATA['GET'] += array_fill_keys(DOCUMENT_ADDRESS_OPTIONS, "on");

$isQuote = $_GET['type'] == "quote";
$isDeliveryNote = $_GET['type'] == "deliveryNote";
$PAGEDATA['GET']['quote'] = $isQuote;
$PAGEDATA['GET']['deliveryNote'] = $isDeliveryNote;

$typeId = 20;
$PAGEDATA['documentType'] = "invoice";
$PAGEDATA['GET']['fileType'] = documentName('invoice', 'Invoice');

switch ($_GET['type']) {
    case 'quote':
        $typeId = 21;
        $PAGEDATA['documentType'] = "quote";
        $PAGEDATA['GET']['fileType'] = documentName('quote', 'Quotation');
        break;
    case 'deliveryNote':
        $typeId = 22;
        $PAGEDATA['documentType'] = "deliveryNote";
        $PAGEDATA['GET']['fileType'] = documentName('deliveryNote', 'Delivery Note');
        break;
    case 'changeOrder':
        //Nothing but prices, so only for those who can see them
        if (!$AUTH->instancePermissionCheck("PROJECTS:QUOTES:VIEW") or $PAGEDATA['project']['projectsTypes_config_finance'] != 1) die($TWIG->render('404.twig', $PAGEDATA));
        $typeId = CHANGE_ORDER_FILE_TYPE;
        $PAGEDATA['documentType'] = "changeOrder";
        $PAGEDATA['GET']['fileType'] = documentName('changeOrder', DOCUMENT_NAMES['changeOrder']);
        break;
    case 'callSheet':
        if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));
        $typeId = CALL_SHEET_FILE_TYPE;
        $PAGEDATA['documentType'] = "callSheet";
        $PAGEDATA['GET']['fileType'] = documentName('callSheet', DOCUMENT_NAMES['callSheet']);
        break;
    default:
        break;
}
//The type of the project decides which documents it has. Previewing settings that aren't saved yet shows the document whatever the project is
$typeProblem = projectTypeDocumentProblem($PAGEDATA['project']['features'], $PAGEDATA['documentType']);
if ($typeProblem !== null and !(isset($_GET['preview']) and count($_POST) > 0)) die($TWIG->render('project/pdfProblem.twig', ["message" => $typeProblem]));
if (!$PAGEDATA['project']['features']['subprojects']) unset($_GET['subProjects'], $PAGEDATA['GET']['subProjects']);
//Change orders and call sheets print one thing about the project, however many pages it has for itself
$isAboutProject = !in_array($PAGEDATA['documentType'], ["changeOrder", "callSheet"]);

$DBLIB->where("s3files_meta_type", $typeId);
$DBLIB->where("instances_id",$AUTH->data['instance']['instances_id']);
$DBLIB->where("s3files_meta_subType",$_GET['id']);
$count = $DBLIB->getValue ("s3files", "count(*)");
if ($count) $fileNumber = ($count+1);
else $fileNumber = 1;
$PAGEDATA['fileNumber'] = $fileNumber;

//Sub-projects are printed after the project, with a summary of them all at the front
$PAGEDATA['CHILDREN'] = [];
if ($isAboutProject and isset($_GET['subProjects']) and $_GET['subProjects'] and count($PAGEDATA['project']['subProjects']) > 0) {
    $PAGEDATA['CHILDREN'] = subProjectsWithFinancials($PAGEDATA['project']['subProjects']);
    $PAGEDATA['SUMMARY'] = projectsSummary(array_merge([["project" => $PAGEDATA['project'], "FINANCIALS" => $PAGEDATA['FINANCIALS']]], $PAGEDATA['CHILDREN']));
}

if ($PAGEDATA['USERDATA']['instance']['instances_logo'] and $PAGEDATA['GET']['instancelogo']) {
    $PAGEDATA['INSTANCELOGO'] = $bCMS->s3DataUri($PAGEDATA['USERDATA']['instance']['instances_logo']);
} else $PAGEDATA['INSTANCELOGO'] = false;

$PAGEDATA['DOCUMENTS'] = documentSettings();
//A preview is shown in the page rather than downloaded or stored. The settings page previews settings before
//they are saved by posting them - they change nothing, and go through the same checks as saving them does
$PAGEDATA['PREVIEW'] = isset($_GET['preview']);
if ($PAGEDATA['PREVIEW'] and count($_POST) > 0) {
    $previewSettings = documentSettingsFromInput(documentSettingsStored(), $_POST);
    //Saving these would be refused, so say why rather than show the saved ones as if they were these
    if (!is_array($previewSettings)) die($TWIG->render('project/pdfProblem.twig', ["message" => $previewSettings]));
    $PAGEDATA['DOCUMENTS'] = documentSettingsForDisplay($previewSettings);
    foreach (DOCUMENT_NAMES as $type => $name) {
        if ($type == $PAGEDATA['documentType']) $PAGEDATA['GET']['fileType'] = $previewSettings['names'][$type] !== "" ? $previewSettings['names'][$type] : $name;
    }
}

//Like purchase orders, change orders and call sheets have no Current layout, so they are printed as Ruled
if (!$isAboutProject and $PAGEDATA['DOCUMENTS']['layout'] == "current") $PAGEDATA['DOCUMENTS']['layout'] = "ruled";

//What a quote or change order says, which is kept with its number, and which number it gets: a revision of the last one,
//the same revision again if it would say the same, or for a quote a new number
$cantMake = function ($message) use ($TWIG) { die($TWIG->render('project/pdfProblem.twig', ["message" => $message])); };
$snapshot = null;
$revise = true;
$sameRevision = null;
$invoice = null;
$PAGEDATA['INVOICE'] = null;
if ($PAGEDATA['documentType'] == "quote") {
    $snapshot = documentSnapshot($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], $PAGEDATA['CHILDREN'], ["type" => "quote", "subProjects" => !empty($_GET['subProjects']), "options" => array_values(array_filter(DOCUMENT_OPTIONS, fn($option) => !empty($_GET[$option]))), "publishedNames" => $QUOTE_PUBLISHED_NAMES !== false]);
    if (($_GET['numbering'] ?? "") === "new") $revise = false;
    elseif (($_GET['numbering'] ?? "") === "same" and empty($_GET['draft'])) {
        $sameRevision = projectContract((int) $PAGEDATA['project']['projects_id'])['latest'];
        $problem = quoteRemakeProblem($sameRevision, $snapshot);
        if ($problem !== null) $cantMake($problem);
    }
} elseif ($PAGEDATA['documentType'] == "changeOrder") {
    $contract = projectContract((int) $PAGEDATA['project']['projects_id']);
    $snapshot = changeOrderDraft($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], $contract, $PAGEDATA['PREVIEW'] and count($_POST) > 0);
    if (is_string($snapshot)) $cantMake($snapshot);
    $PAGEDATA['CHANGEORDER'] = $snapshot;
    $PAGEDATA['CHANGEORDER']['changes'] = documentChangesForDisplay($snapshot['changes'], true, $PAGEDATA['DOCUMENTS']['labels']['otherAdjustments']);
    $revise = $contract['open'] ? (int) $contract['open']['documents_number'] : false;
} elseif ($PAGEDATA['documentType'] == "invoice" and $PAGEDATA['project']['projectsTypes_config_finance'] == 1 and ($isSample or ($CONFIG['FILES_ENABLED'] == "Enabled" and $AUTH->data['instance']['instances_storageEnabled'] == 1))) {
    //What it bills and which number it gets. Where files aren't stored there are no other invoices to take into account, but for the sample's
    $previewingSettings = ($PAGEDATA['PREVIEW'] and count($_POST) > 0);
    $invoice = invoiceDraft($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], $PAGEDATA['CHILDREN'], $_GET, ["subProjects" => !empty($_GET['subProjects']), "options" => array_values(array_filter(DOCUMENT_OPTIONS, fn($option) => !empty($_GET[$option]))), "publishedNames" => $QUOTE_PUBLISHED_NAMES !== false]);
    if (is_string($invoice)) {
        if (!$previewingSettings) $cantMake($invoice);
        $invoice = null; //The settings can be previewed whatever has been invoiced
    } else {
        $snapshot = $invoice['snapshot'];
        $revise = $invoice['revise'];
        $sameRevision = $invoice['same'];
        $PAGEDATA['INVOICE'] = $invoice['print'];
        //One that only bills some of the project lists what it bills in place of the project's own lines
        if ($PAGEDATA['INVOICE'] and $PAGEDATA['INVOICE']['table']) {
            $PAGEDATA['GET'] = array_replace($PAGEDATA['GET'], array_fill_keys(["assets", "subHires", "sales", "staff", "finance", "rateBreakdown", "totalmass", "totalvalue"], false));
            $PAGEDATA['CHILDREN'] = [];
        } elseif ($PAGEDATA['INVOICE'] and !$PAGEDATA['INVOICE']['plain']) $PAGEDATA['GET']['finance'] = false;
    }
} elseif ($PAGEDATA['documentType'] == "callSheet") {
    require_once __DIR__ . '/../common/libs/Documents/callSheet.php';
    $PAGEDATA['CALLSHEET'] = callSheet($PAGEDATA['project'], $_GET);
}

//The staff and supplier lines as this document prints them, and which are under the project's own headings, for the project and each sub-project
$PAGEDATA['FINANCIALS'] = quoteDocumentFinancials($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], $PAGEDATA['documentType'], $PAGEDATA['GET'], $PAGEDATA['DOCUMENTS']);
foreach ($PAGEDATA['CHILDREN'] as $key => $child) $PAGEDATA['CHILDREN'][$key]['FINANCIALS'] = quoteDocumentFinancials($child['project'], $child['FINANCIALS'], $PAGEDATA['documentType'], $PAGEDATA['GET'], $PAGEDATA['DOCUMENTS']);

//The document's number. Only a document that will be stored (pdf.twig decides the same way) takes one; a preview shows the
//number it would take, a draft says it is one, and where files aren't stored documents have no numbers
$PAGEDATA['STOREDOCUMENT'] = (!$PAGEDATA['PREVIEW'] and empty($_GET['draft']) and $CONFIG['FILES_ENABLED'] == "Enabled" and $AUTH->data['instance']['instances_storageEnabled'] == 1);
$PAGEDATA['DOCUMENTNUMBER'] = null;
$PAGEDATA['SNAPSHOTHASH'] = "";
if ($PAGEDATA['documentType'] == "callSheet") $PAGEDATA['DOCUMENTNUMBER'] = null; //They aren't numbered: a crew only wants the latest, so each has the version of its file
elseif ($sameRevision) $PAGEDATA['DOCUMENTNUMBER'] = $sameRevision;
elseif ($PAGEDATA['STOREDOCUMENT']) {
    $PAGEDATA['DOCUMENTNUMBER'] = DocumentNumbers::take($PAGEDATA['documentType'], $PAGEDATA['project']['projects_id'], false, $revise);
    if ($invoice) $PAGEDATA['SNAPSHOTHASH'] = invoiceSave((int) $PAGEDATA['DOCUMENTNUMBER']['documents_id'], $snapshot, $invoice['columns']);
    elseif ($snapshot) $PAGEDATA['SNAPSHOTHASH'] = documentSnapshotSave((int) $PAGEDATA['DOCUMENTNUMBER']['documents_id'], array_diff_key($snapshot, ["basedOn" => true]), $snapshot['basedOn'] ?? null);
} elseif ($PAGEDATA['PREVIEW']) $PAGEDATA['DOCUMENTNUMBER'] = DocumentNumbers::preview($PAGEDATA['documentType'], $PAGEDATA['project']['projects_id'], $PAGEDATA['DOCUMENTS'], $revise);
elseif (!empty($_GET['draft'])) $PAGEDATA['DOCUMENTNUMBER'] = ["documents_prefix" => DocumentNumbers::prefix($PAGEDATA['documentType']), "documents_number" => "DRAFT", "documents_revision" => 1];
$PAGEDATA['DOCUMENTNUMBERPRINTED'] = DocumentNumbers::printed($PAGEDATA['DOCUMENTNUMBER']);
if ($sameRevision) $PAGEDATA['SNAPSHOTHASH'] = documentSnapshotHash((int) $sameRevision['documents_id']);
$PAGEDATA['SAMEREVISION'] = $sameRevision !== null;
$PAGEDATA['SUPERSEDES'] = ($PAGEDATA['documentType'] == "changeOrder" or ($PAGEDATA['documentType'] == "quote" and !empty($_GET['revisionNote']))) ? documentSupersedes($PAGEDATA['DOCUMENTNUMBER'] ?? ["documents_revision" => 1], $PAGEDATA['documentType'], (int) $PAGEDATA['project']['projects_id'], $PAGEDATA['DOCUMENTS']) : "";

if ($isSample) $PAGEDATA['project']['projects_id'] = "####"; //Its number, as it is printed. Nothing after this looks it up

//Which of the business's addresses the document prints as ours: the one chosen when generating it ("main" or one of the
//business's other addresses), otherwise the project's. A project whose address has since been removed uses the main one
$chosenAddress = $_GET['businessAddress'] ?? "";
if ($chosenAddress === "main") $ourAddress = null;
elseif ($chosenAddress !== "") {
    $ourAddress = businessAddress($chosenAddress);
    if (!$ourAddress) die($TWIG->render('404.twig', $PAGEDATA));
} else $ourAddress = businessAddress($PAGEDATA['project']['instancesAddresses_id']);
$PAGEDATA['OURDETAILS'] = documentOurDetails($ourAddress);
//Where an invoice says to mail payments, if the business has chosen somewhere that it still has
$PAGEDATA['MAILPAYMENTSTO'] = null;
if ($PAGEDATA['documentType'] == "invoice" and $PAGEDATA['DOCUMENTS']['mailPaymentsTo'] === "main") $PAGEDATA['MAILPAYMENTSTO'] = documentOurDetails();
elseif ($PAGEDATA['documentType'] == "invoice" and $PAGEDATA['DOCUMENTS']['mailPaymentsTo'] !== "") {
    $mailTo = businessAddress($PAGEDATA['DOCUMENTS']['mailPaymentsTo']);
    if ($mailTo) $PAGEDATA['MAILPAYMENTSTO'] = documentOurDetails($mailTo);
}

//The business's own text for the cover page and the start of the document, with its formatting and placeholders
$PAGEDATA['documentPlaceholders'] = [
    "{project}" => $PAGEDATA['project']['projects_name'], "{client}" => $PAGEDATA['project']['features']['client'] ? (string) ($PAGEDATA['project']['clients_name'] ?? "") : "",
    "{business}" => $AUTH->data['instance']['instances_name'], "{manager}" => (string) ($PAGEDATA['project']['projects_manager_name'] ?? ""),
    "{managerEmail}" => (string) ($PAGEDATA['project']['projects_manager_email'] ?? ""), "{document}" => $PAGEDATA['GET']['fileType'],
    "{date}" => date($PAGEDATA['DOCUMENTS']['dateFormat']), "{number}" => (string) $PAGEDATA['project']['projects_id'],
    "{reference}" => documentReference($PAGEDATA['DOCUMENTS'], $PAGEDATA['documentType'], $PAGEDATA['project']['projects_id'], $fileNumber, $PAGEDATA['DOCUMENTNUMBER']),
    "{documentNumber}" => $PAGEDATA['DOCUMENTNUMBERPRINTED'], //{number} was the project's number before documents had their own
];
foreach (["cover" => "COVERTEXT", "intro" => "INTROTEXT"] as $setting => $key) {
    $PAGEDATA[$key] = documentFormattedText($PAGEDATA['DOCUMENTS'][$setting][$PAGEDATA['documentType']], $PAGEDATA['documentPlaceholders'], $PAGEDATA['DOCUMENTS']['contentWidth'], $PAGEDATA['DOCUMENTS']['accentColour'] ?: "#000000");
}
//The footer for this type of document, formatted the same way. The quote and invoice footers are stored as cleaned HTML
$footer = $PAGEDATA['DOCUMENTS']['deliveryNoteFooter'];
if ($PAGEDATA['documentType'] == "quote") $footer = html_entity_decode(strip_tags((string) $AUTH->data['instance']['instances_quoteTerms']), ENT_QUOTES | ENT_HTML5);
elseif ($PAGEDATA['documentType'] == "changeOrder") $footer = $PAGEDATA['DOCUMENTS']['changeOrderTerms'];
elseif ($PAGEDATA['documentType'] == "callSheet") $footer = $PAGEDATA['DOCUMENTS']['callSheetFooter'];
elseif ($PAGEDATA['documentType'] == "invoice") $footer = html_entity_decode(strip_tags(str_replace(["</p>", "<br/>"], "\n", (string) $AUTH->data['instance']['instances_termsAndPayment'])), ENT_QUOTES | ENT_HTML5);
$PAGEDATA['FOOTERTEXT'] = documentFormattedText(trim($footer), $PAGEDATA['documentPlaceholders'], $PAGEDATA['DOCUMENTS']['contentWidth'] - 10, $PAGEDATA['DOCUMENTS']['accentColour'] ?: "#000000");

//When an invoice was issued and is due: the dates locked in with the project if it has them, otherwise today and the date worked out from the project's dates
$PAGEDATA['INVOICEDATES'] = null;
//Generating the PDF can lock the dates in, for those allowed to - a draft or a preview never does
if ($PAGEDATA['documentType'] == "invoice" and !empty($_GET['upload']) and !empty($_GET['lockDueDate']) and !$PAGEDATA['PREVIEW'] and ($PAGEDATA['INVOICE']['kind'] ?? "full") == "full" and $AUTH->instancePermissionCheck("PROJECTS:EDIT:PAYMENT_COLLECTION")) {
    $locked = projectLockInvoiceDueDate($PAGEDATA['project']);
    if (is_array($locked)) $PAGEDATA['project'] = array_merge($PAGEDATA['project'], ["projects_invoiceIssueDate" => $locked['issueDate'], "projects_invoiceDueDate" => $locked['dueDate']]);
}
if ($PAGEDATA['documentType'] == "invoice" and !empty($PAGEDATA['GET']['dueDate'])) {
    $invoiceProject = $PAGEDATA['project'];
    $dueDate = projectPaymentDueDate($invoiceProject, $AUTH->data['instance']['instances_config_paymentDueDays']);
    if ($PAGEDATA['INVOICE'] and !$PAGEDATA['INVOICE']['plain']) $PAGEDATA['INVOICEDATES'] = ["issue" => $PAGEDATA['INVOICE']['issueDate'], "due" => $PAGEDATA['INVOICE']['dueDate'], "locked" => false];
    elseif ($dueDate !== null) $PAGEDATA['INVOICEDATES'] = ["issue" => !empty($invoiceProject['projects_invoiceDueDate']) ? $invoiceProject['projects_invoiceIssueDate'] : date("Y-m-d"), "due" => $dueDate, "locked" => !empty($invoiceProject['projects_invoiceDueDate'])];
}

//Only now that everything is worked out, as the dates and shipping that a project's type doesn't include aren't printed but can still count
$PAGEDATA['project'] = projectTypeForPrinting($PAGEDATA['project']);
foreach ($PAGEDATA['CHILDREN'] as $key => $child) $PAGEDATA['CHILDREN'][$key]['project'] = projectTypeForPrinting($child['project']);
if ($PAGEDATA['documentType'] == "changeOrder" and !$PAGEDATA['project']['features']['delivery']) $PAGEDATA['CHANGEORDER']['dates'] = array_values(array_filter($PAGEDATA['CHANGEORDER']['dates'], fn($change) => !in_array($change['date'], ["deliver", "collect"])));

echo $TWIG->render('project/pdf.twig', $PAGEDATA);
if ($isSample) $DBLIB->rollback();