<?php

/**
 * The numbers of a business's documents. Each business has one running counter, shared by every type of document, and
 * each numbered document is a row in the documents table. A document made again for the same project keeps its number
 * and takes the next revision. It is printed as prefix + number, then the revision once there is more than one:
 * Q-1042, Q-1042 R2. The prefix for each type is in the business's document settings.
 *
 * Making a PDF needs its number before the PDF exists, so it's done in two steps: take() reserves the number, then
 * store() confirms it once the document is safely kept. A reservation that is never confirmed is used again next time.
 *
 * Everything here is for the current business, except next().
 *
 * PDFs from before documents were numbered can be imported (documentImport.php). They have documents_imported, may have no
 * number, and count nowhere until they are locked: see isUnlocked().
 */
class DocumentNumbers
{
    /** Someone else's reservation is left alone for this long, as they may still be making their document */
    private const RESERVATION_MINUTES = 15;

    /**
     * Takes the number for a document that is about to be made.
     *
     * @param string $type "quote", "invoice", "deliveryNote" or any later type (up to 50 characters)
     * @param int|null $projectId A project of this business - check that first - or null for a document of its own
     * @param bool $newNumber Give it a number of its own, even if the project already has a document of this type
     * @param bool|int $revise For a project's document: true to make a revision of its newest number, an int to make one of
     *                         that number, or false for a new number (which uses an unconfirmed new one again, unlike $newNumber)
     * @return array The row of the documents table: documents_id, documents_prefix, documents_number, documents_revision...
     */
    public static function take($type, $projectId = null, $newNumber = false, $revise = true)
    {
        global $DBLIB, $AUTH;
        $instanceId = $AUTH->data['instance']['instances_id'];
        $document = [
            "instances_id" => $instanceId, "documents_type" => $type, "documents_prefix" => self::prefix($type), "documents_revision" => 1, "projects_id" => $projectId,
            "users_userid" => $AUTH->data['users_userid'], "documents_created" => date("Y-m-d H:i:s"), "documents_reserved" => 1,
        ];
        $DBLIB->startTransaction();
        try {
            //Holding the business's row makes requests at the same moment wait their turn, for the counter and the revisions
            self::hold($instanceId);
            $last = ($projectId !== null and !$newNumber) ? self::latest($type, $projectId, $revise) : null;
            if ($last and self::reusable($last)) {
                $DBLIB->where("documents_id", $last['documents_id']);
                if (!$DBLIB->update("documents", array_intersect_key($document, array_flip(["documents_prefix", "users_userid", "documents_created"])))) throw new Exception("Could not reserve the document's number");
                $document = array_merge($last, $document, ["documents_revision" => $last['documents_revision']]);
            } else {
                if ($last) {
                    $document['documents_number'] = $last['documents_number'];
                    $document['documents_revision'] = self::nextRevision($last);
                } else {
                    $document['documents_number'] = self::next($instanceId);
                }
                $document['documents_id'] = $DBLIB->insert("documents", $document);
                if (!$document['documents_id']) throw new Exception("Could not reserve the document's number");
            }
            $DBLIB->commit();
        } catch (Throwable $e) {
            $DBLIB->rollback();
            throw $e;
        }
        return $document;
    }

    /** Holds a business's row until the transaction ends, so that only one request at a time numbers its documents. Returns the last number taken */
    public static function hold(int $instanceId): int
    {
        global $DBLIB;
        $counter = $DBLIB->rawQueryOne("SELECT instances_documentCounter FROM instances WHERE instances_id = ? FOR UPDATE", [$instanceId]);
        if (!$counter) throw new Exception("Business not found");
        return (int) $counter['instances_documentCounter'];
    }

    /** Takes a business's next number, or the first of the next $count. Only in a transaction, which holds its counter until it ends */
    public static function next(int $instanceId, int $count = 1): int
    {
        global $DBLIB;
        $number = self::hold($instanceId) + 1;
        $DBLIB->where("instances_id", $instanceId);
        if (!$DBLIB->update("instances", ["instances_documentCounter" => $number + $count - 1])) throw new Exception("Could not count the document's number");
        return $number;
    }

