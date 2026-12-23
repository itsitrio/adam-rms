<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Purchase orders and their lines (src/common/libs/bCMS/purchaseOrders.php). Money is in minor units of the business's
 * currency.
 *
 * A purchase order is for a vendor (vendors_id), a user of the business (purchaseOrders_payeeUser) or, when neither is
 * set, just the name in purchaseOrders_payeeName. The payee's details are copied onto it, so changing a vendor later
 * doesn't change it. documents_id is the numbered document of its current revision, and documents.purchaseOrders_id
 * leads back from every revision's.
 *
 * A line with a purchaseOrderLines_parent is a note under that line, without money. purchaseOrderLines_sourceType and
 * _sourceId are for whatever a line was made from (such as a crew assignment), and are otherwise empty.
 *
 * Gives each new permission to the roles that have all of the ones listed for it.
 */
final class PurchaseOrders extends AbstractMigration
{
    private const PERMISSIONS = [
        "PURCHASE_ORDERS:VIEW" => ["VENDORS:VIEW", "PROJECTS:PROJECT_PAYMENTS:VIEW"],
        "PURCHASE_ORDERS:CREATE" => ["VENDORS:VIEW", "VENDORS:CREATE", "PROJECTS:PROJECT_PAYMENTS:VIEW"],
        "PURCHASE_ORDERS:EDIT" => ["VENDORS:VIEW", "VENDORS:EDIT", "PROJECTS:PROJECT_PAYMENTS:VIEW"],
        "PURCHASE_ORDERS:ISSUE" => ["VENDORS:VIEW", "VENDORS:EDIT", "PROJECTS:PROJECT_PAYMENTS:VIEW", "PROJECTS:PROJECT_PAYMENTS:CREATE"],
        "PURCHASE_ORDERS:DELETE" => ["VENDORS:VIEW", "VENDORS:EDIT", "PROJECTS:PROJECT_PAYMENTS:VIEW", "PROJECTS:PROJECT_PAYMENTS:DELETE"],
    ];

