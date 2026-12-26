<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Backup copies of stored files (see FileBackup): the location chosen to hold them (storageLocations_backup), and for each
 * file where its copy is, when it was made, and why the last attempt failed. s3files_missingSince is when a file was
 * first found not to be where it should be. Nothing is backed up until a location is chosen on the File storage page.
 */
final class FileBackups extends AbstractMigration
{
    public function change(): void
    {
        $this->table('storageLocations')
            ->addColumn('storageLocations_backup', 'boolean', ['null' => false, 'default' => 0, 'after' => 'storageLocations_readOnly', 'comment' => 'Holds the backup copy of every file, and nothing else'])
            ->update();
        $this->table('s3files')
            ->addColumn('s3files_backupLocation', 'integer', ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR, 'comment' => 'The storageLocations_id that holds a backup copy of the file'])
            ->addColumn('s3files_backupTime', 'timestamp', ['null' => true, 'default' => null, 'comment' => 'When the backup copy was made'])
            ->addColumn('s3files_backupError', 'string', ['null' => true, 'default' => null, 'limit' => 255, 'comment' => 'Why the last attempt at a backup copy failed'])
            ->addColumn('s3files_missingSince', 'timestamp', ['null' => true, 'default' => null, 'comment' => 'When the file was first found not to be in its location'])
            ->addIndex(['s3files_backupLocation'])
            ->addIndex(['s3files_missingSince'])
            ->update();
    }
}
