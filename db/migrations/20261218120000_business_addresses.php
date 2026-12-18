<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * More than one address for a business. The main address stays on the business (instances_address, with its phone,
 * email and website); a business can add others - another warehouse, or where payments are sent - each with a name and
 * its own phone and email if they differ. A project can say which of them it is run from, which its documents print as
 * the business's address. Nothing changes for a project that doesn't choose one: it uses the main address.
 */
final class BusinessAddresses extends AbstractMigration
{
    public function change(): void
    {
        $this->table('instancesAddresses', ['id' => false, 'primary_key' => ['instancesAddresses_id']])
            ->addColumn('instancesAddresses_id', 'integer', ['null' => false, 'identity' => true])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('instancesAddresses_name', 'string', ['limit' => 200, 'null' => false])
            ->addColumn('instancesAddresses_address', 'text', ['null' => false])
            ->addColumn('instancesAddresses_phone', 'string', ['limit' => 200, 'null' => true, 'default' => null])
            ->addColumn('instancesAddresses_email', 'string', ['limit' => 200, 'null' => true, 'default' => null])
            ->addColumn('instancesAddresses_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addIndex(['instances_id'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['constraint' => 'instancesAddresses_instances_instances_id_fk', 'update' => 'CASCADE', 'delete' => 'CASCADE'])
            ->create();
        $this->table('projects')
            ->addColumn('instancesAddresses_id', 'integer', ['null' => true, 'default' => null])
            ->addForeignKey('instancesAddresses_id', 'instancesAddresses', 'instancesAddresses_id', ['constraint' => 'projects_instancesAddresses_instancesAddresses_id_fk', 'update' => 'CASCADE', 'delete' => 'SET_NULL'])
            ->update();
    }
}
