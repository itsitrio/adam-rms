<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Vendors: who the business buys from and hires in. They're separate from clients, but a vendor can be linked to the
 * client that is the same company (vendors.clients_id). A client has at most one vendor, which the unique index holds
 * to, so whatever deletes a vendor should clear its clients_id. vendors_syncWithClient keeps the details the two have
 * in common the same (src/common/libs/bCMS/vendors.php).
 *
 * Gives each new permission to the roles that have the same one for clients.
 */
final class Vendors extends AbstractMigration
{
    private const PERMISSIONS = ["CLIENTS:VIEW" => "VENDORS:VIEW", "CLIENTS:CREATE" => "VENDORS:CREATE", "CLIENTS:EDIT" => "VENDORS:EDIT"];

    public function up(): void
    {
        $this->table('vendors', ['id' => false, 'primary_key' => ['vendors_id']])
            ->addColumn('vendors_id', 'integer', ['null' => false, 'identity' => true])
            ->addColumn('instances_id', 'integer', ['null' => false])
            ->addColumn('vendors_name', 'string', ['limit' => 500, 'null' => false])
            ->addColumn('vendors_contactName', 'string', ['limit' => 200, 'null' => true, 'default' => null])
            ->addColumn('vendors_email', 'string', ['limit' => 500, 'null' => true, 'default' => null])
            ->addColumn('vendors_phone', 'string', ['limit' => 500, 'null' => true, 'default' => null])
            ->addColumn('vendors_website', 'string', ['limit' => 500, 'null' => true, 'default' => null])
            ->addColumn('vendors_address', 'string', ['limit' => 500, 'null' => true, 'default' => null])
            ->addColumn('vendors_terms', 'string', ['limit' => 200, 'null' => true, 'default' => null, 'comment' => 'Payment terms, such as Net 30'])
            ->addColumn('vendors_notes', 'text', ['null' => true, 'default' => null])
            ->addColumn('vendors_archived', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('vendors_deleted', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('clients_id', 'integer', ['null' => true, 'default' => null, 'comment' => 'The client that is the same company, if one is linked'])
            ->addColumn('vendors_syncWithClient', 'boolean', ['null' => false, 'default' => 0, 'comment' => 'Whether the name, address, phone, email and website are kept the same as the linked client\'s'])
            ->addIndex(['instances_id'])
            ->addIndex(['clients_id'], ['unique' => true, 'name' => 'vendors_clients_id_unique'])
            ->addForeignKey('instances_id', 'instances', 'instances_id', ['constraint' => 'vendors_instances_instances_id_fk', 'update' => 'CASCADE', 'delete' => 'CASCADE'])
            ->addForeignKey('clients_id', 'clients', 'clients_id', ['constraint' => 'vendors_clients_clients_id_fk', 'update' => 'CASCADE', 'delete' => 'SET_NULL'])
            ->create();

        foreach ($this->fetchAll("SELECT instancePositions_id, instancePositions_actions FROM instancePositions") as $position) {
            $actions = array_filter(explode(",", (string) $position['instancePositions_actions']));
            $new = $actions;
            foreach (self::PERMISSIONS as $has => $gets) {
                if (in_array($has, $actions, true) and !in_array($gets, $new, true)) $new[] = $gets;
            }
            if ($new === $actions) continue;
            $this->execute("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [implode(",", $new), $position['instancePositions_id']]);
        }
    }

    public function down(): void
    {
        foreach ($this->fetchAll("SELECT instancePositions_id, instancePositions_actions FROM instancePositions") as $position) {
            $actions = array_filter(explode(",", (string) $position['instancePositions_actions']));
            $kept = array_values(array_diff($actions, self::PERMISSIONS));
            if (count($kept) == count($actions)) continue;
            $this->execute("UPDATE instancePositions SET instancePositions_actions = ? WHERE instancePositions_id = ?", [implode(",", $kept), $position['instancePositions_id']]);
        }
        $this->table('vendors')->drop()->save();
    }
}
