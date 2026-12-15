<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * A log of where each asset has been moved to, so there is one record of where gear is rather than three (its home
 * location, its last barcode scan and its project status) that don't know about each other.
 *
 * A movement goes to one of: a project (the gear is out on it), a location, the warehouse with no particular spot, an
 * asset (packed in a case, say) or somewhere typed in by hand. It comes from a status change, a barcode scan, or being
 * set by hand.
 *
 * A status can now also move gear to a set location (MOVES_TO_LOCATION, with assetsAssignmentsStatus_locations_id) -
 * a quarantine shelf for a "Faulty" status, say. Existing statuses keep the effect they have, so nothing moves until a
 * business gives its statuses an effect.
 */
final class AssetMovements extends AbstractMigration
{
    public function change(): void
    {
        $this->table('assetsAssignmentsStatus')
            ->addColumn('assetsAssignmentsStatus_locations_id', 'integer', ['null' => true, 'default' => null])
            ->update();

        $this->table('assetsMovements', ['id' => 'assetsMovements_id'])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('assets_id', 'integer', ['null' => false])
            ->addColumn('assetsMovements_to', 'string', ['limit' => 16, 'null' => false]) //PROJECT, LOCATION, WAREHOUSE, ASSET or CUSTOM
            ->addColumn('projects_id', 'integer', ['null' => true, 'default' => null])
            ->addColumn('locations_id', 'integer', ['null' => true, 'default' => null])
            ->addColumn('location_assets_id', 'integer', ['null' => true, 'default' => null])
            ->addColumn('assetsMovements_customLocation', 'string', ['limit' => 500, 'null' => true, 'default' => null])
            ->addColumn('assetsMovements_source', 'string', ['limit' => 16, 'null' => false]) //STATUS, SCAN or MANUAL
            ->addColumn('assetsAssignments_id', 'integer', ['null' => true, 'default' => null])
            ->addColumn('assetsAssignmentsStatus_id', 'integer', ['null' => true, 'default' => null])
            ->addColumn('assetsBarcodesScans_id', 'integer', ['null' => true, 'default' => null])
            ->addColumn('users_userid', 'integer', ['null' => true, 'default' => null])
            ->addColumn('assetsMovements_timestamp', 'datetime', ['null' => false])
            ->addIndex(['assets_id', 'assetsMovements_timestamp'])
            ->addIndex(['instances_id'])
            ->addIndex(['projects_id'])
            ->addIndex(['locations_id'])
            ->create();
    }
}
