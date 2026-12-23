<?php
/**
 * Vendors, and the client one can be linked to. A linked pair is one company that the business both buys from and
 * hires to: two records, edited separately unless vendors_syncWithClient is on, when a change to a detail both have
 * (VENDOR_SHARED_FIELDS) is written to the other.
 *
 * A vendor can also be linked to the user of the business who is the same person, such as a freelancer who is on crews
 * and is paid as a vendor. vendorForUser() finds the vendor to pay for a user.
 */

//The details a vendor and a client both have: vendors_name and clients_name, and so on
const VENDOR_SHARED_FIELDS = ["name", "address", "phone", "email", "website"];
//The fields a user can set on a vendor, with their longest values (vendors_notes is a TEXT column, counted in bytes)
const VENDOR_FIELDS = ["vendors_name" => 500, "vendors_contactName" => 200, "vendors_email" => 500, "vendors_phone" => 500, "vendors_website" => 500, "vendors_address" => 500, "vendors_terms" => 200, "vendors_notes" => 65535];

/** The vendor fields in a request, checked and ready to save. Ends the request if one isn't valid. */
function vendorFieldsFromPost(): array
{
    $fields = [];
    foreach (VENDOR_FIELDS as $field => $limit) {
        if (!isset($_POST[$field])) continue;
        if (!is_string($_POST[$field])) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid vendor details"]);
        $value = trim($_POST[$field]);
        if (($field == "vendors_notes" ? strlen($value) : mb_strlen($value)) > $limit) finish(false, ["code" => "PARAM-ERROR", "message" => "One of the vendor's details is too long"]);
        $fields[$field] = $value === "" ? null : $value;
    }
    if (isset($_POST['vendors_isCarrier'])) {
        if ($_POST['vendors_isCarrier'] !== "1" and $_POST['vendors_isCarrier'] !== "0") finish(false, ["code" => "PARAM-ERROR", "message" => "Carrier has to be 1 or 0"]);
        $fields['vendors_isCarrier'] = (int) $_POST['vendors_isCarrier'];
    }
    if (array_key_exists("vendors_name", $fields) and $fields['vendors_name'] === null) finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter the vendor's name"]);
    return $fields;
}

/**
 * One of this business's vendors, or null. linkedClient is its client's ID, or null if it has none (or it's been deleted)
 *
 * @param mixed $vendorId the ID, which can be as it was sent in a request
 */
function vendorById($vendorId): ?array
{
    global $DBLIB, $AUTH;
    if (!is_scalar($vendorId) or !ctype_digit((string) $vendorId)) return null;
    $DBLIB->where("vendors.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vendors.vendors_deleted", 0);
    $DBLIB->where("vendors.vendors_id", $vendorId);
    $DBLIB->join("clients", "vendors.clients_id=clients.clients_id AND clients.clients_deleted=0 AND clients.instances_id=vendors.instances_id", "LEFT");
    return $DBLIB->getOne("vendors", ["vendors.*", "clients.clients_id AS linkedClient"]) ?: null;
}

/** One of this business's clients, or null. The ID can be as it was sent in a request, as for vendorById() */
function vendorClientById($clientId): ?array
{
    global $DBLIB, $AUTH;
    if (!is_scalar($clientId) or !ctype_digit((string) $clientId)) return null;
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("clients_deleted", 0);
    $DBLIB->where("clients_id", $clientId);
    return $DBLIB->getOne("clients", ["clients_id", "clients_name", "clients_address", "clients_phone", "clients_email", "clients_website"]) ?: null;
}

/** The vendors linked to these clients of the business, by client ID */
function vendorsOfClients(array $clientIds): array
{
    global $DBLIB, $AUTH;
    if (count($clientIds) == 0) return [];
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vendors_deleted", 0);
    $DBLIB->where("clients_id", $clientIds, "IN");
    return array_column($DBLIB->get("vendors", null, ["clients_id", "vendors_id", "vendors_name", "vendors_syncWithClient"]), null, "clients_id");
}

