<?php
/**
 * Saves which businesses can have a beta feature, for the Beta features page of the server admin (server/betaFeatures.php).
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!BetaFeatures::exists($_POST['beta'] ?? null)) finish(false, ["code" => "PARAM-ERROR", "message" => "Beta feature not found"]);
$beta = $_POST['beta'];

$mode = $_POST['mode'] ?? null;
if (!in_array($mode, BetaFeatures::serverOptions($beta), true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose who the beta feature is available to"]);

$feedbackUrl = null;
if (BetaFeatures::all()[$beta]['feedback'] and ($_POST['feedbackUrl'] ?? "") !== "") {
    $feedbackUrl = is_string($_POST['feedbackUrl']) ? BetaFeatures::cleanFeedbackUrl($_POST['feedbackUrl']) : null;
    if ($feedbackUrl === null) finish(false, ["code" => "PARAM-ERROR", "message" => "The feedback link must start with https://, http:// or mailto:"]);
}

//The businesses chosen are kept while it is hidden or for all of them, so they're still there if it goes back to chosen ones
$businesses = null;
if ($mode == BetaFeatures::CHOSEN) {
    $DBLIB->where("instances_deleted", 0);
    $known = $DBLIB->getValue("instances", "instances_id", null) ?: [];
    $businesses = [];
    foreach ((array) ($_POST['businesses'] ?? []) as $id) {
        if (!is_string($id) or !ctype_digit($id) or !in_array((int) $id, $known)) finish(false, ["code" => "PARAM-ERROR", "message" => "Business not found"]);
        $businesses[] = (int) $id;
    }
    if (!$businesses) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose at least one business"]);
}

if (!BetaFeatures::saveServer($beta, $mode, $feedbackUrl, $businesses)) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not save the setting"]);
$bCMS->auditLog("UPDATE", "betaFeatures", json_encode(["beta" => $beta, "mode" => $mode, "feedbackUrl" => $feedbackUrl, "businesses" => $businesses]), $AUTH->data['users_userid']);
finish(true);
