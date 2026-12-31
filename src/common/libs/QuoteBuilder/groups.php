<?php
/**
 * The Quote Builder's groups of quote headings: a "Main stage" with Video, Audio and Lighting under it. Only the Quote
 * Builder has them, so they are in tables of their own and the classic project page and its documents never see them.
 *
 * Those have the same headings as one list, in the order of projectsQuoteSections_rank. That order comes first here too: a
 * group is where the first of its headings is, whatever the classic page has done to them, and a heading made there is outside
 * any group. Each change made here writes the order again so that a group's headings are next to each other
 * (quoteGroupsSave()), and the classic list reads as the groups do from top to bottom.
 */

/** The permission to change groups, and to start one from a template, as for the headings themselves */
const QUOTE_GROUP_PERMISSION = "PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES";
/** The permission to save and delete the business's templates: anyone who can lay out a quote. The only place to change if that should be fewer people, with its test in permissions.spec.ts */
const QUOTE_GROUP_TEMPLATE_PERMISSION = QUOTE_GROUP_PERMISSION;

/** A project's headings that haven't been deleted, in the order they are printed: [projectsQuoteSections_id, projectsQuoteSections_name] */
function quoteGroupSections(int $projectId): array
{
    global $DBLIB;
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("projectsQuoteSections_deleted", 0);
    $DBLIB->orderBy("projectsQuoteSections_rank", "ASC");
    $DBLIB->orderBy("projectsQuoteSections_id", "ASC");
    return $DBLIB->get("projectsQuoteSections", null, ["projectsQuoteSections_id", "projectsQuoteSections_name"]) ?: [];
}

/**
 * A project's groups and headings, as they go down the quote: [id, name, sections]. A heading outside any group is on its own,
 * with an id of 0 and no name, and a group can have none.
 *
 * $sections are the project's headings in the order they are printed, as any rows with their id in $key, such as
 * $FINANCIALS['quote']['sections'] for a document or quoteBoard()'s. They are given back as they are. Left out, they are
 * quoteGroupSections().
 */
function quoteGroups(int $projectId, ?array $sections = null, string $key = "projectsQuoteSections_id"): array
{
    global $DBLIB;
    $sections = array_values($sections ?? quoteGroupSections($projectId));
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("projectsQuoteGroups_deleted", 0);
    $groups = array_column($DBLIB->get("projectsQuoteGroups", null, ["projectsQuoteGroups_id", "projectsQuoteGroups_name", "projectsQuoteGroups_sectionsBefore", "projectsQuoteGroups_rank"]) ?: [], null, "projectsQuoteGroups_id");
    $links = [];
    if ($groups and $sections) {
        $DBLIB->where("projectsQuoteSections_id", array_column($sections, $key), "IN");
        $links = array_column($DBLIB->get("projectsQuoteSectionGroups", null, ["projectsQuoteSections_id", "projectsQuoteGroups_id"]) ?: [], "projectsQuoteGroups_id", "projectsQuoteSections_id");
    }
    $items = $order = [];
    foreach ($sections as $index => $section) {
        $group = $groups[$links[$section[$key]] ?? 0] ?? null;
        $item = $group ? "group" . $group['projectsQuoteGroups_id'] : "section" . $section[$key];
        if (!isset($items[$item])) {
            $items[$item] = ["id" => (int) ($group['projectsQuoteGroups_id'] ?? 0), "name" => $group['projectsQuoteGroups_name'] ?? null, "sections" => []];
            $order[$item] = [$index, 1, 0];
        }
        $items[$item]['sections'][] = $section;
    }
    foreach ($groups as $id => $group) {
        if (isset($items["group" . $id])) continue;
        $items["group" . $id] = ["id" => (int) $id, "name" => $group['projectsQuoteGroups_name'], "sections" => []];
        $order["group" . $id] = [min((int) $group['projectsQuoteGroups_sectionsBefore'], count($sections)), 0, (int) $group['projectsQuoteGroups_rank']];
    }
    uksort($items, fn($a, $b) => $order[$a] <=> $order[$b]);
    return array_values($items);
}

/** A project's groups in order for its documents (documents.php): [id, name, sections (ids)]. Headings outside a group are in none of them */
function quoteBuilderGroups(int $projectId): array
{
    $groups = array_filter(quoteGroups($projectId), fn($item) => $item['id'] > 0);
    return array_values(array_map(fn($group) => ["sections" => array_map("intval", array_column($group['sections'], "projectsQuoteSections_id"))] + $group, $groups));
}

/** The same with only ids, to change and give to quoteGroupsSave(): [id, sections] */
function quoteGroupIds(int $projectId): array
{
    return array_map(fn($item) => ["id" => $item['id'], "sections" => array_map("intval", array_column($item['sections'], "projectsQuoteSections_id"))], quoteGroups($projectId));
}

