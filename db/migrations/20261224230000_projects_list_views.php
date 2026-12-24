<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Db\Adapter\MysqlAdapter;

/**
 * Views of the Projects page people save under a name. A row is one person's (users_userid) in one business: only they
 * see it, unless it's shared with everyone in the business. The params are JSON: the page's query parameters, which are
 * its view, filters, sorting and columns (see common/libs/bCMS/projectsListViews.php). The default is the one its owner
 * has the page open with, and nobody has one until they choose it.
 */
final class ProjectsListViews extends AbstractMigration
{
    public function change(): void
    {
        $this->table('projectsListViews', ['id' => 'projectsListViews_id'])
            ->addColumn('instances_id', 'integer', ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('users_userid', 'integer', ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('projectsListViews_name', 'string', ['null' => false, 'limit' => 100])
            ->addColumn('projectsListViews_params', 'text', ['null' => false])
            ->addColumn('projectsListViews_shared', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('projectsListViews_isDefault', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('projectsListViews_updated', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('projectsListViews_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['instances_id', 'users_userid'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }
}
