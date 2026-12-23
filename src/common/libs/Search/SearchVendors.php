<?php
require_once __DIR__ . '/BaseSearch.php';

class SearchVendors extends BaseSearch
{
    /**
     * Load the vendors for searching. Archived ones aren't found, as on the vendors page
     *
     * @return array An array of search objects
     */
    public function load(): array
    {
        // The user cannot access Vendors
        if (!$this->AUTH->instancePermissionCheck("VENDORS:VIEW")) {
            return [];
        }

        $this->DBLIB->where("vendors_deleted", 0);
        $this->DBLIB->where("vendors_archived", 0);
        $this->DBLIB->where("instances_id", $this->AUTH->data['instance']['instances_id']);
        $vendors = $this->DBLIB->get("vendors", null, ['vendors_id', 'vendors_name', 'vendors_contactName', 'vendors_email', 'vendors_phone', 'vendors_website', 'vendors_address', 'vendors_notes']);

        // Generate the array and return the function
        return array_map(function ($vendor) {

            // Return the data to the list. A column with nothing in it is null, which can't be searched
            return [
                'type' => "vendor",
                'searchable' => array_map("strval", [
                    $vendor['vendors_name'],
                    $vendor['vendors_contactName'],
                    $vendor['vendors_email'],
                    $vendor['vendors_phone'],
                    $vendor['vendors_website'],
                    $vendor['vendors_address'],
                    $vendor['vendors_notes'],
                ]),
                'title' => $vendor['vendors_name'],
                'except'=> mb_strimwidth((string) $vendor['vendors_notes'], 0, 200, "..."),
                'data' => $vendor
            ];
        }, $vendors);

    }
}
