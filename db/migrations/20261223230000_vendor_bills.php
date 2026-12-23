<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Vendor bills and what is paid on them (src/common/libs/bCMS/vendorBills.php and vendorPayments.php). Money is in minor
 * units of the business's currency.
 *
 * purchaseOrderInvoices, the vendors' invoices that could be noted on one purchase order, becomes vendorBills. Each keeps
 * its ID, which its files refer to. What it is for moves to vendorBillLines: one line, for the whole amount, on the
 * purchase order it was noted on. Its payee and terms are copied from the purchase order, and its due date is worked out
 * where the terms are like "Net 30". Nobody has approved it yet, so its status is Awaiting approval.
 *
 * A bill's lines are each for a purchase order (and maybe one line of a receipt of it) or an expense, which can be for a
 * project. vendorBillLines_total is the line's amount with its share of the bill's tax and shipping.
 *
 * vendorPayments are what was paid to a vendor, or a credit the vendor gave. vendorPaymentAllocations are the bills it went
 * to: what isn't on one is still to be used. A voided payment and its allocations are marked deleted, with why, and stay in
 * the history.
 *
 * Gives the new permissions to the roles that have all of the ones listed for them.
 */
final class VendorBills extends AbstractMigration
{
    private const PERMISSIONS = [
        "VENDOR_BILLS:VIEW" => ["PURCHASE_ORDERS:VIEW"],
        "VENDOR_BILLS:CREATE" => ["PURCHASE_ORDERS:VIEW", "PURCHASE_ORDERS:EDIT"], //As it took to note an invoice
        "VENDOR_BILLS:EDIT" => ["PURCHASE_ORDERS:VIEW", "PURCHASE_ORDERS:EDIT"],
        "VENDOR_BILLS:APPROVE" => ["PURCHASE_ORDERS:VIEW", "PURCHASE_ORDERS:ISSUE"],
        "VENDOR_BILLS:PAY" => ["PURCHASE_ORDERS:VIEW", "PURCHASE_ORDERS:ISSUE", "FINANCE:PAYMENTS_LEDGER:VIEW"],
    ];

    public function up(): void
    {
        $id = ['limit' => MysqlAdapter::INT_REGULAR];
        $optional = ['null' => true, 'default' => null];
        $setNull = ['delete' => 'SET_NULL', 'update' => 'CASCADE'];
        $cascade = ['delete' => 'CASCADE', 'update' => 'CASCADE'];

        $this->table('purchaseOrderInvoices')->rename('vendorBills')->save();
        $bills = $this->table('vendorBills');
        foreach (["id", "number", "date", "amount", "note", "created", "deleted"] as $column) $bills->renameColumn('purchaseOrderInvoices_' . $column, 'vendorBills_' . $column);
        $bills->save();
        $this->table('vendorBills')
            ->addColumn('instances_id', 'integer', $id + $optional + ['after' => 'vendorBills_id'])
            ->addColumn('vendors_id', 'integer', $id + $optional + ['after' => 'instances_id'])
            ->addColumn('vendorBills_payeeUser', 'integer', $id + $optional + ['after' => 'vendors_id'])
            ->addColumn('vendorBills_payeeName', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'after' => 'vendorBills_payeeUser'])
            ->addColumn('vendorBills_status', 'string', ['limit' => 20, 'null' => false, 'default' => 'draft', 'after' => 'vendorBills_payeeName'])
            ->addColumn('vendorBills_statusReason', 'string', $optional + ['limit' => 500, 'after' => 'vendorBills_status', 'comment' => 'Why it is disputed or void'])
            ->addColumn('vendorBills_dueDate', 'date', $optional + ['after' => 'vendorBills_date'])
            ->addColumn('vendorBills_terms', 'string', $optional + ['limit' => 200, 'after' => 'vendorBills_dueDate'])
            ->addColumn('vendorBills_tax', 'biginteger', $optional + ['after' => 'vendorBills_amount', 'comment' => 'How much of its total is sales tax'])
            ->addColumn('vendorBills_shipping', 'biginteger', $optional + ['after' => 'vendorBills_tax', 'comment' => 'How much of its total is shipping'])
            ->addColumn('vendorBills_changedBy', 'integer', $id + $optional + ['after' => 'users_userid', 'comment' => 'Who last changed what it is for or how much'])
            ->addColumn('vendorBills_approved', 'datetime', $optional + ['after' => 'vendorBills_changedBy', 'comment' => 'Set for as long as it is approved'])
            ->addColumn('vendorBills_approvedBy', 'integer', $id + $optional + ['after' => 'vendorBills_approved', 'comment' => 'Not set if it was approved automatically'])
            ->update();

