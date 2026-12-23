<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Weekly overtime for hourly crew. The rules themselves are more keys in the JSON of the overtime columns (see
 * crewRulesFromInput() in src/common/libs/bCMS/crewPricing.php), and there are none to begin with.
 *
 * - crewAssignments_weeklyOvertime: how many of a row's regular hours are weekly overtime. It depends on the person's
 *   other shifts that week, so it's worked out when any of them changes (src/common/libs/bCMS/crewWeeks.php) and saved,
 *   for everything that shows the row to use the same number.
 * - instances_config_weekStart: the day the business's weeks start on, for counting those hours.
 */
final class CrewWeeklyOvertime extends AbstractMigration
{
    public function change(): void
    {
        $this->table('crewAssignments')
            ->addColumn('crewAssignments_weeklyOvertime', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => 0, 'comment' => 'How many of its regular hours are weekly overtime, given the person\'s other shifts that week'])
            ->addIndex(['crewAssignments_start'])
            ->update();
        $this->table('instances')
            ->addColumn('instances_config_weekStart', 'integer', ['limit' => 1, 'null' => false, 'default' => 0, 'comment' => 'The day weeks start on, to count weekly overtime: 0 is Sunday and 6 is Saturday'])
            ->update();
    }
}