/** The business's clients that a vendor can be linked to: those that don't have a vendor already */
function clientsWithoutVendor(): array
{
    global $DBLIB, $AUTH;
    $DBLIB->where("clients.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("clients.clients_deleted", 0);
    $DBLIB->where("clients.clients_archived", 0);
    $DBLIB->join("vendors", "vendors.clients_id=clients.clients_id AND vendors.vendors_deleted=0", "LEFT");
    $DBLIB->where("vendors.vendors_id", null, "IS");
    $DBLIB->orderBy("clients.clients_name", "ASC");
    return $DBLIB->get("clients", null, ["clients.clients_id", "clients.clients_name"]);
}

/**
 * The vendor of the current business that a user is paid as: a row of vendors, or null if they aren't linked to one or
 * it is archived. To make a purchase order for someone on a crew, pass its vendors_id to purchaseOrderPayee() rather
 * than the user's ID, so that the address, terms and so on come from the vendor:
 *
 *   $vendor = vendorForUser($userId);
 *   $payee = purchaseOrderPayee($vendor['vendors_id'] ?? null, $vendor ? null : $userId, null);
 *
 * It doesn't check permissions.
 */
function vendorForUser($userId): ?array
{
    global $DBLIB, $AUTH;
    if (!is_scalar($userId) or !ctype_digit((string) $userId)) return null;
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vendors_deleted", 0);
    $DBLIB->where("vendors_archived", 0);
    $DBLIB->where("users_userid", $userId);
    return $DBLIB->getOne("vendors") ?: null;
}

/** The user a vendor (its row) is linked to, as users_userid and name, or null if there isn't one or they have left the business */
function vendorUser(array $vendor): ?array
{
    global $DBLIB, $AUTH, $bCMS;
    if (!$vendor['users_userid'] or !$bCMS->userIsInInstance($vendor['users_userid'], $AUTH->data['instance']['instances_id'])) return null;
    $DBLIB->where("users_userid", $vendor['users_userid']);
    $user = $DBLIB->getOne("users", ["users_userid", "users_name1", "users_name2"]);
    return ["users_userid" => $user['users_userid'], "name" => trim($user['users_name1'] . " " . $user['users_name2'])];
}

/** The shared details of one record of a pair, named as the other's columns */
function vendorSharedDetails(array $record, string $from, string $to): array
{
    $details = [];
    foreach (VENDOR_SHARED_FIELDS as $field) $details[$to . "_" . $field] = $record[$from . "_" . $field];
    return $details;
}

/** Ends the request unless the user may turn on keeping a vendor and client in sync, as it lets a change to one change the other */
function requireVendorSyncPermission(): void
{
    global $AUTH;
    if (!$AUTH->instancePermissionCheck("VENDORS:EDIT") or !$AUTH->instancePermissionCheck("CLIENTS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "Keeping a vendor and client in sync needs permission to edit both"]);
}

/**
 * What saving a vendor or client should do to its pair's sync switch: the switch's new value, or null to leave it.
 * Ends the request if it can't be changed.
 *
 * @param ?array $vendor the pair's vendor (its vendors_syncWithClient is read), or null if the record isn't linked
 * @param mixed $requested the switch as the form sent it, or null if it didn't
 */
function vendorSyncChange(?array $vendor, $requested): ?int
{
    if ($requested === null) return null;
    $requested = $requested === "1" ? 1 : 0;
    if ($requested === ($vendor ? intval($vendor['vendors_syncWithClient']) : 0)) return null;
    if (!$vendor) finish(false, ["code" => "NOT-LINKED", "message" => "Link the vendor and client before keeping them in sync"]);
    requireVendorSyncPermission();
    return $requested;
}

/**
 * After a vendor or client has been saved: changes its pair's sync switch if asked to, then, if the switch is on,
 * writes the saved record's details over the other's.
 *
 * @param string $saved "vendors" or "clients": the record that was saved, whose details win
 * @param ?int $change from vendorSyncChange()
 */
function finishVendorSync(int $vendorId, string $saved, ?int $change = null): void
{
    global $DBLIB, $AUTH, $bCMS;
    if ($change !== null) {
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("vendors_id", $vendorId);
        if (!$DBLIB->update("vendors", ["vendors_syncWithClient" => $change])) finish(false);
        $bCMS->auditLog("SYNC", "vendors", $change ? "Turned on keeping the vendor in sync with its client" : "Turned off keeping the vendor in sync with its client", $AUTH->data['users_userid'], null, null, $vendorId);
    }
    $vendor = vendorById($vendorId);
    if (!$vendor or !$vendor['vendors_syncWithClient'] or !$vendor['linkedClient']) return;
    $client = vendorClientById($vendor['linkedClient']);

    [$from, $to, $target, $targetId] = $saved == "vendors" ? [$vendor, "clients", $client, $client['clients_id']] : [$client, "vendors", $vendor, $vendorId];
    $details = vendorSharedDetails($from, $saved, $to);
    if ($details === array_intersect_key(array_replace($details, $target), $details)) return; //Already the same
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where($to . "_id", $targetId);
    if (!$DBLIB->update($to, $details)) finish(false);
    $bCMS->auditLog("EDIT", $to, "Kept in sync with the linked " . ($saved == "vendors" ? "vendor" : "client") . ": " . json_encode($details), $AUTH->data['users_userid'], null, null, $targetId);
}

/** Ends the request if the client already has a vendor. One that's been deleted no longer counts, so its link is cleared. */
function requireClientHasNoVendor(int $clientId): void
{
    global $DBLIB, $AUTH;
    $existing = vendorsOfClients([$clientId])[$clientId] ?? null;
    if ($existing) finish(false, ["code" => "ALREADY-LINKED", "message" => "This client is already linked to a vendor", "vendors_id" => $existing['vendors_id']]);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vendors_deleted", 1);
    $DBLIB->where("clients_id", $clientId);
    $DBLIB->update("vendors", ["clients_id" => null, "vendors_syncWithClient" => 0]);
}
