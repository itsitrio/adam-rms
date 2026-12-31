<?php

/**
 * This file is used by every page. It is included in every page and contains the following:
 * - Database connection
 * - Twig setup
 * - Error handling
 * - Sentry error reporting
 * - Global functions ("bCMS" class)
 * - Config Variables 
 */
require_once(__DIR__ . '/../../vendor/autoload.php'); //Composer
require_once __DIR__ . '/libs/Config/Config.php';
require_once __DIR__ . '/libs/FileStorage/FileStorage.php';

use Aws\S3\S3Client;
use Aws\S3\Exception\S3Exception;
use Aws\CloudFront\CloudFrontClient;
use Aws\Exception\AwsException;
use Twig\Extra\String\StringExtension;

//TWIG
$TWIGLOADER = new \Twig\Loader\FilesystemLoader([__DIR__ . '/../']);
if (getenv('DEV_MODE') == "true") {
    $TWIG = new \Twig\Environment($TWIGLOADER, array(
        'debug' => true,
        'auto_reload' => true,
        'charset' => 'utf-8'
    ));
    $TWIG->addExtension(new \Twig\Extension\DebugExtension());
} else {
    // Compiled templates are kept in a folder of their own for each copy of the app on the server, and are compiled
    // again when their template changes, so an upgrade, or a second copy sharing the temp folder, never shows pages
    // from compiled templates of another version.
    $TWIG = new \Twig\Environment($TWIGLOADER, array(
        'debug' => false,
        'auto_reload' => true,
        'cache' => rtrim(sys_get_temp_dir(), '/') . '/twig-' . substr(sha1(realpath(__DIR__ . '/../')), 0, 16),
        'charset' => 'utf-8'
    ));
}
$TWIG->addExtension(new StringExtension());

if (getenv('DEV_MODE') == "true") {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    error_reporting(E_ERROR | E_PARSE);
} else {
    // Never show errors to visitors, but do log them (to the web server's error log, which Docker shows in the
    // container's log) and let Sentry see them. Warnings and notices are left out as they'd drown out real errors.
    ini_set('display_errors', 0);
    ini_set('display_startup_errors', 0);
    ini_set('log_errors', 1);
    error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED & ~E_USER_DEPRECATED);
}

/* DATBASE CONNECTION */
try {
    $DBLIB = new MysqliDb([
        'host' => getenv('DB_HOSTNAME'),
        'username' => getenv('DB_USERNAME'), //CREATE INSERT SELECT UPDATE DELETE
        'password' => getenv('DB_PASSWORD'),
        'db' => getenv('DB_DATABASE'),
        'port' => getenv('DB_PORT') ?: 3306,
        //'prefix' => 'adamrms_',
        'charset' => 'utf8mb4'
    ]);
} catch (Exception $e) {
    // TODO use twig for this
    if (getenv('DEV_MODE') == "true") {
        echo "Could not connect to database: " . $e->getMessage() . "\n\n\nPlease doulbe check you have setup environment variables correctly for the database connection.";
        exit;
    } else {
        echo "Could not connect to database";
        exit;
    }
}

$CONFIGCLASS = new Config;
$CONFIG = $CONFIGCLASS->getConfigArray();
if (count($CONFIGCLASS->CONFIG_MISSING_VALUES) > 0) {
    $update = false;
    if (isset($_POST['settingUpConfigUsingConfigFormTwig']) and $_POST['settingUpConfigUsingConfigFormTwig'] == "true") {
        $update = $CONFIGCLASS->formArrayProcess($_POST);
    }
    if ($update !== true)
        die($TWIG->render('common/libs/Config/configForm.twig', ["form" => $CONFIGCLASS->formArrayBuild(), "errors" => is_array($update) ? $update : []]));
    else {
        header("Location: " . $CONFIG['ROOTURL'] . "?");
        exit;
    }
}

// Set the timezone
date_default_timezone_set($CONFIG['TIMEZONE']);

// Include the bCMS class, which contains useful functions 
require_once __DIR__ . '/libs/bCMS/bCMS.php';
require_once __DIR__ . '/libs/bCMS/receivables.php';
require_once __DIR__ . '/libs/bCMS/projectTypes.php';
require_once __DIR__ . '/libs/bCMS/projectTypeData.php';
require_once __DIR__ . '/libs/Documents/DocumentNumbers.php';
require_once __DIR__ . '/libs/Documents/contract.php';
require_once __DIR__ . '/libs/Documents/formattedText.php';
require_once __DIR__ . '/libs/Documents/invoices.php';
require_once __DIR__ . '/libs/Documents/documentImport.php';
$GLOBALS['bCMS'] = new bCMS;

if (getenv('DEV_MODE') != "true" and $CONFIG['ERRORS_PROVIDERS_SENTRY'] and strlen($CONFIG['ERRORS_PROVIDERS_SENTRY']) > 0) {
    Sentry\init([
        'dsn' => $CONFIG['ERRORS_PROVIDERS_SENTRY'],
        'release' => $bCMS->getVersionNumber(),
        'sample_rate' => 1.0,
    ]);
}

// TODO move these functions to a class
function generateNewTag()
{
    global $DBLIB;
    //Get highest current tag - sort numerically so A-10000 ranks above A-9999
    $DBLIB->orderBy("CAST(SUBSTRING(assets_tag, 3) AS UNSIGNED)", "DESC");
    $DBLIB->where("assets_tag", 'A-%', 'like');
    $tag = $DBLIB->getone("assets", ["assets_tag"]);
    if ($tag) {
        if (is_numeric(str_replace("A-", "", $tag["assets_tag"]))) {
            $value = intval(str_replace("A-", "", $tag["assets_tag"])) + 1;
            if ($value <= 9999)
                $value = sprintf('%04d', $value);
            return "A-" . $value;
        } else
            return "A-0001";
    } else
        return "A-0001";
}
/** What a hold does at one stage of an asset's life on a project, from least to most strict */
const ASSET_HOLD_MODES = ["ALLOW" => "Allow", "WARN" => "Warn", "BLOCK" => "Block"];
/** The stages a hold has a rule for: adding the asset to a project, and sending it out (a status that leaves the warehouse) */
const ASSET_HOLD_STAGES = ["assign" => "Adding to a project", "dispatch" => "Sending out"];
/** What a status says about where the gear is. Reaching a status that leaves the warehouse is sending it out, and going past one has to say whether it went out; a status that returns the gear to the warehouse is where the gear that went out comes back to */
const ASSET_STATUS_EFFECTS = ["LEAVES_WAREHOUSE" => "Gear leaves the warehouse", "RETURNS_TO_WAREHOUSE" => "Gear returns to the warehouse", "MOVES_TO_LOCATION" => "Gear moves to a set location"];
/** Where an asset can be moved to (assetsMovements_to): out on a project, a location, the warehouse with no particular spot, inside another asset, or somewhere typed in by hand */
const ASSET_MOVEMENT_DESTINATIONS = ["PROJECT" => "Out on a project", "LOCATION" => "At a location", "WAREHOUSE" => "In the warehouse", "ASSET" => "Inside another asset", "CUSTOM" => "Somewhere else"];

/**
 * Every active hold on an asset, from the maintenance jobs it's on and the holds put on it directly, each with the
 * rule it has for adding the asset to a project (assign) and for sending it out (dispatch).
 *
 * A maintenance job's assign rule comes from its flag and block settings: a block blocks, a flag warns.
 *
 * A job can take only some of an unserialized asset's units out of service (maintenanceJobsAssets). Its hold then has
 * those units in "units" (and what the asset holds in "unitsHeld"), and its block doesn't block the whole asset:
 * assetAvailableQuantity() counts the units as taken instead, so the hold only warns. A job on the whole asset - every
 * serialized asset, and every job without a count - has "units" null and works as it always has.
 *
 * @return array[] Each with source (JOB or HOLD), maintenanceJobs_id or assetHolds_id, title, description, assign,
 *                 dispatch, overridable (whether the dispatch rule can be signed off by whoever is sending it), and
 *                 units (null for the whole asset)
 */
