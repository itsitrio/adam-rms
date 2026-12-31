<?php
/**
 * The Quote Builder's Crew lens (project/twigIncludes/quoteBuilder/crewLens.twig): the same crew as the classic Crew tab,
 * changed with the same endpoints (api/projects/crew). The two in api/projects/builder/crew are for what that tab can't do,
 * adding roles nobody has yet and giving them to someone. A role like that is a crew assignment with no user and no name,
 * which the rest of the app already shows as vacant.
 */
require_once __DIR__ . '/../bCMS/crewWeeks.php';
require_once __DIR__ . '/../bCMS/crewDocuments.php';
require_once __DIR__ . '/../Documents/callSheet.php';

use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Formatter\DecimalMoneyFormatter;
use Money\Money;

const QUOTE_BUILDER_ROLES_LIMIT = 20; //Unfilled roles that can be added in one go

/**
 * What the lens needs, from the page data of api/projects/data.php, or null for someone who doesn't get it. The names are
 * those project/index.php gives the classic tab, so both can use the same forms:
 *   project            with each person's overtime rules as the edit form has them
 *   crewRateCard       the roles and overtime rules for the forms
 *   purchaseLines      the crew's vendors and purchase orders, by "crew:12"
 *   canPurchaseLines, canMuteLines
 *   callSheetDays
 *   crewRecruitment    the open vacancies, with how many applications wait for an answer for those who can give one. Null if they can't see vacancies
 *   otherLabor         Money, or null: Staff lines typed in by hand, which are in the quote's labor but aren't crew
 */
function quoteBuilderCrew(array $page): ?array
{
    global $AUTH;
    $project = $page['project'];
    if (!$project['features']['crew'] or !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW")) return null;
    $money = $project['crewMoney'];

    $lines = array_filter(purchaseOrderProjectLines($project['projects_id'], $money['seeCost']), fn($line) => $line['type'] == "crew");
    if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) $lines = array_map(fn($line) => array_replace($line, ["purchaseOrder" => null, "differs" => false, "quotes" => []]), $lines);
    [$card, $project['crewAssignments']] = quoteBuilderCrewForms($project['crewAssignments'], $money);
    $other = $money['seePrice'] ? $page['FINANCIALS']['payments']['staff']['total']->subtract(new Money($project['crewTotals']['price'], new Currency($AUTH->data['instance']['instances_config_currency']))) : null;
    return [
        "project" => $project,
        "crewRateCard" => $card,
        "purchaseLines" => $lines,
        "canPurchaseLines" => ($project['features']['purchasing'] and $AUTH->instancePermissionCheck("PURCHASE_ORDERS:CREATE") and $money['seeCost']),
        "canMuteLines" => $money['setPrice'],
        "callSheetDays" => array_map("strval", array_keys(callSheetDays($project['crewAssignments']))),
        "crewRecruitment" => quoteBuilderVacancies($project),
        "otherLabor" => ($other !== null and !$other->isZero()) ? $other : null,
    ];
}

/** The rate card and overtime rules for the crew forms, without what the user can't see, and the crew with theirs: [card, crew]. As project/index.php makes them */
function quoteBuilderCrewForms(array $crew, array $money): array
{
    global $AUTH;
    $card = ["roles" => [], "overtime" => null];
    if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:CREATE") and !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT")) return [$card, $crew];
    $typed = function ($amount) use ($AUTH) { //Minor units as someone would type them
        return $amount === null ? "" : (new DecimalMoneyFormatter(new ISOCurrencies()))->format(new Money($amount, new Currency($AUTH->data['instance']['instances_config_currency'])));
    };
    $roleRules = [];
    foreach (crewRateCard(array_column($crew, "crewRates_id")) as $rate) {
        $role = ["id" => (int) $rate['crewRates_id'], "name" => $rate['crewRates_name'], "deleted" => $rate['crewRates_deleted'] == 1];
        $roleRules[$role['id']] = crewRulesVisible(crewRulesDecode($rate['crewRates_overtime']), $money['seeCost']);
        if ($money['setPrice']) {
            $role += ["overtime" => crewRulesForForm($roleRules[$role['id']], $money['setCost']), "rates" => []];
            foreach (["hour", "day", "week"] as $unit) {
                $amounts = crewRateFor($rate, $unit);
                if (!$money['setCost']) $amounts['cost'] = null;
                if ($amounts['cost'] !== null or $amounts['price'] !== null) $role['rates'][$unit] = array_map($typed, $amounts);
            }
        }
        $card['roles'][] = $role;
    }
    if (!$money['setPrice']) return [$card, $crew];
    $business = crewRulesVisible(crewRulesDecode($AUTH->data['instance']['instances_config_overtime']), $money['seeCost']);
    $card['overtime'] = crewRulesForForm($business, $money['setCost']);
    foreach ($crew as $key => $person) {
        $own = $person['crewAssignments_overtimeOverride'];
        $crew[$key]['overtimeForm'] = $own === null ? "" : ($own ? crewRulesForForm($own, $money['setCost']) : "none");
        $crew[$key]['rulesChanged'] = ($person['crewAssignments_rateUnit'] == "hour" and crewRulesResolve($own, $roleRules[$person['crewRates_id']] ?? null, $business) != ($person['crewAssignments_overtime'] ?? []));
    }
    return [$card, $crew];
}

