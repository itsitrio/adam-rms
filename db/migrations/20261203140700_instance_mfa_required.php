<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Lets a business require two-step verification: its users who log in with a password and haven't set it up
 * are sent to set it up before they can use AdamRMS. Off for every existing business.
 */
final class InstanceMfaRequired extends AbstractMigration
{
    public function change(): void
    {
        $this->table('instances')
            ->addColumn('instances_mfaRequired', 'boolean', [
                'null' => false,
                'default' => false,
            ])
            ->update();
    }
}
