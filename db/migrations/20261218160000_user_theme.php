<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * The theme a user has chosen on their account page (a key of THEMES in src/common/libs/Themes/themes.php, or
 * "device"). NULL, as every user starts, keeps Light or Dark from users_dark_mode, which stays in step with the
 * chosen theme for the mobile app.
 */
final class UserTheme extends AbstractMigration
{
    public function change(): void
    {
        $this->table('users')
            ->addColumn('users_theme', 'string', [
                'null' => true,
                'default' => null,
                'limit' => 32,
                'after' => 'users_dark_mode',
            ])
            ->update();
    }
}
