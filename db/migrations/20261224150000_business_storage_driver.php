<?php
declare(strict_types=1);
use Phinx\Migration\AbstractMigration;

/** The storage driver a business's new files go to (S3 or Local), or null for the server's own rules: see FileStorage::nameFor */
final class BusinessStorageDriver extends AbstractMigration
{
    public function change(): void
    {
        $this->table('instances')
            ->addColumn('instances_storageDriver', 'string', ['limit' => 5, 'null' => true, 'default' => null, 'after' => 'instances_storageEnabled'])
            ->update();
    }
}
