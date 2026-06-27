<?php
/**
 * clone_structure.php
 * ------------------------------------------------------------------
 * Create an EMPTY schema (structure only, no data) cloned from an
 * existing PostgreSQL schema: tables + sequences + foreign keys.
 *
 * Usage:
 *   php clone_structure.php /abs/path/.env SOURCE_SCHEMA DEST_SCHEMA
 *
 * Reads DB credentials from the given .env (DB_DATABASE/DB_USERNAME/
 * DB_PASSWORD). Connects to 127.0.0.1:5433 (adjust HOST/PORT below if
 * you are not using an SSH tunnel). Runs in a single transaction.
 *
 * NOTE: writes to the target database. No secrets are hard-coded.
 */

if ($argc < 4) {
    fwrite(STDERR, "Usage: php clone_structure.php <.env> <SRC> <DST>\n");
    exit(1);
}
[$_, $envPath, $SRC, $DST] = $argv;

const HOST = '127.0.0.1';
const PORT = '5433';

$env = [];
foreach (file($envPath) as $line) {
    if (preg_match("/^\s*([A-Z_]+)\s*=\s*(.*)$/", $line, $m)) {
        $env[$m[1]] = trim($m[2], " \"'\r\n");
    }
}
function qi(string $id): string { return '"' . str_replace('"', '""', $id) . '"'; }

$pdo = new PDO(
    "pgsql:host=" . HOST . ";port=" . PORT . ";dbname=" . ($env["DB_DATABASE"] ?? "postgres"),
    $env["DB_USERNAME"], $env["DB_PASSWORD"],
    [PDO::ATTR_TIMEOUT => 30, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
echo "connected\n";
$pdo->exec("SET search_path TO ''");
$qsrc = "'" . str_replace("'", "''", $SRC) . "'";

$tables = $pdo->query("SELECT relname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
    WHERE n.nspname=$qsrc AND c.relkind='r' ORDER BY relname")->fetchAll(PDO::FETCH_COLUMN);
$sequences = $pdo->query("SELECT relname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
    WHERE n.nspname=$qsrc AND c.relkind='S' ORDER BY relname")->fetchAll(PDO::FETCH_COLUMN);
$fks = $pdo->query("SELECT t.relname AS tbl, c.conname AS name, pg_get_constraintdef(c.oid) AS def
    FROM pg_constraint c JOIN pg_class t ON t.oid=c.conrelid JOIN pg_namespace n ON n.oid=c.connamespace
    WHERE n.nspname=$qsrc AND c.contype='f'")->fetchAll(PDO::FETCH_ASSOC);
echo "source: " . count($tables) . " tables, " . count($sequences) . " sequences, " . count($fks) . " FKs\n";

$pdo->beginTransaction();
try {
    if ($pdo->query("SELECT count(*) FROM information_schema.schemata WHERE schema_name='" . str_replace("'", "''", $DST) . "'")->fetchColumn()) {
        throw new RuntimeException("destination schema $DST already exists");
    }
    $pdo->exec("CREATE SCHEMA " . qi($DST));
    foreach ($sequences as $s) {
        $pdo->exec("CREATE SEQUENCE " . qi($DST) . "." . qi($s));
    }
    foreach ($tables as $t) {
        $pdo->exec("CREATE TABLE " . qi($DST) . "." . qi($t) . " (LIKE " . qi($SRC) . "." . qi($t) . " INCLUDING ALL)");
    }
    // Repoint serial defaults to the new schema's sequences
    $defs = $pdo->query("SELECT table_name, column_name, column_default FROM information_schema.columns
        WHERE table_schema=$qsrc AND column_default LIKE 'nextval%'")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($defs as $d) {
        $newDefault = str_replace(qi($SRC) . ".", qi($DST) . ".", $d['column_default']);
        $pdo->exec("ALTER TABLE " . qi($DST) . "." . qi($d['table_name']) .
            " ALTER COLUMN " . qi($d['column_name']) . " SET DEFAULT " . $newDefault);
    }
    // Recreate FKs (remap schema in the constraint def)
    foreach ($fks as $fk) {
        $def = str_replace(qi($SRC) . ".", qi($DST) . ".", $fk['def']);
        $pdo->exec("ALTER TABLE " . qi($DST) . "." . qi($fk['tbl']) .
            " ADD CONSTRAINT " . qi($fk['name']) . " " . $def);
    }
    $pdo->commit();
    echo "COMMITTED: created empty schema $DST (" . count($tables) . " tables)\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    echo "ROLLED BACK -- " . $e->getMessage() . "\n";
    exit(1);
}
