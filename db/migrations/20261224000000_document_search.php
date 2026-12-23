<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * For finding documents (src/common/libs/Documents/documentSearch.php):
 *  - documents_searchText is what each document's lines say, as plain text, so that searching doesn't have to read the
 *    snapshots. It is written whenever a document is, and filled in here for those there already are.
 *  - documents_total is kept for purchase orders too, whose total was only ever worked out from their lines. Revisions from
 *    before this don't get one, as there is no telling what they came to.
 */
final class DocumentSearch extends AbstractMigration
{
    private const LENGTH = 16000; //Bytes of text kept, as documentSearchText() has it
    private const BATCH = 200;

    public function up(): void
    {
        $this->table('documents')
            ->addColumn('documents_searchText', 'text', ['null' => true, 'default' => null, 'comment' => 'What its lines say, for searching (documentSearchText)'])
            ->addIndex(['instances_id', 'documents_created'])
            ->update();

        $last = 0;
        while ($rows = $this->fetchAll("SELECT documents_id, documents_snapshot FROM documents WHERE documents_id > " . $last . " AND documents_snapshot IS NOT NULL ORDER BY documents_id LIMIT " . self::BATCH)) {
            foreach ($rows as $row) {
                $last = (int) $row['documents_id'];
                $snapshot = json_decode($row['documents_snapshot'], true);
                if (is_array($snapshot)) $this->save($last, $this->snapshotTexts($snapshot));
            }
        }

        $last = 0;
        while ($rows = $this->fetchAll("SELECT purchaseOrders_id, documents_id FROM purchaseOrders WHERE purchaseOrders_id > " . $last . " AND documents_id IS NOT NULL ORDER BY purchaseOrders_id LIMIT " . self::BATCH)) {
            $documents = array_column($rows, "documents_id", "purchaseOrders_id");
            $last = (int) max(array_keys($documents));
            $texts = [];
            foreach ($this->fetchAll("SELECT purchaseOrders_id, purchaseOrderLines_partNumber, purchaseOrderLines_description, purchaseOrderLines_notes FROM purchaseOrderLines WHERE purchaseOrderLines_deleted = 0 AND purchaseOrders_id IN (" . implode(",", array_map("intval", array_keys($documents))) . ") ORDER BY purchaseOrderLines_order, purchaseOrderLines_id") as $line) {
                foreach (["partNumber", "description", "notes"] as $column) $texts[$line['purchaseOrders_id']][] = $line['purchaseOrderLines_' . $column];
            }
            foreach ($texts as $id => $text) $this->save((int) $documents[$id], $text);
        }

        //As purchaseOrderTotals() works it out. ROUND() on a DECIMAL is exact, with halves away from zero
        $this->execute(
            "UPDATE documents
                JOIN purchaseOrders ON purchaseOrders.documents_id = documents.documents_id
                LEFT JOIN (
                    SELECT purchaseOrders_id, SUM(ROUND(ROUND(COALESCE(purchaseOrderLines_rate, 0) * COALESCE(purchaseOrderLines_timeQuantity, 1)) * purchaseOrderLines_quantity)) AS subtotal
                    FROM purchaseOrderLines WHERE purchaseOrderLines_deleted = 0 AND purchaseOrderLines_parent IS NULL GROUP BY purchaseOrders_id
                ) sums ON sums.purchaseOrders_id = purchaseOrders.purchaseOrders_id
            SET documents_total = COALESCE(subtotal, 0) + COALESCE(purchaseOrders_taxAmount, ROUND(COALESCE(subtotal, 0) * purchaseOrders_taxRate / 100), 0) + purchaseOrders_shipping"
        );
    }

    public function down(): void
    {
        $this->execute("UPDATE documents SET documents_total = NULL WHERE purchaseOrders_id IS NOT NULL");
        //The foreign key on instances_id has the unique index to use
        $this->table('documents')->removeIndex(['instances_id', 'documents_created'])->removeColumn('documents_searchText')->update();
    }

    /** As documentSnapshotSearchText() has it: what an invoice bills, what a change order changes, and otherwise every line */
    private function snapshotTexts(array $snapshot): array
    {
        if (isset($snapshot['invoice'])) $lines = array_column($snapshot['invoice']['billed'] ?? [], "line");
        elseif (isset($snapshot['changes'])) $lines = array_filter(array_merge(array_column($snapshot['changes'], "before"), array_column($snapshot['changes'], "after")));
        else $lines = $snapshot['lines'] ?? [];
        return array_merge(array_column($snapshot['projects'] ?? [], "name"), array_column($lines, "description"));
    }

    private function save(int $id, array $texts): void
    {
        $texts = array_unique(array_filter(array_map(fn($text) => trim((string) $text), $texts), fn($text) => $text !== ""));
        $this->execute("UPDATE documents SET documents_searchText = ? WHERE documents_id = ?", [$texts ? mb_strcut(implode("\n", $texts), 0, self::LENGTH, "UTF-8") : null, $id]);
    }
}
