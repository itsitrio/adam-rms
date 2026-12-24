<?php
require_once __DIR__ . '/projectFinance.php';
use Money\Currency;
use Money\Money;

/** Assigning assets to a project, for api/projects/assets/assign.php and for goods received on a purchase order. Needs api/apiHead.php */

//The columns of assets joined to assetTypes that assignAssetsToProject() needs
const PROJECT_ASSIGN_ASSET_FIELDS = ["assetTypes_name","assets_tag","assets_id","assets_dayRate","assets_weekRate","assetTypes_dayRate","assetTypes_weekRate","assetTypes_mass","assetTypes_value","assets_value","assets_mass","assets_assetGroups","assets_unserialized","assets_quantity"];

/** One of the business's projects, as assignAssetsToProject() takes it, or why assets can't be assigned to it */
function projectForAssigning($projectId)
{
    global $DBLIB, $AUTH;
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projects.projects_id", $projectId);
    $project = $DBLIB->getone("projects", ["projects_id","projects_dates_deliver_start","projects_dates_deliver_end","projects_defaultDiscount","projects_name"]);
    if (!$project) return "Project not found";
    if ($project["projects_dates_deliver_start"] == null or $project["projects_dates_deliver_end"] == null or (strtotime($project["projects_dates_deliver_start"]) >= strtotime($project["projects_dates_deliver_end"]))) return "Please set the dates for the project before attempting to assign assets";
    return $project;
}

/**
 * Assigns assets, and those linked to them, to a project, and adds them to its finances
 *
 * @param array $project from projectForAssigning()
 * @param array $assets rows with PROJECT_ASSIGN_ASSET_FIELDS, that the user may assign
 * @param mixed $assetId the asset that was asked for, if it was only one: then it's an error if that one can't be assigned
 * @param int $quantityWanted how many units of that asset
 * @return array|string ["failed" => [["assets_id" => ...], ...]] for those that couldn't be, or what's wrong
 */
