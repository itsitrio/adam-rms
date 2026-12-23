<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Numbered documents (quotes, invoices, delivery notes, and whatever other types come later - the type is free text).
 * A business has one running counter for all of them, instances_documentCounter: the last number it has given out.
 * src/common/libs/Documents/DocumentNumbers.php takes the numbers.
 *
 * documents_prefix is the prefix the document was printed with, so it still reads the same after the business changes
 * its prefixes. documents_reserved is 1 between a number being taken and its document being stored.
 */
final class Documents extends AbstractMigration
{
    public function change(): void
    {
        $this->table('instances')
            ->addColumn('instances_documentCounter', 'integer', ['null' => false, 'default' => 0])
            ->update();

        $this->table('documents', ['id' => 'documents_id'])
            ->addColumn('instances_id', 'integer', ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('documents_type', 'string', ['limit' => 50, 'null' => false])
            ->addColumn('documents_prefix', 'string', ['limit' => 20, 'null' => false, 'default' => ''])
            ->addColumn('documents_number', 'integer', ['null' => false])
            ->addColumn('documents_revision', 'integer', ['null' => false, 'default' => 1])
            ->addColumn('projects_id', 'integer', ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('s3files_id', 'integer', ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('users_userid', 'integer', ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('documents_created', 'datetime', ['null' => false])
            ->addColumn('documents_reserved', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('documents_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['instances_id', 'documents_number', 'documents_type', 'documents_revision'], ['unique' => true])
            ->addIndex(['projects_id', 'documents_type'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('s3files_id', 's3files', 's3files_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
    }
}
