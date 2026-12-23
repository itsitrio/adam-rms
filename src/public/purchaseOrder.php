<?php
/**
 * Where a vendor confirms a purchase order, or asks for a change, from the link in the email it was sent with. Nobody
 * logs in: whoever has the link's token can see that one purchase order, so this gives the template only what the PDF
 * says, and answers every link that doesn't work in the same way. See purchaseOrderFromToken() for when one stops.
 */
require_once __DIR__ . '/../common/head.php';
require_once __DIR__ . '/../common/libs/bCMS/purchaseOrderEmails.php';

header("Cache-Control: no-store");
header("Referrer-Policy: no-referrer"); //The address is the key to the page, so it isn't given to anywhere it loads from
header("X-Robots-Tag: noindex, nofollow");
header("X-Frame-Options: DENY");
$AUTH->login = false; //Someone who happens to be logged in sees what the vendor sees

$token = $_GET['t'] ?? null;
$link = purchaseOrderFromToken($token);
if (!$link) {
    http_response_code(404);
    die($TWIG->render('public/purchaseOrder.twig', ["INSTANCE" => null]));
}
["instance" => $instance, "purchaseOrder" => $purchaseOrder, "email" => $email] = $link;
$GLOBALS['REGION_PUBLIC_BUSINESS'] = $instance; //Dates and numbers are written as this business writes them
$address = $CONFIG['ROOTURL'] . "/public/purchaseOrder.php?t=" . $token;

//The PDF that was attached to the email, while it is still kept
$file = null;
if ($email['s3files_id']) {
    $DBLIB->where("s3files_id", $email['s3files_id']);
    $DBLIB->where("instances_id", $instance['instances_id']);
    $DBLIB->where("s3files_meta_type", PURCHASE_ORDER_FILE_TYPE);
    $DBLIB->where("s3files_meta_subType", $purchaseOrder['purchaseOrders_id']);
    $DBLIB->where("s3files_meta_physicallyStored", 1);
    $DBLIB->where("(s3files_meta_deleteOn IS NULL OR s3files_meta_deleteOn >= NOW())");
    $file = $DBLIB->getOne("s3files");
}
if (isset($_GET['pdf'])) {
    $pdf = $file ? FileStorage::forFile($file)->get(FileStorage::key($file)) : false;
    if (!$pdf) {
        http_response_code(404);
        die($TWIG->render('public/purchaseOrder.twig', ["INSTANCE" => null]));
    }
    header("Content-Type: application/pdf");
    header("X-Content-Type-Options: nosniff");
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', "-", $purchaseOrder['numberPrinted']) . '.pdf"');
    die($pdf);
}

