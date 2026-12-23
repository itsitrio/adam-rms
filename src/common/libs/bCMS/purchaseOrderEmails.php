<?php
require_once __DIR__ . '/purchaseOrders.php';
require_once __DIR__ . '/../Email/EmailHandler.php';

use Money\Currency;
use Money\Money;

/**
 * Emailing a purchase order to whoever it is for, with its PDF, and the page where they can confirm it
 * (src/public/purchaseOrder.php), which a business has to turn on in its document settings.
 *
 * The link to that page has a random token, of which only a hash is kept, with the email it was in. It stops working
 * when it expires, when the purchase order is revised or cancelled, or when the business turns the page off.
 *
 * As with purchaseOrders.php, these do not check permissions.
 */

const PURCHASE_ORDER_LINK_DAYS = 60; //How long the link to confirm a purchase order works for
const PURCHASE_ORDER_EMAIL_ADDRESSES = 20; //The most addresses one email can go to
const PURCHASE_ORDER_PDF_BYTES = 10485760; //The largest PDF that is attached. Many mail servers refuse more than this
const PURCHASE_ORDER_VENDOR_NOTES_PER_HOUR = 5; //How many times the vendor can ask for a change in an hour

/** What a purchase order can be sent as: "order", "quote" (a request for one), or null if it can't be sent as it is */
function purchaseOrderSendableAs(array $purchaseOrder): ?string
{
    if ($purchaseOrder['purchaseOrders_status'] == "quoteRequested") return "quote";
    return $purchaseOrder['status']['issued'] ? "order" : null;
}

/** The address replies go to, as [address, name]: whoever sends it or, if they have no email address, its account manager or the business */
function purchaseOrderReplyTo(array $purchaseOrder): ?array
{
    global $AUTH;
    foreach ([
        [$AUTH->data['users_email'], trim($AUTH->data['users_name1'] . " " . $AUTH->data['users_name2'])],
        [$purchaseOrder['accountManagerEmail'], $purchaseOrder['accountManagerName']],
        [$AUTH->data['instance']['instances_email'], $AUTH->data['instance']['instances_name']],
    ] as $reply) if (filter_var((string) $reply[0], FILTER_VALIDATE_EMAIL)) return $reply;
    return null;
}

/**
 * One of the business's email templates with its placeholders swapped for the purchase order's details. A line that has
 * placeholders, all of which are empty, is left out.
 */
function purchaseOrderEmailText(string $template, array $values): string
{
    $lines = [];
    foreach (explode("\n", str_replace("\r", "", $template)) as $line) {
        $used = array_filter(array_keys($values), fn($placeholder) => str_contains($line, $placeholder));
        if (count($used) > 0 and implode("", array_intersect_key($values, array_flip($used))) === "") continue;
        $lines[] = rtrim(strtr($line, $values));
    }
    return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));
}

/** What the email about a purchase order says before anyone changes it: ["to", "subject", "message"] */
function purchaseOrderEmailDraft(array $purchaseOrder): array
{
    global $AUTH;
    $settings = documentSettings();
    $instance = $AUTH->data['instance'];
    $quote = $purchaseOrder['purchaseOrders_status'] == "quoteRequested";
    $totals = purchaseOrderTotalsFor($purchaseOrder, purchaseOrderLines($purchaseOrder['purchaseOrders_id']));
    $values = [
        "{number}" => $purchaseOrder['numberPrinted'], "{documentNumber}" => $purchaseOrder['numberPrinted'],
        "{document}" => $quote ? "Request for Quote" : $purchaseOrder['type']['title'],
        "{vendor}" => (string) $purchaseOrder['purchaseOrders_payeeName'],
        "{contact}" => (string) ($purchaseOrder['purchaseOrders_payeeContact'] ?: $purchaseOrder['purchaseOrders_payeeName']),
        "{project}" => (string) $purchaseOrder['projects_name'],
        "{total}" => $GLOBALS['TWIG']->getFilter('money')->getCallable()(new Money($totals['total'], new Currency($instance['instances_config_currency']))),
        "{requiredBy}" => $purchaseOrder['purchaseOrders_requiredDate'] ? date($settings['dateFormat'], strtotime($purchaseOrder['purchaseOrders_requiredDate'])) : "",
        "{date}" => date($settings['dateFormat']),
        "{business}" => (string) $instance['instances_name'],
        "{sender}" => trim($AUTH->data['users_name1'] . " " . $AUTH->data['users_name2']),
        "{manager}" => (string) $purchaseOrder['accountManagerName'], "{managerEmail}" => (string) $purchaseOrder['accountManagerEmail'],
    ];
    $kind = $quote ? "poQuoteEmail" : "poEmail";
    return [
        "to" => (string) $purchaseOrder['purchaseOrders_payeeEmail'],
        "subject" => mb_substr(trim(preg_replace('/\s+/', " ", purchaseOrderEmailText($settings[$kind . 'Subject'] ?: DOCUMENT_EMAIL_DEFAULTS[$kind . 'Subject'], $values))), 0, 200),
        "message" => purchaseOrderEmailText($settings[$kind . 'Message'] ?: DOCUMENT_EMAIL_DEFAULTS[$kind . 'Message'], $values),
    ];
}

