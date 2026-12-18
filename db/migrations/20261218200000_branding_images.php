<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Images uploaded on the server's Branding page (src/server/branding.php): a logo, an icon, the login page's
 * background. They are kept here rather than in file storage because they are server-wide, must be shown to visitors
 * who aren't logged in (the login page, emails) at an address that never expires, and must work on a server with no
 * file storage set up. api/branding/image.php serves one by its token.
 *
 * The file is held base64-encoded. When an image is no longer used by any branding setting its row is kept, marked
 * deleted, and the file itself is cleared.
 */
final class BrandingImages extends AbstractMigration
{
    public function change(): void
    {
        $this->table('brandingImages', ['id' => 'brandingImages_id'])
            ->addColumn('brandingImages_token', 'string', ['limit' => 40, 'null' => false])
            ->addColumn('brandingImages_type', 'string', ['limit' => 40, 'null' => false])
            ->addColumn('brandingImages_size', 'integer', ['null' => false])
            ->addColumn('brandingImages_name', 'string', ['limit' => 255, 'null' => true, 'default' => null])
            ->addColumn('brandingImages_data', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null])
            ->addColumn('brandingImages_uploaded', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('users_userid', 'integer', ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('brandingImages_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['brandingImages_token'], ['unique' => true])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
    }
}
