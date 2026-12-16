<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Db\Adapter\MysqlAdapter;

/**
 * "Remember this device": after two-step verification, a user can choose not to be asked for a code on that
 * device for 30 days. The device keeps a random token in a cookie; only its hash is stored here. Each business
 * chooses how long it accepts a remembered device (instances_mfaRememberDays: 30, 7, or 0 for never).
 */
final class MfaRememberedDevices extends AbstractMigration
{
    public function change(): void
    {
        $this->table('usersMfaDevices', [
                'id' => false,
                'primary_key' => ['usersMfaDevices_id'],
                'engine' => 'InnoDB',
                'encoding' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'row_format' => 'DYNAMIC',
            ])
            ->addColumn('usersMfaDevices_id', 'integer', [
                'null' => false,
                'limit' => MysqlAdapter::INT_REGULAR,
                'identity' => 'enable',
            ])
            ->addColumn('users_userid', 'integer', [
                'null' => false,
                'limit' => MysqlAdapter::INT_REGULAR,
            ])
            ->addColumn('usersMfaDevices_tokenHash', 'string', [
                'null' => false,
                'limit' => 64,
            ])
            // The browser's user agent when it was remembered, so the user can tell their devices apart
            ->addColumn('usersMfaDevices_name', 'string', [
                'null' => false,
                'limit' => 255,
            ])
            ->addColumn('usersMfaDevices_created', 'datetime', [
                'null' => false,
            ])
            ->addColumn('usersMfaDevices_expires', 'datetime', [
                'null' => false,
            ])
            ->addColumn('usersMfaDevices_lastUsed', 'datetime', [
                'null' => true,
                'default' => null,
            ])
            ->addColumn('usersMfaDevices_deleted', 'boolean', [
                'null' => false,
                'default' => false,
            ])
            ->addIndex(['usersMfaDevices_tokenHash'])
            ->addIndex(['users_userid'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->table('instances')
            ->addColumn('instances_mfaRememberDays', 'integer', [
                'null' => false,
                'default' => 30,
                'limit' => MysqlAdapter::INT_SMALL,
            ])
            ->update();
    }
}
