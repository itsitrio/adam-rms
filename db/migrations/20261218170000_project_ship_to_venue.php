<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Deliver to the venue, on behalf of a client. When set, a project's documents ship to its venue's address, on behalf
 * of its ship-to client (or its client, without one). Off by default, so existing projects behave as they did.
 */
final class ProjectShipToVenue extends AbstractMigration
{
    public function change(): void
    {
        $this->table('projects')
            ->addColumn('projects_shipToVenue', 'boolean', ['null' => false, 'default' => 0])
            ->update();
    }
}
