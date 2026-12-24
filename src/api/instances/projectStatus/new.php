<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectStatuses.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_STATUSES:CREATE")) die("404");

$array = [];
foreach ($_POST['formData'] ?? [] as $item) {
    $array[$item['name']] = $item['value'];
}
$fields = projectStatusFieldsToSave($array, $AUTH->data['instance']['instances_id']);
if (is_string($fields)) finish(false, ["code" => "PARAM-ERROR", "message" => $fields]);

$fields['instances_id'] = $AUTH->data['instance']['instances_id'];
$status = $DBLIB->insert("projectsStatuses", $fields);
if (!$status) finish(false);
projectStatusRenumber($AUTH->data['instance']['instances_id']);
if (($fields['projectsStatuses_default'] ?? 0) == 1) projectStatusOnlyDefault($AUTH->data['instance']['instances_id'], $status);

$bCMS->auditLog("INSERT", "projectsStatuses", json_encode($fields), $AUTH->data['users_userid']);
finish(true, null, ["projectsStatuses_id" => $status]);

/**
 *  @OA\Post(
 *      path="/instances/projectStatus/new.php",
 *      summary="Create Project Status",
 *      description="Create new Project Status  
Requires Instance Permission PROJECTS:PROJECT_STATUSES:CREATE
",
 *      operationId="createProjectStatus",
 *      tags={"projectStatus"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *      @OA\Parameter(
 *          name="formData",
 *          in="query",
 *          description="Project Status Data",
 *          required="true",
 *          @OA\Schema(
 *              type="object",
 *              @OA\Property(
 *                  property="projectsStatuses_name",
 *                  type="string",
 *                  description="The status's name",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_description",
 *                  type="string",
 *                  description="Shown with the name when choosing a status",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_fontAwesome",
 *                  type="string",
 *                  description="Font Awesome classes for its icon, such as ""fas fa-check"", or empty for none",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_backgroundColour",
 *                  type="string",
 *                  description="A #rrggbb color. The text color is worked out from it",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_pipelineStage",
 *                  type="string",
 *                  description="LEAD, OPPORTUNITY, WON, LOST or CANCELLED",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_assetsReleased",
 *                  type="boolean",
 *                  description="Assets on projects with this status are free for other bookings",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_default",
 *                  type="boolean",
 *                  description="New projects start in this status",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_retired",
 *                  type="boolean",
 *                  description="Don't offer this status for projects that don't have it",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_parent",
 *                  type="integer",
 *                  description="The status this is a sub-status of, or empty for none",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_rank",
 *                  type="integer",
 *                  description="Its place in the list of statuses. Leave out to put it last",
 *              ),
 *          ),
 *      ),
 *  )
 */