<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * How a business runs its report of who it paid enough to look at for a tax form, such as a 1099 in the US
 * (src/common/libs/reports/vendorReport.php). Everyone starts with what the report did before:
 * - instances_config_vendorReportName: what it's called. NULL is the usual name for the business's region.
 * - instances_config_vendorReportThreshold: the least someone was paid to be listed, in minor units. NULL is 600.
 * - instances_config_vendorReportTypes: the types of purchase order that count, separated by commas. NULL is labor and service.
 * - instances_config_vendorReportYearStart: the month its years start in, which needn't be the financial year's.
 */
final class VendorTaxReportSettings extends AbstractMigration
{
    public function change(): void
    {
        $this->table('instances')
            ->addColumn('instances_config_vendorReportName', 'string', ['null' => true, 'default' => null, 'limit' => 100])
            ->addColumn('instances_config_vendorReportThreshold', 'biginteger', ['null' => true, 'default' => null, 'signed' => false])
            ->addColumn('instances_config_vendorReportTypes', 'string', ['null' => true, 'default' => null, 'limit' => 100])
            ->addColumn('instances_config_vendorReportYearStart', 'integer', ['null' => false, 'default' => 1, 'signed' => false, 'limit' => \Phinx\Db\Adapter\MysqlAdapter::INT_TINY])
            ->update();
    }
}
