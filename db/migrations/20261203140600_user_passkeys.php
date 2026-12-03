<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Phinx\Db\Adapter\MysqlAdapter;

/**
 * Passkeys (WebAuthn) as a second step for password logins, alongside authenticator apps (usersMfaTotp).
 * Only the public key is stored.
 */
final class UserPasskeys extends AbstractMigration
{
    public function change(): void
    {
        $this->table('usersPasskeys', [
                'id' => false,
                'primary_key' => ['usersPasskeys_id'],
                'engine' => 'InnoDB',
                'encoding' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'row_format' => 'DYNAMIC',
            ])
            ->addColumn('usersPasskeys_id', 'integer', [
                'null' => false,
                'limit' => MysqlAdapter::INT_REGULAR,
                'identity' => 'enable',
            ])
            ->addColumn('users_userid', 'integer', [
                'null' => false,
                'limit' => MysqlAdapter::INT_REGULAR,
            ])
            ->addColumn('usersPasskeys_name', 'string', [
                'null' => false,
                'limit' => 255,
            ])
            // base64url, as the browser gives it
            ->addColumn('usersPasskeys_credentialId', 'string', [
                'null' => false,
                'limit' => 1400,
            ])
            ->addColumn('usersPasskeys_publicKey', 'text', [
                'null' => false,
            ])
            ->addColumn('usersPasskeys_signCount', 'biginteger', [
                'null' => false,
                'default' => 0,
            ])
            ->addColumn('usersPasskeys_created', 'datetime', [
                'null' => false,
            ])
            ->addColumn('usersPasskeys_lastUsed', 'datetime', [
                'null' => true,
                'default' => null,
            ])
            ->addColumn('usersPasskeys_deleted', 'boolean', [
                'null' => false,
                'default' => false,
            ])
            ->addIndex(['users_userid'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }
}
