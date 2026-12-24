<?php
/**
 * The sample project and purchase orders that the document settings page can preview: made up, with something in every part of
 * every document, and printed by the same code and templates as real ones.
 *
 * The sample project is written to the database because a document reads its project from many places, but only in a
 * transaction that is never committed: nothing else can see it, and it is gone once the page has been made. sampleProject()
 * starts the transaction. End it with $DBLIB->rollback() (which also happens by itself if the page ends early), and never call
 * anything in between that starts or commits one of its own, such as DocumentNumbers::take(). The purchase orders are only
 * arrays, as theirs is a single record.
 *
 * When a document gains a section, add something for it to print here: e2e/authenticated/document-sample.spec.ts looks for each.
 * Nothing here checks permissions.
 */
require_once __DIR__ . '/../bCMS/crewPricing.php';
require_once __DIR__ . '/../bCMS/projectStatuses.php';
require_once __DIR__ . '/../bCMS/purchaseOrders.php';

use Money\Currencies\ISOCurrencies;
use Money\Currency;

const SAMPLE_PROJECT_ID = "sample"; //The id that the preview asks for it by
const SAMPLE_PURCHASE_ORDER_ID = "sample-"; //With a key of PURCHASE_ORDER_TYPES after it
//The parts of a document that are only printed if they are asked for, which the sample always is
const SAMPLE_OPTIONS = [
    "quote" => ["revisionNote" => "on"],
    "invoice" => ["dueDate" => "on", "projectAccount" => "on", "previouslyInvoiced" => "on", "previouslyInvoicedLines" => "on", "notYetInvoiced" => "on"],
    "callSheet" => ["phones" => "on", "vacancies" => "on"],
];

/** The samples that the user can preview, for the settings page: kind => [["id", "name"], ...] */
function sampleChoices(): array
{
    global $AUTH;
    $choices = ["project" => [], "purchaseOrder" => []];
    if ($AUTH->instancePermissionCheck("PROJECTS:VIEW")) $choices['project'][] = ["id" => SAMPLE_PROJECT_ID, "name" => "Sample project"];
    if ($AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) foreach (PURCHASE_ORDER_TYPES as $key => $type) $choices['purchaseOrder'][] = ["id" => SAMPLE_PURCHASE_ORDER_ID . $key, "name" => "Sample " . strtolower($type['name']) . " purchase order"];
    return $choices;
}

/** An amount in minor units of the business's currency, from whole units of it */
function sampleMoney(int $units): int
{
    global $AUTH;
    return $units * 10 ** (new ISOCurrencies())->subunitFor(new Currency($AUTH->data['instance']['instances_config_currency']));
}

/** A day of the sample project, which is always a month away, as the database has it */
function sampleDate(int $day, string $time = "00:00"): string
{
    return date("Y-m-d", strtotime("+" . (30 + $day) . " days")) . " " . $time . ":00";
}

/**
 * Starts a transaction and adds the sample project to it. Once api/projects/data.php has worked out its finances, call
 * sampleProjectDocuments() with them.
 *
 * @return int Its projects_id
 */
