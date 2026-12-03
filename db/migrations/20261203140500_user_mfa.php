<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Db\Adapter\MysqlAdapter;

/**
 * Multi-factor authentication for password logins: an authenticator app (TOTP) secret per user, and
 * one-time recovery codes, stored hashed, for when the user can't use their authenticator.
 * Users without a confirmed secret log in exactly as before.
 */
final class UserMfa extends AbstractMigration
{
    public function change(): void
    {
        $this->table('usersMfaTotp', [
                'id' => false,
                'primary_key' => ['usersMfaTotp_id'],
                'engine' => 'InnoDB',
                'encoding' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'row_format' => 'DYNAMIC',
            ])
            ->addColumn('usersMfaTotp_id', 'integer', [
                'null' => false,
                'limit' => MysqlAdapter::INT_REGULAR,
                'identity' => 'enable',
            ])
            ->addColumn('users_userid', 'integer', [
                'null' => false,
                'limit' => MysqlAdapter::INT_REGULAR,
            ])
            ->addColumn('usersMfaTotp_secret', 'string', [
                'null' => false,
                'limit' => 64,
            ])
            // Unconfirmed until the user enters a code from their app, so a half-finished setup can't lock them out
            ->addColumn('usersMfaTotp_confirmed', 'boolean', [
                'null' => false,
                'default' => false,
            ])
            // The last 30-second step a code was accepted for, so a code can't be used twice
            ->addColumn('usersMfaTotp_lastStep', 'biginteger', [
                'null' => true,
                'default' => null,
            ])
            ->addColumn('usersMfaTotp_created', 'datetime', [
                'null' => false,
            ])
            ->addColumn('usersMfaTotp_deleted', 'boolean', [
                'null' => false,
                'default' => false,
            ])
            ->addIndex(['users_userid'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->table('usersMfaRecoveryCodes', [
                'id' => false,
                'primary_key' => ['usersMfaRecoveryCodes_id'],
                'engine' => 'InnoDB',
                'encoding' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'row_format' => 'DYNAMIC',
            ])
            ->addColumn('usersMfaRecoveryCodes_id', 'integer', [
                'null' => false,
                'limit' => MysqlAdapter::INT_REGULAR,
                'identity' => 'enable',
            ])
            ->addColumn('users_userid', 'integer', [
                'null' => false,
                'limit' => MysqlAdapter::INT_REGULAR,
            ])
            ->addColumn('usersMfaRecoveryCodes_hash', 'string', [
                'null' => false,
                'limit' => 255,
            ])
            ->addColumn('usersMfaRecoveryCodes_created', 'datetime', [
                'null' => false,
            ])
            ->addColumn('usersMfaRecoveryCodes_used', 'datetime', [
                'null' => true,
                'default' => null,
            ])
            ->addColumn('usersMfaRecoveryCodes_deleted', 'boolean', [
                'null' => false,
                'default' => false,
            ])
            ->addIndex(['users_userid'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }
}
