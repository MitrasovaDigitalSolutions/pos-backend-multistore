<?php
/**
 * clone_full.php
 * ------------------------------------------------------------------
 * Full clone (structure + data) of a PostgreSQL schema. Used to make a
 * backup / rollback point before destructive operations.
 *
 * Usage:
 *   php clone_full.php /abs/path/.env SOURCE_SCHEMA DEST_SCHEMA
 *
 * Single transaction: tables + sequences (with current values) + FKs + data.
 * Reads credentials from .env. Writes to the target DB. No hard-coded secrets.
 */

if ($argc < 4) {
    fwrite(STDERR, "Usage: php clone_full.php <.env> <SRC> <DST>\n");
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
    [PDO::ATTR_TIMEOUT => 120, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
echo "connected\n";
$pdo->exec("SET search_path TO ''");
$qsrc = "'" . str_replace("'", "''", $SRC) . "'";

$tables = $pdo->query("SELECT relname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname=$qsrc AND c.relkind='r' ORDER BY relname")->fetchAll(PDO::FETCH_COLUMN);
$sequences = $pdo->query("SELECT relname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname=$qsrc AND c.relkind='S' ORDER BY relname")->fetchAll(PDO::FETCH_COLUMN);
$fks = $pdo->query("SELECT t.relname AS tbl, c.conname AS name, pg_get_constraintdef(c.oid) AS def FROM pg_constraint c JOIN pg_class t ON t.oid=c.conrelid JOIN pg_namespace n ON n.oid=c.connamespace WHERE n.nspname=$qsrc AND c.contype='f'")->fetchAll(PDO::FETCH_ASSOC);
echo "src: " . count($tables) . " tables, " . count($sequences) . " seq, " . count($fks) . " FKs\n";

$colStmt = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema=:s AND table_name=:t AND is_generated='NEVER' ORDER BY ordinal_position");

$pdo->beginTransaction();
try {
    if ($pdo->query("SELECT count(*) FROM information_schema.schemata WHERE schema_name='" . str_replace("'", "''", $DST) . "'")->fetchColumn()) {
        throw new RuntimeException("$DST already exists");
    }
    $pdo->exec("CREATE SCHEMA " . qi($DST));
    foreach ($sequences as $s) $pdo->exec("CREATE SEQUENCE " . qi($DST) . "." . qi($s));
    foreach ($tables as $t) $pdo->exec("CREATE TABLE " . qi($DST) . "." . qi($t) . " (LIKE " . qi($SRC) . "." . qi($t) . " INCLUDING ALL)");
    $defs = $pdo->query("SELECT table_name, column_name, column_default FROM information_schema.columns WHERE table_schema=$qsrc AND column_default LIKE 'nextval%'")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($defs as $d) {
        $nd = str_replace(qi($SRC) . ".", qi($DST) . ".", $d['column_default']);
        $pdo->exec("ALTER TABLE " . qi($DST) . "." . qi($d['table_name']) . " ALTER COLUMN " . qi($d['column_name']) . " SET DEFAULT " . $nd);
    }
    $total = 0;
    foreach ($tables as $t) {
        $colStmt->execute([':s' => $SRC, ':t' => $t]);
        $cols = $colStmt->fetchAll(PDO::FETCH_COLUMN);
        $cl = implode(", ", array_map('qi', $cols));
        $total += (int) $pdo->exec("INSERT INTO " . qi($DST) . "." . qi($t) . " ($cl) SELECT $cl FROM " . qi($SRC) . "." . qi($t));
    }
    foreach ($fks as $fk) {
        $def = str_replace(qi($SRC) . ".", qi($DST) . ".", $fk['def']);
        $pdo->exec("ALTER TABLE " . qi($DST) . "." . qi($fk['tbl']) . " ADD CONSTRAINT " . qi($fk['name']) . " " . $def);
    }
    foreach ($sequences as $s) {
        $lv = $pdo->query("SELECT last_value, is_called FROM " . qi($SRC) . "." . qi($s))->fetch(PDO::FETCH_ASSOC);
        $pdo->exec("SELECT setval('" . str_replace("'", "''", $DST) . "." . str_replace("'", "''", $s) . "', " . (int) $lv['last_value'] . ", " . ($lv['is_called'] ? 'true' : 'false') . ")");
    }
    $pdo->commit();
    echo "COMMITTED: $DST ($total rows copied)\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    echo "ROLLED BACK -- " . $e->getMessage() . "\n";
    exit(1);
}
