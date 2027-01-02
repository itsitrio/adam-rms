<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!BetaFeatures::exists($_POST['beta'] ?? null)) finish(false, ["code" => "PARAM-ERROR", "message" => "Beta feature not found"]);
$beta = $_POST['beta'];
if (!BetaFeatures::availableToInstance($beta)) finish(false, ["code" => "NOT-AVAILABLE", "message" => "This beta feature isn't available to this business"]);
$instanceId = (int) $AUTH->data['instance']['instances_id'];

$mode = $_POST['mode'] ?? null;
if (!in_array($mode, BetaFeatures::businessOptions($beta), true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose whether to offer the beta feature"]);

//Who it's offered to is kept while it is off or on for everyone, so it's still there if they go back to offering it
$offer = null;
if (isset($_POST['to'])) {
    if (!in_array($_POST['to'], BetaFeatures::OFFER_TO, true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose who to offer the beta feature to"]);
    $offer = ["to" => $_POST['to'], "ids" => []];
    if ($offer['to'] != "everyone") {
        $known = $offer['to'] == "roles" ? array_column(BetaFeatures::roles($instanceId), "instancePositions_id") : array_column(BetaFeatures::members($instanceId), "users_userid");
        foreach ((array) ($_POST['ids'] ?? []) as $id) {
            if (!is_string($id) or !ctype_digit($id) or !in_array((int) $id, $known)) finish(false, ["code" => "PARAM-ERROR", "message" => "Not a role or person in this business"]);
            $offer['ids'][] = (int) $id;
        }
        if (!$offer['ids']) finish(false, ["code" => "PARAM-ERROR", "message" => $offer['to'] == "roles" ? "Choose at least one role" : "Choose at least one person"]);
    }
}

if (!BetaFeatures::saveBusiness($beta, $mode, $offer)) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not save the setting"]);
$bCMS->auditLog("EDIT-INSTANCE", "instances", "Beta feature " . json_encode(["beta" => $beta, "mode" => $mode] + ($offer === null ? [] : ["offer" => $offer])), $AUTH->data['users_userid'], null, null, $instanceId);
finish(true);

/**
 *  @OA\Post(
 *      path="/instances/betaFeature.php",
 *      summary="Set Who Has a Beta Feature",
 *      description="Set whether the current business offers a beta feature, and to whom. Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT, and the server to allow the beta for the business",
 *      operationId="instanceBetaFeature",
 *      tags={"instances"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *      @OA\Parameter(
 *          name="beta",
 *          in="query",
 *          description="The beta feature's ID, such as quote-builder",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="mode",
 *          in="query",
 *          description="off, offer (people are invited to try it) or on (everyone has it until they switch back)",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="to",
 *          in="query",
 *          description="Who it is offered to: everyone, roles or people. Leave it out to keep what is set",
 *          required="false",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="ids",
 *          in="query",
 *          description="Array of the instancePositions_ids or users_userids it is offered to",
 *          required="false",
 *          @OA\Schema(
 *              type="array",
 *              @OA\Items(type="number"),
 *          ),
 *      ),
 *  )
 */
