<?php
/**
 * Adds a storage location, or changes one, for the File storage page of the server admin (server/fileStorage.php).
 *
 * A built-in location keeps its name and settings, which come from the configuration page: only how its files reach
 * browsers can be changed here, and whether it is read-only. A secret is never sent back to the browser, so leaving it empty keeps the saved one.
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if ($_SERVER['REQUEST_METHOD'] !== "POST") finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]); //So that a link can't change where files go

$input = [];
foreach (["storageLocations_id", "type", "name", "delivery", "upload", "publicUrl", "preset", "account", "bucket", "region", "key", "secret", "serverEndpoint", "browserEndpoint", "pathStyle", "path",
    "url", "username", "password", "storage_account", "container", "account_key", "endpoint", "host", "port", "auth", "private_key", "key_passphrase", "base_path", "fingerprint"] as $field) {
    $input[$field] = $_POST[$field] ?? "";
    if (!is_scalar($input[$field])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
    $input[$field] = in_array($field, ["password", "key_passphrase"], true) ? (string) $input[$field] : trim((string) $input[$field]); //A password can begin or end with a space
}
$readOnly = $_POST['readOnly'] ?? null; //Left out, it stays as it is
if ($readOnly !== null and !in_array($readOnly, ["0", "1", 0, 1, true, false], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$refuse = fn($message) => finish(false, ["code" => "PARAM-ERROR", "message" => $message]);

$location = null;
if ($input['storageLocations_id'] !== "") {
    $location = ctype_digit($input['storageLocations_id']) ? FileStorage::find($input['storageLocations_id']) : null;
    if ($location === null) $refuse("Storage location not found");
}
$type = $location?->type() ?? $input['type'];
if (!isset(FileStorage::TYPES[$type]) or ($input['type'] !== "" and $input['type'] !== $type)) $refuse($location ? "A location's type can't be changed: add another, and move the files to it" : "Choose a type of location");

$row = ["storageLocations_type" => $type] + ($location?->row() ?? []);
$row["storageLocations_readOnly"] = (int) ($readOnly ?? ($location?->isReadOnly() ?? false));
$input['readOnly'] = (string) $row["storageLocations_readOnly"];
if ($location?->isBuiltIn()) {
    if ($type === "Local" and $readOnly === null) $refuse("The local folder's settings are on the configuration page");
} else {
    if ($input['name'] === "" or mb_strlen($input['name']) > 100 or !mb_check_encoding($input['name'], "UTF-8") or preg_match('/[\x00-\x1F\x7F]/', $input['name'])) $refuse("Enter a name of up to 100 characters");
    foreach (FileStorage::locations() as $other) {
        if ($other->id() !== $location?->id() and mb_strtolower($other->name()) === mb_strtolower($input['name'])) $refuse("Another location has that name");
    }
    $settings = FileStorage::TYPES[$type]::settingsFrom($input, $location?->settings() ?? []);
    if (is_string($settings)) $refuse($settings);
    $row["storageLocations_name"] = $input['name'];
    $row["storageLocations_settings"] = json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

//How files travel. Those of any type but a bucket always go through this server, and an empty choice follows the server's configuration
$deliveries = $type === "S3" ? ["", "server", "signed", "public"] : ["", "server"];
$uploads = $type === "S3" ? ["", "server", "direct"] : ["", "server"];
if (!in_array($input['delivery'], $deliveries, true)) $refuse("Choose how files are downloaded");
if (!in_array($input['upload'], $uploads, true)) $refuse("Choose how files are uploaded");
$publicUrl = null;
if ($type === "S3" and $input['publicUrl'] !== "") {
    $publicUrl = FileStorage::publicUrlFrom($input['publicUrl']);
    if ($publicUrl === null) $refuse("The public URL must be an http:// or https:// address, with nothing after its path");
}
if ($input['delivery'] === "public" and $publicUrl === null) $refuse("Enter the public URL, the address the bucket's files are at");
$row["storageLocations_delivery"] = ($type === "S3" and $input['delivery'] !== "") ? $input['delivery'] : null;
$row["storageLocations_upload"] = ($type === "S3" and $input['upload'] !== "") ? $input['upload'] : null;
$row["storageLocations_publicUrl"] = $publicUrl;

//A read-only location never takes a file, so nothing can still be sending them there
$new = FileStorage::make($row);
if ($new->isReadOnly() and $location !== null and !$location->isReadOnly()) {
    $problem = $location->whyNotReadOnly();
    if ($problem !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $location->name() . " can't be read-only. " . $problem]);
}
$clash = $new->readOnlyClash();
if ($clash !== null) finish(false, ["code" => "STATUS-ERROR", "message" => "This is the same place as " . $clash->name() . ", and only one of the two would be read-only, so the other's changes would reach its files. Use a place of its own"]);

//Nor can the backup copies share a place with the files themselves
$clash = $new->backupClash();
if ($clash !== null) finish(false, ["code" => "STATUS-ERROR", "message" => "This is the same place as " . $clash->name() . ($clash->isBackup() ? ", which holds the backup copies" : "") . ". Backup copies need a place of their own"]);

//A public location only ever holds the kinds of file that are shown without a login
if ($new->isPublic() and $location !== null) {
    $problem = $location->whyNotPublic();
    if ($problem !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $location->name() . " can't have public links. " . $problem]);
}
$clash = $new->publicClash();
if ($clash !== null) finish(false, ["code" => "STATUS-ERROR", "message" => "This is the same bucket as " . $clash->name() . ", and only one of the two would be public. The public URL would open the files of both, so use a bucket of its own"]);

$values = array_intersect_key($row, array_flip($location?->isBuiltIn()
    ? ["storageLocations_readOnly", "storageLocations_delivery", "storageLocations_upload", "storageLocations_publicUrl"]
    : ["storageLocations_readOnly", "storageLocations_type", "storageLocations_name", "storageLocations_settings", "storageLocations_delivery", "storageLocations_upload", "storageLocations_publicUrl"]));
//What a test said of the old settings says nothing about new ones
foreach ($location ? array_diff_key($values, ["storageLocations_name" => true]) : [] as $column => $value) {
    if ((string) $value === (string) ($location->row()[$column] ?? "")) continue;
    $values += ["storageLocations_working" => null, "storageLocations_workedTime" => null, "storageLocations_failedTime" => null, "storageLocations_failure" => null];
    break;
}
if ($location) {
    $DBLIB->where("storageLocations_id", $location->id());
    $id = $DBLIB->update("storageLocations", $values, 1) ? $location->id() : false;
} else $id = $DBLIB->insert("storageLocations", $values);
if (!$id) finish(false, ["code" => null, "message" => "The location couldn't be saved"]);

$logged = ["name" => $new->name(), "type" => $type] + $new->formValues() + ["delivery" => $values["storageLocations_delivery"], "upload" => $values["storageLocations_upload"], "publicUrl" => $publicUrl, "readOnly" => $new->isReadOnly()];
if (!$new->isBuiltIn() and $type === "S3") $logged["bucketAddress"] = $new->settings()['serverEndpoint'];
$bCMS->auditLog($location ? "EDIT-STORAGE-LOCATION" : "ADD-STORAGE-LOCATION", "storageLocations", json_encode($logged), $AUTH->data['users_userid'], null, null, $id);

finish(true, null, ["storageLocations_id" => (int) $id, "problem" => $new->problem()]);

/** @OA\Post(
 *     path="/server/storageLocationSave.php",
 *     summary="Save Storage Location",
 *     description="Add a storage location, or change one. A location can only be given public links if it holds, and is used for, nothing but the kinds of file shown without a login, and can only become read-only if nothing sends new files to it
Requires Server Permission CONFIG:SET
",
 *     operationId="saveStorageLocation",
 *     tags={"server"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful"), @OA\Property(property="response", type="object", description="storageLocations_id: the location. problem: why files can't be stored there yet, or null")))),
 *     @OA\Parameter(name="storageLocations_id", in="query", description="The location to change. Leave out to add one", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="type", in="query", description="S3 for a bucket, Local for a folder on the server, or WebDAV, SFTP or Azure. Can't be changed later", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="name", in="query", description="What to call it. Not for a built-in location", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="delivery", in="query", description="How browsers get files from a bucket: server, signed or public, or empty to follow the file transfer mode setting", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="upload", in="query", description="How browsers send files to a bucket: server or direct, or empty to follow the file transfer mode setting", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="publicUrl", in="query", description="The address a bucket's files are at, for public delivery", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="preset", in="query", description="A bucket's provider: r2, aws, b2, spaces, wasabi, gcs or other", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="account", in="query", description="The account ID, for r2", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="bucket", in="query", description="The bucket's name", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="region", in="query", description="The bucket's region, or empty for the provider's default", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="key", in="query", description="The access key ID", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="secret", in="query", description="The secret access key. Empty keeps the saved one", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="serverEndpoint", in="query", description="The address of the S3 API, or empty for the provider's", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="browserEndpoint", in="query", description="The address browsers reach the S3 API at, or empty if it's the same", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="pathStyle", in="query", description="Whether to send path-style requests: Enabled or Disabled, or empty for the provider's default", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="path", in="query", description="A folder's absolute path, outside the web root", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="readOnly", in="query", description="1 for a location that files are only read from, never added to or deleted from. Left out, it stays as it is", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="url", in="query", description="A WebDAV folder's address", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="username", in="query", description="The username, for WebDAV and SFTP", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="password", in="query", description="The password, for WebDAV and SFTP. Empty keeps the saved one", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="host", in="query", description="An SFTP server's host name or IP address", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="port", in="query", description="An SFTP server's port, or empty for 22", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="auth", in="query", description="What to log in to an SFTP server with: password or key", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="private_key", in="query", description="The private key for an SFTP server. Empty keeps the saved one", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="key_passphrase", in="query", description="The passphrase of the private key given, if it has one. It unlocks the key, and isn't kept", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="base_path", in="query", description="The folder on an SFTP server, or empty for the one logging in leads to", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="fingerprint", in="query", description="The SHA-256 fingerprint an SFTP server's host key must have, or empty not to check", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="storage_account", in="query", description="An Azure storage account's name", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="container", in="query", description="An Azure container's name", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="account_key", in="query", description="An Azure storage account's key. Empty keeps the saved one", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="endpoint", in="query", description="An Azure storage account's Blob service address, if it isn't the usual one", required="false", @OA\Schema(type="string")),
 * )
 */
