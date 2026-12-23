<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * How a crew assignment's Staff line appears on quotes and invoices (src/common/libs/bCMS/crewDocuments.php). Existing
 * crew print as they did: without a name, unless the business chooses to print them, and not as an estimate.
 */
final class CrewOnClientDocuments extends AbstractMigration
{
    public function change(): void
    {
        $this->table('crewAssignments')
            ->addColumn('crewAssignments_showName', 'boolean', ['null' => true, 'default' => null, 'comment' => 'Whether quotes and invoices print the person\'s name. NULL is as the business\'s document settings say'])
            ->addColumn('crewAssignments_estimate', 'boolean', ['null' => false, 'default' => 0, 'comment' => 'Whether the time is an estimate, and the client pays for the actual time worked'])
            ->update();
    }
}