function sampleProject(): int
{
    global $DBLIB, $AUTH;
    $instanceId = $AUTH->data['instance']['instances_id'];
    $userId = $AUTH->data['users_userid'];
    $currency = new Currency($AUTH->data['instance']['instances_config_currency']);
    $DBLIB->startTransaction();

    //IDs below zero don't move a table's next ID on, so previews leave no gaps in the numbers of real projects. They are
    //random so that two previews at once don't wait for each other
    $nextId = -100 * random_int(1, 20000000);
    $add = function (string $table, array $row) use ($DBLIB, &$nextId): int {
        $id = $nextId--;
        if (!$DBLIB->insert($table, [$table . "_id" => $id] + $row)) throw new Exception("Could not make the sample project");
        return $id;
    };

    //A type of its own, as a new one includes everything
    $type = $add("projectsTypes", ["projectsTypes_name" => "Sample", "instances_id" => $instanceId]);
    $status = projectStatusDefault($instanceId) ?? $add("projectsStatuses", ["projectsStatuses_name" => "Confirmed", "projectsStatuses_description" => "", "projectsStatuses_foregroundColour" => "#000000", "projectsStatuses_backgroundColour" => "#f5f5f5", "instances_id" => $instanceId]);
    $client = fn($name, $address, $contact, $phone, $isCarrier = 0) => $add("clients", [
        "clients_name" => $name, "clients_address" => $address . "\nAnytown", "clients_email" => $contact . "@example.com", "clients_phone" => $phone, "clients_website" => "www.example.com", "clients_isCarrier" => $isCarrier, "instances_id" => $instanceId,
    ]);
    $venue = $add("locations", [
        "locations_name" => "Sample Venue", "locations_address" => "300 Example Avenue\nAnytown", "instances_id" => $instanceId,
        "clients_id" => $client("Sample Venue Management", "300 Example Avenue", "venue", "555-0103"),
    ]);
    $project = $add("projects", [
        "projects_name" => "Sample project", "instances_id" => $instanceId, "projects_manager" => $userId, "projectsTypes_id" => $type, "projectsStatuses_id" => $status, "locations_id" => $venue,
        "clients_id" => $client("Sample Client", "100 Example Street", "client", "555-0100"),
        "shipToClients_id" => $client("Sample Ship-To Client", "200 Example Street", "receiving", "555-0101"),
        "carrierClients_id" => $client("Sample Carrier", "400 Example Road", "dispatch", "555-0102", 1),
        "projects_dates_deliver_start" => sampleDate(0, "08:00"), "projects_dates_use_start" => sampleDate(0, "18:00"), "projects_dates_use_end" => sampleDate(1, "23:00"), "projects_dates_deliver_end" => sampleDate(2, "12:00"),
        "projects_dates_finances_days" => 3, "projects_dates_finances_weeks" => 0,
        "projects_invoiceNotes" => "Sample notes for the client.", "projects_deliveryNotes" => "Sample delivery notes: use the loading dock.", "projects_callSheetNotes" => "Sample call sheet notes: check in at the stage door.",
        "projects_trackingReference" => "SAMPLE-TRACKING",
    ]);

    //Equipment under two of the project's headings and under none, one with a discount, and note lines both ways
    $group = $add("assetCategoriesGroups", ["assetCategoriesGroups_name" => "Sample", "instances_id" => $instanceId]);
    $manufacturer = $add("manufacturers", ["manufacturers_name" => "Sample Brand", "instances_id" => $instanceId]);
    $sections = [];
    foreach (["Sample Lighting", "Sample Audio"] as $rank => $name) $sections[] = $add("projectsQuoteSections", ["projects_id" => $project, "projectsQuoteSections_name" => $name, "projectsQuoteSections_rank" => $rank]);
    foreach ([
        ["LED Wash Light", "Lighting", 8, 45, 900, 9.5, 0, $sections[0]], ["Lighting Console", "Lighting", 1, 150, 6000, 18, 0, $sections[0]],
        ["Powered Speaker", "Audio", 4, 60, 1200, 22, 10, $sections[1]], ["Stage Deck", "Staging", 6, 25, 400, 40, 0, null],
    ] as $rank => [$name, $category, $quantity, $dayRate, $value, $mass, $discount, $section]) {
        $asset = $add("assets", [
            "assets_tag" => "SAMPLE-" . ($rank + 1), "instances_id" => $instanceId, "assets_unserialized" => 1, "assets_quantity" => $quantity,
            "assetTypes_id" => $add("assetTypes", [
                "assetTypes_name" => $name, "manufacturers_id" => $manufacturer, "instances_id" => $instanceId, "assetTypes_mass" => $mass, "assetTypes_definableFields" => "",
                "assetTypes_dayRate" => sampleMoney($dayRate), "assetTypes_weekRate" => sampleMoney($dayRate * 4), "assetTypes_value" => sampleMoney($value),
                "assetCategories_id" => $add("assetCategories", ["assetCategories_name" => $category, "assetCategories_rank" => $rank, "assetCategoriesGroups_id" => $group, "instances_id" => $instanceId]),
            ]),
        ]);
        $assignment = $add("assetsAssignments", ["assets_id" => $asset, "projects_id" => $project, "assetsAssignments_quantity" => $quantity, "assetsAssignments_discount" => $discount, "assetsAssignments_comment" => "Sample note"]);
        if ($section) $add("projectsQuoteAllocations", ["assetsAssignments_id" => $assignment, "projectsQuoteSections_id" => $section, "projectsQuoteAllocations_quantity" => $quantity]);
    }
    $add("projectsQuoteLines", ["projects_id" => $project, "projectsQuoteSections_id" => $sections[0], "projectsQuoteLines_text" => "Color filters", "projectsQuoteLines_quantity" => 2, "projectsQuoteLines_price" => sampleMoney(15)]);
    $add("projectsQuoteLines", ["projects_id" => $project, "projectsQuoteLines_text" => "Cables and adapters", "projectsQuoteLines_price" => sampleMoney(75)]);

    //The documents before the one being previewed. The amounts and lines of the quote and partial invoice are filled in by
    //sampleProjectDocuments(). Their numbers are far enough on from the last one taken that nobody is about to be given them
    $number = (int) $DBLIB->rawQueryOne("SELECT instances_documentCounter FROM instances WHERE instances_id = ?", [$instanceId])['instances_documentCounter'] + 1000;
    $documents = [];
    foreach ([
        "quote" => ["documents_type" => "quote", "documents_status" => "accepted", "documents_acceptedDate" => date("Y-m-d", strtotime("-20 days")), "documents_acceptedName" => "Sample Client", "documents_acceptedRecorded" => date("Y-m-d H:i:s", strtotime("-20 days"))],
        "deposit" => ["documents_type" => "invoice", "documents_status" => "sent", "documents_kind" => "deposit", "documents_total" => sampleMoney(500)],
        "partial" => ["documents_type" => "invoice", "documents_status" => "sent", "documents_kind" => "partial"],
    ] as $name => $document) {
        $documents[$name] = $DBLIB->insert("documents", $document + [ //documents_id can't be below zero
            "instances_id" => $instanceId, "projects_id" => $project, "users_userid" => $userId, "documents_prefix" => DocumentNumbers::prefix($document['documents_type']), "documents_number" => ++$number,
            "documents_created" => date("Y-m-d H:i:s", strtotime("-" . (24 - 3 * count($documents)) . " days")), "documents_dueDate" => date("Y-m-d", strtotime("+10 days")),
            "documents_credit" => 0, "documents_creditHeld" => 0, "documents_billsProjects" => $document['documents_type'] == "invoice" ? (string) $project : null,
        ]);
        if (!$documents[$name]) throw new Exception("Could not make the sample project's documents");
    }

    $pay = fn($type, $comment, $amount, $columns = []) => $add("payments", $columns + ["projects_id" => $project, "payments_type" => $type, "payments_comment" => $comment, "payments_amount" => $amount, "payments_date" => sampleDate(-1, "09:00")]);
    $pay(3, "Video projector", sampleMoney(350), ["payments_supplier" => "Sample Rental Vendor", "payments_quantity" => 2, "payments_mass" => 12, "payments_cost" => sampleMoney(250)]);
    $pay(2, "Gaffer tape", sampleMoney(20), ["payments_supplier" => "Sample Supply Vendor", "payments_quantity" => 6, "payments_cost" => sampleMoney(12)]);
    $pay(2, "Delivery and pickup service", sampleMoney(280), ["payments_supplier" => "Sample Trucking Vendor"]);
    $pay(projectFinance::PROJECT_DISCOUNT_TYPE, "Sample project discount", sampleMoney(100));
    $received = ["payments_method" => "Check", "payments_reference" => "SAMPLE", "payments_date" => date("Y-m-d H:i:s", strtotime("-10 days"))];
    $pay(1, "Deposit", sampleMoney(500), $received + ["documents_id" => $documents['deposit']]);
    $pay(1, "Partial invoice", sampleMoney(6 * 20 + 280), $received + ["documents_id" => $documents['partial']]); //All of it: the sales lines

    //Crew in three roles: the user themselves with overtime, someone at a discount, and a role nobody has yet whose time is an estimate
    $vacancy = $add("projectsVacantRoles", ["projects_id" => $project, "projectsVacantRoles_name" => "Lighting technician"]);
    $add("projectsVacantRolesApplications", ["projectsVacantRoles_id" => $vacancy, "users_userid" => $userId, "projectsVacantRolesApplications_phone" => "555-0104", "projectsVacantRolesApplications_status" => 1]);
    foreach ([
        ["crewAssignments_role" => "Lighting technician", "users_userid" => $userId, "crewAssignments_start" => sampleDate(0, "08:00"), "crewAssignments_end" => sampleDate(0, "18:00"), "crewAssignments_quantity" => 10, "crewAssignments_rateUnit" => "hour", "crewAssignments_price" => sampleMoney(50), "crewAssignments_overtime" => crewRulesEncode(["dailyAfter" => "8.00", "dailyMultiplier" => "1.50"])],
        ["crewAssignments_role" => "Audio engineer", "crewAssignments_personName" => "Sample Engineer", "crewAssignments_start" => sampleDate(0, "09:00"), "crewAssignments_end" => sampleDate(1, "23:00"), "crewAssignments_quantity" => 2, "crewAssignments_rateUnit" => "day", "crewAssignments_price" => sampleMoney(450), "crewAssignments_discount" => 10],
        ["crewAssignments_role" => "Stagehand", "crewAssignments_quantity" => 8, "crewAssignments_rateUnit" => "hour", "crewAssignments_price" => sampleMoney(30), "crewAssignments_estimate" => 1],
    ] as $rank => $crew) {
        $payment = $pay(4, $crew['crewAssignments_role'] . " - " . crewRateSummary($crew), crewAssignmentBreakdown($crew)['priceTotal'], ["payments_discount" => $crew['crewAssignments_discount'] ?? null, "payments_date" => $crew['crewAssignments_start'] ?? sampleDate(1, "08:00")]);
        $add("crewAssignments", $crew + ["projects_id" => $project, "payments_id" => $payment, "crewAssignments_rank" => $rank, "crewAssignments_comment" => "Sample note"]);
    }
    return $project;
}

