<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * PDFs of quotes, invoices and delivery notes from before documents were numbered can be brought into the documents table,
 * for one business at a time (src/common/libs/Documents/documentImport.php). This only makes room for them: nothing is imported here.
 */
final class ImportedDocuments extends AbstractMigration
{
    private const PERMISSION = "INSTANCES:DOCUMENTS:BACKFILL";
    private const ACTIONS = "REPLACE(positionsGroups_actions, ' ', '')";

    public function up(): void
    {
        $optional = ['null' => true, 'default' => null];
        $this->table('documents')
            ->changeColumn('documents_number', 'integer', $optional + ['comment' => 'Null for one that was imported without a number'])
            ->addColumn('documents_imported', 'datetime', $optional + ['comment' => 'When it was imported from a PDF without a record. Null if it was made here'])
            ->addColumn('documents_locked', 'datetime', $optional + ['comment' => 'When what an imported document says was confirmed. Until then it can be edited and counts nowhere'])
            ->addColumn('documents_lockedUser', 'integer', $optional + ['limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('documents_importGroup', 'integer', $optional + ['signed' => false, 'comment' => 'Shared by the revisions of an imported quote without a number: the lowest documents_id of them'])
            ->addColumn('documents_statedTotal', 'biginteger', $optional + ['comment' => 'For an imported invoice, the total of what it is for, in minor units. documents_total is what it billed of that'])
            ->addIndex(['documents_importGroup'])
            ->addForeignKey('documents_lockedUser', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->update();

        //Server positions that can already edit positions could give it to themselves anyway
        $this->execute("UPDATE positionsGroups SET positionsGroups_actions = CONCAT(positionsGroups_actions, '," . self::PERMISSION . "') WHERE FIND_IN_SET('PERMISSIONS:EDIT', " . self::ACTIONS . ") AND NOT FIND_IN_SET('" . self::PERMISSION . "', " . self::ACTIONS . ")");
    }

    /** Forgets the documents that were imported. Their PDFs stay on their projects, as they were before */
    public function down(): void
    {
        $this->execute("UPDATE positionsGroups SET positionsGroups_actions = TRIM(BOTH ',' FROM REPLACE(CONCAT(',', " . self::ACTIONS . ", ','), '," . self::PERMISSION . ",', ',')) WHERE FIND_IN_SET('" . self::PERMISSION . "', " . self::ACTIONS . ")");
        $this->execute("DELETE FROM documents WHERE documents_imported IS NOT NULL");
        $this->table('documents')
            ->dropForeignKey('documents_lockedUser')
            ->removeIndex(['documents_importGroup'])
            ->removeColumn('documents_imported')
            ->removeColumn('documents_locked')
            ->removeColumn('documents_lockedUser')
            ->removeColumn('documents_importGroup')
            ->removeColumn('documents_statedTotal')
            ->changeColumn('documents_number', 'integer', ['null' => false])
            ->update();
    }
}
