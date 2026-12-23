<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Each time a purchase order was emailed (src/common/libs/bCMS/purchaseOrderEmails.php): who to, which revision
 * (documents_id) and which PDF. purchaseOrderEmails_sent is empty until the email has gone, and stays empty if it couldn't.
 *
 * When the email had a link for the vendor to confirm the purchase order, only a hash of the link's token is kept, and
 * the vendor's latest answer is kept with it.
 */
final class PurchaseOrderEmails extends AbstractMigration
{
    public function change(): void
    {
        $id = ['limit' => MysqlAdapter::INT_REGULAR];
        $optional = ['null' => true, 'default' => null];
        $this->table('purchaseOrderEmails', ['id' => false, 'primary_key' => ['purchaseOrderEmails_id']])
            ->addColumn('purchaseOrderEmails_id', 'integer', $id + ['null' => false, 'identity' => true])
            ->addColumn('purchaseOrders_id', 'integer', $id + ['null' => false])
            ->addColumn('documents_id', 'integer', $id + ['null' => false, 'signed' => false, 'comment' => 'The revision that was sent'])
            ->addColumn('users_userid', 'integer', $id + $optional + ['comment' => 'Who sent it'])
            ->addColumn('s3files_id', 'integer', $id + $optional + ['comment' => 'The PDF that was sent, if files are kept'])
            ->addColumn('purchaseOrderEmails_to', 'text', ['null' => false, 'comment' => 'Addresses, separated by a comma and a space'])
            ->addColumn('purchaseOrderEmails_cc', 'text', $optional)
            ->addColumn('purchaseOrderEmails_subject', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('purchaseOrderEmails_created', 'datetime', ['null' => false])
            ->addColumn('purchaseOrderEmails_sent', 'datetime', $optional + ['comment' => 'Empty if it could not be sent'])
            ->addColumn('purchaseOrderEmails_tokenHash', 'string', $optional + ['limit' => 64, 'comment' => 'SHA-256 of the token in the link to confirm it'])
            ->addColumn('purchaseOrderEmails_tokenExpires', 'datetime', $optional)
            ->addColumn('purchaseOrderEmails_response', 'string', $optional + ['limit' => 20, 'comment' => 'confirmed or declined'])
            ->addColumn('purchaseOrderEmails_responseName', 'string', $optional + ['limit' => 200, 'comment' => 'As they typed it'])
            ->addColumn('purchaseOrderEmails_responseNote', 'text', $optional)
            ->addColumn('purchaseOrderEmails_responseIp', 'string', $optional + ['limit' => 45])
            ->addColumn('purchaseOrderEmails_responded', 'datetime', $optional)
            ->addIndex(['purchaseOrderEmails_tokenHash'], ['unique' => true])
            ->addForeignKey('purchaseOrders_id', 'purchaseOrders', 'purchaseOrders_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('documents_id', 'documents', 'documents_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('s3files_id', 's3files', 's3files_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
    }
}