function assetHolds($assetid)
{
    global $DBLIB;
    $holds = [];
    $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
    $DBLIB->where("(maintenanceJobs.maintenanceJobs_blockAssets = 1 OR maintenanceJobs.maintenanceJobs_flagAssets = 1 OR maintenanceJobs.maintenanceJobs_dispatchMode != 'ALLOW')");
    $DBLIB->where("(FIND_IN_SET(?, maintenanceJobs.maintenanceJobs_assets) > 0)", [$assetid]);
    $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
    $DBLIB->join("maintenanceJobsAssets", "maintenanceJobsAssets.maintenanceJobs_id=maintenanceJobs.maintenanceJobs_id AND maintenanceJobsAssets.assets_id=" . intval($assetid), "LEFT");
    $DBLIB->orderBy("maintenanceJobs.maintenanceJobs_priority", "DESC");
    $jobs = $DBLIB->get('maintenanceJobs', null, ["maintenanceJobs.maintenanceJobs_id", "maintenanceJobs.maintenanceJobs_faultDescription", "maintenanceJobs.maintenanceJobs_title", "maintenanceJobs.maintenanceJobs_flagAssets", "maintenanceJobs.maintenanceJobs_blockAssets", "maintenanceJobs.maintenanceJobs_dispatchMode", "maintenanceJobs.maintenanceJobs_dispatchOverridable", "maintenanceJobsStatuses.maintenanceJobsStatuses_name", "maintenanceJobsAssets.maintenanceJobsAssets_quantity"]);
    $held = null; //What the asset holds, looked up only if a job takes some of its units
    foreach ($jobs ?: [] as $job) {
        $units = null;
        if ($job["maintenanceJobsAssets_quantity"] !== null) {
            if ($held === null) {
                $DBLIB->where("assets_id", $assetid);
                $asset = $DBLIB->getOne("assets", ["assets_unserialized", "assets_quantity"]);
                $held = ($asset and $asset["assets_unserialized"] == 1) ? max(1, intval($asset["assets_quantity"])) : 1;
            }
            //Taking every unit, or more, is taking the whole asset
            if (intval($job["maintenanceJobsAssets_quantity"]) < $held) $units = intval($job["maintenanceJobsAssets_quantity"]);
        }
        $holds[] = $job + [
            "source" => "JOB", "title" => $job["maintenanceJobs_title"], "description" => $job["maintenanceJobs_faultDescription"],
            "assign" => $job["maintenanceJobs_blockAssets"] == 1 ? ($units === null ? "BLOCK" : "WARN") : ($job["maintenanceJobs_flagAssets"] == 1 ? "WARN" : "ALLOW"),
            "dispatch" => array_key_exists($job["maintenanceJobs_dispatchMode"], ASSET_HOLD_MODES) ? $job["maintenanceJobs_dispatchMode"] : "ALLOW",
            "overridable" => $job["maintenanceJobs_dispatchOverridable"] == 1,
            "units" => $units, "unitsHeld" => $units === null ? null : $held,
        ];
    }
    $DBLIB->where("assetHolds.assets_id", $assetid);
    $DBLIB->where("assetHolds.assetHolds_deleted", 0);
    $DBLIB->orderBy("assetHolds.assetHolds_id", "ASC");
    foreach ($DBLIB->get("assetHolds") ?: [] as $hold) {
        $holds[] = $hold + [
            "source" => "HOLD", "maintenanceJobs_id" => null, "title" => "On hold", "description" => $hold["assetHolds_reason"],
            "maintenanceJobs_title" => "On hold", "maintenanceJobs_faultDescription" => $hold["assetHolds_reason"],
            "assign" => array_key_exists($hold["assetHolds_assignMode"], ASSET_HOLD_MODES) ? $hold["assetHolds_assignMode"] : "ALLOW",
            "dispatch" => array_key_exists($hold["assetHolds_dispatchMode"], ASSET_HOLD_MODES) ? $hold["assetHolds_dispatchMode"] : "ALLOW",
            "overridable" => $hold["assetHolds_overridable"] == 1, "units" => null, "unitsHeld" => null,
        ];
    }
    return $holds;
}

/**
 * The flags and blocks on an asset that apply when adding it to a project - its holds with a WARN (a flag) or a BLOCK
 * for that stage. Everything that decides whether an asset can be assigned, or shows a flag or block, goes through this.
 */
function assetFlagsAndBlocks($assetid)
{
    $return = ["BLOCK" => [], "FLAG" => [], "COUNT" => ["BLOCK" => 0, "FLAG" => 0]];
    foreach (assetHolds($assetid) as $hold) {
        if ($hold["assign"] == "BLOCK") {
            $return['BLOCK'][] = $hold;
            $return['COUNT']['BLOCK'] += 1;
        } elseif ($hold["assign"] == "WARN") {
            $return['FLAG'][] = $hold;
            $return['COUNT']['FLAG'] += 1;
        }
    }
    return $return;
}

/**
 * Whether an asset can be sent out: its holds with a rule for the dispatch stage.
 *
 * A job holding back only some of an unserialized asset's units doesn't stop the rest going: if the units being sent
 * fit in what's left once every such job's units are set aside, those jobs' rules don't apply. If they don't fit, or
 * the number being sent isn't known, the rules apply as for the whole asset.
 *
 * @param int|null $units How many units are being sent out
 * @return array ["mode" => the strictest rule (ALLOW, WARN or BLOCK), "overridable" => whether every blocking hold
 *               can be signed off, "holds" => the holds that aren't ALLOW]
 */
function assetDispatchHolds($assetid, $units = null)
{
    $result = ["mode" => "ALLOW", "overridable" => true, "holds" => []];
    $holds = assetHolds($assetid);
    $heldBack = 0;
    $held = null;
    foreach ($holds as $hold) {
        if ($hold["units"] === null or $hold["dispatch"] == "ALLOW") continue;
        $heldBack += $hold["units"];
        $held = $hold["unitsHeld"];
    }
    $goodUnitsCover = ($units !== null and $held !== null and intval($units) <= $held - $heldBack);
    foreach ($holds as $hold) {
        if ($hold["dispatch"] == "ALLOW") continue;
        if ($hold["units"] !== null and $goodUnitsCover) continue;
        $result["holds"][] = $hold;
        if ($hold["dispatch"] == "BLOCK") {
            $result["mode"] = "BLOCK";
            if (!$hold["overridable"]) $result["overridable"] = false;
        } elseif ($result["mode"] == "ALLOW") $result["mode"] = "WARN";
    }
    return $result;
}

/**
 * Check that some assets can be sent out before an assignment is given a status that takes them out of the warehouse.
 * Finishes the request with the reason if they can't: a hold that can't be overridden, or holds that need someone to
 * confirm (PARAM holdOverride) that they're happy to send the asset anyway - the packer has tested it, say.
 *
 * @param int[] $assetIds The assets whose assignments are changing to a status that leaves the warehouse
 * @param int|null $projectId The project, for the audit log
 * @param int[] $units How many units of each asset are going, by asset ID, where it's known
 */
