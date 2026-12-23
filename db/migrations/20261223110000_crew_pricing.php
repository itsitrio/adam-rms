<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Crew assignments can have a time, a cost and a client price. Everything is optional: an assignment without them works
 * as it always has. Amounts are in minor units of the business's currency, as in payments, and are for one unit
 * (an hour, a day, or the whole job for a flat rate) - multiply by crewAssignments_quantity for the total.
 *
 * - payments_id: the Staff line (payments, type 4) that charges the client for this assignment. The assignment owns it:
 *   it's set exactly while the assignment has a price, and the line is only changed by changing the assignment.
 * - instances_config_laborMarkupPercent: the markup new crew start with. NULL is no default.
 */
final class CrewPricing extends AbstractMigration
{
    public function change(): void
    {
        $this->table('crewAssignments')
            ->addColumn('crewAssignments_start', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('crewAssignments_end', 'datetime', ['null' => true, 'default' => null])
            ->addColumn('crewAssignments_quantity', 'decimal', ['null' => true, 'default' => null, 'precision' => 8, 'scale' => 2, 'comment' => 'How many rate units: hours or days. Always 1 for a flat rate'])
            ->addColumn('crewAssignments_rateUnit', 'string', ['null' => true, 'default' => null, 'limit' => 8, 'comment' => 'hour, day or flat'])
            ->addColumn('crewAssignments_cost', 'biginteger', ['null' => true, 'default' => null, 'comment' => 'What one unit costs the business, in minor units'])
            ->addColumn('crewAssignments_price', 'biginteger', ['null' => true, 'default' => null, 'comment' => 'What the client is charged for one unit, in minor units'])
            ->addColumn('crewAssignments_priceMode', 'string', ['null' => true, 'default' => null, 'limit' => 8, 'comment' => 'How the price was set: direct, percent or amount (markups over the cost). NULL without a price'])
            ->addColumn('crewAssignments_markupPercent', 'decimal', ['null' => true, 'default' => null, 'precision' => 7, 'scale' => 2, 'comment' => 'For priceMode percent: 25 is 25% over the cost'])
            ->addColumn('crewAssignments_markupAmount', 'biginteger', ['null' => true, 'default' => null, 'comment' => 'For priceMode amount: added to the cost of one unit, in minor units'])
            ->addColumn('payments_id', 'integer', ['null' => true, 'default' => null, 'comment' => 'The Staff line this assignment owns, if it has a price'])
            ->addIndex(['payments_id'], ['unique' => true, 'name' => 'crewAssignments_payments_id_uindex'])
            ->addForeignKey('payments_id', 'payments', 'payments_id', [
                'constraint' => 'crewAssignments_payments_payments_id_fk',
                'update' => 'CASCADE',
                'delete' => 'SET_NULL',
            ])
            ->update();
        $this->table('instances')
            ->addColumn('instances_config_laborMarkupPercent', 'decimal', ['null' => true, 'default' => null, 'precision' => 7, 'scale' => 2])
            ->update();
    }
}