/** Starts a change to a project's groups. Nobody else can change them until it is committed, as each change writes the whole order */
function quoteGroupsStart(int $projectId): void
{
    global $DBLIB;
    $DBLIB->startTransaction();
    $DBLIB->rawQuery("SELECT projects_id FROM projects WHERE projects_id = ? FOR UPDATE", [$projectId]);
}

/** Puts all of a project's groups and headings in this order, as quoteGroupIds() has them */
function quoteGroupsSave(int $projectId, array $items): void
{
    global $DBLIB;
    $failed = fn() => finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not change the groups"]);
    $all = array_merge([], ...array_column($items, "sections"));
    if ($all) {
        $DBLIB->where("projectsQuoteSections_id", $all, "IN");
        if (!$DBLIB->delete("projectsQuoteSectionGroups")) $failed();
    }
    $rank = 0;
    foreach (array_values($items) as $position => $item) {
        if ($item['id']) {
            $DBLIB->where("projects_id", $projectId);
            $DBLIB->where("projectsQuoteGroups_id", $item['id']);
            if (!$DBLIB->update("projectsQuoteGroups", ["projectsQuoteGroups_sectionsBefore" => $rank, "projectsQuoteGroups_rank" => $position])) $failed();
        }
        foreach ($item['sections'] as $section) {
            $DBLIB->where("projects_id", $projectId);
            $DBLIB->where("projectsQuoteSections_id", $section);
            if (!$DBLIB->update("projectsQuoteSections", ["projectsQuoteSections_rank" => $rank++])) $failed();
            if ($item['id'] and !$DBLIB->insert("projectsQuoteSectionGroups", ["projectsQuoteSections_id" => $section, "projectsQuoteGroups_id" => $item['id']])) $failed();
        }
    }
}

/** Makes a heading, for quoteGroupsSave() to put somewhere */
function quoteGroupNewSection(int $projectId, string $name): int
{
    global $DBLIB, $AUTH, $bCMS;
    $id = $DBLIB->insert("projectsQuoteSections", ["projects_id" => $projectId, "projectsQuoteSections_name" => $name, "projectsQuoteSections_rank" => 0]);
    if (!$id) finish(false, ["message" => "Could not create section"]);
    $bCMS->auditLog("INSERT", "projectsQuoteSections", $id, $AUTH->data['users_userid'], null, $projectId);
    return $id;
}

/** A name someone typed for a group, heading or template. Ends the request if there isn't one */
function quoteGroupName(mixed $name): string
{
    $name = is_string($name) ? trim($name) : "";
    if ($name === "" or !mb_check_encoding($name, "UTF-8")) finish(false, ["code" => "PARAM-ERROR", "message" => "Give it a name"]);
    return mb_substr($name, 0, 255);
}

/** A group of one of the business's projects. Ends the request if there is none */
function quoteGroupAsked(mixed $id): array
{
    global $DBLIB, $AUTH;
    if (!is_scalar($id)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
    $DBLIB->join("projects", "projectsQuoteGroups.projects_id=projects.projects_id", "INNER");
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projectsQuoteGroups.projectsQuoteGroups_deleted", 0);
    $DBLIB->where("projectsQuoteGroups.projectsQuoteGroups_id", $id);
    $group = $DBLIB->getone("projectsQuoteGroups", ["projectsQuoteGroups.projectsQuoteGroups_id", "projectsQuoteGroups.projects_id", "projectsQuoteGroups.projectsQuoteGroups_name"]);
    if (!$group) finish(false, ["message" => "Cannot find group"]);
    projectTypeRefuse($group['projects_id'], ["finance", "assets"]);
    return $group;
}

/** The business's templates to start a group from: [id, name, sections (names)] */
function quoteGroupTemplates(): array
{
    global $DBLIB, $AUTH;
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsQuoteGroupTemplates_deleted", 0);
    $DBLIB->orderBy("projectsQuoteGroupTemplates_name", "ASC");
    $DBLIB->orderBy("projectsQuoteGroupTemplates_id", "ASC");
    return array_map(fn($template) => [
        "id" => (int) $template['projectsQuoteGroupTemplates_id'], "name" => $template['projectsQuoteGroupTemplates_name'], "sections" => json_decode($template['projectsQuoteGroupTemplates_sections'], true) ?: [],
    ], $DBLIB->get("projectsQuoteGroupTemplates", null, ["projectsQuoteGroupTemplates_id", "projectsQuoteGroupTemplates_name", "projectsQuoteGroupTemplates_sections"]) ?: []);
}

/** One of them. Ends the request if there is none */
function quoteGroupTemplateAsked(mixed $id): array
{
    foreach (quoteGroupTemplates() as $template) if (is_scalar($id) and (string) $template['id'] === (string) $id) return $template;
    finish(false, ["message" => "Cannot find template"]);
}
