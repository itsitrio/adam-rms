<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** So that the file browser of the server admin can tell quickly which of the objects in a storage location have an s3files row: see StoredFiles::unlinked */
final class S3filesFilenameIndex extends AbstractMigration
{
    public function change(): void
    {
        $this->table('s3files')
            ->addIndex(['s3files_filename'])
            ->update();
    }
}
