<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Shared brands: a brand with no client belongs to the business, and any project can be tagged with it, whether or not
 * the project has a client (a subrental brand otherwise has to be copied under every client). Existing brands keep their client.
 */
final class SharedBrands extends AbstractMigration
{
    public function change(): void
    {
        $this->table('clientsBrands')
            ->changeColumn('clients_id', 'integer', ['null' => true, 'default' => null])
            ->update();
    }
}