    /**
     * Confirms a number that take() reserved, now its document is being kept. Only the first request to confirm one
     * succeeds, so two PDFs can't share a number and revision.
     *
     * @param int $documentId From take()
     * @param string $type The type and project it was taken for
     * @param int|null $projectId
     * @return array|null The row, or null if there is no such reservation
     */
    public static function store($documentId, $type, $projectId = null)
    {
        global $DBLIB, $AUTH;
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("documents_id", $documentId);
        $DBLIB->where("documents_type", $type);
        if ($projectId === null) $DBLIB->where("projects_id", null, "IS");
        else $DBLIB->where("projects_id", $projectId);
        $DBLIB->where("documents_deleted", 0);
        $DBLIB->where("documents_reserved", 1);
        if (!$DBLIB->update("documents", ["documents_reserved" => 0]) or $DBLIB->count !== 1) return null;
        $DBLIB->where("documents_id", $documentId);
        return $DBLIB->getOne("documents");
    }

    /**
     * The next revision of a document that has a number of its own (one take() gave a new number), such as a purchase
     * order. The caller must hold whatever the document is of, so that two revisions aren't made at once.
     *
     * @param int $documentId The document's latest revision
     * @return array The new revision's row, which doesn't need confirming with store()
     */
    public static function revise($documentId)
    {
        global $DBLIB, $AUTH;
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("documents_id", $documentId);
        $document = $DBLIB->getOne("documents");
        if (!$document) throw new Exception("Document not found");
        $document = array_replace($document, [
            "documents_revision" => $document['documents_revision'] + 1, "s3files_id" => null, "users_userid" => $AUTH->data['users_userid'],
            "documents_created" => date("Y-m-d H:i:s"), "documents_reserved" => 0,
        ]);
        unset($document['documents_id']);
        $document['documents_id'] = $DBLIB->insert("documents", $document);
        if (!$document['documents_id']) throw new Exception("Could not save the document's revision");
        return $document;
    }

    /** Makes a document another type, with that type's prefix. It keeps its number, as types share one counter */
    public static function changeType($documentId, $type)
    {
        global $DBLIB, $AUTH;
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("documents_id", $documentId);
        if (!$DBLIB->update("documents", ["documents_type" => $type, "documents_prefix" => self::prefix($type)])) throw new Exception("Could not change the document's type");
    }

    /** Notes the stored file of a document from store() */
    public static function setFile($document, $fileId)
    {
        global $DBLIB;
        $DBLIB->where("documents_id", $document['documents_id']);
        return $DBLIB->update("documents", ["s3files_id" => $fileId]);
    }

    /** Puts back a number from store() whose document couldn't be kept after all, to be used next time */
    public static function release($document)
    {
        global $DBLIB;
        $DBLIB->where("documents_id", $document['documents_id']);
        return $DBLIB->update("documents", ["documents_reserved" => 1]);
    }

    /**
     * What a document would be numbered, for a preview. Takes nothing. The number is #### if the project has none yet.
     *
     * @param array|null $settings Document settings to preview, instead of the saved ones
     * @param bool|int $revise As take() has it
     */
    public static function preview($type, $projectId, $settings = null, $revise = true)
    {
        $last = $revise === false ? null : self::latest($type, $projectId, $revise); //Which number a new document gets isn't known until it is made
        return [
            "documents_prefix" => self::prefix($type, $settings),
            "documents_number" => $last ? $last['documents_number'] : "####",
            "documents_revision" => $last ? (self::reusable($last) ? $last['documents_revision'] : self::nextRevision($last)) : 1,
        ];
    }

    /** Whether a document was imported and hasn't been locked yet: it can be edited, and counts nowhere */
    public static function isUnlocked(array $document): bool
    {
        return $document['documents_imported'] !== null and $document['documents_locked'] === null;
    }

    /** What tells one of a business's documents of a type from another, whatever its revision: its number, or for one that was imported without one a negative number */
    public static function key(array $document): int
    {
        return (int) ($document['documents_number'] ?? -($document['documents_importGroup'] ?? $document['documents_id']));
    }

    /** A document's number as it is printed, such as Q-1042 or Q-1042 R2. One that was imported without a number has its date instead, for which the row needs documents_created */
    public static function printed($document)
    {
        if (!$document) return "";
        return ($document['documents_number'] === null && !empty($document['documents_created']) ? "Imported " . regionDate($document['documents_created']) : $document['documents_prefix'] . $document['documents_number']) . ($document['documents_revision'] > 1 ? " R" . $document['documents_revision'] : "");
    }