/**
 * What the purchase order's page needs to offer sending it, or null if it can't be sent or issued as it is. "unavailable"
 * says why emails can't be sent from this server, if they can't.
 */
function purchaseOrderSendDialog(array $purchaseOrder): ?array
{
    $as = purchaseOrderSendableAs($purchaseOrder);
    $issueFirst = ($as === null and $purchaseOrder['status']['editable'] and in_array("issued", purchaseOrderNextStatuses($purchaseOrder), true));
    if ($as === null and !$issueFirst) return null;
    return [
        "unavailable" => EmailHandler::unavailable(),
        "label" => $issueFirst ? "Issue and send" : ($as == "quote" ? "Send request for quote" : "Send"),
        "issueFirst" => $issueFirst,
        "draft" => purchaseOrderEmailDraft($purchaseOrder),
        "replyTo" => purchaseOrderReplyTo($purchaseOrder)[0] ?? null,
        "confirmLink" => (documentSettingsStored()['poConfirmLink'] and ($issueFirst or $purchaseOrder['purchaseOrders_status'] == "issued")),
    ];
}

/** The addresses in what someone typed, separated by commas, semicolons or new lines, or what's wrong with them */
function purchaseOrderAddresses($typed)
{
    if (!is_string($typed)) return [];
    $addresses = [];
    foreach (preg_split('/[,;\r\n]+/', $typed) as $address) {
        $address = trim($address);
        if ($address === "") continue;
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) return "\"" . mb_substr($address, 0, 100) . "\" isn't an email address";
        $addresses[strtolower($address)] = $address;
    }
    return array_values($addresses);
}

/**
 * The stored PDF of a purchase order as it is now: its s3files row, or null if there isn't one or something has been
 * changed since it was made.
 */
function purchaseOrderStoredPdf(array $purchaseOrder): ?array
{
    global $DBLIB, $AUTH;
    if (!$purchaseOrder['s3files_id']) return null;
    $latest = fn($actions) => intval($DBLIB->rawQueryOne("SELECT MAX(auditLog_id) AS latest FROM auditLog WHERE auditLog_actionTable = 'purchaseOrders' AND auditLog_targetID = ? AND " . $actions[0], array_merge([$purchaseOrder['purchaseOrders_id']], array_slice($actions, 1)))['latest'] ?? 0);
    if ($latest(["auditLog_actionType = 'PDF' AND auditLog_actionData = ?", "Generated " . $purchaseOrder['numberPrinted']]) < $latest(["auditLog_actionType IN ('EDIT', 'REVISION', 'STATUS')"])) return null;
    $DBLIB->where("s3files_id", $purchaseOrder['s3files_id']);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("s3files_meta_type", PURCHASE_ORDER_FILE_TYPE);
    $DBLIB->where("s3files_meta_physicallyStored", 1);
    $DBLIB->where("(s3files_meta_deleteOn IS NULL OR s3files_meta_deleteOn >= NOW())");
    return $DBLIB->getOne("s3files") ?: null;
}

/** Why an uploaded file (from $_FILES) can't be sent as a PDF, or null if it can */
function purchaseOrderPdfProblem($upload): ?string
{
    if (!is_array($upload) or is_array($upload['error']) or $upload['error'] !== UPLOAD_ERR_OK) return "The PDF didn't upload. It may be too large for this server";
    if ($upload['size'] > PURCHASE_ORDER_PDF_BYTES) return "The PDF is too large to email. It can be up to 10MB";
    $data = (string) file_get_contents($upload['tmp_name']);
    if (!str_starts_with($data, "%PDF-") or !str_contains(substr($data, -1024), "%%EOF") or (new finfo(FILEINFO_MIME_TYPE))->buffer($data) !== "application/pdf") return "The file isn't a PDF";
    return null;
}

