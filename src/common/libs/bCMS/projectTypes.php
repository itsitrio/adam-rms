<?php
/**
 * What a project type lets its projects include.
 *
 * Each feature is a projectsTypes_config_* column. Some only make sense with another one on
 * (a subrental line is a charge, so it needs Finance): ask projectTypeFeatures() or
 * projectTypeHas() what a project really has, not the column, so that rule is applied everywhere.
 */
const PROJECT_TYPE_FEATURES = [
    "client" => ["column" => "projectsTypes_config_client", "group" => "Who and where", "name" => "Client", "description" => "Client on the project, bill-to on documents, client reports"],
    "venue" => ["column" => "projectsTypes_config_venue", "group" => "Who and where", "name" => "Venue", "description" => "Venue on the project and on documents and call sheets"],
    "delivery" => ["column" => "projectsTypes_config_delivery", "group" => "Who and where", "name" => "Delivery and shipping", "description" => "Ship-to, carrier, delivery dates and delivery notes"],
    "assets" => ["column" => "projectsTypes_config_assets", "group" => "Equipment", "name" => "Rental assets", "description" => "Assign your own inventory, availability checks, dispatch board"],
    "subrentals" => ["column" => "projectsTypes_config_subrentals", "group" => "Equipment", "name" => "Subrentals", "description" => "Gear hired in from a vendor and charged on", "needs" => "finance"],
    "sales" => ["column" => "projectsTypes_config_sales", "group" => "Equipment", "name" => "Sales", "description" => "Items sold outright: stock, consumables, one-off charges", "needs" => "finance"],
    "crew" => ["column" => "projectsTypes_config_crew", "group" => "People", "name" => "Crew", "description" => "Crew roles, rates, hours and call sheets"],
    "vacancies" => ["column" => "projectsTypes_config_vacancies", "group" => "People", "name" => "Crew vacancies", "description" => "Advertise open roles for people to apply to", "needs" => "crew"],
    "finance" => ["column" => "projectsTypes_config_finance", "group" => "Money", "name" => "Finance", "description" => "Prices, quotes, invoices and payments"],
    "purchasing" => ["column" => "projectsTypes_config_purchasing", "group" => "Money", "name" => "Purchasing", "description" => "Purchase orders, vendor bills and budget against actual", "needs" => "finance"],
    "files" => ["column" => "projectsTypes_config_files", "group" => "Records", "name" => "Files", "description" => "File attachments on the project"],
    "notes" => ["column" => "projectsTypes_config_notes", "group" => "Records", "name" => "Notes", "description" => "Project notes"],
    "subprojects" => ["column" => "projectsTypes_config_subprojects", "group" => "Records", "name" => "Sub-projects", "description" => "Split the job into parts with their own dates"],
];

/**
 * The features a project has, as feature => bool, from a row that holds its type's projectsTypes_config_* columns
 * (a projectsTypes row, or a projects row joined to it). A feature whose "needs" is off is off too.
 * A column the row doesn't hold counts as on, as it was before the column existed: select projectsTypes.* (or the
 * columns you ask about) wherever the answer decides what someone may do. A project with no type has everything.
 */
function projectTypeFeatures(?array $row): array
{
    $features = [];
    foreach (PROJECT_TYPE_FEATURES as $feature => $details) $features[$feature] = (!isset($row[$details["column"]]) or $row[$details["column"]] == 1);
    foreach (PROJECT_TYPE_FEATURES as $feature => $details) if (isset($details['needs']) and !$features[$details['needs']]) $features[$feature] = false;
    return $features;
}

/** Whether a project (or type) has one feature: see projectTypeFeatures() */
function projectTypeHas(?array $row, string $feature): bool
{
    return projectTypeFeatures($row)[$feature];
}
