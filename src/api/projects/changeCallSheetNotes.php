<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT") or !isset($_POST['projects_id'])) die("404");
if (!is_string($_POST['projects_callSheetNotes'] ?? null) or mb_strlen($_POST['projects_callSheetNotes']) > 5000) finish(false, ["code" => "PARAM-ERROR", "message" => "The notes can be up to 5000 characters"]);

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$project = $DBLIB->getOne("projects", ["projects_id"]);
if (!$project) finish(false);
if (trim($_POST['projects_callSheetNotes']) !== "") projectTypeRefuse($project['projects_id'], "crew");
$DBLIB->where("projects_id", $project['projects_id']);
if (!$DBLIB->update("projects", ["projects_callSheetNotes" => trim($_POST['projects_callSheetNotes'])])) finish(false);

$bCMS->auditLog("UPDATE-CALL-SHEET-NOTES", "projects", "Set the call sheet notes to " . trim($_POST['projects_callSheetNotes']), $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/changeCallSheetNotes.php",
 *     summary="Change Call Sheet Notes",
 *     description="Change the notes a project's call sheets print
Requires Instance Permission PROJECTS:PROJECT_CREW:EDIT
",
 *     operationId="changeCallSheetNotes",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Response(response="404", description="Permission Error"),
 *     @OA\Parameter(name="projects_id", in="query", description="Project ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="projects_callSheetNotes", in="query", description="The notes, up to 5000 characters", required="true", @OA\Schema(type="string")),
 * )
 */
