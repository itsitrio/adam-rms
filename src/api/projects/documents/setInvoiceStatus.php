<?php
/**
 * Marks an invoice as a draft or sent, or voids it
 */
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!is_string($_POST['status'] ?? null) or !isset($_POST['documents_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
if (!$AUTH->instancePermissionCheck($_POST['status'] === "void" ? "PROJECTS:PROJECT_PAYMENTS:DELETE" : "PROJECTS:PROJECT_PAYMENTS:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$invoice = invoiceById($_POST['documents_id']);
if (!$invoice) finish(false, ["code" => "PARAM-ERROR", "message" => "Invoice not found"]);
if ($invoice['documents_id'] != $_POST['documents_id']) finish(false, ["code" => "STATUS-ERROR", "message" => "There is a newer revision of this invoice"]);
$error = invoiceSetStatus($invoice, $_POST['status'], is_string($_POST['reason'] ?? null) ? $_POST['reason'] : "");
if ($error !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $error]);
finish(true);

/** @OA\Post(
 *     path="/projects/documents/setInvoiceStatus.php",
 *     summary="Set Invoice Status",
 *     description="Mark an invoice as a draft or sent, or void it. What a void invoice billed can be invoiced again, and what was paid on it becomes credit on the project. Voiding can't be undone
Requires Instance Permission PROJECTS:PROJECT_PAYMENTS:CREATE, or PROJECTS:PROJECT_PAYMENTS:DELETE to void it
",
 *     operationId="setProjectInvoiceStatus",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="documents_id", in="query", description="The newest revision of the invoice", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="status", in="query", description="draft, sent or void", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="reason", in="query", description="Why it is void, up to 1000 characters. Needed for void", required="false", @OA\Schema(type="string")),
 * )
 */