function assetDispatchHoldsCheckOrFinish($assetIds, $projectId = null, $units = [])
{
    global $AUTH, $bCMS, $DBLIB;
    $problems = [];
    $needsSignOff = false;
    $absolute = false;
    foreach (array_unique($assetIds) as $assetId) {
        $check = assetDispatchHolds($assetId, $units[$assetId] ?? null);
        if ($check["mode"] == "ALLOW") continue;
        $problems[$assetId] = $check;
        if ($check["mode"] == "BLOCK" and !$check["overridable"]) $absolute = true;
        $needsSignOff = true;
    }
    if (!$needsSignOff) return;
    $tags = [];
    foreach ($problems as $assetId => $check) {
        $DBLIB->where("assets_id", $assetId);
        $tags[$assetId] = $bCMS->aTag($DBLIB->getValue("assets", "assets_tag"));
    }
    $describe = function ($holds) { return implode("; ", array_map(function ($hold) { return $hold["title"] . ($hold["description"] ? " - " . strip_tags($hold["description"]) : ""); }, $holds)); };
    $summary = [];
    foreach ($problems as $assetId => $check) $summary[] = ["assets_id" => $assetId, "assets_tag" => $tags[$assetId], "mode" => $check["mode"], "overridable" => $check["overridable"], "holds" => array_map(function ($hold) { return ["title" => $hold["title"], "description" => $hold["description"], "mode" => $hold["dispatch"], "overridable" => $hold["overridable"]]; }, $check["holds"])];
    $messages = [];
    foreach ($problems as $assetId => $check) $messages[] = $tags[$assetId] . ": " . $describe($check["holds"]);
    if ($absolute) finish(false, ["code" => "HOLD-BLOCKED", "message" => "Can't be sent out: " . implode(" | ", $messages), "holds" => $summary]);
    if (empty($_POST['holdOverride'])) {
        $blocked = count(array_filter($problems, function ($check) { return $check["mode"] == "BLOCK"; })) > 0;
        finish(false, ["code" => $blocked ? "HOLD-BLOCKED-OVERRIDABLE" : "HOLD-WARNING", "message" => ($blocked ? "Shouldn't be sent out: " : "Held: ") . implode(" | ", $messages), "holds" => $summary]);
    }
    //Someone has signed them off - say who did and what they were told
    $bCMS->auditLog("SIGN-OFF-HOLD", "projects", "Sent out despite: " . implode(" | ", $messages), $AUTH->data['users_userid'], null, $projectId);
}

/**
 * Before assignments are given a status, check whether the change sends gear out of the warehouse.
 *
 * - Reaching a status that leaves the warehouse is sending it out, so the holds on the assets are checked.
 * - Skipping past one - reaching a status later in the business's order, whatever it is, from before it or from no
 *   status at all - might have been sent out or might not, and whoever is doing it has to say which (POST wentOut:
 *   1 or 0): either the gear went, and the system needs to know, or it stayed on the shelf and they are tidying up
 *   the statuses. That's asked whether or not there's a hold. If it did go out the holds can't stop it - it's
 *   happened, and it's logged with them - but if it didn't and the status is still one that has it out, the holds
 *   are checked as for sending it out.
 * - Assets already on a status that leaves the warehouse aren't asked about or checked again.
 *
 * Finishes the request with the question, or the reason it can't, if there's one.
 *
 * @param int[] $assignmentIds The assignments being changed
 * @param int $newStatusId The status they're being changed to
 * @param int|null $projectId The project, for the audit log
 * @return int[] The assets moved past a status that sends them out which did go out, so assetMovementsForStatusChange()
 *               can record that they did
 */
function assetDispatchHoldsForStatusChange($assignmentIds, $newStatusId, $projectId = null)
{
    global $DBLIB, $AUTH, $bCMS;
    if (count($assignmentIds) < 1) return [];
    $DBLIB->where("assetsAssignmentsStatus_id", $newStatusId);
    $new = $DBLIB->getOne("assetsAssignmentsStatus", ["assetsAssignmentsStatus_order", "assetsAssignmentsStatus_effect", "assetsAssignmentsStatus_name", "instances_id"]);
    if (!$new) return [];
    $leaves = $new["assetsAssignmentsStatus_effect"] == "LEAVES_WAREHOUSE";
    $leavesOrders = [];
    if (!$leaves) {
        $DBLIB->where("instances_id", $new["instances_id"]);
        $DBLIB->where("assetsAssignmentsStatus_deleted", 0);
        $DBLIB->where("assetsAssignmentsStatus_effect", "LEAVES_WAREHOUSE");
        $leavesOrders = array_column($DBLIB->get("assetsAssignmentsStatus", null, ["assetsAssignmentsStatus_order"]) ?: [], "assetsAssignmentsStatus_order");
        if (count($leavesOrders) < 1) return []; //Nothing the business has set up sends gear out
    }
    $DBLIB->where("assetsAssignments.assetsAssignments_id", $assignmentIds, "IN");
    $DBLIB->join("assetsAssignmentsStatus", "assetsAssignments.assetsAssignmentsStatus_id=assetsAssignmentsStatus.assetsAssignmentsStatus_id", "LEFT");
    $DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "LEFT");
    $assignments = $DBLIB->get("assetsAssignments", null, ["assetsAssignments.assets_id", "assets.assets_tag", "assetsAssignmentsStatus.assetsAssignmentsStatus_order AS oldOrder", "assetsAssignmentsStatus.assetsAssignmentsStatus_effect AS oldEffect", "assetsAssignments.assetsAssignments_quantity"]) ?: [];
    $sending = []; //Assets being sent out
    $skipped = []; //Assets moved past a status that sends them out
    $wentOutAssets = [];
    $units = []; //How many units of each asset are going, for a job that only holds back some of them
    foreach ($assignments as $assignment) {
        $units[$assignment["assets_id"]] = ($units[$assignment["assets_id"]] ?? 0) + max(1, intval($assignment["assetsAssignments_quantity"]));
        if ($assignment["oldEffect"] == "LEAVES_WAREHOUSE") continue; //Already out
        if ($leaves) {
            $sending[] = $assignment["assets_id"];
            continue;
        }
        $oldOrder = $assignment["oldOrder"] === null ? -1 : intval($assignment["oldOrder"]);
        $passes = array_filter($leavesOrders, function ($order) use ($oldOrder, $new) { return $order > $oldOrder && $order <= $new["assetsAssignmentsStatus_order"]; });
        if (count($passes) > 0) $skipped[$assignment["assets_id"]] = $assignment["assets_tag"];
    }
    if (count($skipped) > 0) {
        if (!isset($_POST['wentOut']) or ($_POST['wentOut'] !== '1' and $_POST['wentOut'] !== '0')) {
            finish(false, ["code" => "DISPATCH-SKIPPED", "message" => "Skipped sending out: " . implode(", ", array_map(function ($tag) use ($bCMS) { return $bCMS->aTag($tag); }, $skipped)) . " - say whether it went out or stayed in the warehouse", "assets" => array_map(function ($id, $tag) use ($bCMS) { return ["assets_id" => $id, "assets_tag" => $bCMS->aTag($tag)]; }, array_keys($skipped), array_values($skipped))]);
        }
        $wentOut = $_POST['wentOut'] === '1';
        if ($wentOut) $wentOutAssets = array_keys($skipped);
        $tags = implode(", ", array_map(function ($tag) use ($bCMS) { return $bCMS->aTag($tag); }, $skipped));
        $holdNotes = [];
        foreach ($skipped as $assetId => $tag) {
            $check = assetDispatchHolds($assetId, $units[$assetId] ?? null);
            if (count($check["holds"]) > 0) $holdNotes[] = $bCMS->aTag($tag) . " was held: " . implode("; ", array_map(function ($hold) { return $hold["title"] . ($hold["description"] ? " - " . strip_tags($hold["description"]) : ""); }, $check["holds"]));
        }
        $bCMS->auditLog($wentOut ? "WENT-OUT-SKIPPED-DISPATCH" : "STAYED-IN-SKIPPED-DISPATCH", "projects", $tags . " was moved straight to " . $new["assetsAssignmentsStatus_name"] . ", skipping being sent out - " . ($wentOut ? "it did go out" : "it stayed in the warehouse") . (($wentOut && count($holdNotes) > 0) ? ". " . implode(" | ", $holdNotes) : ""), $AUTH->data['users_userid'], null, $projectId);
        //Still on a status that has the gear out, though they say it didn't go: the holds apply as for sending it out
        if (!$wentOut and $new["assetsAssignmentsStatus_effect"] != "RETURNS_TO_WAREHOUSE") $sending = array_keys($skipped);
    }
    assetDispatchHoldsCheckOrFinish($sending, $projectId, $units);
    return $wentOutAssets;
}

/**
 * Record that an asset has moved, unless its latest movement already has it there.
 *
 * @param int $assetId
 * @param array $to Where it's gone: ["to" => a key of ASSET_MOVEMENT_DESTINATIONS] with projects_id for PROJECT,
 *                  locations_id for LOCATION (or WAREHOUSE, optionally), location_assets_id for ASSET or
 *                  assetsMovements_customLocation for CUSTOM
 * @param array $source What moved it: ["source" => STATUS, SCAN or MANUAL] with any of assetsAssignments_id,
 *                      assetsAssignmentsStatus_id and assetsBarcodesScans_id
 * @return bool Whether a movement was recorded
 */
