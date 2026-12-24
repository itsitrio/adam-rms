<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * The Quote Layout board: which quote heading a project's subrental, sale and staff lines are printed under, and the order
 * of the lines under each heading (src/common/libs/bCMS/quoteLayout.php).
 *
 * A line that belongs to crew is placed by its crew assignment, as its payments row is made again whenever the assignment
 * gets a price after not having one. Equipment and note lines keep their heading where it is already, and get a position.
 * A position of NULL is printed after those that have one, in the order everything was printed in before there were any,
 * so existing quotes are unchanged.
 */
final class QuoteLayoutPlacements extends AbstractMigration
{
    public function change(): void
    {
        $position = ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR, 'comment' => 'Order under its heading. NULL for after those with one, in the usual order'];
        $this->table('projectsQuoteAllocations')->addColumn('projectsQuoteAllocations_position', 'integer', $position)->update();
        $this->table('projectsQuoteLines')->addColumn('projectsQuoteLines_position', 'integer', $position)->update();

        $id = ['null' => true, 'default' => null, 'limit' => MysqlAdapter::INT_REGULAR];
        $this->table('projectsQuotePlacements', ['id' => false, 'primary_key' => ['projectsQuotePlacements_id'], 'engine' => 'InnoDB', 'encoding' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'row_format' => 'DYNAMIC'])
            ->addColumn('projectsQuotePlacements_id', 'integer', ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR, 'identity' => true])
            ->addColumn('projects_id', 'integer', ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR])
            ->addColumn('payments_id', 'integer', $id)
            ->addColumn('crewAssignments_id', 'integer', $id)
            ->addColumn('projectsQuoteSections_id', 'integer', $id + ['comment' => 'NULL if it is not under a heading any more'])
            ->addColumn('projectsQuotePlacements_position', 'integer', $position)
            ->addIndex(['payments_id'], ['name' => 'projectsQuotePlacements_payments_uindex', 'unique' => true])
            ->addIndex(['crewAssignments_id'], ['name' => 'projectsQuotePlacements_crewAssignments_uindex', 'unique' => true])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['constraint' => 'projectsQuotePlacements_projects_id_fk', 'update' => 'CASCADE', 'delete' => 'CASCADE'])
            ->addForeignKey('payments_id', 'payments', 'payments_id', ['constraint' => 'projectsQuotePlacements_payments_id_fk', 'update' => 'CASCADE', 'delete' => 'CASCADE'])
            ->addForeignKey('crewAssignments_id', 'crewAssignments', 'crewAssignments_id', ['constraint' => 'projectsQuotePlacements_crewAssignments_id_fk', 'update' => 'CASCADE', 'delete' => 'CASCADE'])
            ->addForeignKey('projectsQuoteSections_id', 'projectsQuoteSections', 'projectsQuoteSections_id', ['constraint' => 'projectsQuotePlacements_projectsQuoteSections_id_fk', 'update' => 'CASCADE', 'delete' => 'SET_NULL'])
            ->create();
    }
}
