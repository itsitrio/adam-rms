<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Db\Adapter\MysqlAdapter;

/**
 * Two things for unserialized assets (assets held as a quantity of interchangeable units):
 *
 * - Purchase batches: the units of an unserialized asset are often bought a few at a time, at different prices. Each
 *   batch is a number of units bought on a date at a cost per unit (in the currency's minor units, like every other
 *   amount). The reports work out book value batch by batch. An asset with no batches keeps using its single purchase
 *   cost and date, exactly as before.
 *
 * - Units out of order on a maintenance job: a job can take some of an unserialized asset's units out of service
 *   rather than all of them. maintenanceJobs_assets is still the list of which assets are on a job; this table only
 *   says how many units of one of them the job takes. No row, or a null quantity, means the whole asset, which is how
 *   every existing job behaves.
 *
 * Both tables are new, so no existing row changes.
 */
final class UnserializedAssetBatchesAndUnits extends AbstractMigration
{
    public function change(): void
    {
        $this->table('assetsPurchaseBatches', ['id' => 'assetsPurchaseBatches_id'])
            ->addColumn('assets_id', 'integer', ['null' => false])
            ->addColumn('assetsPurchaseBatches_quantity', 'integer', ['null' => false, 'default' => '1'])
            ->addColumn('assetsPurchaseBatches_date', 'date', ['null' => false])
            ->addColumn('assetsPurchaseBatches_unitCost', 'integer', ['null' => false, 'default' => '0'])
            ->addColumn('assetsPurchaseBatches_note', 'string', ['limit' => 500, 'null' => true, 'default' => null])
            ->addColumn('users_userid', 'integer', ['null' => true, 'default' => null])
            ->addColumn('assetsPurchaseBatches_added', 'datetime', ['null' => false])
            ->addColumn('assetsPurchaseBatches_deleted', 'boolean', ['null' => false, 'default' => '0', 'limit' => MysqlAdapter::INT_TINY])
            ->addIndex(['assets_id'])
            ->create();

        $this->table('maintenanceJobsAssets', ['id' => 'maintenanceJobsAssets_id'])
            ->addColumn('maintenanceJobs_id', 'integer', ['null' => false])
            ->addColumn('assets_id', 'integer', ['null' => false])
            ->addColumn('maintenanceJobsAssets_quantity', 'integer', ['null' => true, 'default' => null])
            ->addIndex(['maintenanceJobs_id', 'assets_id'], ['unique' => true])
            ->addIndex(['assets_id'])
            ->create();
    }
}
