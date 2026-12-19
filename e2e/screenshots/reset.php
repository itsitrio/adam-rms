<?php
// Empties the screenshots' own database (DB_DATABASE) by dropping and creating it again, before e2e/screenshots/globalSetup.ts
// migrates and seeds it. The MySQL user needs CREATE and DROP on that database (see README.md). Refuses any other database.
$database = getenv('DB_DATABASE');
if (!preg_match('/^\w*screenshots\w*$/', (string) $database)) {
    fwrite(STDERR, "Refusing to drop '$database': the screenshots use their own database, whose name contains 'screenshots'\n");
    exit(1);
}
try {
    $db = new PDO("mysql:host=" . getenv('DB_HOSTNAME') . ";port=" . (getenv('DB_PORT') ?: 3306), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("DROP DATABASE IF EXISTS `$database`");
    $db->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
} catch (PDOException $e) {
    fwrite(STDERR, "Could not recreate the database '$database': " . $e->getMessage() . "\nGive the MySQL user rights to it, e.g. as root: GRANT ALL ON `$database`.* TO '" . getenv('DB_USERNAME') . "'@'localhost';\n");
    exit(1);
}