/**
 * Emails a purchase order, and notes it in its history.
 *
 * @param array $email "to", "cc" (lists of addresses), "subject" and "message" (plain text)
 * @param string $pdf the PDF's contents
 * @param int|null $fileId the PDF's s3files_id, if it is stored
 * @return string|null what's wrong, or null if it was sent
 */
function purchaseOrderSend(array $purchaseOrder, array $email, string $pdf, ?int $fileId): ?string
{
    global $DBLIB, $AUTH, $CONFIG, $CONFIGCLASS, $TWIG, $bCMS;
    $instance = $AUTH->data['instance'];
    //Only an issued purchase order can be confirmed, so the link would be no use on any other
    $token = (documentSettingsStored()['poConfirmLink'] and $purchaseOrder['purchaseOrders_status'] == "issued") ? bin2hex(random_bytes(32)) : null;
    $id = $DBLIB->insert("purchaseOrderEmails", [
        "purchaseOrders_id" => $purchaseOrder['purchaseOrders_id'],
        "documents_id" => $purchaseOrder['documents_id'],
        "users_userid" => $AUTH->data['users_userid'],
        "s3files_id" => $fileId,
        "purchaseOrderEmails_to" => implode(", ", $email['to']),
        "purchaseOrderEmails_cc" => count($email['cc']) > 0 ? implode(", ", $email['cc']) : null,
        "purchaseOrderEmails_subject" => $email['subject'],
        "purchaseOrderEmails_created" => date("Y-m-d H:i:s"),
        "purchaseOrderEmails_tokenHash" => $token === null ? null : hash("sha256", $token),
        "purchaseOrderEmails_tokenExpires" => $token === null ? null : date("Y-m-d H:i:s", strtotime("+" . PURCHASE_ORDER_LINK_DAYS . " days")),
    ]);
    if (!$id) return "The email couldn't be recorded, so it wasn't sent";

    $link = $token === null ? null : $CONFIG['ROOTURL'] . "/public/purchaseOrder.php?t=" . $token;
    $data = ["SUBJECT" => $email['subject'], "MESSAGE" => $email['message'], "BUSINESS" => $instance['instances_name'], "LINK" => $link, "LINKDAYS" => PURCHASE_ORDER_LINK_DAYS, "FOOTER" => $CONFIGCLASS->get('EMAILS_FOOTER')];
    $html = $TWIG->render('api/notifications/email/document_template.twig', $data);
    EmailHandler::$lastError = "";
    try {
        $sent = emailDeliver(["userData" => $AUTH->data], $email['subject'], $html, [
            "to" => $email['to'], "cc" => $email['cc'], "replyTo" => purchaseOrderReplyTo($purchaseOrder), "fromName" => $instance['instances_name'],
            "text" => $email['message'] . ($link ? "\n\nView and confirm this purchase order: " . $link : ""),
            "attachments" => [["name" => trim(preg_replace('/[^\w .()-]+/u', "-", $purchaseOrder['numberPrinted'] . " - " . $purchaseOrder['purchaseOrders_payeeName']), " -.") . ".pdf", "type" => "application/pdf", "data" => $pdf]],
            //The log is kept forever and server administrators can read it, so it doesn't have the link
            "logBody" => $link ? str_replace($token, "(removed)", $html) : $html,
        ]);
    } catch (Throwable $e) {
        $sent = false;
        EmailHandler::$lastError = $e->getMessage();
    }
    $DBLIB->where("purchaseOrderEmails_id", $id);
    if (!$sent) {
        $DBLIB->update("purchaseOrderEmails", ["purchaseOrderEmails_tokenHash" => null, "purchaseOrderEmails_tokenExpires" => null]);
        return "The email wasn't sent" . (EmailHandler::$lastError !== "" ? ": " . EmailHandler::$lastError : "");
    }
    $DBLIB->update("purchaseOrderEmails", ["purchaseOrderEmails_sent" => date("Y-m-d H:i:s")]);
    $bCMS->auditLog("SEND", "purchaseOrders", "Sent " . $purchaseOrder['numberPrinted'] . (purchaseOrderSendableAs($purchaseOrder) == "quote" ? " as a request for a quote" : "") . " to " . implode(", ", $email['to']) . (count($email['cc']) > 0 ? ", cc " . implode(", ", $email['cc']) : ""), $AUTH->data['users_userid'], null, null, $purchaseOrder['purchaseOrders_id']);
    return null;
}

