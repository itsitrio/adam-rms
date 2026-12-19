<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Regional formats (src/common/libs/Regions/regions.php): the region a business writes dates, times and numbers in,
 * and a user's own choice for their screens. Existing businesses start in GB, the formats the app always used, so
 * nothing changes until someone picks a region. NULL users_region, as every user starts, follows the business.
 */
final class RegionalFormats extends AbstractMigration
{
    public function change(): void
    {
        $this->table('instances')
            ->addColumn('instances_config_region', 'string', [
                'null' => false,
                'default' => 'GB',
                'limit' => 8,
                'after' => 'instances_config_massUnit',
            ])
            ->update();
        $this->table('users')
            ->addColumn('users_region', 'string', [
                'null' => true,
                'default' => null,
                'limit' => 8,
                'after' => 'users_theme',
            ])
            ->update();
    }
}