/**
 * Fills in what the sample project's accepted quote and partial invoice said, from the project as it is now. The quote was for a
 * day less, without the stage decks, with a cheaper subrental and with something since taken off, which is what a change order prints
 */
function sampleProjectDocuments(array $project, array $financials): void
{
    global $DBLIB, $AUTH;
    $projectId = (int) $project['projects_id'];
    $save = function (string $type, string $kind, array $snapshot, int $total) use ($DBLIB, $projectId) {
        $DBLIB->where("projects_id", $projectId);
        $DBLIB->where("documents_type", $type);
        $DBLIB->where("documents_kind", $kind === "" ? null : $kind, $kind === "" ? "IS" : "=");
        if (!$DBLIB->update("documents", ["documents_snapshot" => json_encode($snapshot), "documents_total" => $total])) throw new Exception("Could not make the sample project's documents");
    };
    $now = documentSnapshot($project, $financials);

    $quote = ["type" => "quote"] + $now;
    $quote['projects'][0] = ["collect" => sampleDate(1, "12:00"), "days" => $now['projects'][0]['days'] - 1] + $now['projects'][0];
    $quote['lines'] = [["key" => "asset:0", "item" => "type:0", "group" => "equipment", "description" => "Sample Brand - Fog Machine", "unit" => sampleMoney(80), "total" => sampleMoney(80)] + $now['lines'][0]];
    $quote['lines'][0]['quantity'] = 1;
    unset($quote['lines'][0]['rates']);
    foreach ($now['lines'] as $line) {
        if ($line['description'] == "Sample Brand - Stage Deck") continue;
        if (isset($line['rates'])) $line['unit'] = $line['rates'][0] * $quote['projects'][0]['days'];
        elseif ($line['group'] == "subHire") $line['unit'] -= sampleMoney(50);
        if (isset($line['rates']) or $line['group'] == "subHire") $line['total'] = (int) projectFinance::paymentPrice(["payments_amount" => $line['unit'], "payments_quantity" => $line['quantity'], "payments_discount" => $line['discount']], new Currency($now['currency']))->getAmount();
        $quote['lines'][] = $line;
    }
    $quote['totals']['total'] = array_sum(array_column($quote['lines'], "total"));
    $save("quote", "", $quote, $quote['totals']['total']);

    $billed = invoiceBillAll(array_filter(invoiceLines($now['lines'], [], [$projectId]), fn($row) => $row['line']['group'] == "sales"));
    $total = array_sum(array_column($billed, "amount"));
    $save("invoice", "partial", ["type" => "invoice", "invoice" => ["method" => "lines", "percent" => null, "billed" => $billed, "total" => $total, "credit" => 0, "hold" => false, "basis" => ""]] + $now, $total);
}

