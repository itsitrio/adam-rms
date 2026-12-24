<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Seeing and accepting quotes have permissions of their own, apart from those for a project's payments. Everyone who could
 * do either still can: each new permission is given to the roles, and the people with extra ones, that have the one it was.
 */
final class QuotePermissions extends AbstractMigration
{
    private const PERMISSIONS = [
        "PROJECTS:QUOTES:VIEW" => "PROJECTS:PROJECT_PAYMENTS:VIEW",
        "PROJECTS:QUOTES:ACCEPT" => "PROJECTS:PROJECT_PAYMENTS:CREATE",
    ];
    private const HOLDERS = ["instancePositions" => "instancePositions_actions", "userInstances" => "userInstances_extraPermissions"];

    public function up(): void
    {
        $this->eachHolder(function (array $actions): array {
            foreach (self::PERMISSIONS as $gets => $has) {
                if (in_array($has, $actions, true) and !in_array($gets, $actions, true)) $actions[] = $gets;
            }
            return $actions;
        });
    }

    public function down(): void
    {
        $this->eachHolder(fn(array $actions): array => array_values(array_diff($actions, array_keys(self::PERMISSIONS))));
    }

    private function eachHolder(callable $change): void
    {
        foreach (self::HOLDERS as $table => $column) {
            foreach ($this->fetchAll("SELECT {$table}_id, $column FROM $table WHERE $column IS NOT NULL") as $row) {
                $actions = array_values(array_filter(array_map("trim", explode(",", (string) $row[$column]))));
                $new = $change($actions);
                if ($new === $actions) continue;
                $this->execute("UPDATE $table SET $column = ? WHERE {$table}_id = ?", [implode(",", $new), $row["{$table}_id"]]);
            }
        }
    }
}
