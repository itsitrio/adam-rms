<?php
/**
 * Bringing in the quotes, invoices and delivery notes from before documents were numbered. Those are only PDFs on their
 * projects: rows of s3files without one in documents.
 *
 *  1. A server administrator imports them for one business at a time (documentImportRun()), which gives each PDF a row in
 *     documents. Nothing is known about it but its project, its date and who made it, and the PDF isn't changed.
 *  2. The business's own users fill in the rest (documentImportSave()). Until they lock it, it counts nowhere
 *     (DocumentNumbers::isUnlocked()): not in the contract, what has been invoiced or is owed, nor any report.
 *  3. Locking one (documentImportLock()) makes it like any other document, for good. Only a server administrator can undo
 *     that (documentImportUnlock()).
 *  4. The business can delete one instead (documentImportDelete()), locked or not, such as to make it again here. Its row is
 *     kept, with documents_deleted, so that its number isn't used again and its PDF isn't imported again.
 *
 * documents_imported is when it was imported, and never changes. What a document says is never read from its PDF or guessed:
 * it is blank until somebody enters it, or copies the lines of the project as it is now.
 *
 * Importing and unlocking are for the business they are given, not the current one. The rest is for the current business.
 * Money is in minor units of its currency.
 */

//s3files_meta_type of the PDFs, and which type of document each is
const DOCUMENT_IMPORT_FILES = [21 => "quote", 20 => "invoice", 22 => "deliveryNote"];
const DOCUMENT_IMPORT_NUMBERING = ["next" => "Numbered after whatever exists", "none" => "No number"];
//What an imported document can be until it is locked. An invoice's other states follow from its payments, as ever
const DOCUMENT_IMPORT_STATUSES = ["quote" => ["sent", "accepted", "declined"], "invoice" => ["draft", "sent", "void"], "deliveryNote" => []];

/** Whether the user can edit and lock imported documents of this type: as for making one, and for quotes and invoices seeing and changing what clients are charged. A quote's status is part of it, so that also needs what accepting one does. $finance is whether the project's type has finance on */
function documentImportMayEdit(string $type, bool $finance): bool
{
    global $AUTH;
    if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW")) return false;
    if ($type == "quote" and (!$AUTH->instancePermissionCheck("PROJECTS:QUOTES:VIEW") or !$AUTH->instancePermissionCheck("PROJECTS:QUOTES:ACCEPT"))) return false;
    return $type == "deliveryNote" or ($finance and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:VIEW") and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE"));
}

