<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * For comparing projects with their budgets, and for purchase order templates.
 *
 * documents_costs is what each project on a quote or change order was expected to cost the business when it was made, in
 * minor units: {projects_id: {labor, subrental, sales, other}} (src/common/libs/bCMS/projectBudget.php). It isn't in
 * documents_snapshot, which is what the client's copy says. Those made before this don't have it.
 *
 * purchaseOrderTemplates are purchase orders to start new ones from. purchaseOrderTemplates_content is JSON of the columns
 * of purchaseOrders it fills in, and its lines (src/common/libs/bCMS/purchaseOrderTemplates.php).
 */
final class PurchasingReports extends AbstractMigration
{
    public function change(): void
    {
        $this->table('documents')
            ->addColumn('documents_costs', 'text', ['null' => true, 'default' => null, 'after' => 'documents_snapshot', 'comment' => 'JSON of what its projects were expected to cost. Never shown to clients'])
            ->update();

        $id = ['limit' => MysqlAdapter::INT_REGULAR, 'null' => false];
        $this->table('purchaseOrderTemplates', ['id' => false, 'primary_key' => ['purchaseOrderTemplates_id']])
            ->addColumn('purchaseOrderTemplates_id', 'integer', $id + ['identity' => true])
            ->addColumn('instances_id', 'integer', $id)
            ->addColumn('users_userid', 'integer', ['limit' => MysqlAdapter::INT_REGULAR, 'null' => true, 'default' => null, 'comment' => 'Who saved it'])
            ->addColumn('purchaseOrderTemplates_name', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('purchaseOrderTemplates_type', 'string', ['limit' => 20, 'null' => false])
            ->addColumn('purchaseOrderTemplates_content', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => false])
            ->addColumn('purchaseOrderTemplates_created', 'datetime', ['null' => false])
            ->addColumn('purchaseOrderTemplates_deleted', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['instances_id', 'purchaseOrderTemplates_deleted'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
    }
}
