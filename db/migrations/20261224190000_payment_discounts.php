<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** A percentage off what the client is charged for a sales or subrental line. NULL for none, as on payments received and staff lines, which never have one */
final class PaymentDiscounts extends AbstractMigration
{
    public function change(): void
    {
        $this->table('payments')
            ->addColumn('payments_discount', 'decimal', ['null' => true, 'default' => null, 'precision' => 5, 'scale' => 2, 'after' => 'payments_amount', 'comment' => 'Percentage off the price of a sales or subrental line. Never changes payments_cost'])
            ->update();
    }
}