function assetMove($assetId, $to, $source)
{
    global $DBLIB, $AUTH;
    if (!array_key_exists($to["to"] ?? null, ASSET_MOVEMENT_DESTINATIONS)) return false;
    $DBLIB->where("assets_id", $assetId);
    $instanceId = $DBLIB->getValue("assets", "instances_id");
    if (!$instanceId) return false;
    $where = [
        "assetsMovements_to" => $to["to"],
        "projects_id" => $to["projects_id"] ?? null,
        "locations_id" => $to["locations_id"] ?? null,
        "location_assets_id" => $to["location_assets_id"] ?? null,
        "assetsMovements_customLocation" => $to["assetsMovements_customLocation"] ?? null,
    ];
    $latest = assetLatestMovement($assetId);
    if ($latest) {
        $same = true;
        foreach ($where as $field => $value) if ((string) $latest[$field] !== (string) $value) $same = false;
        if ($same) return false;
    }
    $movementId = $DBLIB->insert("assetsMovements", $where + [
        "instances_id" => $instanceId,
        "assets_id" => $assetId,
        "assetsMovements_source" => $source["source"],
        "assetsAssignments_id" => $source["assetsAssignments_id"] ?? null,
        "assetsAssignmentsStatus_id" => $source["assetsAssignmentsStatus_id"] ?? null,
        "assetsBarcodesScans_id" => $source["assetsBarcodesScans_id"] ?? null,
        "users_userid" => $AUTH->data['users_userid'] ?? null,
        "assetsMovements_timestamp" => date('Y-m-d H:i:s'),
    ]);
    if (!$movementId) return false;
    //Where it is now, for the asset list
    $DBLIB->where("assets_id", $assetId);
    $DBLIB->update("assets", ["assetsMovements_id" => $movementId]);
    return true;
}

/**
 * An asset's movements, newest first, with what's needed to say where each went and what moved it: the project,
 * location, container asset or text it went to, the status that moved it, who did, and the scan's note.
 *
 * A project another business owns, that this user isn't in, is left unnamed.
 *
 * @param int $assetId
 * @param int|null $limit
 * @param int|null $movementId Just this movement
 * @return array[]
 */
function assetMovements($assetId, $limit = 50, $movementId = null)
{
    global $DBLIB, $AUTH;
    $DBLIB->where("assetsMovements.assets_id", $assetId);
    if ($movementId) $DBLIB->where("assetsMovements.assetsMovements_id", $movementId);
    $DBLIB->join("projects", "projects.projects_id=assetsMovements.projects_id", "LEFT");
    $DBLIB->join("locations", "locations.locations_id=assetsMovements.locations_id", "LEFT");
    $DBLIB->join("assets container", "container.assets_id=assetsMovements.location_assets_id", "LEFT");
    $DBLIB->join("assetTypes containerType", "containerType.assetTypes_id=container.assetTypes_id", "LEFT");
    $DBLIB->join("assetsAssignmentsStatus", "assetsAssignmentsStatus.assetsAssignmentsStatus_id=assetsMovements.assetsAssignmentsStatus_id", "LEFT");
    $DBLIB->join("assetsBarcodesScans", "assetsBarcodesScans.assetsBarcodesScans_id=assetsMovements.assetsBarcodesScans_id", "LEFT");
    $DBLIB->join("users", "users.users_userid=assetsMovements.users_userid", "LEFT");
    $DBLIB->orderBy("assetsMovements.assetsMovements_timestamp", "DESC");
    $DBLIB->orderBy("assetsMovements.assetsMovements_id", "DESC");
    $movements = $DBLIB->get("assetsMovements", $limit, [
        "assetsMovements.*", "projects.projects_name", "projects.instances_id AS projectInstance", "locations.locations_name",
        "container.assets_tag AS container_tag", "container.assetTypes_id AS container_assetTypes_id", "containerType.assetTypes_name AS container_assetTypes_name",
        "assetsAssignmentsStatus.assetsAssignmentsStatus_name", "assetsBarcodesScans.assetsBarcodesScans_validation", "users.users_name1", "users.users_name2",
    ]) ?: [];
    foreach ($movements as &$movement) {
        if ($movement["projects_id"] and !in_array($movement["projectInstance"], $AUTH->data['instance_ids'] ?? [])) $movement["projects_name"] = null;
    }
    return $movements;
}

/** Where an asset is now - its latest movement, as from assetMovements() - or null if it has never been recorded */
function assetCurrentPlace($asset)
{
    if (empty($asset["assetsMovements_id"])) return null;
    return assetMovements($asset["assets_id"], 1, $asset["assetsMovements_id"])[0] ?? null;
}

/** The ways the asset list can be filtered by where an asset is now, and the SQL each adds to a query of assets */
const ASSET_WHERE_FILTERS = [
    "in" => ["name" => "In the warehouse", "sql" => "assets.assetsMovements_id IN (SELECT assetsMovements_id FROM assetsMovements WHERE assetsMovements_to IN ('LOCATION', 'WAREHOUSE'))"],
    "out" => ["name" => "Out on a project", "sql" => "assets.assetsMovements_id IN (SELECT assetsMovements_id FROM assetsMovements WHERE assetsMovements_to = 'PROJECT')"],
    //Not out on a project, but not in its home location either - misplaced, or waiting to be put away
    "away" => ["name" => "In, but not in its home location", "sql" => "(assets.assets_storageLocation IS NOT NULL AND assets.assetsMovements_id IN (SELECT away.assetsMovements_id FROM assetsMovements away WHERE away.assetsMovements_to <> 'PROJECT' AND NOT (away.assetsMovements_to = 'LOCATION' AND away.locations_id <=> assets.assets_storageLocation)))"],
    "unknown" => ["name" => "Not recorded", "sql" => "assets.assetsMovements_id IS NULL"],
];

/** An asset's latest movement, or null if it has never been moved */
function assetLatestMovement($assetId)
{
    global $DBLIB;
    $DBLIB->where("assets_id", $assetId);
    $DBLIB->orderBy("assetsMovements_timestamp", "DESC");
    $DBLIB->orderBy("assetsMovements_id", "DESC");
    return $DBLIB->getOne("assetsMovements") ?: null;
}

/**
 * After assignments have been given a status, record where that has moved their gear:
 *
 * - Assets that were moved past a status that sends them out, and did go out, went out on the project.
 * - A status that leaves the warehouse has the gear out on the project.
 * - A status that returns the gear to the warehouse puts it back in its home location, or in the warehouse with no
 *   particular spot if it doesn't have one.
 * - A status that moves the gear to a set location puts it there.
 *
 * Gear that's out on a different project isn't brought back or moved by a status on this one - tidying up an old
 * project's statuses mustn't move gear that has since gone out on the next. A status with no effect doesn't move it.
 *
 * @param int[] $assignmentIds The assignments that were changed
 * @param int $statusId The status they were given
 * @param int[] $wentOut What assetDispatchHoldsForStatusChange() returned
 */
