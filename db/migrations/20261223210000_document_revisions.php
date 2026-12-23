<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * What each revision of a quote or change order said, and what the client answered (src/common/libs/Documents/contract.php),
 * and the notes a project's call sheets print. Quotes from before this have no snapshot, so there is no telling what they said.
 */
final class DocumentRevisions extends AbstractMigration
{
    public function change(): void
    {
        $optional = ['null' => true, 'default' => null];
        $this->table('documents')
            ->addColumn('documents_snapshot', 'text', $optional + ['limit' => MysqlAdapter::TEXT_MEDIUM, 'comment' => 'JSON: the lines, totals and options when it was made (documentSnapshot)'])
            ->addColumn('documents_total', 'biginteger', $optional + ['comment' => 'The snapshot\'s total, in minor units: for a change order, the revised contract total'])
            ->addColumn('documents_basedOn', 'integer', $optional + ['signed' => false, 'comment' => 'For a change order, the accepted quote or change order it changes'])
            ->addColumn('documents_status', 'string', $optional + ['limit' => 20, 'comment' => 'accepted, or for a change order draft, sent or declined too'])
            ->addColumn('documents_acceptedDate', 'date', $optional)
            ->addColumn('documents_acceptedName', 'string', $optional + ['limit' => 200, 'comment' => 'Who accepted it for the client'])
            ->addColumn('documents_acceptedNote', 'string', $optional + ['limit' => 1000])
            ->addColumn('documents_acceptedRecorded', 'datetime', $optional + ['comment' => 'When the acceptance was entered. The quote accepted last is the one in force'])
            ->addColumn('documents_acceptedUser', 'integer', $optional + ['limit' => MysqlAdapter::INT_REGULAR, 'comment' => 'Who entered it'])
            ->addForeignKey('documents_basedOn', 'documents', 'documents_id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('documents_acceptedUser', 'users', 'users_userid', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->update();

        $this->table('projects')
            ->addColumn('projects_callSheetNotes', 'text', $optional)
            ->update();
    }
}
