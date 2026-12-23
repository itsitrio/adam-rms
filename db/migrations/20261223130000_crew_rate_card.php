<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * A rate card of crew roles for each business, and overtime rules. Amounts are in minor units of the business's currency.
 *
 * Overtime rules are JSON written by crewRulesFromInput() (src/common/libs/bCMS/crewPricing.php), which describes the
 * keys. In every column, NULL is "nothing set here" and {} is "no overtime rules". Nothing is set to begin with.
 *
 * - instances_config_overtime: the business's default rules.
 * - crewRates_overtime: a role's own rules, used instead of the default.
 * - crewAssignments_overtimeOverride: a crew row's own rules, used instead of both.
 * - crewAssignments_overtime: the rules the row was last saved under, which are the ones its totals are worked out with.
 *   NULL if there were none. Changing the business's or a role's rules doesn't change it until the row is next saved.
 */
final class CrewRateCard extends AbstractMigration
{
    public function change(): void
    {
        $rates = $this->table('crewRates', ['id' => false, 'primary_key' => ['crewRates_id']])
            ->addColumn('crewRates_id', 'integer', ['null' => false, 'identity' => true])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('crewRates_name', 'string', ['limit' => 200, 'null' => false]);
        foreach (['Hour', 'Day', 'Week'] as $unit) {
            $rates->addColumn('crewRates_cost' . $unit, 'biginteger', ['null' => true, 'default' => null, 'comment' => 'What one ' . strtolower($unit) . ' costs the business, in minor units'])
                ->addColumn('crewRates_price' . $unit, 'biginteger', ['null' => true, 'default' => null, 'comment' => 'What the client is charged for one ' . strtolower($unit) . ', in minor units']);
        }
        $rates->addColumn('crewRates_overtime', 'string', ['limit' => 500, 'null' => true, 'default' => null, 'comment' => 'JSON overtime rules. NULL uses the business\'s, {} is none'])
            ->addColumn('crewRates_rank', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('crewRates_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['instances_id'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['constraint' => 'crewRates_instances_instances_id_fk', 'update' => 'CASCADE', 'delete' => 'CASCADE'])
            ->create();
        $this->table('crewAssignments')
            ->addColumn('crewRates_id', 'integer', ['null' => true, 'default' => null, 'comment' => 'The rate card role it was filled in from, if any'])
            ->addColumn('crewAssignments_mealPenalties', 'integer', ['null' => false, 'default' => 0, 'comment' => 'How many meal penalties, for hourly crew'])
            ->addColumn('crewAssignments_overtimeOverride', 'string', ['limit' => 500, 'null' => true, 'default' => null, 'comment' => 'JSON overtime rules for this row alone. NULL uses the role\'s or business\'s, {} is none'])
            ->addColumn('crewAssignments_overtime', 'string', ['limit' => 500, 'null' => true, 'default' => null, 'comment' => 'JSON overtime rules in force when it was last saved, which its totals use'])
            ->addForeignKey('crewRates_id', 'crewRates', 'crewRates_id', ['constraint' => 'crewAssignments_crewRates_crewRates_id_fk', 'update' => 'CASCADE', 'delete' => 'SET_NULL'])
            ->update();
        $this->table('instances')
            ->addColumn('instances_config_overtime', 'string', ['limit' => 500, 'null' => true, 'default' => null, 'comment' => 'JSON overtime rules for hourly crew. NULL is none'])
            ->update();
    }
}