/** The project's vacancies people can still apply for, as the classic Crew tab lists them, or null for someone who can't see them */
function quoteBuilderVacancies(array $project): ?array
{
    global $DBLIB, $AUTH;
    if (!$project['features']['vacancies'] or !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES")) return null;
    $DBLIB->where("projectsVacantRoles_deleted", 0);
    $DBLIB->where("projectsVacantRoles_open", 1);
    $DBLIB->where("(projectsVacantRoles_deadline IS NULL OR projectsVacantRoles_deadline >= ?)", [date("Y-m-d H:i:s")]);
    $DBLIB->where("projectsVacantRoles_slots > projectsVacantRoles_slotsFilled");
    $DBLIB->where("projects_id", $project['projects_id']);
    if ($AUTH->data['instance']['instancePositions_id']) $DBLIB->where("(projectsVacantRoles_visibleToGroups IS NULL OR FIND_IN_SET(?, projectsVacantRoles_visibleToGroups) > 0)", [$AUTH->data['instance']['instancePositions_id']]); //Server admins can have no position
    $vacancies = $DBLIB->get("projectsVacantRoles") ?: [];
    $recruits = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT:CREW_RECRUITMENT");
    foreach ($vacancies as $key => $vacancy) {
        //Who the applications page (project/crew/applications.php) lets in
        $manages = $project['projects_manager'] == $AUTH->data['users_userid'];
        if ($vacancy['projectsVacantRoles_privateToPM'] == 1) $mayReview = $manages;
        else $mayReview = ($manages or $vacancy['projectsVacantRoles_applicationVisibleToUsers'] == null or in_array($AUTH->data['users_userid'], explode(",", $vacancy['projectsVacantRoles_applicationVisibleToUsers'])));
        $vacancies[$key]['waiting'] = null;
        if (!$recruits or !$mayReview) continue;
        $DBLIB->where("projectsVacantRoles_id", $vacancy['projectsVacantRoles_id']);
        $DBLIB->where("projectsVacantRolesApplications_deleted", 0);
        $DBLIB->where("projectsVacantRolesApplications_withdrawn", 0);
        $DBLIB->where("projectsVacantRolesApplications_status", 0);
        $vacancies[$key]['waiting'] = $DBLIB->getValue("projectsVacantRolesApplications", "COUNT(*)");
    }
    return $vacancies;
}

/** For the lens's endpoints: one of the business's projects, with what the email to new crew says about it. Ends the request if there isn't one, or its type has no crew */
function quoteBuilderCrewProject($id): array
{
    global $DBLIB, $AUTH, $bCMS;
    if (!is_scalar($id)) finish(false, ["code" => "PARAM-ERROR", "message" => "Project not found"]);
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projects.projects_id", $id);
    $DBLIB->join("users", "projects.projects_manager=users.users_userid", "LEFT");
    $DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
    $project = $DBLIB->getOne("projects", [...$bCMS->projectManagerPersonaJoin(), "projects_id", "projects_name", "projectsTypes_config_finance", "projects_dates_use_start", "projects_dates_use_end", "users.users_name1", "users.users_name2", "users.users_email"]);
    if (!$project) finish(false, ["code" => "PARAM-ERROR", "message" => "Project not found"]);
    projectTypeRefuse($project['projects_id'], "crew");
    return $project;
}

/** The other projects someone is on the crew of while this one runs, as api/projects/crew/assign.php tells them */
function quoteBuilderCrewClashes(array $project, int $userId): array
{
    global $DBLIB;
    if (!$project['projects_dates_use_start'] or !$project['projects_dates_use_end']) return [];
    $DBLIB->join("projects", "crewAssignments.projects_id=projects.projects_id", "INNER");
    $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
    $DBLIB->where("crewAssignments.users_userid", $userId);
    $DBLIB->where("crewAssignments.crewAssignments_deleted", 0);
    $DBLIB->where("crewAssignments.projects_id", $project['projects_id'], "!=");
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projectsStatuses.projectsStatuses_assetsReleased", 0);
    $DBLIB->where("projects.projects_dates_use_start", $project['projects_dates_use_end'], "<=");
    $DBLIB->where("projects.projects_dates_use_end", $project['projects_dates_use_start'], ">=");
    return $DBLIB->get("crewAssignments", null, ["crewAssignments.projects_id", "projects.projects_name", "crewAssignments.crewAssignments_role"]) ?: [];
}