function assignAssetsToProject(array $project, array $assets, $assetId = null, int $quantityWanted = 1)
{
    global $DBLIB, $AUTH, $bCMS;
    if (!assetBookingsLock()) return "Someone else is booking assets. Please try again";
    $projectFinanceHelper = new projectFinance();
    $projectFinanceCacher = new projectFinanceCacher($project['projects_id']);
    $priceMaths = $projectFinanceHelper->durationMaths($project['projects_id']);

    $addLinked = function ($linkedTo, $linkCount) use (&$addLinked, &$assetsToProcess, &$assetsLinked, $project) {
        global $DBLIB;
        array_push($assetsLinked,$linkedTo);
        $DBLIB->where("assets.assets_linkedTo", $linkedTo);
        $DBLIB->where("assets.assets_id", $assetsLinked, "NOT IN"); // Make sure an asset is not double counted
        $DBLIB->where("assets.assets_deleted", 0);
        $DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= '" . $project["projects_dates_deliver_end"] . "')");
        $DBLIB->join("assetTypes","assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
        foreach ($DBLIB->get("assets",null,PROJECT_ASSIGN_ASSET_FIELDS) as $asset) {
            $asset['linkedto'] = $linkCount;
            $assetsToProcess[] = $asset;
            $addLinked($asset['assets_id'],(count($assetsToProcess)-1));
        }
    };
    $assetsToProcess = [];
    $assetsLinked = [];
    foreach ($assets as $asset) {
        $asset['linkedto'] = false;
        $assetsToProcess[] = $asset;
        $addLinked($asset['assets_id'],(count($assetsToProcess)-1));
    }
    $assetsFailed = [];
    $assetsProcessing = [];
    foreach ($assetsToProcess as $asset) {
        //Linked assets come along one unit at a time however many units of the asset they hang off were taken
        $quantity = (($assetId !== null and $assetId == $asset['assets_id']) ? $quantityWanted : 1);
        if ($quantity > 1 and $asset['assets_unserialized'] != 1) return "Only unserialized assets can be assigned in quantities - assign another asset of this type instead";
        $availability = assetAvailableQuantity($asset, $project["projects_dates_deliver_start"], $project["projects_dates_deliver_end"], $project['projects_id']);
        //An asset gets one assignment per project, so more units of something the project already has are a change to that assignment rather than a new one
        $alreadyOnProject = false;
        foreach ($availability['assignments'] as $clashingAssignment) {
            if ($clashingAssignment['projects_id'] == $project['projects_id']) $alreadyOnProject = true;
        }
        if ($alreadyOnProject) {
            if ($assetId !== null and $assetId == $asset['assets_id']) return ($asset['assets_unserialized'] == 1 ? "This asset is already assigned to this project - change the quantity on that assignment instead" : "Asset wanted not available");
            $assetsFailed[] = ["assets_id" => $asset['assets_id']];
            $assetsProcessing[] = $asset;
            continue;
        }
        $flagsBlocks = assetFlagsAndBlocks($asset['assets_id']); //Can't assign anything with a block on it, however many units it holds
        if ($flagsBlocks['COUNT']['BLOCK'] > 0 or $availability['available'] < $quantity) {
            if ($assetId !== null and $assetId == $asset['assets_id']) return (($flagsBlocks['COUNT']['BLOCK'] == 0 and $availability['quantity'] > 1) ? "Only " . $availability['available'] . " of the " . $availability['quantity'] . " units held are available" : "Asset wanted not available"); //Fail because the one we were supposed to assign hasn't worked
            $assetsFailed[] = ["assets_id" => $asset['assets_id']];
        } else {
            $insertData = [
                "projects_id" => $project['projects_id'],
                "assets_id" => $asset['assets_id'],
                "assetsAssignments_deleted" => 0,
                "assetsAssignments_timestamp" => date('Y-m-d H:i:s'),
                "assetsAssignments_quantity" => $quantity,
                //The project keeps the rates in effect now, so a later change to the asset's or its type's rates doesn't reprice it
                "assetsAssignments_dayRate" => projectFinance::currentRate($asset, 'dayRate'),
                "assetsAssignments_weekRate" => projectFinance::currentRate($asset, 'weekRate'),
                "assetsAssignments_linkedTo" => ($asset['linkedto'] !== false ? $assetsProcessing[$asset['linkedto']]['insertedid'] : null),
                "assetsAssignments_discount" => ($asset['linkedto'] !== false ? $AUTH->data['instance']['instances_config_linkedDefaultDiscount'] : $project['projects_defaultDiscount'])
            ];
            $insert = $DBLIB->insert("assetsAssignments", $insertData);
            if ($insert) {
                //Calculate the maths changes needed for this assignment and add it to the project
                $projectFinanceCacher->adjust('projectsFinanceCache_mass',($asset['assets_mass'] !== null ? $asset['assets_mass'] : $asset['assetTypes_mass']) * $quantity);
                $projectFinanceCacher->adjust('projectsFinanceCache_value',(new Money(($asset['assets_value'] !== null ? $asset['assets_value'] : $asset['assetTypes_value']), new Currency($AUTH->data['instance']['instances_config_currency'])))->multiply($quantity));

                $price = new Money(null, new Currency($AUTH->data['instance']['instances_config_currency']));
                $price = $price->add((new Money(projectFinance::currentRate($asset, 'dayRate'), new Currency($AUTH->data['instance']['instances_config_currency'])))->multiply($priceMaths['days']));
                $price = $price->add((new Money(projectFinance::currentRate($asset, 'weekRate'), new Currency($AUTH->data['instance']['instances_config_currency'])))->multiply($priceMaths['weeks']));
                $price = $price->multiply($quantity);
                $projectFinanceCacher->adjust('projectsFinanceCache_equipmentSubTotal', $price,false);

                //Thought a discount can't be set, there might be a default one from the project
                if ($insertData['assetsAssignments_discount'] > 0) $projectFinanceCacher->adjust('projectsFinanceCache_equiptmentDiscounts', $price->subtract($price->multiply(1 - ($insertData['assetsAssignments_discount'] / 100))));

                $asset['insertedid'] = $insert;

                $usersNotified = []; //If user follows multiple groups which this asset is in they'll be notified multiple times otherwise
                foreach (explode(",",$asset['assets_assetGroups']) as $group) {
                    if (is_numeric($group)) {
                        foreach ($bCMS->usersWatchingGroup($group) as $user) {
                            if ($user != $AUTH->data['users_userid'] and !in_array($user,$usersNotified)) {
                                array_push($usersNotified,$user);
                                notify(18,$user, $AUTH->data['instance']['instances_id'], "Asset " . $bCMS->aTag($asset['assets_tag']) . " assigned to project", ($quantity > 1 ? $quantity . " units of asset " : "Asset ") . $bCMS->aTag($asset['assets_tag']) . " (" . $asset["assetTypes_name"] . ") ha" . ($quantity > 1 ? "ve" : "s") . " been added to the project " . $project['projects_name'] . " by " . $AUTH->data['users_name1'] . " " . $AUTH->data['users_name2']);
                            }
                        }
                    }
                }

                $bCMS->auditLog("ASSIGN-ASSET", "assetsAssignments", $insert, $AUTH->data['users_userid'], null, $project['projects_id']);
            } elseif ($assetId !== null and $assetId == $asset['assets_id']) return "Cannot insert assignment"; //Fail because the one we were supposed to assign hasn't worked
            else $assetsFailed[] = $asset;
        }
        $assetsProcessing[] = $asset;
    }
    return $projectFinanceCacher->save() ? ["failed" => $assetsFailed] : "Finance Cacher Save failed";
}
