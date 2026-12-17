<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Db\Adapter\MysqlAdapter;

/**
 * Which business a user in more than one starts in when they log in: the one they used last (as before, the
 * default), a home business they choose, or one they pick from a list each time.
 */
final class BusinessOnLogin extends AbstractMigration
{
    public function change(): void
    {
        $this->table('users')
            // "last", "home" or "pick"
            ->addColumn('users_instanceOnLogin', 'string', [
                'null' => false,
                'default' => 'last',
                'limit' => 10,
            ])
            ->addColumn('users_homeInstanceID', 'integer', [
                'null' => true,
                'default' => null,
                'limit' => MysqlAdapter::INT_REGULAR,
            ])
            ->addForeignKey('users_homeInstanceID', 'instances', 'instances_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->update();
    }
}