/** Whether the user can delete imported documents of this type: as for voiding an invoice, and for quotes and invoices seeing what clients are charged, and for quotes seeing quotes. $finance as above */
function documentImportMayDelete(string $type, bool $finance): bool
{
    global $AUTH;
    if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:DELETE")) return false;
    if ($type == "quote" and !$AUTH->instancePermissionCheck("PROJECTS:QUOTES:VIEW")) return false;
    return $type == "deliveryNote" or ($finance and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:VIEW"));
}

/* THE IMPORT, FOR SERVER ADMINISTRATORS */

/** The business with this ID, or null if there is none or it has been deleted */
function documentImportBusiness($id): ?array
{
    global $DBLIB;
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    $DBLIB->where("instances_id", $id);
    $DBLIB->where("instances_deleted", 0);
    return $DBLIB->getOne("instances", ["instances_id", "instances_name", "instances_config_documents"]) ?: null;
}

/**
 * The PDFs of a business that can be imported, oldest first: those that still exist, are of a project that does too, and
 * have never been given a row in documents, even one that has been deleted since. When a document is generated again as the same revision, its row has the new
 * PDF and the one before is left without. Those aren't documents of their own: they are only counted, as "copies".
 *
 * @return array ["files" => [s3files_id, users_userid, date, projects_id, type], "copies" => int]
 */
function documentImportFiles(int $instanceId): array
{
    global $DBLIB;
    $numbers = [];
    foreach ($DBLIB->rawQuery("SELECT documents_type, projects_id, documents_prefix, documents_number, documents_revision, documents_created FROM documents WHERE instances_id = ? AND projects_id IS NOT NULL AND documents_number IS NOT NULL AND documents_imported IS NULL", [$instanceId]) ?: [] as $row) {
        $numbers[$row['documents_type']][$row['projects_id']][DocumentNumbers::printed($row)] = true;
    }
    $files = [];
    $copies = 0;
    foreach ($DBLIB->rawQuery(
        "SELECT s3files.s3files_id, s3files_name, s3files_meta_type, s3files_meta_uploaded, s3files.users_userid, projects.projects_id
        FROM s3files JOIN projects ON projects.projects_id = s3files.s3files_meta_subType AND projects.instances_id = s3files.instances_id AND projects.projects_deleted = 0
        WHERE s3files.instances_id = ? AND s3files_meta_type IN (" . implode(",", array_keys(DOCUMENT_IMPORT_FILES)) . ") AND s3files_meta_physicallyStored = 1 AND s3files_meta_deleteOn IS NULL
            AND NOT EXISTS (SELECT 1 FROM documents WHERE documents.s3files_id = s3files.s3files_id)
        ORDER BY s3files_meta_uploaded ASC, s3files.s3files_id ASC",
        [$instanceId]
    ) ?: [] as $file) {
        $type = DOCUMENT_IMPORT_FILES[$file['s3files_meta_type']];
        //uploadProjectInvoice.php names a PDF after its number: "Q-1042 R2 - v3"
        if (preg_match('/^(.+) - v[^-]*$/', (string) $file['s3files_name'], $match) and isset($numbers[$type][$file['projects_id']][$match[1]])) $copies++;
        else $files[] = ["s3files_id" => (int) $file['s3files_id'], "users_userid" => $file['users_userid'], "date" => $file['s3files_meta_uploaded'], "projects_id" => (int) $file['projects_id'], "type" => $type];
    }
    return ["files" => $files, "copies" => $copies];
}

/** What importing a business's documents would do, and what it has already: [types => [type => [count, from, to]], total, copies, deleted, numbered, locked, unlocked] */
function documentImportPreview(int $instanceId): array
{
    global $DBLIB;
    $found = documentImportFiles($instanceId);
    $types = array_fill_keys(DOCUMENT_IMPORT_FILES, ["count" => 0, "from" => null, "to" => null]);
    foreach ($found['files'] as $file) $types[$file['type']] = ["count" => $types[$file['type']]['count'] + 1, "from" => $types[$file['type']]['from'] ?? $file['date'], "to" => $file['date']];
    $has = $DBLIB->rawQueryOne(
        "SELECT COUNT(documents_number) AS numbered, COUNT(IF(documents_imported IS NOT NULL AND documents_locked IS NOT NULL, 1, NULL)) AS locked, COUNT(IF(documents_imported IS NOT NULL AND documents_locked IS NULL, 1, NULL)) AS unlocked
        FROM documents WHERE instances_id = ? AND documents_reserved = 0 AND documents_deleted = 0",
        [$instanceId]
    );
    $deleted = $DBLIB->rawQueryOne("SELECT COUNT(*) AS deleted FROM documents WHERE instances_id = ? AND documents_imported IS NOT NULL AND documents_deleted = 1", [$instanceId]);
    return ["types" => $types, "total" => count($found['files']), "copies" => $found['copies']] + array_map("intval", $has + $deleted);
}

/**
 * Gives every PDF of documentImportFiles() a row in documents. Running it again only imports those that weren't there before.
 *
 * @param array $instance From documentImportBusiness()
 * @param string $numbering "next" for the business's next numbers, oldest first, or "none"
 * @return array How many of each type were imported
 */
function documentImportRun(array $instance, string $numbering): array
{
    global $DBLIB, $AUTH, $bCMS;
    $instanceId = (int) $instance['instances_id'];
    $settings = documentSettingsStored($instance);
    $counts = array_fill_keys(DOCUMENT_IMPORT_FILES, 0);
    $now = date("Y-m-d H:i:s");
    $DBLIB->startTransaction();
    try {
        DocumentNumbers::hold($instanceId); //Another import at the same moment waits here, and then finds nothing left
        $files = documentImportFiles($instanceId)['files'];
        $number = ($numbering === "next" and $files) ? DocumentNumbers::next($instanceId, count($files)) : null;
        foreach ($files as $file) {
            if (!$DBLIB->insert("documents", [
                "instances_id" => $instanceId, "documents_type" => $file['type'], "documents_prefix" => DocumentNumbers::prefix($file['type'], $settings), "documents_number" => $number === null ? null : $number++,
                "documents_revision" => 1, "projects_id" => $file['projects_id'], "s3files_id" => $file['s3files_id'], "users_userid" => $file['users_userid'], "documents_created" => $file['date'], "documents_reserved" => 0, "documents_imported" => $now,
            ])) throw new Exception("Could not import a document: " . $DBLIB->getLastError());
            $counts[$file['type']]++;
        }
        $bCMS->auditLog("IMPORT-DOCUMENTS", "instances", "Imported old documents of " . $instance['instances_name'] . " (business " . $instanceId . "), " . ($numbering === "next" ? "numbered after whatever exists" : "without numbers") . ". Quotes: " . $counts['quote'] . ", invoices: " . $counts['invoice'] . ", delivery notes: " . $counts['deliveryNote'], $AUTH->data['users_userid'], null, null, $instanceId);
        $DBLIB->commit();
    } catch (Throwable $e) {
        $DBLIB->rollback();
        throw $e;
    }
    return $counts;
}

/** Why nothing can be taken away from under a quote: the change order that was accepted on top of it, or null if there is none */
function documentImportAcceptedOn(int $instanceId, int $documentId): ?string
{
    global $DBLIB;
    $on = $DBLIB->rawQueryOne("SELECT * FROM documents WHERE documents_basedOn = ? AND instances_id = ? AND documents_status = 'accepted' AND documents_deleted = 0", [$documentId, $instanceId]);
    return $on ? DocumentNumbers::printed($on) . " was accepted on top of this. Its acceptance has to be taken back first" : null;
}

/**
 * Lets an imported document be edited again, so that it counts nowhere until it is locked once more
 *
 * @return string|null What is wrong, or null if it was unlocked
 */
function documentImportUnlock(int $instanceId, $documentId): ?string
{
    global $DBLIB, $AUTH, $bCMS;
    if (!is_scalar($documentId) or !ctype_digit((string) $documentId)) return "Document not found";
    $DBLIB->startTransaction();
    try {
        DocumentNumbers::hold($instanceId);
        $document = $DBLIB->rawQueryOne("SELECT * FROM documents WHERE documents_id = ? AND instances_id = ? AND documents_imported IS NOT NULL AND documents_locked IS NOT NULL AND documents_deleted = 0 FOR UPDATE", [$documentId, $instanceId]);
        $error = $document ? null : "Document not found";
        if ($document) $error = documentImportAcceptedOn($instanceId, (int) $documentId);
        if ($error) {
            $DBLIB->rollback();
            return $error;
        }
        //What it was worked out to bill when it was locked is worked out again next time
        $snapshot = json_decode((string) $document['documents_snapshot'], true);
        if (isset($snapshot['invoice'])) {
            unset($snapshot['invoice']);
            if ($snapshot['source'] === "lock") $snapshot = null;
        }
        $DBLIB->where("documents_id", $documentId);
        if (!$DBLIB->update("documents", ["documents_locked" => null, "documents_lockedUser" => null] + documentImportSnapshotColumns($snapshot))) throw new Exception("Could not unlock the document");
        $bCMS->auditLog("DOCUMENT-STATUS", "projects", "Unlocked " . DocumentNumbers::printed($document) . ", which was imported, so it can be edited and isn't counted", $AUTH->data['users_userid'], null, $document['projects_id'], $documentId);
        $DBLIB->commit();
    } catch (Throwable $e) {
        $DBLIB->rollback();
        throw $e;
    }
    return null;
}

/* EDITING AND LOCKING, FOR THE BUSINESS'S USERS */

/** One of the business's imported documents, whose project isn't deleted, with the project's name and "finance" (whether its type has it on), or null */
function documentImportById($id): ?array
{
    global $DBLIB, $AUTH;
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    $document = $DBLIB->rawQueryOne(
        "SELECT documents.*, projects_name, COALESCE(projectsTypes_config_finance, 0) = 1 AS finance FROM documents
            JOIN projects ON projects.projects_id = documents.projects_id AND projects.instances_id = documents.instances_id AND projects_deleted = 0
            LEFT JOIN projectsTypes ON projectsTypes.projectsTypes_id = projects.projectsTypes_id
        WHERE documents_id = ? AND documents.instances_id = ? AND documents_imported IS NOT NULL AND documents_deleted = 0",
        [$id, $AUTH->data['instance']['instances_id']]
    );
    return $document ? ["finance" => $document['finance'] == 1] + $document : null;
}

/** A project's delivery notes that were imported, by their PDF's s3files_id: the row of documents, with "printed". The Documents tab lists delivery notes by their PDFs */
function documentImportNotes(int $projectId): array
{
    global $DBLIB, $AUTH;
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("documents_type", "deliveryNote");
    $DBLIB->where("documents_imported", null, "IS NOT");
    $DBLIB->where("s3files_id", null, "IS NOT");
    $DBLIB->where("documents_deleted", 0);
    return array_column(array_map(fn($note) => $note + ["printed" => DocumentNumbers::printed($note)], $DBLIB->get("documents") ?: []), null, "s3files_id");
}

/** The columns that keep a snapshot, or null for none */
function documentImportSnapshotColumns(?array $snapshot): array
{
    return ["documents_snapshot" => $snapshot === null ? null : json_encode($snapshot, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE), "documents_searchText" => $snapshot === null ? null : documentSnapshotSearchText($snapshot)];
}

/** What tells whether the project's lines are still those the user was shown, given projectSnapshotNow() */
function documentImportHash(array $now): string
{
    return md5(json_encode([$now['subProjects'], $now['lines'], $now['totals']['total']]));
}

/**
 * A project's stored quotes for putting imported ones together as revisions of the same quote:
 * [documents_id => [..., "key" => the same for the revisions of one, "open" => whether all of those can be put with others]].
 * They can't once one of them is locked, or a revision has been made here.
 */
function documentImportQuotes(int $projectId): array
{
    global $DBLIB, $AUTH;
    $rows = array_column($DBLIB->rawQuery(
        "SELECT documents_id, documents_type, documents_prefix, documents_number, documents_revision, documents_importGroup, documents_created, documents_imported, documents_locked, documents_total FROM documents
        WHERE instances_id = ? AND projects_id = ? AND documents_type = 'quote' AND documents_deleted = 0 ORDER BY documents_created, documents_id",
        [$AUTH->data['instance']['instances_id'], $projectId]
    ) ?: [], null, "documents_id");
    $fixed = [];
    foreach ($rows as $id => $row) {
        $rows[$id]['key'] = DocumentNumbers::key($row);
        if (!DocumentNumbers::isUnlocked($row)) $fixed[$rows[$id]['key']] = true;
    }
    return array_map(fn($row) => $row + ["open" => !isset($fixed[$row['key']])], $rows);
}

/**
 * Makes these the revisions of one quote, by date. They share the number of the one that is being edited. If it has none
 * they share the lowest of the others', or if none of them has one, a documents_importGroup. Quotes that were with them
 * and aren't any more stay together, with a new number if theirs was taken. Only in a transaction that holds the business's row.
 *
 * @param int $id The quote being edited
 * @param array $with The others' documents_id
 * @return string|null What is wrong, or null
 */
function documentImportGroup(int $projectId, int $id, array $with): ?string
{
    global $DBLIB, $AUTH;
    $quotes = documentImportQuotes($projectId);
    $old = array_filter($quotes, fn($quote) => $quote['key'] === $quotes[$id]['key']);
    $new = array_fill_keys([$id, ...$with], true);
    if (!$quotes[$id]['open']) return array_diff_key($new, $old) || array_diff_key($old, $new) ? "Another revision of this quote is locked, so which quotes go together can't be changed" : null;
    foreach ($with as $other) if (!($quotes[$other]['open'] ?? false)) return "One of the quotes you chose can't be put with this one";
    $new = array_intersect_key($quotes, $new);
    $numbers = array_filter(array_column($new, "documents_number"), fn($number) => $number !== null);
    $number = $quotes[$id]['documents_number'] ?? ($numbers ? min($numbers) : null);
    $groups = [["quotes" => $new, "number" => $number]];
    foreach (array_unique(array_column($new, "key")) as $key) {
        $left = array_diff_key(array_filter($quotes, fn($quote) => $quote['key'] === $key), $new);
        if (!$left) continue;
        $was = reset($left)['documents_number'];
        $groups[] = ["quotes" => $left, "number" => ($was !== null and $was == $number) ? DocumentNumbers::next((int) $AUTH->data['instance']['instances_id']) : $was];
    }
    $rows = [];
    foreach ($groups as $group) {
        $revision = 0;
        $deleted = $group['number'] === null ? [] : array_column($DBLIB->rawQuery("SELECT documents_revision FROM documents WHERE instances_id = ? AND documents_type = 'quote' AND documents_number = ? AND documents_deleted = 1", [$AUTH->data['instance']['instances_id'], $group['number']]) ?: [], "documents_revision");
        foreach ($group['quotes'] as $quote) {
            do $revision++; while (in_array($revision, $deleted)); //One that was deleted keeps its number and revision
            $rows[$quote['documents_id']] = [
                "documents_number" => $group['number'], "documents_revision" => $revision, "documents_importGroup" => ($group['number'] === null and count($group['quotes']) > 1) ? min(array_keys($group['quotes'])) : null,
            ];
        }
    }
    $changed = array_filter($rows, fn($row, $quote) => $row != array_intersect_key($quotes[$quote], $row), ARRAY_FILTER_USE_BOTH);
    if (!$changed) return null;
    //No two can have the same number and revision even for a moment, so they have none first
    $DBLIB->where("documents_id", array_keys($changed), "IN");
    if (!$DBLIB->update("documents", ["documents_number" => null])) throw new Exception("Could not put the quotes together");
    foreach ($changed as $quote => $row) {
        $DBLIB->where("documents_id", $quote);
        if (!$DBLIB->update("documents", $row)) throw new Exception("Could not put the quotes together");
    }
    return null;
}

/** Everything the editor shows of a document from documentImportById(). Amounts are as they are typed, and "" for what isn't known */
function documentImportForEditor(array $document): array
{
    global $AUTH, $DBLIB, $bCMS;
    $type = $document['documents_type'];
    $isInvoice = $type == "invoice";
    $formatter = new Money\Formatter\DecimalMoneyFormatter(new Money\Currencies\ISOCurrencies());
    $typed = fn($amount) => $amount === null ? "" : $formatter->format(new Money\Money($amount, new Money\Currency($AUTH->data['instance']['instances_config_currency'])));
    $snapshot = documentSnapshotLoad((int) $document['documents_id']);
    $quotes = $type == "quote" ? documentImportQuotes((int) $document['projects_id']) : [];
    $key = $quotes[$document['documents_id']]['key'] ?? null;
    $names = [];
    if ($quotes) foreach ($DBLIB->rawQuery("SELECT documents_id, s3files_name FROM documents JOIN s3files USING (s3files_id) WHERE documents.instances_id = ? AND documents_id IN (" . implode(",", array_keys($quotes)) . ")", [$AUTH->data['instance']['instances_id']]) ?: [] as $row) $names[$row['documents_id']] = $row['s3files_name'];
    $DBLIB->where("projects_parent_project_id", $document['projects_id']);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_deleted", 0);
    $hasSubProjects = $DBLIB->getValue("projects", "projects_id") !== null;
    return [
        "documents_id" => (int) $document['documents_id'], "type" => $type, "printed" => DocumentNumbers::printed($document), "project" => $document['projects_name'], "file" => $document['s3files_id'] ? ($bCMS->s3URL($document['s3files_id']) ?: null) : null,
        "date" => substr($document['documents_created'], 0, 10), "total" => $typed($isInvoice ? $document['documents_statedTotal'] : $document['documents_total']),
        "status" => (string) $document['documents_status'], "statuses" => array_map(fn($status) => ["key" => $status, "name" => ($isInvoice ? INVOICE_STATUSES : CHANGE_ORDER_STATUSES)[$status]['name']], DOCUMENT_IMPORT_STATUSES[$type]),
        "acceptedDate" => (string) $document['documents_acceptedDate'], "acceptedName" => (string) $document['documents_acceptedName'], "acceptedNote" => (string) $document['documents_acceptedNote'],
        "kind" => (string) $document['documents_kind'], "billed" => $typed($document['documents_total']), "due" => (string) $document['documents_dueDate'], "voidReason" => (string) $document['documents_voidReason'],
        "mayVoid" => $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:DELETE"),
        "lines" => $snapshot ? documentImportLines($snapshot) : null, "hasSubProjects" => $hasSubProjects,
        "revisionsFixed" => $key !== null and !$quotes[$document['documents_id']]['open'],
        "revisions" => array_values(array_map(
            fn($quote) => ["documents_id" => $quote['documents_id'], "name" => DocumentNumbers::printed($quote) . ($quote['documents_number'] === null ? "" : ", " . regionDate($quote['documents_created'])) . (isset($names[$quote['documents_id']]) ? " (" . $names[$quote['documents_id']] . ")" : ""), "with" => $quote['key'] === $key],
            array_filter($quotes, fn($quote) => $quote['documents_id'] != $document['documents_id'] and ($quote['open'] or $quote['key'] === $key))
        )),
    ];
}

/** A snapshot's lines as the editor lists them, for the user to check: ["total", "totalFormatted", "rows" => [description, quantity, total]] */
function documentImportLines(array $snapshot): array
{
    $names = count($snapshot['projects']) > 1 ? array_column($snapshot['projects'], "name", "id") : [];
    $rows = [];
    foreach ($snapshot['lines'] as $line) {
        $same = json_encode([$line['project'], $line['group'], $line['item'], $line['description'], $line['unit'], $line['discount']]);
        $rows[$same] ??= ["description" => $line['description'], "project" => $names[$line['project']] ?? "", "quantity" => 0, "total" => 0];
        $rows[$same]['quantity'] += $line['quantity'];
        $rows[$same]['total'] += $line['total'];
    }
    return ["total" => $snapshot['totals']['total'], "totalFormatted" => invoiceMoney($snapshot['totals']['total']), "rows" => array_map(fn($row) => ["total" => invoiceMoney($row['total'])] + $row, array_values($rows))];
}

/** Runs a change to an imported document that isn't locked, holding what it depends on. $change is given the document as it is now, and returns what is wrong or null */
function documentImportChange(array $document, callable $change): ?string
{
    global $DBLIB, $AUTH;
    $DBLIB->startTransaction();
    try {
        //The business first, as taking a number does, so that two of these can't wait for each other
        DocumentNumbers::hold((int) $AUTH->data['instance']['instances_id']);
        invoiceLock([$document['projects_id']]);
        $current = documentImportById($document['documents_id']);
        $error = !$current ? "Document not found" : (!DocumentNumbers::isUnlocked($current) ? DocumentNumbers::printed($current) . " is locked, so it can't be changed" : $change($current));
        if ($error !== null) {
            $DBLIB->rollback();
            return $error;
        }
        $DBLIB->commit();
    } catch (Throwable $e) {
        $DBLIB->rollback();
        throw $e;
    }
    return null;
}

/**
 * Saves what somebody entered about an imported document. Anything can be left blank until it is locked.
 *
 * @param array $document From documentImportById()
 * @param array $input date, total, status, acceptedDate, acceptedName and acceptedNote (accepted), voidReason (void), kind, billed
 *   and due (invoices), revisions (quotes: the documents_id of the others that go with it, separated by commas; left as they are if
 *   it isn't given), lines ("project" to copy the project's as they are now, with their hash, or "none" for none; left as they are otherwise)
 * @param array|null $now projectSnapshotNow(), if lines is "project"
 * @return string|null What is wrong, or null if it was saved
 */
function documentImportSave(array $document, array $input, ?array $now = null): ?string
{
    global $AUTH;
    $type = $document['documents_type'];
    $given = fn($name) => is_string($input[$name] ?? null) ? trim($input[$name]) : "";
    $isDate = function ($value) {
        $date = DateTime::createFromFormat("!Y-m-d", $value);
        return $date and $date->format("Y-m-d") === $value and $date->format("Y") > 1900;
    };
    if (!$isDate($given("date"))) return "Enter the date it was made";
    if ($given("date") > date("Y-m-d")) return "It can't have been made in the future";
    $update = $given("date") === substr($document['documents_created'], 0, 10) ? [] : ["documents_created" => $given("date") . substr($document['documents_created'], 10)];

    if ($type != "deliveryNote") {
        $currency = $AUTH->data['instance']['instances_config_currency'];
        $amounts = [];
        foreach (["total" => "total", "billed" => "amount billed"] as $name => $label) {
            $amounts[$name] = moneyInputParse($given($name), $currency);
            if ($amounts[$name] === false or strlen((string) $amounts[$name]) > 15) return "Enter the " . $label . " as an amount, like 250.00";
            if ($amounts[$name] !== null) $amounts[$name] = (int) $amounts[$name];
        }
        $snapshot = documentSnapshotLoad((int) $document['documents_id']);
        if ($given("lines") === "none") $snapshot = null;
        elseif ($given("lines") === "project") {
            if (!$now or !hash_equals(documentImportHash($now), $given("hash"))) return "The project has changed since you copied its lines. Copy them again";
            $snapshot = ["source" => "project"] + $now;
        }
        if ($snapshot) {
            $snapshot['date'] = $given("date");
            $amounts['total'] = (int) $snapshot['totals']['total']; //They always add up to the total
        }
        $update += documentImportSnapshotColumns($snapshot);

        $status = $given("status");
        if ($status !== "" and !in_array($status, DOCUMENT_IMPORT_STATUSES[$type], true)) return "Status not recognized";
        $update += ["documents_status" => $status === "" ? null : $status];
        if ($type == "quote") {
            $accepted = array_fill_keys(["documents_acceptedDate", "documents_acceptedName", "documents_acceptedNote", "documents_acceptedRecorded", "documents_acceptedUser"], null);
            if ($status === "accepted") {
                $columns = contractAcceptance(["date" => $given("acceptedDate"), "name" => $given("acceptedName"), "note" => $given("acceptedNote")]);
                if (is_string($columns)) return $columns;
                //The quote accepted last is the one in force: this was accepted then, not now
                $accepted = ["documents_acceptedRecorded" => $given("acceptedDate") . " 00:00:00"] + $columns + $accepted;
            }
            $update = ["documents_total" => $amounts['total']] + $update + $accepted;
        } else {
            $kind = $given("kind");
            if ($kind !== "" and !isset(INVOICE_KINDS[$kind])) return "Choose what kind of invoice it is";
            if ($given("due") !== "" and !$isDate($given("due"))) return "Enter the date it is due";
            if ($kind === "full") $amounts['billed'] = $amounts['total'];
            if ($amounts['billed'] !== null and $amounts['total'] !== null and $amounts['billed'] > $amounts['total']) return "It can't have billed more than its total";
            $void = array_fill_keys(["documents_voided", "documents_voidReason", "documents_voidUser"], null);
            if ($status === "void") {
                if ($document['documents_status'] !== "void" and !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:DELETE")) return "You need permission to delete project payments to mark an invoice as void";
                if ($given("voidReason") === "" or mb_strlen($given("voidReason")) > 1000) return "Enter why it is void, in up to 1000 characters";
                $void = ["documents_voided" => $document['documents_voided'] ?? date("Y-m-d H:i:s"), "documents_voidReason" => $given("voidReason"), "documents_voidUser" => $document['documents_voidUser'] ?? $AUTH->data['users_userid']];
            }
            $update += ["documents_total" => $amounts['billed'], "documents_statedTotal" => $amounts['total'], "documents_kind" => $kind === "" ? null : $kind, "documents_dueDate" => $given("due") === "" ? null : $given("due")] + $void;
        }
    }

    return documentImportChange($document, function ($current) use ($update, $input, $type, $given) {
        global $DBLIB, $AUTH, $bCMS;
        $id = (int) $current['documents_id'];
        if ($update) {
            $DBLIB->where("documents_id", $id);
            if (!$DBLIB->update("documents", $update)) throw new Exception("Could not save the document");
        }
        if ($type == "quote") {
            $quotes = documentImportQuotes((int) $current['projects_id']);
            $with = isset($input['revisions']) ? array_filter(explode(",", $given("revisions")), fn($other) => $other !== "") : array_keys(array_filter($quotes, fn($quote) => $quote['key'] === $quotes[$id]['key']));
            $with = array_values(array_diff(array_unique(array_map("intval", $with)), [$id]));
            $error = documentImportGroup((int) $current['projects_id'], $id, $with);
            if ($error !== null) return $error;
        }
        $bCMS->auditLog("DOCUMENT-STATUS", "projects", "Edited " . DocumentNumbers::printed(documentImportById($id)) . ", which was imported", $AUTH->data['users_userid'], null, $current['projects_id'], $id);
        return null;
    });
}

/**
 * Confirms what an imported document says, so that it counts as one made here does and can't be edited.
 *
 * An invoice has to say how much of each line it billed for the invoices after it to bill what is left. Only the amount is
 * known, so it is spread over the lines that were copied from the project, or if none were, over what isn't invoiced yet of
 * the project's lines as they are now. Anything more than that is a line of its own, which later invoices take off.
 *
 * @param array $document From documentImportById()
 * @param array|null $now projectSnapshotNow() without sub-projects, for an invoice without lines
 * @return string|null What is wrong, or null if it was locked
 */
function documentImportLock(array $document, ?array $now): ?string
{
    return documentImportChange($document, function ($current) use ($now) {
        global $DBLIB, $AUTH, $bCMS;
        $type = $current['documents_type'];
        $missing = [];
        if ($type == "quote") $missing = ["total" => $current['documents_total'], "status" => $current['documents_status']];
        if ($type == "invoice") $missing = ["total" => $current['documents_statedTotal'], "kind" => $current['documents_kind'], "amount billed" => $current['documents_total'], "status" => $current['documents_status']];
        $missing = array_keys(array_filter($missing, fn($value) => $value === null));
        if ($missing) return "Edit " . DocumentNumbers::printed($current) . " and enter its " . implode(", ", $missing) . " first";
        $update = [];
        if ($type == "invoice") {
            $snapshot = documentSnapshotLoad((int) $current['documents_id']);
            if (!$snapshot and !$now) return "This was changed by someone else. Try again";
            $snapshot ??= ["source" => "lock", "date" => substr($current['documents_created'], 0, 10)] + $now;
            $scope = array_map("intval", array_column($snapshot['projects'], "id"));
            invoiceLock($scope);
            $amount = (int) $current['documents_total'];
            $billed = [];
            if ($current['documents_kind'] != "deposit") {
                $rows = invoiceLines($snapshot['lines'], invoicesBilled(invoicesOf($scope)), $scope);
                $spread = min($amount, array_sum(array_column($rows, "remaining")));
                if ($spread > 0) $billed = invoiceBillSpread($rows, $spread);
                $rest = $amount - array_sum(array_column($billed, "amount"));
                if ($rest !== 0) {
                    $line = ["key" => "import:" . $current['documents_id'], "group" => "notes", "project" => (int) $current['projects_id'], "item" => null, "description" => "Other items on " . DocumentNumbers::printed($current), "quantity" => 1, "unit" => $rest, "discount" => 0, "total" => $rest, "hidden" => false, "estimate" => false];
                    $billed[] = ["key" => $line['key'], "amount" => $rest, "quantity" => null, "invoiced" => 0, "rest" => 0, "adjustment" => false, "line" => $line];
                }
            }
            $snapshot['invoice'] = ["method" => ["full" => "full", "final" => "final", "deposit" => "deposit"][$current['documents_kind']] ?? "amount", "percent" => null, "billed" => $billed, "total" => $amount, "credit" => 0, "hold" => false, "basis" => ""];
            $update = ["documents_credit" => 0, "documents_creditHeld" => 0, "documents_billsProjects" => implode(",", $scope)] + documentImportSnapshotColumns($snapshot);
        }
        $DBLIB->where("documents_id", $current['documents_id']);
        if (!$DBLIB->update("documents", ["documents_locked" => date("Y-m-d H:i:s"), "documents_lockedUser" => $AUTH->data['users_userid']] + $update)) throw new Exception("Could not lock the document");
        $bCMS->auditLog("DOCUMENT-STATUS", "projects", "Confirmed and locked " . DocumentNumbers::printed($current) . ", which was imported" . ($current['documents_total'] === null ? "" : ", at " . invoiceMoney((int) $current['documents_total'])), $AUTH->data['users_userid'], null, $current['projects_id'], $current['documents_id']);
        return null;
    });
}

/**
 * Deletes an imported document, locked or not, so that it is listed and counts nowhere, and what an invoice billed can be invoiced
 * again. Its PDF stays on the project. Its row is kept, so its number isn't used again and importing again leaves the PDF alone.
 *
 * @param array $document From documentImportById()
 * @return string|null What is wrong, or null if it was deleted
 */
function documentImportDelete(array $document): ?string
{
    global $DBLIB, $AUTH, $bCMS;
    $instanceId = (int) $AUTH->data['instance']['instances_id'];
    $DBLIB->startTransaction();
    try {
        DocumentNumbers::hold($instanceId);
        invoiceLock(array_filter([$document['projects_id'], ...explode(",", (string) $document['documents_billsProjects'])]));
        $current = documentImportById($document['documents_id']);
        $error = $current ? documentImportAcceptedOn($instanceId, (int) $current['documents_id']) : "Document not found";
        if ($error === null and $DBLIB->rawQueryOne("SELECT payments_id FROM payments WHERE documents_id = ? AND payments_deleted = 0 LIMIT 1", [$current['documents_id']])) $error = "Payments have been recorded for " . DocumentNumbers::printed($current) . ". Move them to another invoice or to the project as a whole, or delete them, on the project's Finance tab first";
        if ($error !== null) {
            $DBLIB->rollback();
            return $error;
        }
        $DBLIB->where("documents_id", $current['documents_id']);
        $DBLIB->where("instances_id", $instanceId);
        if (!$DBLIB->update("documents", ["documents_deleted" => 1])) throw new Exception("Could not delete the document");
        $bCMS->auditLog("DOCUMENT-STATUS", "projects", "Deleted " . DocumentNumbers::printed($current) . ", which was imported" . (DocumentNumbers::isUnlocked($current) ? " and wasn't locked" : " and locked") . ($current['documents_total'] === null ? "" : ", at " . invoiceMoney((int) $current['documents_total'])) . ". Its PDF is still on the project", $AUTH->data['users_userid'], null, $current['projects_id'], $current['documents_id']);
        $DBLIB->commit();
    } catch (Throwable $e) {
        $DBLIB->rollback();
        throw $e;
    }
    return null;
}
