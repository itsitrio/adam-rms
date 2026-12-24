<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectTypeSettings.php';

$array = [];
foreach ($_POST['formData'] ?? [] as $item) {
    $array[$item['name']] = $item['value'];
}
if (!is_numeric($array['projectsTypes_id'] ?? null)) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);
elseif (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_TYPES:EDIT")) die("404");

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsTypes_deleted", 0);
$DBLIB->where("projectsTypes_id", $array['projectsTypes_id']);
$type = $DBLIB->getOne("projectsTypes");
if (!$type) finish(false, ["code" => "PARAM-ERROR", "message" => "Project type not found"]);

$delete = projectTypeDeletePosted($array);
if ($delete) {
    if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_TYPES:DELETE")) die("404");
    $DBLIB->where("projectsTypes_id", $type['projectsTypes_id']);
    $DBLIB->where("projects_deleted", 0);
    $projects = $DBLIB->getValue("projects", "COUNT(*)");
    if ($projects > 0) finish(false, ["code" => "IN-USE", "message" => "This type is used by " . $projects . ($projects == 1 ? " project" : " projects") . ", so it can't be deleted. Retire it instead"]);
    $fields = ["projectsTypes_deleted" => 1, "projectsTypes_default" => 0];
} else {
    $fields = projectTypeFieldsToSave($array, $AUTH->data['instance']['instances_id'], $type);
    if (is_string($fields)) finish(false, ["code" => "PARAM-ERROR", "message" => $fields]);
    if (count($fields) < 1) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);
    $inUse = projectTypeFeaturesInUse($type, $fields);
    if ($inUse) finish(false, ["code" => "IN-USE", "message" => $inUse]);
}

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsTypes_deleted", 0);
$DBLIB->where("projectsTypes_id", $type['projectsTypes_id']);
if (!$DBLIB->update("projectsTypes", $fields)) finish(false);
if (($fields['projectsTypes_default'] ?? 0) == 1) projectTypeOnlyDefault($AUTH->data['instance']['instances_id'], $type['projectsTypes_id']);

$bCMS->auditLog("EDIT", "projectsTypes", json_encode(["projectsTypes_id" => $type['projectsTypes_id']] + $fields), $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/instances/projectTypes/edit.php", 
 *     summary="Edit Project Type", 
 *     description="Edit a project type  
Requires Instance Permission PROJECTS:PROJECT_TYPES:EDIT, and PROJECTS:PROJECT_TYPES:DELETE to delete one, which no project may use
", 
 *     operationId="editProjectType", 
 *     tags={"projectTypes"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *                 @OA\Property(
 *                     property="response", 
 *                     type="array", 
 *                     description="A null Array",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="default", 
 *         description="Error",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="formData",
 *         in="query",
 *         description="The project type data",
 *         required="true", 
 *         @OA\Schema(
 *             type="object", 
 *             @OA\Property(
 *                 property="projectsTypes_id", 
 *                 type="integer", 
 *                 description="The project type id",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_deleted", 
 *                 type="boolean", 
 *                 description="Delete the project type. Nothing else sent with it is saved",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_name", 
 *                 type="string", 
 *                 description="The project type name",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_finance", 
 *                 type="boolean", 
 *                 description="Use finance in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_files", 
 *                 type="boolean", 
 *                 description="Use files in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_assets", 
 *                 type="boolean", 
 *                 description="Use assets in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_client", 
 *                 type="boolean", 
 *                 description="Use clients in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_venue", 
 *                 type="boolean", 
 *                 description="Use locations in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_notes", 
 *                 type="boolean", 
 *                 description="Use notes in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_crew", 
 *                 type="boolean", 
 *                 description="Use crew in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_description", 
 *                 type="string", 
 *                 description="Shown when choosing a type for a new project",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_color", 
 *                 type="string", 
 *                 description="A #rrggbb color, or empty for none",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_startStatus", 
 *                 type="integer", 
 *                 description="The project status id new projects start with, or empty for the business's usual first status",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_default", 
 *                 type="boolean", 
 *                 description="Preselect this type for new projects",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_retired", 
 *                 type="boolean", 
 *                 description="Don't offer this type for new projects",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_delivery", 
 *                 type="boolean", 
 *                 description="Use delivery and shipping in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_subrentals", 
 *                 type="boolean", 
 *                 description="Use subrentals (needs finance) in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_sales", 
 *                 type="boolean", 
 *                 description="Use sales (needs finance) in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_vacancies", 
 *                 type="boolean", 
 *                 description="Use crew vacancies (needs crew) in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_purchasing", 
 *                 type="boolean", 
 *                 description="Use purchasing (needs finance) in project type",
 *             ),
 *             @OA\Property(
 *                 property="projectsTypes_config_subprojects", 
 *                 type="boolean", 
 *                 description="Use sub-projects in project type",
 *             ),
 *         ),
 *     ), 
 * )
 */