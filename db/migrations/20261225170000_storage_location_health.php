<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** How each storage location did when its connection was last tested, for the File storage page: see FileStorage::recordHealth */
final class StorageLocationHealth extends AbstractMigration
{
    public function change(): void
    {
        $this->table('storageLocations')
            ->addColumn('storageLocations_working', 'boolean', ['null' => true, 'default' => null, 'after' => 'storageLocations_backup', 'comment' => 'Whether the last connection test worked. Null if there has been none with these settings'])
            ->addColumn('storageLocations_workedTime', 'timestamp', ['null' => true, 'default' => null, 'after' => 'storageLocations_working', 'comment' => 'The last connection test that worked'])
            ->addColumn('storageLocations_failedTime', 'timestamp', ['null' => true, 'default' => null, 'after' => 'storageLocations_workedTime', 'comment' => 'The last one that did not'])
            ->addColumn('storageLocations_failure', 'string', ['null' => true, 'default' => null, 'limit' => 255, 'after' => 'storageLocations_failedTime', 'comment' => 'What went wrong then'])
            ->update();
    }
}
