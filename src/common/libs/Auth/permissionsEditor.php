<?php
/**
 * What the two roles & permissions pages show (instances/permissions.php for a business's roles, server/permissions.php
 * for the server's position groups), built from the permission definitions in instanceActions.php or serverActions.php:
 * the permissions grouped by area (their Category) and, within an area, by block (their Table), each with a plain
 * label. The page itself is src/twigIncludes/permissionsEditor.twig.
 */

/** A definition's display text in sentence case ("Asset Barcodes" -> "Asset barcodes"), keeping words in capitals ("CMS") */
function permissionsEditorText(?string $text, bool $capitalise = true): string
{
    $words = preg_split('/\s+/', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY);
    $words = array_map(fn ($word) => (strlen($word) > 1 and strtoupper($word) === $word) ? $word : strtolower($word), $words);
    $text = implode(" ", $words);
    return $capitalise ? ucfirst($text) : $text;
}

/** What a permission is called on the page: its own Label if it has one, else its Type and Detail ("Edit: custom price") */
function permissionsEditorLabel(array $action): string
{
    if (!empty($action['Label'])) return $action['Label'];
    $type = permissionsEditorText($action['Type'] ?? '');
    if ($type === '') return permissionsEditorText($action['Detail'] ?? '');
    $detail = permissionsEditorText($action['Detail'] ?? '', false);
    return $detail === '' ? $type : $type . ": " . $detail;
}

/**
 * The definitions grouped for the page, and what the page's script needs to know about each permission.
 *
 * @param array $actions The definitions, keyed by permission
 * @param array $areaOrder Categories in the order to show them; any others follow in alphabetical order
 * @param array $roles Each role as [id, name, count (people who hold it, or null), granted (its permission keys)]
 */
function permissionsEditor(array $actions, array $areaOrder, array $roles): array
{
    $typeOrder = ["View", "Create", "Edit", "Import", "Transfer", "Archive", "Delete", "Permanently Delete"];
    $rank = fn ($list, $value) => ($i = array_search($value, $list)) === false ? count($list) : $i;

    $grouped = [];
    foreach ($actions as $key => $action) $grouped[$action['Category']][$action['Table'] ?? ''][$key] = $action;
    uksort($grouped, fn ($a, $b) => $rank($areaOrder, $a) <=> $rank($areaOrder, $b) ?: strcasecmp($a, $b));

    $areas = [];
    $script = ["areas" => [], "labels" => [], "dependencies" => [], "cautions" => [], "granted" => []];
    foreach ($grouped as $category => $tables) {
        // The area's own block ("Assets" in Assets) first, then the rest alphabetically
        uksort($tables, fn ($a, $b) => ($b === $category) <=> ($a === $category) ?: strcasecmp($a, $b));
        $area = ["id" => count($areas), "name" => permissionsEditorText($category), "total" => 0, "tables" => []];
        $areaKeys = [];
        foreach ($tables as $table => $tableActions) {
            uksort($tableActions, function ($a, $b) use ($tableActions, $typeOrder, $rank) {
                return $rank($typeOrder, $tableActions[$a]['Type']) <=> $rank($typeOrder, $tableActions[$b]['Type'])
                    ?: strcasecmp($tableActions[$a]['Type'], $tableActions[$b]['Type'])
                    ?: strcasecmp((string) $tableActions[$a]['Detail'], (string) $tableActions[$b]['Detail']);
            });
            $block = ["id" => $area['id'] . "-" . count($area['tables']), "name" => permissionsEditorText($table), "permissions" => []];
            foreach ($tableActions as $key => $action) {
                $label = permissionsEditorLabel($action);
                $dependencies = array_values(array_filter((array) ($action['Dependencies'] ?? []), fn ($d) => $d !== '' and $d !== null));
                $block['permissions'][] = [
                    "key" => $key,
                    "label" => $label,
                    "comment" => $action['Comment'] ?? null,
                    "caution" => $action['Caution'] ?? null,
                    "search" => strtolower(implode(" ", [$area['name'], $block['name'], $label, $key, $action['Comment'] ?? ''])),
                ];
                $script['labels'][$key] = ($block['name'] !== '' ? $block['name'] . " – " : "") . $label;
                if ($dependencies) $script['dependencies'][$key] = $dependencies;
                if (!empty($action['Caution'])) $script['cautions'][$key] = $action['Caution'];
                $areaKeys[] = $key;
            }
            $area['tables'][] = $block;
        }
        $area['total'] = count($areaKeys);
        $script['areas'][] = $areaKeys;
        $areas[] = $area;
    }
    foreach ($roles as $role) {
        // Only permissions that exist count: a role can hold keys that are no longer (or never were) defined
        $script['granted'][$role['id']] = array_values(array_intersect($role['granted'], array_keys($actions)));
    }
    $script['granted'] = (object) $script['granted'];
    return ["areas" => $areas, "roles" => $roles, "script" => $script];
}
