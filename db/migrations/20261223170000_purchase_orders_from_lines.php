<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Purchase orders made from a project's lines (src/common/libs/bCMS/purchaseOrderSources.php), and muted lines.
 *
 * A crew assignment or finance line can say which vendor supplies it, and can be muted: kept on the project, but off the
 * client's documents and out of what they are charged.
 *
 * A purchase order line made from one has it as its source. One source can have several lines, as overtime is a line of its
 * own: purchaseOrderLines_sourcePart is which one this is. purchaseOrderLines_prevailing is set where this is the purchase
 * order the project's line is on; without it the line is one vendor's quote, and purchaseOrderLines_quotedRate is what they
 * quoted for one unit.
 */
final class PurchaseOrdersFromLines extends AbstractMigration
{
    public function change(): void
    {
        $vendor = ['limit' => MysqlAdapter::INT_REGULAR, 'null' => true, 'default' => null, 'comment' => 'Who supplies it'];
        $muted = ['null' => false, 'default' => 0, 'comment' => 'Not on the client\'s documents or in what they are charged'];
        foreach (['crewAssignments', 'payments'] as $table) {
            $this->table($table)
                ->addColumn('vendors_id', 'integer', $vendor)
                ->addColumn($table . '_muted', 'boolean', $muted)
                ->addForeignKey('vendors_id', 'vendors', 'vendors_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
                ->update();
        }
        $this->table('purchaseOrderLines')
            ->addColumn('purchaseOrderLines_sourcePart', 'string', ['limit' => 20, 'null' => true, 'default' => null, 'after' => 'purchaseOrderLines_sourceId'])
            ->addColumn('purchaseOrderLines_prevailing', 'boolean', ['null' => false, 'default' => 0, 'after' => 'purchaseOrderLines_sourcePart'])
            ->addColumn('purchaseOrderLines_quotedRate', 'biginteger', ['null' => true, 'default' => null, 'after' => 'purchaseOrderLines_prevailing'])
            ->update();
    }
}
