<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * What each invoice bills, when it is due, the credit it uses and whether it was voided, and which invoice a payment is
 * for (src/common/libs/Documents/invoices.php). What it bills is in its documents_snapshot. Invoices from before this have
 * none, so there is no telling what they billed: they are left as they are, and never count as having billed anything.
 */
final class InvoiceRecords extends AbstractMigration
{
    public function change(): void
    {
        $optional = ['null' => true, 'default' => null];
        $this->table('documents')
            ->addColumn('documents_kind', 'string', $optional + ['limit' => 20, 'comment' => 'For an invoice: full, partial, deposit or final. Null if it is from before they were recorded'])
            ->addColumn('documents_dueDate', 'date', $optional)
            ->addColumn('documents_credit', 'biginteger', $optional + ['comment' => 'The deposits and other credit an invoice says it uses, in minor units'])
            ->addColumn('documents_creditHeld', 'biginteger', $optional + ['comment' => 'How much of the credit there was when the invoice was made was kept for later invoices, in minor units'])
            ->addColumn('documents_billsProjects', 'string', $optional + ['limit' => 2000, 'comment' => 'The projects_id of each project an invoice bills lines of, separated by commas'])
            ->addColumn('documents_voided', 'datetime', $optional)
            ->addColumn('documents_voidReason', 'string', $optional + ['limit' => 1000])
            ->addColumn('documents_voidUser', 'integer', $optional + ['limit' => MysqlAdapter::INT_REGULAR])
            ->addForeignKey('documents_voidUser', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->update();

        $this->table('payments')
            ->addColumn('documents_id', 'integer', $optional + ['signed' => false, 'comment' => 'The invoice a payment received is for, or null if it is for the project'])
            ->addForeignKey('documents_id', 'documents', 'documents_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->update();
    }
}
