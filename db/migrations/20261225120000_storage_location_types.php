<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Storage locations that files are only read from (storageLocations_readOnly: see FileStorage::isReadOnly), and room for
 * the names of the types WebDAV, SFTP and Azure in instances_storageDriver, which was as long as "Local".
 */
final class StorageLocationTypes extends AbstractMigration
{
    public function up(): void
    {
        $this->table('storageLocations')
            ->addColumn('storageLocations_readOnly', 'boolean', ['null' => false, 'default' => 0, 'after' => 'storageLocations_publicUrl', 'comment' => 'Files are never put here or deleted'])
            ->changeColumn('storageLocations_type', 'string', ['null' => false, 'limit' => 10, 'comment' => 'One of FileStorage::TYPES'])
            ->update();
        $this->table('instances')
            ->changeColumn('instances_storageDriver', 'string', ['limit' => 10, 'null' => true, 'default' => null])
            ->update();
    }

    public function down(): void
    {
        // The location itself is in instances_storageLocation, so a type that doesn't fit can be left out
        $this->execute("UPDATE instances SET instances_storageDriver = NULL WHERE CHAR_LENGTH(instances_storageDriver) > 5");
        $this->table('instances')
            ->changeColumn('instances_storageDriver', 'string', ['limit' => 5, 'null' => true, 'default' => null])
            ->update();
        $this->table('storageLocations')
            ->removeColumn('storageLocations_readOnly')
            ->changeColumn('storageLocations_type', 'string', ['null' => false, 'limit' => 10, 'comment' => 'S3 or Local'])
            ->update();
    }
}
