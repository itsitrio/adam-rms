<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * The status a business's new projects start in, statuses that are no longer offered, and sub-statuses. New projects
 * have started in the first status of the list until now, so that one becomes each business's default
 */
final class ProjectStatusSettings extends AbstractMigration
{
    public function up(): void
    {
        $this->table('projectsStatuses')
            ->addColumn('projectsStatuses_default', 'boolean', ['null' => false, 'default' => 0, 'after' => 'projectsStatuses_pipelineStage', 'comment' => 'New projects start in it. One per business'])
            ->addColumn('projectsStatuses_retired', 'boolean', ['null' => false, 'default' => 0, 'after' => 'projectsStatuses_default', 'comment' => 'Kept on its projects but not offered for others'])
            ->addColumn('projectsStatuses_parent', 'integer', ['null' => true, 'default' => null, 'after' => 'projectsStatuses_retired', 'comment' => 'projectsStatuses_id this is a sub-status of. One level only; a status with sub-statuses is a heading no project has'])
            ->update();
        $this->execute("UPDATE projectsStatuses
            INNER JOIN (
                SELECT projectsStatuses_id, ROW_NUMBER() OVER (PARTITION BY instances_id ORDER BY projectsStatuses_rank, projectsStatuses_id) AS place
                FROM projectsStatuses WHERE projectsStatuses_deleted = 0
            ) AS ranked ON ranked.projectsStatuses_id = projectsStatuses.projectsStatuses_id
            SET projectsStatuses.projectsStatuses_default = 1 WHERE ranked.place = 1");
    }

    public function down(): void
    {
        $this->table('projectsStatuses')
            ->removeColumn('projectsStatuses_default')
            ->removeColumn('projectsStatuses_retired')
            ->removeColumn('projectsStatuses_parent')
            ->update();
    }
}
