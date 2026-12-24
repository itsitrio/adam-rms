<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectTypeSettings.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_TYPES:CREATE")) die("404");

$array = [];
foreach ($_POST['formData'] ?? [] as $item) {
    $array[$item['name']] = $item['value'];
}
if (!isset($array['projectsTypes_name'])) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);
$fields = projectTypeFieldsToSave($array, $AUTH->data['instance']['instances_id']);
if (is_string($fields)) finish(false, ["code" => "PARAM-ERROR", "message" => $fields]);

$fields['instances_id'] = $AUTH->data['instance']['instances_id'];
$insert = $DBLIB->insert("projectsTypes", $fields);
if (!$insert) finish(false);
if (($fields['projectsTypes_default'] ?? 0) == 1) projectTypeOnlyDefault($AUTH->data['instance']['instances_id'], $insert);

$bCMS->auditLog("INSERT", "projectsTypes", json_encode($fields), $AUTH->data['users_userid']);
finish(true, null, ["projectsTypes_id" => $insert]);

/** @OA\Post(
 *     path="/instances/projectTypes/new.php", 
 *     summary="Create Project Type", 
 *     description="Create a project type  
Requires Instance Permission PROJECTS:PROJECT_TYPES:CREATE
", 
 *     operationId="createProjectType", 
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