/**
 * The last time each of these purchase orders was emailed, by the purchase order's id: its purchaseOrderEmails row, with
 * the revision's numberPrinted. Look the purchase orders up first, as this doesn't check whose they are.
 */
function purchaseOrdersLastSent(array $purchaseOrderIds): array
{
    global $DBLIB;
    if (count($purchaseOrderIds) == 0) return [];
    $DBLIB->where("purchaseOrderEmails.purchaseOrders_id", $purchaseOrderIds, "IN");
    $DBLIB->where("purchaseOrderEmails.purchaseOrderEmails_sent IS NOT NULL");
    $DBLIB->join("documents", "purchaseOrderEmails.documents_id=documents.documents_id", "LEFT");
    $DBLIB->orderBy("purchaseOrderEmails.purchaseOrderEmails_id", "ASC");
    $sent = [];
    foreach ($DBLIB->get("purchaseOrderEmails", null, ["purchaseOrderEmails.purchaseOrders_id", "purchaseOrderEmails.documents_id", "purchaseOrderEmails.purchaseOrderEmails_to", "purchaseOrderEmails.purchaseOrderEmails_sent", "documents.documents_prefix", "documents.documents_number", "documents.documents_revision"]) as $email) {
        $sent[$email['purchaseOrders_id']] = $email + ["numberPrinted" => DocumentNumbers::printed($email)];
    }
    return $sent;
}

/** The latest answer the vendor gave from the link in an email, for any revision, or null */
function purchaseOrderLastResponse(int $purchaseOrderId): ?array
{
    global $DBLIB;
    $DBLIB->where("purchaseOrderEmails.purchaseOrders_id", $purchaseOrderId);
    $DBLIB->where("purchaseOrderEmails.purchaseOrderEmails_responded IS NOT NULL");
    $DBLIB->join("documents", "purchaseOrderEmails.documents_id=documents.documents_id", "LEFT");
    $DBLIB->orderBy("purchaseOrderEmails.purchaseOrderEmails_responded", "DESC");
    $DBLIB->orderBy("purchaseOrderEmails.purchaseOrderEmails_id", "DESC");
    $email = $DBLIB->getOne("purchaseOrderEmails", ["purchaseOrderEmails.*", "documents.documents_prefix", "documents.documents_number", "documents.documents_revision"]);
    return $email ? $email + ["numberPrinted" => DocumentNumbers::printed($email)] : null;
}

/**
 * What the link in an email leads to: ["email" => its purchaseOrderEmails row, "instance" => the business,
 * "purchaseOrder" => ...], or null if the link doesn't work, whatever the reason.
 */
function purchaseOrderFromToken($token): ?array
{
    global $DBLIB;
    if (!is_string($token) or !preg_match('/^[0-9a-f]{64}$/D', $token)) return null;
    $DBLIB->where("purchaseOrderEmails_tokenHash", hash("sha256", $token));
    $DBLIB->where("purchaseOrderEmails_sent IS NOT NULL");
    $DBLIB->where("purchaseOrderEmails_tokenExpires", date("Y-m-d H:i:s"), ">");
    $email = $DBLIB->getOne("purchaseOrderEmails");
    if (!$email) return null;
    $DBLIB->where("purchaseOrders.purchaseOrders_id", $email['purchaseOrders_id']);
    $DBLIB->where("instances.instances_deleted", 0);
    $DBLIB->where("instances.instances_suspended", 0);
    $DBLIB->join("purchaseOrders", "purchaseOrders.instances_id=instances.instances_id", "INNER");
    $instance = $DBLIB->getOne("instances", ["instances.*"]);
    if (!$instance or !documentSettingsStored($instance)['poConfirmLink']) return null;
    $purchaseOrder = purchaseOrderById($email['purchaseOrders_id'], intval($instance['instances_id']));
    //Only the revision that was sent, and only while the business still stands by it
    if (!$purchaseOrder or $purchaseOrder['documents_id'] != $email['documents_id'] or !$purchaseOrder['status']['issued']) return null;
    return ["email" => $email, "instance" => $instance, "purchaseOrder" => $purchaseOrder];
}

