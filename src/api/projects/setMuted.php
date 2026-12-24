<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrderSources.php';
use Money\Currency;

//Mute lines, which keeps them on the project but off the client's documents and totals, or put them back
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$sources = purchaseOrderSourcesFromPost();
if (!in_array($_POST['muted'] ?? null, ["0", "1"], true) or !isset($_POST['projects_id']) or !is_scalar($_POST['projects_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$muted = intval($_POST['muted']);
$projectId = intval($_POST['projects_id']);
if (!purchaseOrderCostAccess($projectId)['setPrice']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change what this project's client is charged"]);
$found = purchaseOrderSourcesOfProject($projectId, $sources);
if (is_string($found)) finish(false, ["code" => "PARAM-ERROR", "message" => $found]);
$ids = purchaseOrderSourceIds($sources);
if (!$muted) { //Muting is always allowed, but putting a line back charges for it again
    if (count($ids['crew']) > 0) projectTypeRefuse($projectId, "crew");
    if (count($ids['payment']) > 0) {
        $DBLIB->where("payments_id", $ids['payment'], "IN");
        foreach ($DBLIB->get("payments", null, ["DISTINCT payments_type"]) as $payment) projectTypeRefuse($projectId, PROJECT_TYPE_PAYMENTS[$payment['payments_type']] ?? "finance");
    }
}
if (count($ids['crew']) > 0 and !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change this project's crew"]);

if (!crewWeeksBegin()) finish(false, ["code" => "BUSY", "message" => "Someone else is changing the crew. Please try again"]);
$fail = ["code" => "UPDATE-FAIL", "message" => "Could not save the lines"];
if (count($ids['crew']) > 0) {
    $DBLIB->where("crewAssignments_id", $ids['crew'], "IN");
    if (!$DBLIB->update("crewAssignments", ["crewAssignments_muted" => $muted])) finish(false, $fail);
    if (!crewWeeksSync([], $ids['crew'])) finish(false, $fail); //Mutes their Staff lines
    foreach ($ids['crew'] as $id) $bCMS->auditLog($muted ? "MUTE" : "UNMUTE", "crewAssignments", null, $AUTH->data['users_userid'], null, $projectId, $id);
}
if (count($ids['payment']) > 0) {
    $DBLIB->where("payments_id", $ids['payment'], "IN");
    $DBLIB->where("payments_deleted", 0);
    $DBLIB->where("payments_muted", $muted, "!=");
    $payments = $DBLIB->setQueryOption("FOR UPDATE")->get("payments", null, ["payments_id", "payments_type", "payments_amount", "payments_discount", "payments_quantity", "payments_mass"]);
    $cacher = new projectFinanceCacher($projectId);
    foreach ($payments as $payment) {
        $DBLIB->where("payments_id", $payment['payments_id']);
        if (!$DBLIB->update("payments", ["payments_muted" => $muted])) finish(false, $fail);
        $cacher->adjustPayment($payment['payments_type'], projectFinance::paymentPrice($payment, new Currency($AUTH->data['instance']['instances_config_currency'])), $muted == 1);
        $cacher->adjust('projectsFinanceCache_mass', projectFinance::paymentMass($payment), $muted == 1);
        $bCMS->auditLog($muted ? "MUTE" : "UNMUTE", "payments", null, $AUTH->data['users_userid'], null, $projectId, $payment['payments_id']);
    }
    if (!$cacher->save()) finish(false, $fail);
}
if (!crewWeeksCommit()) finish(false, $fail);
finish(true);

/** @OA\Post(
 *     path="/projects/setMuted.php",
 *     summary="Mute Lines",
 *     description="Mute a project's crew and finance lines, or stop. A muted line stays on the project but isn't on quotes or invoices or in what the client is charged. What it costs counts once there is a purchase order for it.
Requires Instance Permission PROJECTS:PROJECT_PAYMENTS:CREATE, and PROJECTS:PROJECT_CREW:EDIT for crew",
 *     operationId="setLinesMuted",
 *     tags={"projects"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="projects_id",
 *         in="query",
 *         description="The project's ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="sources",
 *         in="query",
 *         description="A JSON list of project lines: crew:ID for a crew assignment and payment:ID for a sales, subrental or staff line. All on this project",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="muted",
 *         in="query",
 *         description="1 to mute them, 0 to stop",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
