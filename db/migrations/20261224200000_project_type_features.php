<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * More of a project that a project type can leave out, and what a type starts a project with.
 * Every new switch defaults to on, so existing types and projects keep everything they show today
 */
final class ProjectTypeFeatures extends AbstractMigration
{
    public function change(): void
    {
        $this->table('projectsTypes')
            ->addColumn('projectsTypes_config_delivery', 'integer', ['null' => false, 'default' => 1, 'after' => 'projectsTypes_config_crew', 'comment' => 'Ship-to, carrier, delivery dates and delivery notes'])
            ->addColumn('projectsTypes_config_subrentals', 'integer', ['null' => false, 'default' => 1, 'after' => 'projectsTypes_config_delivery', 'comment' => 'Subrental lines. Needs projectsTypes_config_finance'])
            ->addColumn('projectsTypes_config_sales', 'integer', ['null' => false, 'default' => 1, 'after' => 'projectsTypes_config_subrentals', 'comment' => 'Sales lines. Needs projectsTypes_config_finance'])
            ->addColumn('projectsTypes_config_vacancies', 'integer', ['null' => false, 'default' => 1, 'after' => 'projectsTypes_config_sales', 'comment' => 'Crew vacancies. Needs projectsTypes_config_crew'])
            ->addColumn('projectsTypes_config_purchasing', 'integer', ['null' => false, 'default' => 1, 'after' => 'projectsTypes_config_vacancies', 'comment' => 'Purchase orders, vendor bills and budget. Needs projectsTypes_config_finance'])
            ->addColumn('projectsTypes_config_subprojects', 'integer', ['null' => false, 'default' => 1, 'after' => 'projectsTypes_config_purchasing', 'comment' => 'Sub-projects'])
            ->addColumn('projectsTypes_description', 'string', ['limit' => 255, 'null' => true, 'default' => null, 'after' => 'projectsTypes_name', 'comment' => 'Shown when choosing a type for a new project'])
            ->addColumn('projectsTypes_color', 'string', ['limit' => 7, 'null' => true, 'default' => null, 'after' => 'projectsTypes_description', 'comment' => 'A #rrggbb colour for the calendar and the project list'])
            ->addColumn('projectsTypes_startStatus', 'integer', ['null' => true, 'default' => null, 'after' => 'projectsTypes_color', 'comment' => 'projectsStatuses_id a new project of this type starts with. NULL for the business\'s usual first status'])
            ->addColumn('projectsTypes_default', 'boolean', ['null' => false, 'default' => 0, 'after' => 'projectsTypes_startStatus', 'comment' => 'Preselected for new projects. At most one per business'])
            ->addColumn('projectsTypes_retired', 'boolean', ['null' => false, 'default' => 0, 'after' => 'projectsTypes_default', 'comment' => 'Kept on its projects but not offered for new ones'])
            ->update();
    }
}
