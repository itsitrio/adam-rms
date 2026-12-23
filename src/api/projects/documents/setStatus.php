<?php
/**
 * Marks a quote or change order as accepted by the client or takes that back, or a change order as a draft, sent or declined
 */
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['documents_id']) or !is_string($_POST['status'] ?? null)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$document = contractDocumentById($_POST['documents_id']);
if (!$document) finish(false, ["code" => "PARAM-ERROR", "message" => "Document not found"]);
$acceptance = [];
foreach (["date", "name", "note"] as $field) $acceptance[$field] = is_string($_POST[$field] ?? null) ? $_POST[$field] : "";
$error = contractSetStatus($document, $_POST['status'], $acceptance);
if ($error !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $error]);
finish(true);

/** @OA\Post(
 *     path="/projects/documents/setStatus.php",
 *     summary="Set Quote or Change Order Status",
 *     description="Mark a quote or change order as accepted by the client, or take that back, or mark a change order as a draft, sent or declined. The quote accepted last, and the change orders accepted on it, are the project's contract
Requires Instance Permission PROJECTS:PROJECT_PAYMENTS:CREATE
",
 *     operationId="setProjectDocumentStatus",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="documents_id", in="query", description="The quote or change order", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="status", in="query", description="accepted. For a quote, empty to take its acceptance back. For a change order, draft, sent or declined", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="date", in="query", description="When it was accepted, as YYYY-MM-DD. Needed for accepted", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="name", in="query", description="Who accepted it, up to 200 characters. Needed for accepted", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="note", in="query", description="Up to 1000 characters", required="false", @OA\Schema(type="string")),
 * )
 */
