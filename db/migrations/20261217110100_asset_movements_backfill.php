<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Fill the movement log from what was recorded before it existed, then point each asset at its latest movement.
 *
 * - Each barcode scan, or location set by hand, that said where the asset was becomes a movement there, at the time
 *   of the scan. A location barcode or container asset of a different business from the asset's is ignored, as
 *   scanning now ignores it.
 * - An asset whose latest booking (by the project's start date) is on a status that leaves the warehouse is out on
 *   that project, unless it has been scanned somewhere since the project started. That movement is dated the
 *   project's start, or now if the project hasn't started.
 *
 * Scans already in the log, recorded since it was added, aren't added again. down() removes only what this added.
 */
final class AssetMovementsBackfill extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("
            INSERT INTO assetsMovements (instances_id, assets_id, assetsMovements_to, locations_id, location_assets_id, assetsMovements_customLocation,
                                         assetsMovements_source, assetsBarcodesScans_id, users_userid, assetsMovements_timestamp, assetsMovements_backfilled)
            SELECT assets.instances_id, assets.assets_id,
                   CASE WHEN locations.locations_id IS NOT NULL THEN 'LOCATION' WHEN container.assets_id IS NOT NULL THEN 'ASSET' ELSE 'CUSTOM' END,
                   locations.locations_id,
                   CASE WHEN locations.locations_id IS NULL THEN container.assets_id END,
                   CASE WHEN locations.locations_id IS NULL AND container.assets_id IS NULL THEN LEFT(scans.assetsBarcodes_customLocation, 500) END,
                   CASE WHEN scans.assetsBarcodesScans_barcodeWasScanned = 1 THEN 'SCAN' ELSE 'MANUAL' END,
                   scans.assetsBarcodesScans_id, scans.users_userid, scans.assetsBarcodesScans_timestamp, 1
            FROM assetsBarcodesScans scans
            JOIN assetsBarcodes ON assetsBarcodes.assetsBarcodes_id = scans.assetsBarcodes_id
            JOIN assets ON assets.assets_id = assetsBarcodes.assets_id
            LEFT JOIN locationsBarcodes ON locationsBarcodes.locationsBarcodes_id = scans.locationsBarcodes_id
            LEFT JOIN locations ON locations.locations_id = locationsBarcodes.locations_id AND locations.instances_id = assets.instances_id
            LEFT JOIN assets container ON container.assets_id = scans.location_assets_id AND container.instances_id = assets.instances_id
            WHERE scans.assetsBarcodesScans_timestamp IS NOT NULL
              AND (locations.locations_id IS NOT NULL OR container.assets_id IS NOT NULL OR TRIM(COALESCE(scans.assetsBarcodes_customLocation, '')) <> '')
              AND NOT EXISTS (SELECT 1 FROM assetsMovements logged WHERE logged.assetsBarcodesScans_id = scans.assetsBarcodesScans_id)
        ");

        // Out on its latest booking that's on a status that leaves the warehouse
        $this->execute("
            INSERT INTO assetsMovements (instances_id, assets_id, assetsMovements_to, projects_id, assetsMovements_source, assetsAssignments_id,
                                         assetsAssignmentsStatus_id, assetsMovements_timestamp, assetsMovements_backfilled)
            SELECT assets.instances_id, assets.assets_id, 'PROJECT', projects.projects_id, 'STATUS', assetsAssignments.assetsAssignments_id,
                   assetsAssignments.assetsAssignmentsStatus_id, LEAST(COALESCE(projects.projects_dates_deliver_start, NOW()), NOW()), 1
            FROM assetsAssignments
            JOIN projects ON projects.projects_id = assetsAssignments.projects_id
            JOIN assetsAssignmentsStatus ON assetsAssignmentsStatus.assetsAssignmentsStatus_id = assetsAssignments.assetsAssignmentsStatus_id
            JOIN assets ON assets.assets_id = assetsAssignments.assets_id
            WHERE assetsAssignments.assetsAssignments_deleted = 0 AND projects.projects_deleted = 0 AND assets.assets_deleted = 0
              AND assetsAssignmentsStatus.assetsAssignmentsStatus_effect = 'LEAVES_WAREHOUSE'
              AND NOT EXISTS (
                  SELECT 1 FROM assetsAssignments later
                  JOIN projects laterProjects ON laterProjects.projects_id = later.projects_id
                  JOIN assetsAssignmentsStatus laterStatus ON laterStatus.assetsAssignmentsStatus_id = later.assetsAssignmentsStatus_id
                  WHERE later.assets_id = assetsAssignments.assets_id AND later.assetsAssignments_deleted = 0 AND laterProjects.projects_deleted = 0
                    AND laterStatus.assetsAssignmentsStatus_effect = 'LEAVES_WAREHOUSE'
                    AND (COALESCE(laterProjects.projects_dates_deliver_start, '1970-01-01') > COALESCE(projects.projects_dates_deliver_start, '1970-01-01')
                         OR (COALESCE(laterProjects.projects_dates_deliver_start, '1970-01-01') = COALESCE(projects.projects_dates_deliver_start, '1970-01-01')
                             AND later.assetsAssignments_id > assetsAssignments.assetsAssignments_id))
              )
              AND NOT EXISTS (
                  SELECT 1 FROM assetsMovements since
                  WHERE since.assets_id = assetsAssignments.assets_id
                    AND since.assetsMovements_timestamp >= LEAST(COALESCE(projects.projects_dates_deliver_start, NOW()), NOW())
              )
        ");

        $this->pointAssetsAtLatestMovement();
    }

    public function down(): void
    {
        $this->execute("DELETE FROM assetsMovements WHERE assetsMovements_backfilled = 1");
        $this->pointAssetsAtLatestMovement();
    }

    private function pointAssetsAtLatestMovement(): void
    {
        $this->execute("UPDATE assets SET assetsMovements_id = NULL");
        // Each asset's newest movement: the latest timestamp, and the highest ID among movements at that time. Grouped
        // rather than compared pairwise, which took minutes on a large history while the app waits to start.
        $this->execute("
            UPDATE assets
            JOIN (
                SELECT movements.assets_id, MAX(movements.assetsMovements_id) AS assetsMovements_id
                FROM assetsMovements movements
                JOIN (
                    SELECT assets_id, MAX(assetsMovements_timestamp) AS newest FROM assetsMovements GROUP BY assets_id
                ) newestTimes ON newestTimes.assets_id = movements.assets_id AND movements.assetsMovements_timestamp = newestTimes.newest
                GROUP BY movements.assets_id
            ) latestMovements ON latestMovements.assets_id = assets.assets_id
            SET assets.assetsMovements_id = latestMovements.assetsMovements_id
        ");
    }
}
