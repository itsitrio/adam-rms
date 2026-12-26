<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Db\Adapter\MysqlAdapter;

/**
 * Storage locations: the places uploaded files can be kept (see src/common/libs/FileStorage/FileStorage.php), of which
 * there can be any number, in place of one bucket ("S3") and one folder ("Local"). Those two become the built-in
 * locations 1 and 2. They keep taking their settings from the config, so nothing is copied out of it, and every file and
 * business is given the location of the driver it had. s3files_storage and instances_storageDriver stay, holding the
 * type of the location.
 *
 * Delivery is how browsers get the files ("server" or "signed") and upload how they send them ("server" or "direct").
 * NULL follows the server's configuration.
 */
final class StorageLocations extends AbstractMigration
{
    public function change(): void
    {
        $locations = $this->table('storageLocations', ['id' => 'storageLocations_id']);
        $locations
            ->addColumn('storageLocations_name', 'string', ['null' => false, 'limit' => 100])
            ->addColumn('storageLocations_type', 'string', ['null' => false, 'limit' => 10, 'comment' => 'S3 or Local'])
            ->addColumn('storageLocations_builtIn', 'boolean', ['null' => false, 'default' => 0, 'comment' => 'Takes its settings from the config'])
            ->addColumn('storageLocations_settings', 'text', ['null' => true, 'default' => null, 'comment' => 'JSON'])
            ->addColumn('storageLocations_delivery', 'string', ['null' => true, 'default' => null, 'limit' => 10])
            ->addColumn('storageLocations_upload', 'string', ['null' => true, 'default' => null, 'limit' => 10])
            ->addColumn('storageLocations_publicUrl', 'string', ['null' => true, 'default' => null, 'limit' => 500])
            ->addColumn('storageLocations_created', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('storageLocations_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->create();
        $this->table('s3files')
            ->addColumn('storageLocations_id', 'integer', ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR, 'after' => 's3files_storage', 'comment' => 'The storage location that holds the file'])
            ->addIndex(['storageLocations_id'])
            ->update();
        $this->table('instances')
            ->addColumn('instances_storageLocation', 'integer', ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR, 'after' => 'instances_storageDriver', 'comment' => 'The storageLocations_id its new files go to'])
            ->update();

        if ($this->isMigratingUp()) {
            $locations->insert([
                ['storageLocations_id' => 1, 'storageLocations_name' => 'S3 bucket', 'storageLocations_type' => 'S3', 'storageLocations_builtIn' => 1],
                ['storageLocations_id' => 2, 'storageLocations_name' => 'Local folder', 'storageLocations_type' => 'Local', 'storageLocations_builtIn' => 1],
            ])->saveData();
            //A file that isn't stored any more isn't in either
            $this->execute("UPDATE s3files SET storageLocations_id = IF(s3files_storage = 'Local', 2, 1) WHERE s3files_meta_physicallyStored = 1");
            $this->execute("UPDATE instances SET instances_storageLocation = IF(instances_storageDriver = 'Local', 2, 1) WHERE instances_storageDriver IN ('S3', 'Local')");
        }
    }
}