$error = null;
$typed = ["name" => "", "note" => ""];
$answer = $_POST['answer'] ?? null;
if ($_SERVER['REQUEST_METHOD'] === "POST" and in_array($answer, ["confirmed", "declined"], true)) {
    $typed['name'] = is_string($_POST['name'] ?? null) ? trim(preg_replace('/\s+/u', " ", $_POST['name']) ?? "") : "";
    $typed['note'] = is_string($_POST['note'] ?? null) ? trim(str_replace("\r", "", $_POST['note'])) : "";
    if ($typed['name'] === "" or !mb_check_encoding($typed['name'] . $typed['note'], "UTF-8")) $error = "Please enter your name.";
    elseif (mb_strlen($typed['name']) > 200 or mb_strlen($typed['note']) > 2000) $error = "That is too long. A name can be up to 200 characters and a note up to 2,000.";
    else {
        $ip = $_SERVER["HTTP_CF_CONNECTING_IP"] ?? trim(explode(",", $_SERVER["HTTP_X_FORWARDED_FOR"] ?? "")[0]);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) $ip = $_SERVER["REMOTE_ADDR"];
        $kept = purchaseOrderRespond($link, $answer, $typed['name'], $typed['note'], $ip);
        if (is_string($kept)) {
            $error = $kept;
            if (str_starts_with($kept, "You have sent")) http_response_code(429);
        } else {
            $tell = $kept === true ? purchaseOrderResponseGoesTo($link) : null;
            if ($tell) {
                //Not required until now, as it makes the response an API's. It has to be here, not in a function, for its globals
                require_once __DIR__ . '/../api/notifications/main.php';
                foreach (["Content-Type", "Access-Control-Allow-Origin", "Access-Control-Allow-Methods", "Access-Control-Allow-Headers"] as $header) header_remove($header);
                $did = $answer == "confirmed" ? "confirmed" : "declined, or asked for a change to,";
                try {
                    notify(50, $tell, $instance['instances_id'], $purchaseOrder['purchaseOrders_payeeName'] . ($answer == "confirmed" ? " confirmed " : " asked for a change to ") . $purchaseOrder['numberPrinted'],
                        "<p>" . htmlspecialchars($typed['name'] . " " . $did . " " . $purchaseOrder['numberPrinted'] . " for " . $purchaseOrder['purchaseOrders_payeeName'] . ".") . "</p>"
                        . ($typed['note'] !== "" ? "<p>" . nl2br(htmlspecialchars($typed['note'])) . "</p>" : "")
                        . '<p><a href="' . $CONFIG['ROOTURL'] . "/purchaseOrder.php?id=" . $purchaseOrder['purchaseOrders_id'] . '">Open the purchase order</a></p>');
                } catch (Throwable $e) {
                    error_log("AnthroRMS - Couldn't tell a user about a vendor's answer: " . $e->getMessage()); //The answer is kept either way
                }
            }
            header("Cache-Control: no-store");
            header("Location: " . $address, true, 303); //So reloading the page doesn't answer again
            exit;
        }
    }
}

$settings = documentSettings($instance);
if ($settings['layout'] == "current") $settings['layout'] = "ruled"; //As the PDF does
$lines = purchaseOrderLinesPrinted(purchaseOrderLines($purchaseOrder['purchaseOrders_id']));
echo $TWIG->render('public/purchaseOrder.twig', [
    "INSTANCE" => array_intersect_key($instance, array_flip(["instances_name", "instances_address", "instances_phone", "instances_email", "instances_website", "instances_logo", "instances_config_currency"])),
    "PO" => array_intersect_key($purchaseOrder, array_flip([
        "numberPrinted", "type", "purchaseOrders_type", "purchaseOrders_status", "status", "purchaseOrders_payeeName", "purchaseOrders_payeeContact", "purchaseOrders_payeeAddress", "purchaseOrders_payeePhone", "purchaseOrders_payeeEmail",
        "purchaseOrders_shipToName", "purchaseOrders_shipToAddress", "purchaseOrders_orderDate", "purchaseOrders_requiredDate", "purchaseOrders_terms", "purchaseOrders_vendorNotes", "purchaseOrders_taxRate",
        "accountManagerName", "accountManagerEmail", "enteredByName", "projects_name",
    ])),
    "LINES" => $lines,
    "TOTALS" => purchaseOrderTotalsFor($purchaseOrder, $lines),
    "DOCUMENTS" => $settings,
    "TERMSTEXT" => documentFormattedText($settings['poTerms'], [
        "{vendor}" => $purchaseOrder['purchaseOrders_payeeName'], "{project}" => (string) $purchaseOrder['projects_name'], "{business}" => $instance['instances_name'],
        "{manager}" => (string) $purchaseOrder['accountManagerName'], "{managerEmail}" => (string) $purchaseOrder['accountManagerEmail'], "{document}" => $purchaseOrder['type']['title'],
        "{date}" => date($settings['dateFormat']), "{documentNumber}" => $purchaseOrder['numberPrinted'],
    ]),
    "ADDRESS" => $address,
    "HASPDF" => (bool) $file,
    "ANSWER" => $email['purchaseOrderEmails_response'] ? ["response" => $email['purchaseOrderEmails_response'], "name" => $email['purchaseOrderEmails_responseName'], "note" => $email['purchaseOrderEmails_responseNote'], "when" => $email['purchaseOrderEmails_responded']] : null,
    "ERROR" => $error,
    "TYPED" => $typed,
]);