function assetMovementsForStatusChange($assignmentIds, $statusId, $wentOut = [])
{
    global $DBLIB;
    if (count($assignmentIds) < 1) return;
    $DBLIB->where("assetsAssignmentsStatus_id", $statusId);
    $status = $DBLIB->getOne("assetsAssignmentsStatus", ["assetsAssignmentsStatus_effect", "assetsAssignmentsStatus_locations_id", "instances_id"]);
    if (!$status) return;
    //Only the assignments that are now on the status - any released or changed since are left alone
    $DBLIB->where("assetsAssignments.assetsAssignments_id", $assignmentIds, "IN");
    $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
    $DBLIB->where("assetsAssignments.assetsAssignmentsStatus_id", $statusId);
    $DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "LEFT");
    $assignments = $DBLIB->get("assetsAssignments", null, ["assetsAssignments.assetsAssignments_id", "assetsAssignments.assets_id", "assetsAssignments.projects_id", "assets.assets_storageLocation", "assets.instances_id"]) ?: [];
    $target = null;
    if ($status["assetsAssignmentsStatus_effect"] == "MOVES_TO_LOCATION") {
        $target = assetMovementLocation($status["assetsAssignmentsStatus_locations_id"], $status["instances_id"]);
        if (!$target) return; //Its location has been deleted since it was set: nowhere to move the gear to
    }
    foreach ($assignments as $assignment) {
        $source = ["source" => "STATUS", "assetsAssignments_id" => $assignment["assetsAssignments_id"], "assetsAssignmentsStatus_id" => $statusId];
        $outHere = ["to" => "PROJECT", "projects_id" => $assignment["projects_id"]];
        if (in_array($assignment["assets_id"], $wentOut)) assetMove($assignment["assets_id"], $outHere, $source);
        if ($status["assetsAssignmentsStatus_effect"] == "LEAVES_WAREHOUSE") {
            assetMove($assignment["assets_id"], $outHere, $source);
            continue;
        }
        if (!in_array($status["assetsAssignmentsStatus_effect"], ["RETURNS_TO_WAREHOUSE", "MOVES_TO_LOCATION"])) continue;
        $latest = assetLatestMovement($assignment["assets_id"]);
        if ($latest and $latest["assetsMovements_to"] == "PROJECT" and $latest["projects_id"] != $assignment["projects_id"]) continue; //Out on another project
        if ($status["assetsAssignmentsStatus_effect"] == "MOVES_TO_LOCATION") assetMove($assignment["assets_id"], $target, $source);
        else {
            $home = assetMovementLocation($assignment["assets_storageLocation"], $assignment["instances_id"]);
            assetMove($assignment["assets_id"], $home ? ["to" => "LOCATION", "locations_id" => $home["locations_id"]] : ["to" => "WAREHOUSE"], $source);
        }
    }
}

/**
 * The location a status moves gear to, from POST statusLocation, for a status being given an effect. Only a status
 * that moves gear to a set location has one, and it has to be one of the business's locations that isn't deleted or
 * archived - the request finishes with an error if it isn't.
 *
 * @return int|null
 */
function assetStatusLocationFromPost($effect)
{
    global $DBLIB, $AUTH;
    if ($effect != "MOVES_TO_LOCATION") return null;
    if (!isset($_POST['statusLocation']) or !is_numeric($_POST['statusLocation'])) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose the location this status moves gear to"]);
    $DBLIB->where("locations_id", intval($_POST['statusLocation']));
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("locations_archived", 0);
    $id = $DBLIB->getValue("locations", "locations_id");
    if (!$id) finish(false, ["code" => "PARAM-ERROR", "message" => "Location not found"]);
    return $id;
}

/**
 * The name for an asset status, from POST statusName, trimmed - the request finishes with an error if it's blank or
 * too long.
 */
function assetStatusNameFromPost()
{
    $name = is_string($_POST['statusName'] ?? null) ? trim($_POST['statusName']) : "";
    if ($name === "") finish(false, ["code" => "PARAM-ERROR", "message" => "A status needs a name"]);
    if (mb_strlen($name) > 200) finish(false, ["code" => "PARAM-ERROR", "message" => "A status's name can be up to 200 characters long"]);
    return $name;
}

/** A business's asset statuses that aren't deleted, in order */
function assetStatuses($instanceId)
{
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("assetsAssignmentsStatus_deleted", 0);
    $DBLIB->orderBy("assetsAssignmentsStatus_order", "ASC");
    $DBLIB->orderBy("assetsAssignmentsStatus_id", "ASC");
    return $DBLIB->get("assetsAssignmentsStatus") ?: [];
}

/**
 * How many of a business's assets are on projects with each status, keyed by status id: those on current projects under
 * "current", and on archived ones under "archived". In each, assets that haven't been given a status yet, which the
 * dispatch board shows in the first, are under "unset".
 */
function assetStatusCounts($instanceId)
{
    global $DBLIB;
    //The same assignments as the dispatch board has cards for
    $DBLIB->where("assets.instances_id", $instanceId);
    $DBLIB->where("assets.assets_deleted", 0);
    $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "INNER");
    $DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "INNER");
    $DBLIB->groupBy("assetsAssignments.assetsAssignmentsStatus_id");
    $DBLIB->groupBy("projects.projects_archived");
    $counts = ["current" => ["unset" => 0], "archived" => ["unset" => 0]];
    foreach ($DBLIB->get("assetsAssignments", null, ["assetsAssignments.assetsAssignmentsStatus_id", "projects.projects_archived", "COUNT(*) AS assigned"]) ?: [] as $row) {
        $counts[$row['projects_archived'] == 1 ? "archived" : "current"][$row['assetsAssignmentsStatus_id'] ?? "unset"] = intval($row['assigned']);
    }
    return $counts;
}

/**
 * Number a business's asset statuses from 0 with no gaps: the given ones first, in the order given, then any others in
 * the order they have.
 *
 * @param int[] $first Ids of the business's statuses
 * @return bool
 */
function assetStatusesNumber($instanceId, $first = [])
{
    global $DBLIB;
    $orders = array_column(assetStatuses($instanceId), "assetsAssignmentsStatus_order", "assetsAssignmentsStatus_id");
    foreach (array_values(array_unique(array_merge($first, array_keys($orders)))) as $order => $id) {
        if ($orders[$id] !== null and intval($orders[$id]) === $order) continue;
        $DBLIB->where("assetsAssignmentsStatus_id", $id);
        $DBLIB->where("instances_id", $instanceId);
        if (!$DBLIB->update("assetsAssignmentsStatus", ["assetsAssignmentsStatus_order" => $order], 1)) return false;
    }
    return true;
}

/** A location of the business's that gear can be moved to, as ["to" => "LOCATION", "locations_id"], or null if there isn't one */
function assetMovementLocation($locationId, $instanceId)
{
    global $DBLIB;
    if (!$locationId) return null;
    $DBLIB->where("locations_id", $locationId);
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("locations_deleted", 0);
    $id = $DBLIB->getValue("locations", "locations_id");
    return $id ? ["to" => "LOCATION", "locations_id" => $id] : null;
}

/**
 * Where an asset is being scanned, from POST locationType and location: a location barcode or an asset of the
 * business's, or a place typed in by hand. Anything that isn't the business's is ignored.
 *
 * @return array ["locationsBarcodes_id", "location_assets_id", "assetsBarcodes_customLocation"], each null if not given
 */
function scanLocationFromPost()
{
    global $DBLIB, $AUTH;
    $scanLocation = ["locationsBarcodes_id" => null, "location_assets_id" => null, "assetsBarcodes_customLocation" => null];
    if (!isset($_POST['locationType']) or !isset($_POST['location'])) return $scanLocation;
    if ($_POST['locationType'] == "barcode" and is_numeric($_POST['location'])) {
        $DBLIB->where("locationsBarcodes.locationsBarcodes_id", intval($_POST['location']));
        $DBLIB->where("locationsBarcodes.locationsBarcodes_deleted", 0);
        $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->join("locations", "locations.locations_id=locationsBarcodes.locations_id", "LEFT");
        $scanLocation['locationsBarcodes_id'] = $DBLIB->getValue("locationsBarcodes", "locationsBarcodes.locationsBarcodes_id") ?: null;
    } elseif ($_POST['locationType'] == "asset" and is_numeric($_POST['location'])) {
        $DBLIB->where("assets_id", intval($_POST['location']));
        $DBLIB->where("assets_deleted", 0);
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $scanLocation['location_assets_id'] = $DBLIB->getValue("assets", "assets_id") ?: null;
    } elseif ($_POST['locationType'] == "Custom") $scanLocation['assetsBarcodes_customLocation'] = $_POST['location'];
    return $scanLocation;
}

/**
 * Record the movement a barcode scan (or a location set by hand) makes, if it says where the asset is.
 *
 * @param int $assetId
 * @param array $scanLocation From scanLocationFromPost()
 * @param int|null $scanId The assetsBarcodesScans row
 * @param bool $scanned Whether the barcode was scanned, or the location set by hand
 */
