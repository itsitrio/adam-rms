<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Db\Adapter\MysqlAdapter;

/**
 * Dashboards people arrange themselves. A row is one person's layout in one business (users_userid set), or a
 * business's default for one of its roles (instancePositions_id set) or for everyone (both null). The layout is an
 * ordered JSON list of widgets with their widths. Nobody has a row until they or their business save one, so every
 * dashboard looks as it did until then. Also the notice a business can pin to its dashboards.
 */
final class DashboardLayouts extends AbstractMigration
{
    public function change(): void
    {
        $this->table('dashboardLayouts', ['id' => 'dashboardLayouts_id'])
            ->addColumn('instances_id', 'integer', ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('users_userid', 'integer', ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('instancePositions_id', 'integer', ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('dashboardLayouts_layout', 'text', ['null' => false])
            ->addColumn('dashboardLayouts_updated', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('dashboardLayouts_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['instances_id', 'users_userid'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('instancePositions_id', 'instancePositions', 'instancePositions_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->table('instances')
            ->addColumn('instances_dashboardNotice', 'string', ['null' => true, 'default' => null, 'limit' => 1000])
            ->update();
    }
}