    /** printed() for a document that goes to a client, where one without a number is called what it is: Quote of Jan 5, 2024 */
    public static function printedForClient(array $document): string
    {
        if ($document['documents_number'] !== null) return self::printed($document);
        $type = $document['documents_type'];
        return documentName($type, $type == "quote" ? "Quote" : DOCUMENT_NAMES[$type]) . " of " . date(documentSettings()['dateFormat'], strtotime($document['documents_created']));
    }

    /** What the business puts before the number of this type of document */
    public static function prefix($type, $settings = null)
    {
        return ($settings ?? documentSettingsStored())['prefix'][$type] ?? "";
    }

    /**
     * The newest revision of the number that a new document of a project follows on from, unless it is given another, or null
     * for a number of its own. That is the highest number, of those that documents were made with here if there are any:
     * imported ones got their numbers when they were imported, so theirs are high however old they are, and the newest of
     * those is the one with the latest date. An imported document that isn't locked is never followed on from, and nor is an
     * imported invoice, as the PDF the client has must stay as it is.
     *
     * @param array $documents Stored documents of one type and project, highest number and revision first
     */
    public static function followed(array $documents): ?array
    {
        $newest = $made = [];
        foreach ($documents as $document) {
            if ($document['documents_number'] === null) continue;
            $newest[$document['documents_number']] ??= $document;
            if ($document['documents_imported'] === null) $made[$document['documents_number']] = true;
        }
        $newest = array_filter($newest, fn($document) => !self::isUnlocked($document) and ($document['documents_imported'] === null or $document['documents_type'] != "invoice"));
        foreach ($newest as $number => $document) if (isset($made[$number])) return $document;
        usort($newest, fn($a, $b) => [$b['documents_created'], $b['documents_id']] <=> [$a['documents_created'], $a['documents_id']]);
        return $newest[0] ?? null;
    }

    /**
     * The row that a document about to be made follows on from (its next revision, or the row itself if that is an
     * unconfirmed reservation), or null if it needs a new number. See take() for $revise.
     */
    private static function latest($type, $projectId, $revise)
    {
        global $DBLIB, $AUTH;
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("projects_id", $projectId);
        $DBLIB->where("documents_type", $type);
        $DBLIB->where("documents_deleted", 0);
        $DBLIB->where("documents_number", null, "IS NOT");
        $DBLIB->orderBy("documents_number", "DESC");
        $DBLIB->orderBy("documents_revision", "DESC");
        $documents = $DBLIB->get("documents") ?: [];
        if ($revise === true) {
            //The newest number with a document that was kept: a new number may have been taken since for one that never was
            $kept = array_values(array_filter($documents, fn($document) => $document['documents_reserved'] == 0));
            $reserved = array_values(array_filter($documents, fn($document) => $document['documents_reserved'] == 1));
            $revise = (self::followed($kept) ?? $reserved[0] ?? null)['documents_number'] ?? null;
            if ($revise === null) return null;
        }
        if ($revise === false) {
            $perNumber = array_count_values(array_column($documents, "documents_number"));
            foreach ($documents as $document) if ($perNumber[$document['documents_number']] == 1 and self::reusable($document)) return $document;
            return null;
        }
        foreach ($documents as $document) if ($document['documents_number'] == $revise) return $document;
        return null;
    }

    /** The revision after the last one of a document's number. An imported one that was deleted still has its own */
    private static function nextRevision(array $document): int
    {
        global $DBLIB, $AUTH;
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("documents_type", $document['documents_type']);
        $DBLIB->where("documents_number", $document['documents_number']);
        return (int) $DBLIB->getValue("documents", "MAX(documents_revision)") + 1;
    }

    /** Whether this is a reservation that was never confirmed, and isn't one someone else has just made */
    private static function reusable($document)
    {
        global $AUTH;
        return $document['documents_reserved'] == 1
            and ($document['users_userid'] == $AUTH->data['users_userid'] or strtotime($document['documents_created']) < time() - self::RESERVATION_MINUTES * 60);
    }
}