/**
 * What to print the sample with, on top of what was asked for: every optional part, and an invoice for half of what is left, so
 * that there is some before it and some after it. Someone who can't choose what an invoice bills gets one for all that is left
 */
function sampleOptions(string $type): array
{
    global $AUTH;
    $options = SAMPLE_OPTIONS[$type] ?? [];
    if ($type == "invoice" and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")) $options += ["invoiceKind" => "percent", "invoicePercent" => "50"];
    return $options;
}

/** A sample purchase order as purchaseOrderById() gives one, with its lines as purchaseOrderLines() gives them under "lines", or null if it isn't the id of one */
function samplePurchaseOrder($id): ?array
{
    global $AUTH;
    if (!is_string($id) or !str_starts_with($id, SAMPLE_PURCHASE_ORDER_ID)) return null;
    $type = substr($id, strlen(SAMPLE_PURCHASE_ORDER_ID));
    if (!isset(PURCHASE_ORDER_TYPES[$type])) return null;
    $line = fn($description, $quantity, $unit, $rate, $more = [], $note = "Sample note") => $more + [
        "purchaseOrderLines_description" => $description, "purchaseOrderLines_quantity" => number_format($quantity, 3, ".", ""), "purchaseOrderLines_unit" => $unit, "purchaseOrderLines_rate" => sampleMoney($rate), "purchaseOrderLines_notes" => $note,
        "purchaseOrderLines_parent" => null, "purchaseOrderLines_sourceType" => null, "purchaseOrderLines_sourceId" => null, "subrows" => [["purchaseOrderLines_description" => "Sample detail under a line"]],
    ] + PURCHASE_ORDER_LINE_FIELDS;
    $times = ["purchaseOrderLines_start" => sampleDate(0, "08:00"), "purchaseOrderLines_end" => sampleDate(0, "18:00")];
    $lines = [
        "labor" => fn() => [$line("Audio engineer", 1, "hour", 45, $times + ["purchaseOrderLines_timeQuantity" => "10.000"]), $line("Stagehand", 4, "hour", 25, $times + ["purchaseOrderLines_timeQuantity" => "8.000"])],
        "subrental" => fn() => [$line("Video projector", 2, "day", 250, ["purchaseOrderLines_end" => sampleDate(2, "12:00")] + $times), $line("Projection screen", 1, "day", 90)],
        "service" => fn() => [$line("Delivery and pickup", 1, "trip", 220), $line("Equipment repair", 3, "hour", 75)],
        "goods" => fn() => [$line("Gaffer tape", 12, "roll", 12, ["purchaseOrderLines_partNumber" => "SAMPLE-100"]), $line("Batteries", 5, "box", 18, ["purchaseOrderLines_partNumber" => "SAMPLE-200"])],
    ][$type]();
    $manager = trim($AUTH->data['users_name1'] . " " . $AUTH->data['users_name2']);
    $atVenue = in_array($type, ["labor", "service"]);
    $order = [
        "purchaseOrders_id" => null, "documents_id" => null, "documents_type" => PURCHASE_ORDER_TYPES[$type]['document'], "documents_prefix" => DocumentNumbers::prefix(PURCHASE_ORDER_TYPES[$type]['document']), "documents_number" => "####", "documents_revision" => 1,
        "purchaseOrders_type" => $type, "type" => PURCHASE_ORDER_TYPES[$type], "purchaseOrders_status" => "issued", "status" => PURCHASE_ORDER_STATUSES['issued'],
        "purchaseOrders_payeeName" => "Sample Vendor", "purchaseOrders_payeeContact" => "Sample Contact", "purchaseOrders_payeeAddress" => "500 Example Road\nAnytown", "purchaseOrders_payeePhone" => "555-0105", "purchaseOrders_payeeEmail" => "vendor@example.com",
        "purchaseOrders_shipToName" => $atVenue ? "Sample Venue" : $AUTH->data['instance']['instances_name'], "purchaseOrders_shipToAddress" => $atVenue ? "300 Example Avenue\nAnytown" : ($AUTH->data['instance']['instances_address'] ?: "600 Example Street\nAnytown"),
        "purchaseOrders_orderDate" => date("Y-m-d"), "purchaseOrders_requiredDate" => substr(sampleDate(0), 0, 10), "projects_name" => "Sample project",
        "purchaseOrders_terms" => "Net 30", "purchaseOrders_vendorNotes" => "Sample notes for the vendor.", "purchaseOrders_taxRate" => "8.000", "purchaseOrders_taxAmount" => null, "purchaseOrders_shipping" => sampleMoney(40),
        "accountManagerName" => $manager, "accountManagerEmail" => $AUTH->data['users_email'], "enteredByName" => $manager, "lines" => $lines,
    ];
    return $order + ["numberPrinted" => DocumentNumbers::printed($order)];
}
