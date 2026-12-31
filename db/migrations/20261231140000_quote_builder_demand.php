<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

/**
 * Equipment a project still wants more of than was free: "3 more of these, under Lighting" (src/common/libs/QuoteBuilder/demand.php).
 *
 * It has a table of its own as only the Quote Builder has it. The classic project page, every document and every total only
 * know what is really booked, in assetsAssignments.
 */
final class QuoteBuilderDemand extends AbstractMigration
{
    public function change(): void
    {
        $id = ['null' => false, 'limit' => MysqlAdapter::INT_REGULAR];
        $optional = ['null' => true, 'default' => null] + $id;
        $this->table('projectsQuoteDemand', ['id' => 'projectsQuoteDemand_id'])
            ->addColumn('projects_id', 'integer', $id)
            ->addColumn('assetTypes_id', 'integer', $id)
            ->addColumn('projectsQuoteSections_id', 'integer', $optional + ['comment' => 'The quote heading it is wanted under, or null for none'])
            ->addColumn('projectsQuoteDemand_quantity', 'integer', $id + ['comment' => 'Units wanted beyond those on the project'])
            ->addColumn('users_userid', 'integer', $optional + ['comment' => 'Who noted it last'])
            ->addColumn('projectsQuoteDemand_timestamp', 'timestamp', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'comment' => 'When they did'])
            ->addColumn('projectsQuoteDemand_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addForeignKey('projects_id', 'projects', 'projects_id', ['constraint' => 'projectsQuoteDemand_projects_id_fk', 'delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('assetTypes_id', 'assetTypes', 'assetTypes_id', ['constraint' => 'projectsQuoteDemand_assetTypes_id_fk', 'delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('projectsQuoteSections_id', 'projectsQuoteSections', 'projectsQuoteSections_id', ['constraint' => 'projectsQuoteDemand_sections_id_fk', 'delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('users_userid', 'users', 'users_userid', ['constraint' => 'projectsQuoteDemand_users_userid_fk', 'delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
    }
}