function assetMovementForScan($assetId, $scanLocation, $scanId, $scanned = true)
{
    global $DBLIB;
    $to = null;
    if ($scanLocation['locationsBarcodes_id']) {
        $DBLIB->where("locationsBarcodes_id", $scanLocation['locationsBarcodes_id']);
        $locationId = $DBLIB->getValue("locationsBarcodes", "locations_id");
        if ($locationId) $to = ["to" => "LOCATION", "locations_id" => $locationId];
    } elseif ($scanLocation['location_assets_id']) $to = ["to" => "ASSET", "location_assets_id" => $scanLocation['location_assets_id']];
    elseif (is_string($scanLocation['assetsBarcodes_customLocation']) and trim($scanLocation['assetsBarcodes_customLocation']) !== "") $to = ["to" => "CUSTOM", "assetsMovements_customLocation" => mb_substr($scanLocation['assetsBarcodes_customLocation'], 0, 500)];
    if ($to) assetMove($assetId, $to, ["source" => $scanned ? "SCAN" : "MANUAL", "assetsBarcodesScans_id" => $scanId ?: null]);
}

/**
 * The stages of the sales pipeline a project status can belong to (projectsStatuses_pipelineStage). Only Won projects
 * count as revenue; Lead and Opportunity are still being chased; Lost and Cancelled have fallen through.
 */
const PROJECT_PIPELINE_STAGES = ["LEAD" => "Lead", "OPPORTUNITY" => "Opportunity", "WON" => "Won", "LOST" => "Lost", "CANCELLED" => "Cancelled"];

/**
 * Columns to add to a query that has projectsStatuses in it. A sub-status (projectsStatuses_parent) is shown as
 * "Parent / Name" wherever a project's status is shown or chosen: use projectsStatuses_fullName, not projectsStatuses_name.
 */
const PROJECT_STATUS_PARENT_NAME = "(SELECT parentStatuses.projectsStatuses_name FROM projectsStatuses AS parentStatuses WHERE parentStatuses.projectsStatuses_id=projectsStatuses.projectsStatuses_parent) AS projectsStatuses_parentName";
const PROJECT_STATUS_FULL_NAME = "CONCAT(COALESCE((SELECT CONCAT(parentStatuses.projectsStatuses_name, ' / ') FROM projectsStatuses AS parentStatuses WHERE parentStatuses.projectsStatuses_id=projectsStatuses.projectsStatuses_parent), ''), projectsStatuses.projectsStatuses_name) AS projectsStatuses_fullName";
/** The condition for a status being a heading: one with sub-statuses, which projects sit on instead of on it */
const PROJECT_STATUS_IS_HEADING = "EXISTS (SELECT 1 FROM projectsStatuses AS subStatuses WHERE subStatuses.projectsStatuses_parent=projectsStatuses.projectsStatuses_id AND subStatuses.projectsStatuses_deleted=0)";

/**
 * Work out how many units of an asset are free to assign between two dates.
 *
 * A serialized asset is one row holding one unit, so this returns 1 when it's free and 0 when
 * it clashes - exactly what the old "is there a clashing assignment?" check did. An unserialized
 * asset holds a quantity of interchangeable units instead, so what's free is its stock less
 * everything already committed to projects overlapping these dates.
 *
 * This counts assignments, and the units a blocking maintenance job has taken out of order where it takes only some
 * of an unserialized asset's units - a caller choosing assets to put on a project also needs to check
 * assetFlagsAndBlocks() for maintenance jobs blocking the whole asset.
 *
 * @param array $asset The asset, including at least assets_id and assets_quantity
 * @param string $deliverStart Start of the period to check, as a MySQL datetime
 * @param string $deliverEnd End of the period to check, as a MySQL datetime
 * @param int|null $projectsId A project whose own assignments count towards the total even if its
 *                             status releases assets - the project the units are wanted for
 * @param int|null $ignoreAssignmentsId An assignment to leave out of the total, used when changing
 *                                      an existing assignment rather than making a new one
 * @param bool $countOutOfOrder Whether units out of order take away from what's free. Moving a project that already
 *                              holds units isn't stopped by them, just as a block on the whole asset doesn't stop it
 * @return array ["quantity" => units held, "assigned" => units committed, "outOfOrder" => units a blocking job has
 *               taken out of service, "available" => units free, "assignments" => the clashing assignments found]
 */
function assetAvailableQuantity($asset, $deliverStart, $deliverEnd, $projectsId = null, $ignoreAssignmentsId = null, $countOutOfOrder = true)
{
    global $DBLIB;
    $quantity = (isset($asset['assets_quantity']) ? intval($asset['assets_quantity']) : 1);
    if ($quantity < 1) $quantity = 1; //Pre-migration rows, and anything that's somehow been zeroed, hold one unit

    $DBLIB->where("assetsAssignments.assets_id", $asset['assets_id']);
    $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
    if ($ignoreAssignmentsId !== null) $DBLIB->where("assetsAssignments.assetsAssignments_id", $ignoreAssignmentsId, "!=");
    $DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "LEFT");
    $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
    $DBLIB->where("projects.projects_deleted", 0);
    if ($projectsId !== null) $DBLIB->where("(projects.projects_id = '" . intval($projectsId) . "' OR projectsStatuses.projectsStatuses_assetsReleased = 0)");
    else $DBLIB->where("projectsStatuses.projectsStatuses_assetsReleased", 0);
    $DBLIB->where("((projects_dates_deliver_start >= '" . $deliverStart . "' AND projects_dates_deliver_start <= '" . $deliverEnd . "') OR (projects_dates_deliver_end >= '" . $deliverStart . "' AND projects_dates_deliver_end <= '" . $deliverEnd . "') OR (projects_dates_deliver_end >= '" . $deliverEnd . "' AND projects_dates_deliver_start <= '" . $deliverStart . "'))");
    $assignments = $DBLIB->get("assetsAssignments", null, ["assetsAssignments.assetsAssignments_id", "assetsAssignments.assetsAssignments_quantity", "assetsAssignments.projects_id", "projects.projects_name"]);

    $assigned = 0;
    foreach ($assignments as $assignment) {
        $assigned += (intval($assignment['assetsAssignments_quantity']) > 0 ? intval($assignment['assetsAssignments_quantity']) : 1);
    }
    $outOfOrder = ($countOutOfOrder and $quantity > 1) ? assetUnitsOutOfOrder($asset['assets_id'])['units'] : 0;
    return [
        "quantity" => $quantity,
        "assigned" => $assigned,
        "outOfOrder" => $outOfOrder,
        "available" => max(0, $quantity - $assigned - $outOfOrder),
        "assignments" => $assignments,
    ];
}

/**
 * Waits for any other request that is booking assets to finish, and holds off others until this one ends. Take it before
 * checking what's available, so nobody books the same units between the check and saving. Returns whether it got the lock
 */
function assetBookingsLock(): bool
{
    global $DBLIB;
    return $DBLIB->rawQueryOne("SELECT GET_LOCK(CONCAT('assetBookings:', MD5(DATABASE())), 20) AS locked")['locked'] == 1;
}

/**
 * The units of an unserialized asset that maintenance jobs have taken out of service: those on open jobs with their
 * block switched on that take only some of the asset's units. A job taking the whole asset isn't counted here - it
 * blocks the asset (assetFlagsAndBlocks()).
 *
 * @return array ["units" => units out of order, never more than the asset holds, "jobs" => the holds that take them]
 */
