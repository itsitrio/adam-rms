<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Where each asset is now: assets.assetsMovements_id points at its latest movement, kept up to date each time it
 * moves, so the asset list can show and filter by it without working it out for every asset.
 *
 * Movements worked out from records made before the movement log existed (barcode scans, and assignments on a status
 * that leaves the warehouse) are marked assetsMovements_backfilled, so they can be told apart and removed again.
 */
final class AssetCurrentLocation extends AbstractMigration
{
    public function change(): void
    {
        $this->table('assets')
            ->addColumn('assetsMovements_id', 'integer', ['null' => true, 'default' => null])
            ->addIndex(['assetsMovements_id'])
            ->update();

        $this->table('assetsMovements')
            ->addColumn('assetsMovements_backfilled', 'boolean', ['null' => false, 'default' => false])
            ->addIndex(['assetsBarcodesScans_id'])
            ->update();
    }
}
