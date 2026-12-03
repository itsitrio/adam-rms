<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Bill-to, ship-to and carrier. A project's client (clients_id) stays the party that's billed. A project can also have
 * a ship-to client (where the gear goes) and a carrier (who it's delivered through - a client record marked as a
 * carrier), and a waybill or tracking reference. All optional, so existing projects behave as they did.
 */
final class ProjectShipToAndCarrier extends AbstractMigration
{
    public function change(): void
    {
        $this->table('clients')
            ->addColumn('clients_isCarrier', 'boolean', ['null' => false, 'default' => 0])
            ->update();
        $this->table('projects')
            ->addColumn('shipToClients_id', 'integer', ['null' => true, 'default' => null])
            ->addColumn('carrierClients_id', 'integer', ['null' => true, 'default' => null])
            ->addColumn('projects_trackingReference', 'string', ['limit' => 200, 'null' => true, 'default' => null])
            ->addForeignKey('shipToClients_id', 'clients', 'clients_id', ['constraint' => 'projects_shipToClients_clients_clients_id_fk', 'update' => 'CASCADE', 'delete' => 'SET_NULL'])
            ->addForeignKey('carrierClients_id', 'clients', 'clients_id', ['constraint' => 'projects_carrierClients_clients_clients_id_fk', 'update' => 'CASCADE', 'delete' => 'SET_NULL'])
            ->update();
    }
}