function assetUnitsOutOfOrder($assetId)
{
    $units = 0;
    $held = null;
    $jobs = [];
    foreach (assetHolds($assetId) as $hold) {
        if ($hold["source"] != "JOB" or $hold["units"] === null or $hold["maintenanceJobs_blockAssets"] != 1) continue;
        $units += $hold["units"];
        $held = $hold["unitsHeld"];
        $jobs[] = $hold;
    }
    return ["units" => $held === null ? 0 : min($units, $held), "jobs" => $jobs];
}
function assetLatestScan($assetid)
{
    if ($assetid == null)
        return false;
    global $DBLIB;
    //Only a location or container asset of the asset's own business - scanning to set a status used to record any it was sent
    $DBLIB->where("assets_id", $assetid);
    $instanceId = intval($DBLIB->getValue("assets", "instances_id"));
    $DBLIB->orderBy("assetsBarcodesScans.assetsBarcodesScans_timestamp", "DESC");
    $DBLIB->where("assetsBarcodes.assets_id", $assetid);
    $DBLIB->where("assetsBarcodes.assetsBarcodes_deleted", 0);
    $DBLIB->join("assetsBarcodes", "assetsBarcodes.assetsBarcodes_id=assetsBarcodesScans.assetsBarcodes_id");
    $DBLIB->join("locationsBarcodes", "locationsBarcodes.locationsBarcodes_id=assetsBarcodesScans.locationsBarcodes_id", "LEFT");
    $DBLIB->join("assets", "assets.assets_id=assetsBarcodesScans.location_assets_id AND assets.instances_id=" . $instanceId, "LEFT");
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    $DBLIB->join("locations", "locations.locations_id=locationsBarcodes.locations_id AND locations.instances_id=" . $instanceId, "LEFT");
    $DBLIB->join("users", "users.users_userid=assetsBarcodesScans.users_userid");
    return $DBLIB->getone("assetsBarcodesScans", ["assetsBarcodesScans.*", "users.users_name1", "users.users_name2", "locations.locations_name", "locations.locations_id", "assets.assetTypes_id", "assetTypes.assetTypes_name", "assets.assets_tag"]);
}
/**
 * Where the equipment is at each of a business's statuses: in the warehouse until one that leaves it, out on the job
 * until one that returns it, and so on - the same headings as the asset statuses page gives its steps. Each status
 * gets "phase", the number of its part of the journey counting from 0, and "phaseName". A deleted status has no
 * effect, so it is in the part its place in the order falls in.
 *
 * @param int $instancesId The business the statuses are of
 * @param array $statuses Its statuses, in order
 * @return array The statuses, each with "phase" and "phaseName"
 */
function assetStatusPhases($instancesId, $statuses)
{
    global $DBLIB;
    $locationIds = [];
    foreach ($statuses as $status) {
        if ($status['assetsAssignmentsStatus_effect'] == "MOVES_TO_LOCATION" and $status['assetsAssignmentsStatus_locations_id']) $locationIds[] = $status['assetsAssignmentsStatus_locations_id'];
    }
    $locations = [];
    if (count($locationIds) > 0) {
        $DBLIB->where("instances_id", $instancesId);
        $DBLIB->where("locations_id", $locationIds, "IN");
        $locations = array_column($DBLIB->get("locations", null, ["locations_id", "locations_name"]) ?: [], "locations_name", "locations_id");
    }
    $phase = 0;
    $name = "In the warehouse";
    foreach ($statuses as &$status) {
        $place = null;
        if (!$status['assetsAssignmentsStatus_deleted']) {
            if ($status['assetsAssignmentsStatus_effect'] == "LEAVES_WAREHOUSE") $place = "Out on the job";
            elseif ($status['assetsAssignmentsStatus_effect'] == "RETURNS_TO_WAREHOUSE") $place = "Back in the warehouse";
            elseif ($status['assetsAssignmentsStatus_effect'] == "MOVES_TO_LOCATION") $place = "At " . ($locations[$status['assetsAssignmentsStatus_locations_id']] ?? "a location");
        }
        if ($place !== null and $place !== $name) {
            $phase++;
            $name = $place;
        }
        $status['phase'] = $phase;
        $status['phaseName'] = $name;
    }
    unset($status);
    return $statuses;
}
/**
 * Build the asset dispatch board columns for an instance.
 * Asset assignment statuses are soft-deleted, so a status that's been deleted can still be referenced
 * by assets that were assigned to it before deletion (matched here by ID, so a later reorder of the
 * active statuses can never collide with a deleted one). An asset with no status at all (NULL) is
 * always shown in whichever status is currently first - if they have all been deleted, the one that was
 * first is included here too, so those assets aren't lost from the board.
 * Columns are keyed by assetsAssignmentsStatus_id, and each says which part of the journey it is in (assetStatusPhases()).
 * @param int $instancesId The instance that owns the statuses
 * @param array $assetsList The assigned assets to place onto the board, grouped by assetType (as built in projects/data.php)
 * @return array Board columns keyed by assetsAssignmentsStatus_id, each including an "assets" key
 */
function buildAssetsAssignmentsBoard($instancesId, $assetsList)
{
    global $DBLIB;

    $statuses = assetStatuses($instancesId);
    $statusIds = array_column($statuses, 'assetsAssignmentsStatus_id');
    $defaultStatusId = $statuses[0]['assetsAssignmentsStatus_id'] ?? null; //the single column NULL-status assets are placed into

    $missingIds = [];
    $needsDefaultColumn = false;
    foreach ($assetsList as $assetType) {
        foreach ($assetType['assets'] as $asset) {
            $statusId = $asset['assetsAssignmentsStatus_id'];
            if ($statusId !== null) {
                if (!in_array($statusId, $statusIds)) $missingIds[$statusId] = true;
            } elseif ($defaultStatusId === null) {
                $needsDefaultColumn = true;
            }
        }
    }

    if (!empty($missingIds)) {
        $DBLIB->where("instances_id", $instancesId);
        $DBLIB->where("assetsAssignmentsStatus_id", array_keys($missingIds), "IN");
        foreach ($DBLIB->get("assetsAssignmentsStatus") as $deletedStatus) {
            $statuses[] = $deletedStatus;
            $statusIds[] = $deletedStatus['assetsAssignmentsStatus_id'];
        }
    }
    if ($needsDefaultColumn) {
        $DBLIB->where("instances_id", $instancesId);
        $DBLIB->where("assetsAssignmentsStatus_order", 0);
        $DBLIB->orderBy("assetsAssignmentsStatus_id", "ASC");
        $defaultStatus = $DBLIB->getOne("assetsAssignmentsStatus");
        if ($defaultStatus) {
            $defaultStatusId = $defaultStatus['assetsAssignmentsStatus_id'];
            if (!in_array($defaultStatusId, $statusIds)) $statuses[] = $defaultStatus;
        }
    }
    usort($statuses, function ($a, $b) {
        return $a['assetsAssignmentsStatus_order'] <=> $b['assetsAssignmentsStatus_order'];
    });
    $statuses = assetStatusPhases($instancesId, $statuses);

    $board = [];
    foreach ($statuses as $status) {
        $tempAssets = [];
        foreach ($assetsList as $assetType) {
            foreach ($assetType['assets'] as $asset) {
                if ($asset['assetsAssignmentsStatus_id'] !== null) {
                    if ($asset['assetsAssignmentsStatus_id'] == $status['assetsAssignmentsStatus_id']) $tempAssets[] = $asset;
                } elseif ($status['assetsAssignmentsStatus_id'] == $defaultStatusId) { //assets with no status at all go in the one default column
                    $tempAssets[] = $asset;
                }
            }
        }
        foreach ($tempAssets as &$tempAsset) {
            //The holds that warn about or block this asset, at either stage, for the badges on its card
            $tempAsset['boardHolds'] = [];
            foreach (assetHolds($tempAsset['assets_id']) as $hold) {
                $mode = ($hold['assign'] == "BLOCK" or $hold['dispatch'] == "BLOCK") ? "BLOCK" : (($hold['assign'] == "WARN" or $hold['dispatch'] == "WARN") ? "WARN" : "ALLOW");
                if ($hold['units'] !== null and $mode == "BLOCK") $mode = "WARN"; //It only holds back some units, so the rest can still go
                if ($mode != "ALLOW") $tempAsset['boardHolds'][] = $hold + ["mode" => $mode];
            }
        }
        unset($tempAsset);
        $status['assets'] = $tempAssets;
        $board[$status['assetsAssignmentsStatus_id']] = $status;
    }
    return $board;
}
/**
 * Strip the "assets" key from each column of a board built by buildAssetsAssignmentsBoard().
 * Used for the copy of the board that's JSON-encoded into the page for JavaScript, which only
 * needs the status metadata - the assets themselves are already rendered from the full board and
 * would otherwise be duplicated in full in the page's HTML and in client memory for no purpose.
 * @param array $board A board as returned by buildAssetsAssignmentsBoard()
 * @return array The same board with each column's "assets" key removed
 */
