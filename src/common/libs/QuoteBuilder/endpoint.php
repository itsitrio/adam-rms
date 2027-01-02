<?php
/** What the Quote Builder's own endpoints (api/projects/builder/) start with */

/** Ends the request unless the Quote Builder is on for whoever is asking */
function quoteBuilderRefuse(): void
{
    if (!BetaFeatures::enabledFor("quote-builder")) finish(false, ["code" => "BETA-OFF", "message" => "The Quote Builder isn't turned on for you"]);
}

/** The id of a project of the business's that someone asked for. Ends the request if there is none, or its type has nothing to put on a quote */
function quoteBuilderProject(mixed $id): int
{
    global $DBLIB, $AUTH;
    if (!is_scalar($id)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projects.projects_id", $id);
    $project = $DBLIB->getone("projects", ["projects_id"]);
    if (!$project) finish(false, ["message" => "Cannot find project"]);
    projectTypeRefuse($project['projects_id'], ["finance", "assets"]);
    return (int) $project['projects_id'];
}