    public function up(): void
    {
        $id = ['limit' => MysqlAdapter::INT_REGULAR];
        $optional = ['null' => true, 'default' => null];
        $this->table('purchaseOrders', ['id' => false, 'primary_key' => ['purchaseOrders_id']])
            ->addColumn('purchaseOrders_id', 'integer', $id + ['null' => false, 'identity' => true])
            ->addColumn('instances_id', 'integer', $id + ['null' => false])
            ->addColumn('purchaseOrders_type', 'string', ['limit' => 50, 'null' => false, 'comment' => 'labor, subrental, service or goods'])
            ->addColumn('purchaseOrders_status', 'string', ['limit' => 50, 'null' => false, 'default' => 'draft'])
            ->addColumn('purchaseOrders_statusBefore', 'string', $optional + ['limit' => 50, 'comment' => 'What a closed or cancelled one goes back to if it is reopened'])
            ->addColumn('documents_id', 'integer', $id + $optional + ['signed' => false, 'comment' => 'The number of the current revision'])
            ->addColumn('purchaseOrders_revision', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('projects_id', 'integer', $id + $optional)
            ->addColumn('vendors_id', 'integer', $id + $optional)
            ->addColumn('purchaseOrders_payeeUser', 'integer', $id + $optional)
            ->addColumn('purchaseOrders_payeeName', 'string', ['limit' => 500, 'null' => false])
            ->addColumn('purchaseOrders_payeeContact', 'string', $optional + ['limit' => 200])
            ->addColumn('purchaseOrders_payeeAddress', 'string', $optional + ['limit' => 500])
            ->addColumn('purchaseOrders_payeeEmail', 'string', $optional + ['limit' => 500])
            ->addColumn('purchaseOrders_payeePhone', 'string', $optional + ['limit' => 500])
            ->addColumn('locations_id', 'integer', $id + $optional + ['comment' => 'The location it ships to, if it is one'])
            ->addColumn('purchaseOrders_shipToName', 'string', $optional + ['limit' => 500])
            ->addColumn('purchaseOrders_shipToAddress', 'string', $optional + ['limit' => 500])
            ->addColumn('purchaseOrders_orderDate', 'date', $optional)
            ->addColumn('purchaseOrders_requiredDate', 'date', $optional)
            ->addColumn('purchaseOrders_terms', 'string', $optional + ['limit' => 200])
            ->addColumn('purchaseOrders_vendorNotes', 'text', $optional + ['comment' => 'Printed on it'])
            ->addColumn('purchaseOrders_internalNotes', 'text', $optional + ['comment' => 'Never printed'])
            ->addColumn('users_userid', 'integer', $id + $optional + ['comment' => 'Who entered it'])
            ->addColumn('purchaseOrders_accountManager', 'integer', $id + $optional)
            ->addColumn('purchaseOrders_taxRate', 'decimal', $optional + ['precision' => 6, 'scale' => 3, 'comment' => 'Sales tax as a percentage of the subtotal. Not set if it is an amount'])
            ->addColumn('purchaseOrders_taxAmount', 'biginteger', $optional + ['comment' => 'Sales tax as an amount. Not set if it is a percentage'])
            ->addColumn('purchaseOrders_shipping', 'biginteger', ['null' => false, 'default' => 0])
            ->addColumn('purchaseOrders_created', 'datetime', ['null' => false])
            ->addColumn('purchaseOrders_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['instances_id', 'purchaseOrders_status'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('documents_id', 'documents', 'documents_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('vendors_id', 'vendors', 'vendors_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('locations_id', 'locations', 'locations_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('purchaseOrders_payeeUser', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('purchaseOrders_accountManager', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();

        $this->table('purchaseOrderLines', ['id' => false, 'primary_key' => ['purchaseOrderLines_id']])
            ->addColumn('purchaseOrderLines_id', 'integer', $id + ['null' => false, 'identity' => true])
            ->addColumn('purchaseOrders_id', 'integer', $id + ['null' => false])
            ->addColumn('purchaseOrderLines_parent', 'integer', $id + $optional + ['comment' => 'The line this is a note under'])
            ->addColumn('purchaseOrderLines_order', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('purchaseOrderLines_quantity', 'decimal', ['precision' => 12, 'scale' => 3, 'null' => false, 'default' => 1])
            ->addColumn('purchaseOrderLines_description', 'text', $optional)
            ->addColumn('purchaseOrderLines_notes', 'text', $optional)
            ->addColumn('purchaseOrderLines_unit', 'string', $optional + ['limit' => 50, 'comment' => 'What the rate is for: hour, day, each...'])
            ->addColumn('purchaseOrderLines_timeQuantity', 'decimal', $optional + ['precision' => 12, 'scale' => 3, 'comment' => 'How many units of time each of the quantity is for, on labor'])
            ->addColumn('purchaseOrderLines_rate', 'biginteger', $optional + ['comment' => 'The rate or unit cost'])
            ->addColumn('purchaseOrderLines_start', 'datetime', $optional + ['comment' => 'The shift, on labor'])
            ->addColumn('purchaseOrderLines_end', 'datetime', $optional)
            ->addColumn('purchaseOrderLines_partNumber', 'string', $optional + ['limit' => 200])
            ->addColumn('purchaseOrderLines_sourceType', 'string', $optional + ['limit' => 50])
            ->addColumn('purchaseOrderLines_sourceId', 'integer', $id + $optional)
            ->addColumn('purchaseOrderLines_receivedQuantity', 'decimal', ['precision' => 12, 'scale' => 3, 'null' => false, 'default' => 0])
            ->addColumn('purchaseOrderLines_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['purchaseOrderLines_sourceType', 'purchaseOrderLines_sourceId'])
            ->addForeignKey('purchaseOrders_id', 'purchaseOrders', 'purchaseOrders_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('purchaseOrderLines_parent', 'purchaseOrderLines', 'purchaseOrderLines_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->table('documents')
            ->addColumn('purchaseOrders_id', 'integer', $id + $optional + ['after' => 'projects_id'])
            ->addForeignKey('purchaseOrders_id', 'purchaseOrders', 'purchaseOrders_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->update();

        foreach ($this->fetchAll("SELECT instancePositions_id, instancePositions_actions FROM instancePositions") as $position) {
            $actions = array_filter(explode(",", (string) $position['instancePositions_actions']));
            $new = $actions;
            foreach (self::PERMISSIONS as $gets => $has) {
                if (count(array_diff($has, $actions)) == 0 and !in_array($gets, $new, true)) $new[] = $gets;
            }
            if ($new === $actions) continue;
            $this->execute("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [implode(",", $new), $position['instancePositions_id']]);
        }
    }

    public function down(): void
    {
        foreach ($this->fetchAll("SELECT instancePositions_id, instancePositions_actions FROM instancePositions") as $position) {
            $actions = array_filter(explode(",", (string) $position['instancePositions_actions']));
            $kept = array_values(array_diff($actions, array_keys(self::PERMISSIONS)));
            if (count($kept) == count($actions)) continue;
            $this->execute("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [implode(",", $kept), $position['instancePositions_id']]);
        }
        $this->table('documents')->dropForeignKey('purchaseOrders_id')->update();
        $this->table('documents')->removeColumn('purchaseOrders_id')->update();
        $this->table('purchaseOrderLines')->drop()->save();
        $this->table('purchaseOrders')->drop()->save();
    }
}
