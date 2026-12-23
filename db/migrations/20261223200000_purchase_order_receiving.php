<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Receiving purchase orders (src/common/libs/bCMS/purchaseOrderReceiving.php).
 *
 * purchaseOrderReceipts is one delivery, timesheet or, with the type return, rented gear going back. Its lines say how much of
 * each of the purchase order's lines, and for time, how much was really worked. purchaseOrderLines_receivedQuantity and
 * _returnedQuantity are the sums of those that haven't been reversed. A reversed receipt is marked deleted, with why, and
 * stays in the history.
 *
 * crewAssignments_actualQuantity is the time someone really worked where the client pays for the time quoted
 * (crewAssignments_quantity): it only changes what they cost. crewAssignments_actualWeeklyOvertime is likewise
 * crewAssignments_weeklyOvertime for the cost, where the actual times that week make it different.
 *
 * purchaseOrderInvoices are the vendor's own invoices, noted against a purchase order. They have no status: approving and
 * paying them is for vendor bills, which can refer to them.
 *
 * Gives the new permission, to receive, to the roles that can edit purchase orders.
 */
final class PurchaseOrderReceiving extends AbstractMigration
{
    private const PERMISSION = "PURCHASE_ORDERS:RECEIVE";

    public function up(): void
    {
        $id = ['limit' => MysqlAdapter::INT_REGULAR];
        $optional = ['null' => true, 'default' => null];
        $quantity = ['precision' => 12, 'scale' => 3];
        $this->table('purchaseOrderLines')
            ->addColumn('purchaseOrderLines_returnedQuantity', 'decimal', $quantity + ['null' => false, 'default' => 0, 'after' => 'purchaseOrderLines_receivedQuantity', 'comment' => 'How many of a subrental have gone back'])
            ->update();

        $this->table('purchaseOrderReceipts', ['id' => false, 'primary_key' => ['purchaseOrderReceipts_id']])
            ->addColumn('purchaseOrderReceipts_id', 'integer', $id + ['null' => false, 'identity' => true])
            ->addColumn('purchaseOrders_id', 'integer', $id + ['null' => false])
            ->addColumn('purchaseOrderReceipts_type', 'string', ['limit' => 20, 'null' => false, 'default' => 'receipt', 'comment' => 'receipt or return'])
            ->addColumn('purchaseOrderReceipts_date', 'date', ['null' => false])
            ->addColumn('purchaseOrderReceipts_note', 'text', $optional)
            ->addColumn('users_userid', 'integer', $id + $optional + ['comment' => 'Who recorded it'])
            ->addColumn('purchaseOrderReceipts_created', 'datetime', ['null' => false])
            ->addColumn('purchaseOrderReceipts_deleted', 'boolean', ['null' => false, 'default' => 0, 'comment' => 'It has been reversed'])
            ->addColumn('purchaseOrderReceipts_reversed', 'datetime', $optional)
            ->addColumn('purchaseOrderReceipts_reversedBy', 'integer', $id + $optional)
            ->addColumn('purchaseOrderReceipts_reversedReason', 'string', $optional + ['limit' => 500])
            ->addForeignKey('purchaseOrders_id', 'purchaseOrders', 'purchaseOrders_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('purchaseOrderReceipts_reversedBy', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();

        $this->table('purchaseOrderReceiptLines', ['id' => false, 'primary_key' => ['purchaseOrderReceiptLines_id']])
            ->addColumn('purchaseOrderReceiptLines_id', 'integer', $id + ['null' => false, 'identity' => true])
            ->addColumn('purchaseOrderReceipts_id', 'integer', $id + ['null' => false])
            ->addColumn('purchaseOrderLines_id', 'integer', $id + ['null' => false])
            ->addColumn('purchaseOrderReceiptLines_quantity', 'decimal', $quantity + ['null' => false, 'default' => 0])
            ->addColumn('purchaseOrderReceiptLines_timeQuantity', 'decimal', $quantity + $optional + ['comment' => 'How many units of time each of the quantity really was, on labor'])
            ->addColumn('purchaseOrderReceiptLines_rate', 'biginteger', $optional + ['comment' => 'For time that was not ordered, its rate'])
            ->addColumn('purchaseOrderReceiptLines_over', 'decimal', $quantity + ['null' => false, 'default' => 0, 'comment' => 'How many of the quantity were more than was ordered'])
            ->addColumn('purchaseOrderReceiptLines_part', 'string', $optional + ['limit' => 20, 'comment' => 'For time that was not ordered, such as overtime: which part of the crew entry it is. It is not in the line\'s received quantity'])
            ->addColumn('purchaseOrderReceiptLines_description', 'text', $optional + ['comment' => 'For time that was not ordered, what it is'])
            ->addColumn('purchaseOrderReceiptLines_crewChange', 'text', $optional + ['comment' => 'JSON: what this changed on the crew entry, and what it was before'])
            ->addIndex(['purchaseOrderReceipts_id', 'purchaseOrderLines_id', 'purchaseOrderReceiptLines_part'], ['unique' => true, 'name' => 'purchaseOrderReceiptLines_line_part_unique'])
            ->addForeignKey('purchaseOrderReceipts_id', 'purchaseOrderReceipts', 'purchaseOrderReceipts_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('purchaseOrderLines_id', 'purchaseOrderLines', 'purchaseOrderLines_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->table('purchaseOrderInvoices', ['id' => false, 'primary_key' => ['purchaseOrderInvoices_id']])
            ->addColumn('purchaseOrderInvoices_id', 'integer', $id + ['null' => false, 'identity' => true])
            ->addColumn('purchaseOrders_id', 'integer', $id + ['null' => false])
            ->addColumn('purchaseOrderInvoices_number', 'string', ['limit' => 200, 'null' => false, 'comment' => 'The vendor\'s own number'])
            ->addColumn('purchaseOrderInvoices_date', 'date', ['null' => false])
            ->addColumn('purchaseOrderInvoices_amount', 'biginteger', ['null' => false, 'comment' => 'Its total, in minor units of the business\'s currency'])
            ->addColumn('purchaseOrderInvoices_note', 'text', $optional)
            ->addColumn('users_userid', 'integer', $id + $optional + ['comment' => 'Who added it'])
            ->addColumn('purchaseOrderInvoices_created', 'datetime', ['null' => false])
            ->addColumn('purchaseOrderInvoices_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addForeignKey('purchaseOrders_id', 'purchaseOrders', 'purchaseOrders_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();

        $this->table('assets')
            ->addColumn('purchaseOrderReceiptLines_id', 'integer', $id + $optional + ['comment' => 'The receipt it was added to the assets from'])
            ->addForeignKey('purchaseOrderReceiptLines_id', 'purchaseOrderReceiptLines', 'purchaseOrderReceiptLines_id', ['constraint' => 'assets_purchaseOrderReceiptLines_id_fk', 'delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->update();

        $this->table('crewAssignments')
            ->addColumn('crewAssignments_actualQuantity', 'decimal', $optional + ['precision' => 8, 'scale' => 2, 'after' => 'crewAssignments_quantity', 'comment' => 'How many rate units were really worked, which what they cost goes by. The client pays for crewAssignments_quantity'])
            ->addColumn('crewAssignments_actualWeeklyOvertime', 'decimal', $optional + ['precision' => 8, 'scale' => 2, 'after' => 'crewAssignments_weeklyOvertime', 'comment' => 'crewAssignments_weeklyOvertime for the cost, where the time really worked that week makes it different'])
            ->update();

        $this->changeRoles(fn($actions) => (in_array("PURCHASE_ORDERS:EDIT", $actions, true) and !in_array(self::PERMISSION, $actions, true)) ? [...$actions, self::PERMISSION] : $actions);
    }

    public function down(): void
    {
        $this->changeRoles(fn($actions) => array_values(array_diff($actions, [self::PERMISSION])));
        $this->table('crewAssignments')->removeColumn('crewAssignments_actualQuantity')->removeColumn('crewAssignments_actualWeeklyOvertime')->update();
        $this->table('assets')->dropForeignKey('purchaseOrderReceiptLines_id')->update();
        $this->table('assets')->removeColumn('purchaseOrderReceiptLines_id')->update();
        $this->table('purchaseOrderInvoices')->drop()->save();
        $this->table('purchaseOrderReceiptLines')->drop()->save();
        $this->table('purchaseOrderReceipts')->drop()->save();
        $this->table('purchaseOrderLines')->removeColumn('purchaseOrderLines_returnedQuantity')->update();
    }

    private function changeRoles(callable $change): void
    {
        foreach ($this->fetchAll("SELECT instancePositions_id, instancePositions_actions FROM instancePositions") as $position) {
            $actions = array_values(array_filter(explode(",", (string) $position['instancePositions_actions'])));
            $new = $change($actions);
            if ($new === $actions) continue;
            $this->execute("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [implode(",", $new), $position['instancePositions_id']]);
        }
    }
}
