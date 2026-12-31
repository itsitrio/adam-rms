<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * The Quote Builder's groups of quote headings ("Main stage" with Video, Audio and Lighting under it), and the templates to
 * start one from (src/common/libs/QuoteBuilder/groups.php).
 *
 * They have tables of their own as only the Quote Builder has groups: the classic project page and its documents read
 * projectsQuoteSections, which has the headings in the same order as they are in their groups.
 */
final class QuoteBuilderGroups extends AbstractMigration
{
    public function change(): void
    {
        $id = ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR];
        $this->table('projectsQuoteGroups', ['id' => 'projectsQuoteGroups_id'])
            ->addColumn('projects_id', 'integer', $id)
            ->addColumn('projectsQuoteGroups_name', 'string', ['null' => false, 'limit' => 255])
            ->addColumn('projectsQuoteGroups_sectionsBefore', 'integer', ['null' => false, 'default' => 0, 'limit' => MysqlAdapter::INT_REGULAR, 'comment' => 'How many headings are before it, to know where it goes while it has none'])
            ->addColumn('projectsQuoteGroups_rank', 'integer', ['null' => false, 'default' => 0, 'limit' => MysqlAdapter::INT_REGULAR, 'comment' => 'Order among groups in the same place'])
            ->addColumn('projectsQuoteGroups_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['constraint' => 'projectsQuoteGroups_projects_id_fk', 'delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->table('projectsQuoteSectionGroups', ['id' => false, 'primary_key' => ['projectsQuoteSections_id']])
            ->addColumn('projectsQuoteSections_id', 'integer', $id)
            ->addColumn('projectsQuoteGroups_id', 'integer', $id + ['signed' => false])
            ->addForeignKey('projectsQuoteSections_id', 'projectsQuoteSections', 'projectsQuoteSections_id', ['constraint' => 'projectsQuoteSectionGroups_sections_fk', 'delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('projectsQuoteGroups_id', 'projectsQuoteGroups', 'projectsQuoteGroups_id', ['constraint' => 'projectsQuoteSectionGroups_groups_fk', 'delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
        $this->table('projectsQuoteGroupTemplates', ['id' => 'projectsQuoteGroupTemplates_id'])
            ->addColumn('instances_id', 'integer', $id)
            ->addColumn('projectsQuoteGroupTemplates_name', 'string', ['null' => false, 'limit' => 255])
            ->addColumn('projectsQuoteGroupTemplates_sections', 'text', ['null' => false, 'comment' => 'JSON: the names of its headings, in order'])
            ->addColumn('projectsQuoteGroupTemplates_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['constraint' => 'projectsQuoteGroupTemplates_instances_id_fk', 'delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }
}
