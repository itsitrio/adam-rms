<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Db\Adapter\MysqlAdapter;

/**
 * Sidebars people arrange themselves. A row is one person's sidebar in one business (users_userid set), or a
 * business's default for one of its roles (instancePositions_id set) or for everyone (both null), as with
 * dashboardLayouts. The layout is JSON: the sections and the links in each, the links that are hidden, how the list
 * of projects is shown and what is in the bar at the bottom on phones (see common/libs/Sidebar/Sidebar.php). Nobody
 * has a row until they or their business save one, so every sidebar looks as it did until then.
 */
final class SidebarLayouts extends AbstractMigration
{
    public function change(): void
    {
        $this->table('sidebarLayouts', ['id' => 'sidebarLayouts_id'])
            ->addColumn('instances_id', 'integer', ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('users_userid', 'integer', ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('instancePositions_id', 'integer', ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('sidebarLayouts_layout', 'text', ['null' => false])
            ->addColumn('sidebarLayouts_updated', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('sidebarLayouts_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['instances_id', 'users_userid'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('instancePositions_id', 'instancePositions', 'instancePositions_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }
}
