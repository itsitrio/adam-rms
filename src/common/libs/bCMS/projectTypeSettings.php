<?php
/**
 * Setting up project types: the colors and starter types offered, and the checks on what's saved.
 * What a type lets its projects include is in projectTypes.php.
 */

/** The colors a type can be given on its settings page, name => #rrggbb */
const PROJECT_TYPE_COLORS = [
    "Blue" => "#2563eb",
    "Teal" => "#0d9488",
    "Green" => "#16a34a",
    "Yellow" => "#ca8a04",
    "Orange" => "#ea580c",
    "Red" => "#dc2626",
    "Pink" => "#db2777",
    "Purple" => "#7c3aed",
    "Gray" => "#64748b",
];

/** Types a business can add in one go. "features" are the ones that are on; null is all of them */
const PROJECT_TYPE_STARTERS = [
    "Full Project" => ["description" => "Everything a production can need", "color" => "#2563eb", "features" => null],
    "Dry Rental" => ["description" => "Equipment only, with no crew", "color" => "#0d9488", "features" => ["client", "venue", "delivery", "assets", "subrentals", "sales", "finance", "purchasing", "files", "notes"]],
    "Talent Only" => ["description" => "Crew and talent, with no equipment", "color" => "#7c3aed", "features" => ["client", "venue", "crew", "vacancies", "finance", "purchasing", "files", "notes"]],
    "Asset Sale" => ["description" => "Selling equipment or consumables outright", "color" => "#ea580c", "features" => ["client", "delivery", "sales", "finance", "purchasing", "files", "notes"]],
    "Internal" => ["description" => "Our own use, with no client and nothing to bill", "color" => "#64748b", "features" => ["assets", "crew", "files", "notes"]],
];

/** The starter types the business doesn't have a type of the same name as yet, as a list of names */
function projectTypeStartersMissing(int $instanceId): array
{
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("projectsTypes_deleted", 0);
    $names = array_map(fn($type) => mb_strtolower(trim($type['projectsTypes_name'])), $DBLIB->get("projectsTypes", null, ["projectsTypes_name"]));
    return array_values(array_filter(array_keys(PROJECT_TYPE_STARTERS), fn($name) => !in_array(mb_strtolower($name), $names)));
}

/**
 * The projectsTypes columns to save from what was posted, or a message saying what's wrong with it. Anything that
 * isn't a setting of the type (its business, its deleted flag, a column that doesn't exist) is left out.
 * $type is the type being edited, or null for a new one.
 */
function projectTypeFieldsToSave(array $posted, int $instanceId, ?array $type = null): array|string
{
    global $DBLIB;
    foreach ($posted as $value) if ($value !== null and !is_scalar($value)) return "That project type couldn't be read";
    $fields = [];

    if (array_key_exists("projectsTypes_name", $posted) or $type === null) {
        $fields['projectsTypes_name'] = trim($posted['projectsTypes_name'] ?? "");
        if ($fields['projectsTypes_name'] === "") return "Enter a name for the project type";
        if (mb_strlen($fields['projectsTypes_name']) > 200) return "The name can't be longer than 200 characters";
    }
    if (array_key_exists("projectsTypes_description", $posted)) {
        $fields['projectsTypes_description'] = trim($posted['projectsTypes_description'] ?? "") ?: null;
        if (mb_strlen($fields['projectsTypes_description'] ?? "") > 255) return "The description can't be longer than 255 characters";
    }
    if (array_key_exists("projectsTypes_color", $posted)) {
        $fields['projectsTypes_color'] = strtolower($posted['projectsTypes_color'] ?? "") ?: null;
        if ($fields['projectsTypes_color'] !== null and !preg_match('/^#[0-9a-f]{6}$/D', $fields['projectsTypes_color'])) return "Choose a color from the list";
    }
    if (array_key_exists("projectsTypes_startStatus", $posted)) {
        $fields['projectsTypes_startStatus'] = null;
        if (($posted['projectsTypes_startStatus'] ?? "") !== "") {
            if (!ctype_digit((string) $posted['projectsTypes_startStatus'])) return "Project status not found";
            $DBLIB->where("instances_id", $instanceId);
            $DBLIB->where("projectsStatuses_deleted", 0);
            $DBLIB->where("NOT " . PROJECT_STATUS_IS_HEADING);
            $DBLIB->where("(projectsStatuses_retired = 0 OR projectsStatuses_id = ?)", [$type['projectsTypes_startStatus'] ?? 0]); //One the type already has can have been retired since
            $DBLIB->where("projectsStatuses_id", $posted['projectsTypes_startStatus']);
            $fields['projectsTypes_startStatus'] = $DBLIB->getValue("projectsStatuses", "projectsStatuses_id");
            if (!$fields['projectsTypes_startStatus']) return "Project status not found";
        }
    }
    foreach ([...array_column(PROJECT_TYPE_FEATURES, "column"), "projectsTypes_default", "projectsTypes_retired"] as $switch) {
        if (array_key_exists($switch, $posted)) $fields[$switch] = in_array($posted[$switch], [1, "1", true, "true"], true) ? 1 : 0;
    }

    if (($fields['projectsTypes_retired'] ?? $type['projectsTypes_retired'] ?? 0) == 1) {
        if (($fields['projectsTypes_default'] ?? 0) == 1) return "A retired type can't be the one preselected for new projects";
        $fields['projectsTypes_default'] = 0; //Retiring the default leaves the business without one
    }
    return $fields;
}

/** Whether an edit asks for the type to be deleted */
function projectTypeDeletePosted(array $posted): bool
{
    return in_array($posted['projectsTypes_deleted'] ?? null, [1, "1", true, "true"], true);
}

/** Only one type in a business is preselected for new projects: stops the others being it */
function projectTypeOnlyDefault(int $instanceId, int $typeId): void
{
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("projectsTypes_id", $typeId, "!=");
    $DBLIB->where("projectsTypes_default", 1);
    $DBLIB->update("projectsTypes", ["projectsTypes_default" => 0]);
}

/**
 * Why a type can't be changed to have these features, or null if it can. One that affects money or bookings
 * stays on while the type's projects hold any of it, or they would go on counting with nowhere to see them.
 */
function projectTypeFeaturesInUse(array $type, array $fields): ?string
{
    if (!function_exists("projectTypeHiddenData")) return null;
    $before = projectTypeFeatures($type);
    $after = projectTypeFeatures(array_merge($type, $fields));
    $turnedOff = array_keys(array_filter($before, fn($on, $feature) => $on and !$after[$feature], ARRAY_FILTER_USE_BOTH));
    if (count($turnedOff) < 1) return null;
    $problems = [];
    foreach (projectTypeHiddenData($type['instances_id'], $type['projectsTypes_id']) as $feature => $data) {
        if ($data['blocks'] and in_array($feature, $turnedOff)) $problems[] = PROJECT_TYPE_FEATURES[$feature]['name'] . " (" . $data['projects'] . ($data['projects'] == 1 ? " project" : " projects") . ")";
    }
    if (count($problems) < 1) return null;
    return "Projects of this type still use " . implode(", ", $problems) . ". Remove it from them, or change those projects to another type, before turning it off";
}