        $this->table('vendorBillLines', ['id' => false, 'primary_key' => ['vendorBillLines_id']])
            ->addColumn('vendorBillLines_id', 'integer', $id + ['null' => false, 'identity' => true])
            ->addColumn('vendorBills_id', 'integer', $id + ['null' => false])
            ->addColumn('purchaseOrders_id', 'integer', $id + $optional)
            ->addColumn('purchaseOrderReceiptLines_id', 'integer', $id + $optional + ['comment' => 'The line of a receipt it is for, if it is only for one'])
            ->addColumn('projects_id', 'integer', $id + $optional + ['comment' => 'The project an expense is for. Not set on a line for a purchase order'])
            ->addColumn('vendorBillLines_addsCost', 'boolean', ['null' => false, 'default' => 1, 'comment' => 'Whether an expense adds to what its project costs, or is on the project already'])
            ->addColumn('vendorBillLines_description', 'string', $optional + ['limit' => 500])
            ->addColumn('vendorBillLines_quantity', 'decimal', $optional + ['precision' => 12, 'scale' => 3])
            ->addColumn('vendorBillLines_amount', 'biginteger', ['null' => false, 'comment' => 'Before the tax and shipping the bill shows separately'])
            ->addColumn('vendorBillLines_total', 'biginteger', ['null' => false, 'comment' => 'With its share of the tax and shipping'])
            ->addColumn('vendorBillLines_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addForeignKey('vendorBills_id', 'vendorBills', 'vendorBills_id', $cascade)
            ->addForeignKey('purchaseOrders_id', 'purchaseOrders', 'purchaseOrders_id', $setNull)
            ->addForeignKey('purchaseOrderReceiptLines_id', 'purchaseOrderReceiptLines', 'purchaseOrderReceiptLines_id', $setNull)
            ->addForeignKey('projects_id', 'projects', 'projects_id', $setNull)
            ->create();

        $this->table('vendorPayments', ['id' => false, 'primary_key' => ['vendorPayments_id']])
            ->addColumn('vendorPayments_id', 'integer', $id + ['null' => false, 'identity' => true])
            ->addColumn('instances_id', 'integer', $id + ['null' => false])
            ->addColumn('vendors_id', 'integer', $id + $optional)
            ->addColumn('vendorPayments_payeeUser', 'integer', $id + $optional)
            ->addColumn('vendorPayments_payeeName', 'string', ['limit' => 500, 'null' => false])
            ->addColumn('vendorPayments_type', 'string', ['limit' => 20, 'null' => false, 'default' => 'payment', 'comment' => 'payment, or credit for one the vendor gave'])
            ->addColumn('vendorPayments_date', 'date', ['null' => false])
            ->addColumn('vendorPayments_amount', 'biginteger', ['null' => false])
            ->addColumn('vendorPayments_method', 'string', $optional + ['limit' => 50])
            ->addColumn('vendorPayments_reference', 'string', $optional + ['limit' => 200, 'comment' => 'Such as the check number, or the number of the credit note'])
            ->addColumn('vendorPayments_note', 'text', $optional)
            ->addColumn('users_userid', 'integer', $id + $optional + ['comment' => 'Who recorded it'])
            ->addColumn('vendorPayments_created', 'datetime', ['null' => false])
            ->addColumn('vendorPayments_deleted', 'boolean', ['null' => false, 'default' => 0, 'comment' => 'It has been voided'])
            ->addColumn('vendorPayments_voided', 'datetime', $optional)
            ->addColumn('vendorPayments_voidedBy', 'integer', $id + $optional)
            ->addColumn('vendorPayments_voidedReason', 'string', $optional + ['limit' => 500])
            ->addIndex(['instances_id', 'vendorPayments_date'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', $cascade)
            ->addForeignKey('vendors_id', 'vendors', 'vendors_id', $setNull)
            ->addForeignKey('vendorPayments_payeeUser', 'users', 'users_userid', $setNull)
            ->addForeignKey('users_userid', 'users', 'users_userid', $setNull)
            ->addForeignKey('vendorPayments_voidedBy', 'users', 'users_userid', $setNull)
            ->create();

        $this->table('vendorPaymentAllocations', ['id' => false, 'primary_key' => ['vendorPaymentAllocations_id']])
            ->addColumn('vendorPaymentAllocations_id', 'integer', $id + ['null' => false, 'identity' => true])
            ->addColumn('vendorPayments_id', 'integer', $id + ['null' => false])
            ->addColumn('vendorBills_id', 'integer', $id + ['null' => false])
            ->addColumn('vendorPaymentAllocations_amount', 'biginteger', ['null' => false])
            ->addColumn('vendorPaymentAllocations_discount', 'biginteger', ['null' => false, 'default' => 0, 'comment' => 'Taken off the bill as well, for paying early'])
            ->addColumn('vendorPaymentAllocations_date', 'date', ['null' => false, 'comment' => 'When it went to the bill, which for a credit is after it was given'])
            ->addColumn('users_userid', 'integer', $id + $optional)
            ->addColumn('vendorPaymentAllocations_created', 'datetime', ['null' => false])
            ->addColumn('vendorPaymentAllocations_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addForeignKey('vendorPayments_id', 'vendorPayments', 'vendorPayments_id', $cascade)
            ->addForeignKey('vendorBills_id', 'vendorBills', 'vendorBills_id', $cascade)
            ->addForeignKey('users_userid', 'users', 'users_userid', $setNull)
            ->create();

        $this->execute("INSERT INTO vendorBillLines (vendorBills_id, purchaseOrders_id, vendorBillLines_amount, vendorBillLines_total) SELECT vendorBills_id, purchaseOrders_id, vendorBills_amount, vendorBills_amount FROM vendorBills");
        $this->execute("UPDATE vendorBills JOIN purchaseOrders ON vendorBills.purchaseOrders_id = purchaseOrders.purchaseOrders_id
            SET vendorBills.instances_id = purchaseOrders.instances_id, vendorBills.vendors_id = purchaseOrders.vendors_id, vendorBills_payeeUser = purchaseOrders_payeeUser, vendorBills_payeeName = purchaseOrders_payeeName,
                vendorBills_terms = purchaseOrders_terms, vendorBills_status = 'awaiting', vendorBills_changedBy = vendorBills.users_userid");
        foreach ($this->fetchAll("SELECT vendorBills_id, vendorBills_date, vendorBills_terms FROM vendorBills WHERE vendorBills_terms IS NOT NULL") as $bill) {
            if (!preg_match('/^\s*(?:net\s*|n\/?)(\d{1,3})(?:\s*days?)?\s*$/i', $bill['vendorBills_terms'], $days)) continue;
            $this->execute("UPDATE vendorBills SET vendorBills_dueDate = ? WHERE vendorBills_id = ?", [date("Y-m-d", strtotime($bill['vendorBills_date'] . " +" . intval($days[1]) . " days")), $bill['vendorBills_id']]);
        }
        $this->execute("INSERT INTO auditLog (auditLog_actionType, auditLog_actionTable, auditLog_actionData, auditLog_timestamp, users_userid, auditLog_targetID)
            SELECT 'CREATE', 'vendorBills', 'Noted on the purchase order as the vendor''s invoice', vendorBills_created, users_userid, vendorBills_id FROM vendorBills");

        $this->table('vendorBills')->dropForeignKey('purchaseOrders_id')->update();
        $this->table('vendorBills')
            ->removeColumn('purchaseOrders_id')
            ->changeColumn('instances_id', 'integer', $id + ['null' => false])
            ->update();
        $this->table('vendorBills')
            ->addIndex(['instances_id', 'vendorBills_status'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', $cascade)
            ->addForeignKey('vendors_id', 'vendors', 'vendors_id', $setNull)
            ->addForeignKey('vendorBills_payeeUser', 'users', 'users_userid', $setNull)
            ->addForeignKey('vendorBills_changedBy', 'users', 'users_userid', $setNull)
            ->addForeignKey('vendorBills_approvedBy', 'users', 'users_userid', $setNull)
            ->update();

        $this->changeRoles(function ($actions) {
            $new = $actions;
            foreach (self::PERMISSIONS as $gets => $has) if (count(array_diff($has, $actions)) == 0 and !in_array($gets, $new, true)) $new[] = $gets;
            return $new;
        });
    }

    /** A bill goes back to being noted on the first purchase order it was for. Those for none, and all payments, are lost */
    public function down(): void
    {
        $this->changeRoles(fn($actions) => array_values(array_diff($actions, array_keys(self::PERMISSIONS))));
        $id = ['limit' => MysqlAdapter::INT_REGULAR];
        $this->table('vendorBills')->addColumn('purchaseOrders_id', 'integer', $id + ['null' => true, 'default' => null, 'after' => 'vendorBills_id'])->update();
        $this->execute("UPDATE vendorBills SET purchaseOrders_id = (SELECT purchaseOrders_id FROM vendorBillLines WHERE vendorBillLines.vendorBills_id = vendorBills.vendorBills_id AND purchaseOrders_id IS NOT NULL ORDER BY vendorBillLines_deleted, vendorBillLines_id LIMIT 1),
            vendorBills_deleted = IF(vendorBills_status = 'void', 1, vendorBills_deleted)");
        $this->table('vendorPaymentAllocations')->drop()->save();
        $this->table('vendorPayments')->drop()->save();
        $this->table('vendorBillLines')->drop()->save();
        $this->execute("DELETE FROM vendorBills WHERE purchaseOrders_id IS NULL");
        $this->execute("DELETE FROM auditLog WHERE auditLog_actionTable = 'vendorBills'");
        $bills = $this->table('vendorBills');
        foreach (["instances_id", "vendors_id", "vendorBills_payeeUser", "vendorBills_changedBy", "vendorBills_approvedBy"] as $column) $bills->dropForeignKey($column);
        $bills->update();
        $bills = $this->table('vendorBills')->removeIndex(['instances_id', 'vendorBills_status']);
        foreach (["instances_id", "vendors_id", "vendorBills_payeeUser", "vendorBills_payeeName", "vendorBills_status", "vendorBills_statusReason", "vendorBills_dueDate", "vendorBills_terms", "vendorBills_tax", "vendorBills_shipping", "vendorBills_changedBy", "vendorBills_approved", "vendorBills_approvedBy"] as $column) $bills->removeColumn($column);
        $bills->update();
        $bills = $this->table('vendorBills')->changeColumn('purchaseOrders_id', 'integer', $id + ['null' => false]);
        foreach (["id", "number", "date", "amount", "note", "created", "deleted"] as $column) $bills->renameColumn('vendorBills_' . $column, 'purchaseOrderInvoices_' . $column);
        $bills->addForeignKey('purchaseOrders_id', 'purchaseOrders', 'purchaseOrders_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])->update();
        $this->table('vendorBills')->rename('purchaseOrderInvoices')->save();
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
