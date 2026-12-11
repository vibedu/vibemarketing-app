<?php
/* GET /api/migrate.php?key=MIGRATE_SECRET   (POST works too)

   Applies pending database migrations — the files in db/migrations/*.sql, in
   filename order — and records which have run, so a schema change ships with the
   code instead of being a separate "remember to paste this SQL into phpMyAdmin"
   step. Safe to run repeatedly: it only applies what hasn't run yet, and reports
   a no-op when everything is up to date.

   Two situations, handled automatically:
     - Fresh database: every migration runs in order and builds the schema.
     - A database that already exists from the old manual db-*.sql setup: the
       current migrations are ADOPTED as a baseline and recorded WITHOUT running
       (so the one-off ALTERs are never re-applied and nothing is disturbed).
       Only migrations added LATER actually run on it.

   Set up (one time):
     1. In api/config.php set MIGRATE_SECRET to a long random string.
     2. Run it once after a deploy — open in a browser or add a cron job:
          wget -q -O /dev/null "https://app.vibemarketing.in/api/migrate.php?key=YOUR_MIGRATE_SECRET"
     On the very first run against the live database it baselines the existing
     tables (records them, runs nothing). From then on, each deploy that adds a
     db/migrations/NNNN_*.sql file applies just that file.

   Writing a migration: add db/migrations/NNNN_name.sql (next number, zero-padded).
   Keep it idempotent where you can (CREATE TABLE IF NOT EXISTS, guarded inserts)
   so a re-run after a mid-file error is safe. Plain DDL/DML only — no stored
   routines, and no ';' inside string literals (statements are split on ';'). */

require __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
function mg_done($o) { echo json_encode($o); exit; }

$key = $_GET['key'] ?? ($_SERVER['HTTP_X_MIGRATE_KEY'] ?? '');
if (!defined('MIGRATE_SECRET') || MIGRATE_SECRET === '' || strpos(MIGRATE_SECRET, 'REPLACE') !== false) {
  http_response_code(503); mg_done(['error' => 'MIGRATE_SECRET not configured in api/config.php']);
}
if (!is_string($key) || !hash_equals(MIGRATE_SECRET, $key)) {
  http_response_code(401); mg_done(['error' => 'unauthorized']);
}

require __DIR__ . '/db.php';
$pdo = db();

/* The ledger. Created up front and always safe to re-create. */
$pdo->exec(
  "CREATE TABLE IF NOT EXISTS schema_migrations (
     filename   VARCHAR(190) PRIMARY KEY,
     applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
     baseline   TINYINT(1) DEFAULT 0
   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

/* The migration files, in order. */
$dir = __DIR__ . '/../db/migrations';
$paths = glob($dir . '/*.sql');
if ($paths === false) $paths = [];
sort($paths, SORT_STRING);
$files = array_map('basename', $paths);

/* What has already run. */
$done = [];
foreach ($pdo->query("SELECT filename FROM schema_migrations")->fetchAll() as $row) {
  $done[$row['filename']] = true;
}

/* First run against a database that already has the old manual schema: adopt the
   current migrations as a baseline (record them, run nothing). We only ever do
   this when the ledger is empty AND a core table from the old setup is present —
   so a genuinely fresh database (no core table) still runs everything. */
$baselined = [];
if (!$done) {
  $hasCore = mg_table_exists($pdo, 'records') || mg_table_exists($pdo, 'proofs') || mg_table_exists($pdo, 'payments');
  if ($hasCore) {
    $ins = $pdo->prepare("INSERT IGNORE INTO schema_migrations (filename, baseline) VALUES (?, 1)");
    foreach ($files as $f) { $ins->execute([$f]); $done[$f] = true; $baselined[] = $f; }
  }
}

/* Apply everything still pending, in order. Stop at the first failure: the files
   before it are recorded, the failing one is not, so a fixed re-run resumes from
   there. */
$applied = []; $error = null; $failedFile = null;
$recordStmt = $pdo->prepare("INSERT INTO schema_migrations (filename, baseline) VALUES (?, 0)");
foreach ($files as $f) {
  if (isset($done[$f])) continue;
  $sql = @file_get_contents($dir . '/' . $f);
  if ($sql === false) { $error = 'could not read the file'; $failedFile = $f; break; }
  try {
    foreach (mg_split($sql) as $stmt) { $pdo->exec($stmt); }
    $recordStmt->execute([$f]);
    $applied[] = $f;
  } catch (Throwable $e) {
    $error = $e->getMessage(); $failedFile = $f; break;
  }
}

$pending = [];
foreach ($files as $f) { if (!isset($done[$f]) && !in_array($f, $applied, true)) $pending[] = $f; }

http_response_code($error ? 500 : 200);
mg_done([
  'ok'        => !$error,
  'total'     => count($files),
  'baselined' => $baselined,
  'applied'   => $applied,
  'pending'   => $pending,     // not yet run (only non-empty when something failed)
  'failed'    => $failedFile,
  'error'     => $error,
]);

/* ---- helpers ------------------------------------------------------------- */
function mg_table_exists($pdo, $name) {
  try {
    $st = $pdo->prepare("SHOW TABLES LIKE ?");
    $st->execute([$name]);
    return (bool) $st->fetch();
  } catch (Throwable $e) { return false; }
}

/* Split a migration file into statements. Drops whole-line -- comments, then
   splits on a ';' that ends a line. Good for plain schema DDL/DML; it is NOT a
   full SQL parser (no stored routines, no ';' inside strings — see the header). */
function mg_split($sql) {
  $sql = str_replace("\r\n", "\n", (string) $sql);
  $lines = explode("\n", $sql);
  $kept = [];
  foreach ($lines as $ln) {
    if (strpos(ltrim($ln), '--') === 0) continue;   // whole-line comment
    $kept[] = $ln;
  }
  $joined = implode("\n", $kept);
  $parts = preg_split('/;[ \t]*(?:\n|$)/', $joined);
  $out = [];
  foreach ($parts as $p) { if (trim($p) !== '') $out[] = $p; }
  return $out;
}