function stripBoardAssets($board)
{
    $slim = [];
    foreach ($board as $key => $status) {
        unset($status['assets']);
        $slim[$key] = $status;
    }
    return $slim;
}

// Setup the "PAGEDATA" array which is used by Twig
$PAGEDATA = array('CONFIG' => $CONFIG, 'VERSION' => $bCMS->getVersionNumber(), 'VERSIONURL' => $bCMS->getReleasesUrl(), 'SOURCEURL' => $bCMS->getSourceUrl());

// Setup the "MAINTENANCEJOBPRIORITIES" array which is used by Twig
$GLOBALS['MAINTENANCEJOBPRIORITIES'] = [
    1 => ["class" => "danger", "id" => 1, "text" => "Emergency"],
    2 => ["class" => "danger", "id" => 2, "text" => "Business Critical"],
    3 => ["class" => "danger", "id" => 3, "text" => "Urgent"],
    4 => ["class" => "danger", "id" => 4, "text" => "Routine - High"],
    5 => ["class" => "warning", "id" => 5, "text" => "Routine - Medium", "default" => true],
    6 => ["class" => "warning", "id" => 6, "text" => "Routine - Low"],
    7 => ["class" => "warning", "id" => 7, "text" => "Monthly-cycle Maintenance"],
    8 => ["class" => "success", "id" => 8, "text" => "Annual-cycle Maintenance"],
    9 => ["class" => "success", "id" => 9, "text" => "Long Term"],
    10 => ["class" => "info", "id" => 10, "text" => "Log only"]
];
$PAGEDATA['MAINTENANCEJOBPRIORITIES'] = $GLOBALS['MAINTENANCEJOBPRIORITIES'];


// The themes a user can choose
require_once __DIR__ . '/libs/Themes/themes.php';

// The regions dates, times and numbers can be written in
require_once __DIR__ . '/libs/Regions/regions.php';

// The in-app help, for the "?" link on every page
require_once __DIR__ . '/libs/Help/Help.php';

// The sidebar each person arranges for themselves
require_once __DIR__ . '/libs/Sidebar/Sidebar.php';

// Include Twig Extensions
require_once __DIR__ . '/libs/twigExtensions.php';

// Try to open up a session cookie
try {
    session_set_cookie_params([
        "lifetime" => 43200, //12hours
        "path" => "/",
        "httponly" => true, //Scripts have no need to read it
        "samesite" => "Lax", //Not Strict: the cookie has to come back with the redirect from Google/Microsoft sign-in and with links in emails
        "secure" => (!empty($_SERVER['HTTPS']) and $_SERVER['HTTPS'] !== "off") or stripos((string) $CONFIG['ROOTURL'], "https://") === 0,
    ]);
    session_start(); //Open up the session
} catch (Exception $e) {
    //Do Nothing
}


// Include the content security policy
$CSP = [
    "default-src" => [
        ["value" => "'none'", "comment" => ""]
    ],
    "script-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "'unsafe-inline'", "comment" => "We have loads of inline JS"],
        ["value" => "'unsafe-eval'", "comment" => ""],
        ["value" => "https://cdnjs.cloudflare.com", "comment" => ""],
        ["value" => "https://www.youtube.com", "comment" => "Training modules allow youtube embed"],
        ["value" => "https://*.ytimg.com", "comment" => "Training modules allow youtube embed"]
    ],
    "style-src" => [
        ["value" => "'unsafe-inline'", "comment" => "We have loads of inline CSS"],
        ["value" => "'self'", "comment" => ""],
        ["value" => "https://cdnjs.cloudflare.com", "comment" => ""],
        ["value" => "https://fonts.googleapis.com", "comment" => "Google fonts is used extensivley"]
    ],
    "font-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "data:", "comment" => ""],
        ["value" => "https://fonts.googleapis.com", "comment" => "Google fonts is used extensivley"],
        ["value" => "https://fonts.gstatic.com", "comment" => "Google fonts is used extensivley"],
        ["value" => "https://cdnjs.cloudflare.com", "comment" => "Libraries referenced in HTML"]
    ],
    "manifest-src" => [
        ["value" => "'self'", "comment" => ""]
    ],
    "img-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "data:", "comment" => ""],
        ["value" => "blob:", "comment" => ""],
        ["value" => "https://cdnjs.cloudflare.com", "comment" => "Libraries referenced in HTML"],
        ["value" => "https://*.ytimg.com", "comment" => "Training modules allow youtube embed"]
    ],
    "connect-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "https://cdnjs.cloudflare.com", "comment" => "Browser fetches source maps from CDN scripts"],
    ],
    "frame-src" => [
        ["value" => "'self'", "comment" => "Pages that make a PDF, inside the page that needs it"],
        ["value" => "https://www.youtube.com", "comment" => "Training modules allow youtube embed"]
    ],
    "object-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "blob:", "comment" => "Inline PDFs generated by the system"]
    ],
    "worker-src" => [
        ["value" => "'self'", "comment" => ""],
        ["value" => "blob:", "comment" => "Use of camera"]
    ],
    "frame-ancestors" => [
        ["value" => "'self'", "comment" => ""]
    ]
];

foreach (brandingImageOrigins() as $origin) {
    $CSP['img-src'][] = ["value" => $origin, "comment" => "White-label branding image (server/branding.php)"];
}

if ($CONFIG['CSP_ENABLED'] === "Enabled") {
    // The only values allowed into the header from config: a host, optionally with a scheme, a leading "*." and a port
    $CSPSourcePattern = '/^((https?|wss?):\/\/)?(\*\.)?[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*(:\d{1,5})?$/';

    // Browsers upload to and show files from the file storage, wherever this installation keeps it (AWS S3, MinIO, Backblaze B2, Cloudflare R2 etc.)
    $CSPStorageSources = [];
    foreach (FileStorage::locations() as $CSPLocation) $CSPStorageSources = array_merge($CSPStorageSources, $CSPLocation->browserOrigins()); //Wherever new uploads go, older files may still be in any of them
    // Images can be resized through an image transform domain wherever they are kept, folders on the server included
    $CSPTransformURL = parse_url((string) $CONFIGCLASS->get('CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN'));
    if (is_array($CSPTransformURL) and isset($CSPTransformURL['scheme'], $CSPTransformURL['host'])) {
        $CSPStorageSources[] = $CSPTransformURL['scheme'] . "://" . $CSPTransformURL['host'] . (isset($CSPTransformURL['port']) ? ":" . $CSPTransformURL['port'] : "");
    }
    foreach (array_unique($CSPStorageSources) as $CSPSource) {
        if (!preg_match($CSPSourcePattern, $CSPSource)) continue;
        foreach (["img-src", "connect-src"] as $CSPDirective) {
            $CSP[$CSPDirective][] = ["value" => $CSPSource, "comment" => "File storage"];
        }
    }

    // Extra sources the administrator has allowed, such as an analytics host
    foreach (array_unique(preg_split('/[\s,]+/', (string) $CONFIG['CSP_EXTRA_SOURCES'], -1, PREG_SPLIT_NO_EMPTY)) as $CSPSource) {
        if (!preg_match($CSPSourcePattern, $CSPSource)) continue;
        foreach (["script-src", "style-src", "font-src", "img-src", "connect-src", "frame-src"] as $CSPDirective) {
            $CSP[$CSPDirective][] = ["value" => $CSPSource, "comment" => "Set in config"];
        }
    }

    $CSPString = "Content-Security-Policy: ";
    foreach ($CSP as $key => $value) {
        $CSPString .= $key;
        foreach ($value as $subvalue) {
            $CSPString .= " " . $subvalue['value'];
        }
        $CSPString .= ";";
    }
    header($CSPString);
}


// Include the Auth class
require_once __DIR__ . '/libs/Auth/main.php';
$GLOBALS['AUTH'] = new bID;

// Plain numbers in the viewer's region (Twig's number_format filter)
regionApplyNumberFormat($TWIG);
