<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * A 12-hour or 24-hour clock chosen over the region's usual one (src/common/libs/Regions/regions.php): by a business
 * for everything it writes, and by a user for their own screens. NULL, as everyone starts, follows the region, so
 * nothing changes until someone chooses.
 */
final class ClockChoice extends AbstractMigration
{
    public function change(): void
    {
        $this->table('instances')
            ->addColumn('instances_config_clock', 'string', [
                'null' => true,
                'default' => null,
                'limit' => 2,
                'after' => 'instances_config_region',
            ])
            ->update();
        $this->table('users')
            ->addColumn('users_clock', 'string', [
                'null' => true,
                'default' => null,
                'limit' => 2,
                'after' => 'users_region',
            ])
            ->update();
    }
}
