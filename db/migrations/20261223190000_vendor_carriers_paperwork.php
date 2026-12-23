<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Vendors that deliver projects, vendors that are also a user of the business, and vendors' paperwork.
 *
 * A project's carrier is a client (projects.carrierClients_id) or a vendor (projects.carrierVendors_id), never both.
 * A vendor can be linked to one user of its business and a user to one vendor of each business, which the unique index
 * holds to, so whatever deletes a vendor should clear its users_userid. Paperwork is only used by businesses that turn
 * it on in their document settings (src/common/libs/bCMS/vendorPaperwork.php).
 *
 * Gives the new permissions, to see and to change paperwork, to the roles that can edit vendors.
 */
final class VendorCarriersPaperwork extends AbstractMigration
{
    private const PERMISSIONS = ["VENDORS:PAPERWORK:VIEW", "VENDORS:PAPERWORK:EDIT"];

    public function up(): void
    {
        $id = ['limit' => MysqlAdapter::INT_REGULAR];
        $optional = ['null' => true, 'default' => null];
        $this->table('vendors')
            ->addColumn('vendors_isCarrier', 'boolean', ['null' => false, 'default' => 0, 'comment' => 'Whether it can be chosen to deliver a project'])
            ->addColumn('users_userid', 'integer', $id + $optional + ['comment' => 'The user of the business that is the same person, if one is linked'])
            ->addIndex(['instances_id', 'users_userid'], ['unique' => true, 'name' => 'vendors_instances_id_users_userid_unique'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['constraint' => 'vendors_users_users_userid_fk', 'update' => 'CASCADE', 'delete' => 'SET_NULL'])
            ->update();

        $this->table('projects')
            ->addColumn('carrierVendors_id', 'integer', $id + $optional + ['after' => 'carrierClients_id', 'comment' => 'The carrier, if it is a vendor. carrierClients_id is then empty'])
            ->addForeignKey('carrierVendors_id', 'vendors', 'vendors_id', ['constraint' => 'projects_carrierVendors_vendors_vendors_id_fk', 'update' => 'CASCADE', 'delete' => 'SET_NULL'])
            ->update();

        $this->table('vendorPaperwork', ['id' => false, 'primary_key' => ['vendorPaperwork_id']])
            ->addColumn('vendorPaperwork_id', 'integer', $id + ['null' => false, 'identity' => true])
            ->addColumn('vendors_id', 'integer', $id + ['null' => false])
            ->addColumn('vendorPaperwork_type', 'string', ['limit' => 50, 'null' => false, 'comment' => 'w9, insurance, contract or other'])
            ->addColumn('vendorPaperwork_label', 'string', $optional + ['limit' => 100, 'comment' => 'What an other one is'])
            ->addColumn('s3files_id', 'integer', $id + $optional)
            ->addColumn('vendorPaperwork_received', 'date', $optional)
            ->addColumn('vendorPaperwork_expires', 'date', $optional + ['comment' => 'The last day it is valid'])
            ->addColumn('vendorPaperwork_notes', 'text', $optional)
            ->addColumn('users_userid', 'integer', $id + $optional + ['comment' => 'Who added it'])
            ->addColumn('vendorPaperwork_created', 'datetime', ['null' => false])
            ->addColumn('vendorPaperwork_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addForeignKey('vendors_id', 'vendors', 'vendors_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('s3files_id', 's3files', 's3files_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();

        $this->changeRoles(fn($actions) => in_array("VENDORS:EDIT", $actions, true) ? array_merge($actions, array_diff(self::PERMISSIONS, $actions)) : $actions);
    }

    public function down(): void
    {
        $this->changeRoles(fn($actions) => array_values(array_diff($actions, self::PERMISSIONS)));
        $this->table('vendorPaperwork')->drop()->save();
        $this->table('projects')->dropForeignKey('carrierVendors_id')->update();
        $this->table('projects')->removeColumn('carrierVendors_id')->update();
        //The unique index may be the one that serves the key on instances_id, which has its own as well
        $this->table('vendors')->dropForeignKey('users_userid')->update();
        $this->table('vendors')->removeIndexByName('vendors_instances_id_users_userid_unique')->update();
        $this->table('vendors')->removeColumn('users_userid')->removeColumn('vendors_isCarrier')->update();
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
