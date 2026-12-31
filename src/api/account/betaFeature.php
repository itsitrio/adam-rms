<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->data['instance']) finish(false, ["code" => "AUTH-ERROR", "message" => "No business selected"]);
if (!BetaFeatures::exists($_POST['beta'] ?? null)) finish(false, ["code" => "PARAM-ERROR", "message" => "Beta feature not found"]);
$beta = $_POST['beta'];
$choice = $_POST['choice'] ?? null;
if (!in_array($choice, ["in", "out", "dismiss"], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "The choice must be in, out or dismiss"]);

//The caller's own choice in the business they're using - nobody else's
$name = BetaFeatures::all()[$beta]['name'];
if (!BetaFeatures::offeredTo($beta)) finish(false, ["code" => "NOT-OFFERED", "message" => "$name isn't available to you in this business"]);
$enabled = BetaFeatures::enabledFor($beta);
if ($enabled and !BetaFeatures::canSwitchBack($beta)) finish(false, ["code" => "NO-CHOICE", "message" => "Everyone in this business uses $name"]);

if (!($choice == "dismiss" ? BetaFeatures::dismiss($beta) : BetaFeatures::choose($beta, $choice))) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not save your choice"]);
if ($choice != "dismiss" and $enabled != ($choice == "in")) $bCMS->auditLog("BETA-FEATURE", "users", "$name - " . ($choice == "in" ? "switched on" : "switched back"), $AUTH->data['users_userid'], null, null, $AUTH->data['instance']['instances_id']);
finish(true);

/**
 *  @OA\Post(
 *      path="/account/betaFeature.php",
 *      summary="Switch a Beta Feature On or Off",
 *      description="Set whether you use a beta feature in the current business, or turn down the invitation to try it. Refused if it isn't offered to you there, or if everyone in the business has it without a choice",
 *      operationId="betaFeatureChoice",
 *      tags={"account"},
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
 *          name="choice",
 *          in="query",
 *          description="in, out or dismiss",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *  )
 */
