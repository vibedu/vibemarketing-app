<?php
/* GET  /api/sync.php?since=ISO   -> records changed since that moment (server clock)
   POST /api/sync.php {records:[…]} -> upsert; each record wins only if it is newer
                                       than the stored copy (last-write-wins).

   Admin only. This is the office's commercial record — vendors, campaigns,
   payments and vehicles — which previously existed on a single device. */
require __DIR__ . '/db.php';
require_admin();
$role = role_of(current_admin());

/* What each access level may read and change. Staff below Manager do not get
   the whole book: a salesperson has no business receiving payroll or expenses,
   and must not be able to push changes to them either. */
const SALES_READ  = ['vendor', 'order', 'payment', 'followup', 'vehicle', 'kmlog'];
const SALES_WRITE = ['vendor', 'order', 'followup'];
function may_read($role, $kind)  { return $role !== 'Salesperson' || in_array($kind, SALES_READ, true); }
function may_write($role, $kind) {
  if ($role === 'Salesperson') return in_array($kind, SALES_WRITE, true);
  if ($role === 'Finance')     return $kind !== 'vehicle';        // fleet is view-only for finance
  return true;
}
function may_delete($role) { return $role !== 'Salesperson'; }

const SYNC_KINDS = ['vendor', 'supplier', 'order', 'payment', 'vehicle', 'staff', 'advance', 'creditnote', 'expense', 'payrun', 'pettytopup', 'fuelcard', 'fueltxn', 'followup', 'tallymark', 'voucher', 'filing', 'bankclear', 'kmlog', 'staffout', 'wagerate', 'weeknote', 'dutyadj'];

/* Say plainly when the table hasn't been created yet, rather than dying with an
   empty 500 that reaches the app as "could not send changes". */
try { db()->query('SELECT 1 FROM records LIMIT 1'); }
catch (Throwable $e) {
  http_response_code(503);
  echo json_encode(['error' => 'The sync table does not exist yet — run db/db-sync.sql in phpMyAdmin.']);
  exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* Always report the server's clock so the client can page from it next time
   rather than trusting the device's own (which may be wrong). */
$now = gmdate('Y-m-d H:i:s');

if ($method === 'GET') {
  $since = $_GET['since'] ?? '';
  $since = $since !== '' ? gmdate('Y-m-d H:i:s', strtotime($since)) : '1970-01-01 00:00:00';

  $stmt = db()->prepare(
    'SELECT kind, id, updated_at, deleted, data FROM records
      WHERE updated_at > ? ORDER BY updated_at ASC LIMIT 2000'
  );
  $stmt->execute([$since]);

  $out = [];
  foreach ($stmt->fetchAll() as $r) {
    $out[] = [
      'kind'      => $r['kind'],
      'id'        => $r['id'],
      'updatedAt' => str_replace(' ', 'T', $r['updated_at']) . 'Z',
      'deleted'   => (bool) (int) $r['deleted'],
      'data'      => json_decode($r['data'], true),
    ];
  }
  $out = array_values(array_filter($out, function ($r) use ($role) { return may_read($role, $r['kind']); }));
  echo json_encode(['ok' => true, 'now' => str_replace(' ', 'T', $now) . 'Z', 'records' => $out]);
  exit;
}

if ($method === 'POST') {
  $d    = body();
  $recs = isset($d['records']) && is_array($d['records']) ? $d['records'] : [];
  if (count($recs) > 1000) fail('too many records in one push');

  $stmt = db()->prepare(
    'INSERT INTO records (kind, id, updated_at, deleted, data)
     VALUES (?,?,?,?,?)
     ON DUPLICATE KEY UPDATE
       -- >= not >: updated_at is a DATETIME, so it only resolves to the second.
       -- With a strict >, a delete arriving in the same second as the record it
       -- removes was silently ignored, and the row came back on the next pull.
       updated_at = IF(VALUES(updated_at) >= updated_at, VALUES(updated_at), updated_at),
       deleted    = IF(VALUES(updated_at) >= updated_at, VALUES(deleted),    deleted),
       data       = IF(VALUES(updated_at) >= updated_at, VALUES(data),       data)'
  );

  $saved = 0; $skipped = 0;
  foreach ($recs as $r) {
    $kind = (string) ($r['kind'] ?? '');
    $id   = (string) ($r['id'] ?? '');
    if ($id === '' || !in_array($kind, SYNC_KINDS, true)) { $skipped++; continue; }
    if (!may_write($role, $kind) || (!empty($r['deleted']) && !may_delete($role))) { $skipped++; continue; }

    $ts = isset($r['updatedAt']) && $r['updatedAt'] !== ''
      ? gmdate('Y-m-d H:i:s', strtotime($r['updatedAt']))
      : $now;
    // Never accept a timestamp from the future — a device with a wrong clock
    // would otherwise win every conflict from then on.
    if ($ts > $now) $ts = $now;

    $payload = json_encode($r['data'] ?? new stdClass());
    if ($payload === false || strlen($payload) > 400000) { $skipped++; continue; }

    $stmt->execute([$kind, $id, $ts, !empty($r['deleted']) ? 1 : 0, $payload]);
    $saved++;
  }

  echo json_encode(['ok' => true, 'now' => str_replace(' ', 'T', $now) . 'Z', 'saved' => $saved, 'skipped' => $skipped]);
  exit;
}

fail('method not allowed', 405);
