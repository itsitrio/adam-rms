<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Which smaller copies of a picture are kept beside it (s3files_thumbnails: see Thumbnails). Empty for files stored
 * before there were any, until they are made from the File storage page or with bin/file-storage.php thumbnails.
 */
final class StoredThumbnails extends AbstractMigration
{
    public function change(): void
    {
        $this->table('s3files')
            ->addColumn('s3files_thumbnails', 'integer', ['null' => true, 'default' => null, 'limit' => \Phinx\Db\Adapter\MysqlAdapter::INT_TINY, 'signed' => false, 'comment' => 'The bits of the Thumbnails::SIZES kept beside the file. 0 if it needs none, or none can be made. Null if that has not been tried'])
            ->update();
    }
}