/**
 * Keeps the vendor's answer from the page the link leads to: "confirmed" moves an issued purchase order to Confirmed,
 * and "declined" only notes what they said. Giving the same answer again changes nothing.
 *
 * @param array $link from purchaseOrderFromToken()
 * @return string|true|null what's wrong, true if the answer was kept, or null if it had been given already
 */
function purchaseOrderRespond(array $link, string $response, string $name, string $note, string $ip)
{
    global $DBLIB;
    ["email" => $email, "purchaseOrder" => $purchaseOrder] = $link;
    $id = intval($purchaseOrder['purchaseOrders_id']);
    $instanceId = intval($purchaseOrder['instances_id']);
    $said = $name . " (vendor, from " . $ip . ")" . ($note !== "" ? ": " . $note : "");
    if ($response == "confirmed") {
        $error = purchaseOrderSetStatus($id, "confirmed", "by " . $said, $instanceId, ["purchaseOrders_status" => "issued", "documents_id" => $email['documents_id']]);
        if ($error !== null) {
            //They may have pressed the button twice
            $now = purchaseOrderById($id, $instanceId);
            return ($now and $now['purchaseOrders_status'] == "confirmed" and $now['documents_id'] == $email['documents_id']) ? null : "This purchase order can't be confirmed any more. Please contact the sender.";
        }
        purchaseOrderKeepResponse($email, $response, $name, $note, $ip);
        return true;
    }
    return purchaseOrderTransaction($id, $instanceId, function ($purchaseOrder) use ($id, $email, $name, $note, $ip, $said) {
        global $DBLIB, $bCMS;
        if ($purchaseOrder['purchaseOrders_status'] != "issued" or $purchaseOrder['documents_id'] != $email['documents_id']) return "This purchase order has changed since you opened it. Please contact the sender.";
        $DBLIB->where("purchaseOrderEmails_id", $email['purchaseOrderEmails_id']);
        $last = $DBLIB->getOne("purchaseOrderEmails");
        if ($last['purchaseOrderEmails_response'] == "declined" and $last['purchaseOrderEmails_responseName'] === $name and (string) $last['purchaseOrderEmails_responseNote'] === $note) return null;
        $recent = $DBLIB->rawQueryOne("SELECT COUNT(*) AS answers FROM auditLog WHERE auditLog_actionTable = 'purchaseOrders' AND auditLog_targetID = ? AND auditLog_actionType = 'VENDOR' AND auditLog_timestamp > ?", [$id, date("Y-m-d H:i:s", strtotime("-1 hour"))])['answers'];
        if ($recent >= PURCHASE_ORDER_VENDOR_NOTES_PER_HOUR) return "You have sent several messages already. Please wait an hour, or contact the sender.";
        $bCMS->auditLog("VENDOR", "purchaseOrders", "Declined, or change requested, by " . $said, null, null, null, $id);
        purchaseOrderKeepResponse($email, "declined", $name, $note, $ip);
        return true;
    });
}
function purchaseOrderKeepResponse(array $email, string $response, string $name, string $note, string $ip): void
{
    global $DBLIB;
    $DBLIB->where("purchaseOrderEmails_id", $email['purchaseOrderEmails_id']);
    $DBLIB->update("purchaseOrderEmails", [
        "purchaseOrderEmails_response" => $response, "purchaseOrderEmails_responseName" => $name, "purchaseOrderEmails_responseNote" => $note === "" ? null : $note,
        "purchaseOrderEmails_responseIp" => $ip, "purchaseOrderEmails_responded" => date("Y-m-d H:i:s"),
    ]);
}

/** Who to tell about the vendor's answer: whoever sent the email or, if they have left the business, the account manager. Null if neither is in it */
function purchaseOrderResponseGoesTo(array $link): ?int
{
    global $DBLIB;
    foreach ([$link['email']['users_userid'], $link['purchaseOrder']['purchaseOrders_accountManager']] as $userId) {
        if (!$userId) continue;
        $DBLIB->where("userInstances.users_userid", $userId);
        $DBLIB->where("instancePositions.instances_id", $link['instance']['instances_id']);
        $DBLIB->where("userInstances.userInstances_deleted", 0);
        $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
        $DBLIB->where("users.users_deleted", 0);
        $DBLIB->where("users.users_suspended", 0);
        $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "INNER");
        $DBLIB->join("users", "userInstances.users_userid=users.users_userid", "INNER");
        if ($DBLIB->getOne("userInstances", ["userInstances.users_userid"])) return intval($userId);
    }
    return null;
}
