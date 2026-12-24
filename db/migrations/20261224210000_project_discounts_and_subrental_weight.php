<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Discounts on crew, discounts on a whole project and the weight of subrented equipment.
 *
 * A project's discount is a payments row of type 5: an amount (payments_amount), or a percentage of everything the project
 * charges (payments_discount), with what the client's documents call it in payments_comment. What the project's discounts
 * come to is kept in the running totals, as a percentage follows whatever else changes
 */
final class ProjectDiscountsAndSubrentalWeight extends AbstractMigration
{
    public function change(): void
    {
        $this->table('crewAssignments')
            ->addColumn('crewAssignments_discount', 'decimal', ['null' => true, 'default' => null, 'precision' => 5, 'scale' => 2, 'comment' => 'Percentage off what the client is charged for this crew member. Never changes what they cost'])
            ->update();
        $this->table('payments')
            ->addColumn('payments_mass', 'decimal', ['null' => true, 'default' => null, 'precision' => 55, 'scale' => 5, 'comment' => 'What one unit of a subrental line weighs, in kg'])
            ->update();
        $this->table('projectsFinanceCache')
            ->addColumn('projectsFinanceCache_projectDiscounts', 'biginteger', ['null' => false, 'default' => 0, 'comment' => 'What the discounts on the whole project (payments_type 5) come to, which is taken off the grand total'])
            ->update();
    }
}
