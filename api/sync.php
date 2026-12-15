<?php
/* GET  /api/sync.php?since=ISO   -> records changed since that moment (server clock)
   POST /api/sync.php {records:[…]} -> upsert; each record wins only if it is newer
                                       than the stored copy (last-write-wins).

   Admin only. This is the office's commercial record — vendors, campaigns,
   payments and vehicles — which previously existed on a single device. */
require __DIR__ . '/db.php';
require_admin();
$meRow   = current_admin();
$role    = role_of($meRow);
$myEmail = strtolower((string) $meRow['email']);

/* What each access level may read and change. Staff below Manager do not get
   the whole book: a salesperson has no business receiving payroll, expenses or
   payments (their login has no money access at all), and must not be able to push
   changes to them either. Customers (vendor) and campaigns (order) ARE a shared
   sales book — every salesperson works the same customers and campaigns — so those
   stay readable; only money and owned-lead data are scoped. */
/* The record kinds and the kind-arrays these rules use live in ONE place —
   api/sync-rbac.json — so the list can't drift between here, the dev stand-in and
   the client. Changing the access LOGIC still happens in the functions below;
   only the arrays are loaded. */
$RBAC = json_decode((string) @file_get_contents(__DIR__ . '/sync-rbac.json'), true);
if (!is_array($RBAC) || empty($RBAC['kinds']) || empty($RBAC['sales_read']) || empty($RBAC['sales_write'])
    || !isset($RBAC['crm_owned']) || empty($RBAC['ops_kinds'])) {
  http_response_code(500);
  echo json_encode(['error' => 'sync configuration (api/sync-rbac.json) is missing or invalid']);
  exit;
}
define('SYNC_KINDS',  $RBAC['kinds']);
define('SALES_READ',  $RBAC['sales_read']);
define('SALES_WRITE', $RBAC['sales_write']);
define('CRM_OWNED',   $RBAC['crm_owned']);                          // carry ownerEmail; a salesperson only ever handles their own
define('OPS_KINDS',   $RBAC['ops_kinds']);                          // operations: office staff only, not sales or finance
function is_admin_role($role) { return $role === 'Super Admin' || $role === 'Admin'; }
function may_read($role, $kind) {
  if ($kind === 'audit')       return is_admin_role($role);         // the audit log is for the admins
  if ($role === 'Salesperson') return in_array($kind, SALES_READ, true);
  if ($role === 'Finance')     return !in_array($kind, CRM_OWNED, true);
  return true;
}
function may_write($role, $kind) {
  if ($kind === 'crmcfg')      return $role !== 'Salesperson' && $role !== 'Finance';   // team, round-robin, lists
  if ($kind === 'approval')    return $role !== 'Finance';   // finance doesn't price; a salesperson may only *ask* (enforced below)
  if (in_array($kind, OPS_KINDS, true)) return $role !== 'Finance' && $role !== 'Salesperson';
  if ($role === 'Salesperson') return in_array($kind, SALES_WRITE, true);
  if ($role === 'Finance')     return $kind !== 'vehicle' && !in_array($kind, CRM_OWNED, true);
  return true;
}
function may_delete($role, $kind) {
  if ($kind === 'audit')    return false;                           // never
  if ($kind === 'approval') return false;                           // the decision trail stays
  if ($kind === 'stockmove') return false;                          // the stock ledger is append-only
  if ($kind === 'leadact') return is_admin_role($role);             // history is not for ordinary users to remove
  return $role !== 'Salesperson';
}
function owner_of($data) { return strtolower((string) (is_array($data) ? ($data['ownerEmail'] ?? '') : '')); }

/* ---- Server-side GST filing lock --------------------------------------------
   Mirror the client's filingCovering() rule so a crafted sync POST (within a
   role's allowed kinds) cannot alter or remove a record dated inside a period
   already marked filed. A GSTR-1 filing freezes its sales side (credit/debit
   notes); a GSTR-3B filing freezes its input-tax side (expenses, and a positive
   fuel-card recharge, which posts an expense). The sales-invoice (order) side is
   conditional on a real financial change and stays client-enforced for now.
   The documented correction path still works: unmark the filing first. */
const GST_LOCK_KIND = ['expense' => 'gstr3b', 'creditnote' => 'gstr1', 'debitnote' => 'gstr1', 'fueltxn' => 'gstr3b'];

function gst_filed_periods() {
  $out = [];
  try {
    $q = db()->query("SELECT data FROM records WHERE kind = 'filing' AND deleted = 0");
    foreach ($q->fetchAll() as $row) {
      $f = json_decode($row['data'], true);
      if (!is_array($f)) continue;
      $type = (string) ($f['type'] ?? '');
      $from = (string) ($f['from'] ?? '');
      $to   = (string) ($f['to'] ?? '');
      if ($from === '' || $to === '') {                       // legacy id "YYYY-MM-DD_to_YYYY-MM-DD"
        $parts = explode('_to_', (string) ($f['period'] ?? ''));
        if (count($parts) === 2) { if ($from === '') $from = $parts[0]; if ($to === '') $to = $parts[1]; }
      }
      if ($type !== '' && $from !== '' && $to !== '') $out[] = ['type' => $type, 'from' => $from, 'to' => $to];
    }
  } catch (Throwable $e) { /* no records/filings yet — nothing is locked */ }
  return $out;
}

/* True when this record's own date falls inside a filed period of the kind's
   matching return. A fuel transaction counts only as a positive recharge,
   exactly as the client checks. */
function gst_record_locked($filings, $kind, $data) {
  if (!array_key_exists($kind, GST_LOCK_KIND) || !is_array($data)) return false;
  if ($kind === 'fueltxn' && (($data['type'] ?? '') !== 'recharge' || (float) ($data['amount'] ?? 0) <= 0)) return false;
  $type = GST_LOCK_KIND[$kind];
  $d = substr((string) ($data['date'] ?? ''), 0, 10);
  if ($d === '') return false;
  foreach ($filings as $f) {
    if ($f['type'] === $type && $d >= $f['from'] && $d <= $f['to']) return true;
  }
  return false;
}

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
  // A salesperson gets their own leads. One that belongs to someone else (it was
  // reassigned away) arrives as a removal, so it leaves their device.
  if ($role === 'Salesperson') {
    foreach ($out as &$r) {
      if (in_array($r['kind'], CRM_OWNED, true) && !$r['deleted'] && owner_of($r['data']) !== $myEmail) { $r['deleted'] = true; $r['data'] = null; }
    }
    unset($r);
  }
  echo json_encode(['ok' => true, 'now' => str_replace(' ', 'T', $now) . 'Z', 'records' => $out]);
  exit;
}

if ($method === 'POST') {
  $d    = body();
  $recs = isset($d['records']) && is_array($d['records']) ? $d['records'] : [];
  if (count($recs) > 1000) fail('too many records in one push');

  $FILINGS = gst_filed_periods();   // read once per push for the GST filing lock below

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
    if (!may_write($role, $kind) || (!empty($r['deleted']) && !may_delete($role, $kind))) { $skipped++; continue; }
    // A salesperson may raise a pricing request but never decide one, and never
    // edit a request already on the server — only a manager/admin resolves it.
    if ($kind === 'approval' && $role === 'Salesperson') {
      if ((is_array($r['data'] ?? null) ? ($r['data']['status'] ?? '') : '') !== 'pending') { $skipped++; continue; }
      $q = db()->prepare('SELECT 1 FROM records WHERE kind = ? AND id = ? LIMIT 1');
      $q->execute([$kind, $id]);
      if ($q->fetch()) { $skipped++; continue; }
    }
    if ($kind === 'audit' || ($role === 'Salesperson' && in_array($kind, CRM_OWNED, true))) {
      $q = db()->prepare('SELECT data FROM records WHERE kind = ? AND id = ? LIMIT 1');
      $q->execute([$kind, $id]);
      $old = $q->fetch();
      if ($kind === 'audit') { if ($old) { $skipped++; continue; } }                    // write-once
      else {
        if (owner_of($r['data'] ?? null) !== $myEmail) { $skipped++; continue; }         // cannot hand a lead to someone else
        if ($old && owner_of(json_decode($old['data'], true)) !== $myEmail) { $skipped++; continue; }   // nor take over one
      }
    }

    // Server-side GST filing lock: refuse a write or delete that would move a
    // record dated inside an already-filed GST period (mirrors the client).
    if (array_key_exists($kind, GST_LOCK_KIND)) {
      $locked = gst_record_locked($FILINGS, $kind, $r['data'] ?? null);
      if (!$locked && $kind !== 'fueltxn') {
        // A delete (or any payload carrying no usable date) is judged on the
        // stored copy, so a filed record can't be removed by a dateless tombstone.
        $incoming = is_array($r['data'] ?? null) ? substr((string) ($r['data']['date'] ?? ''), 0, 10) : '';
        if ($incoming === '') {
          $q = db()->prepare('SELECT data FROM records WHERE kind = ? AND id = ? LIMIT 1');
          $q->execute([$kind, $id]);
          $old = $q->fetch();
          if ($old) $locked = gst_record_locked($FILINGS, $kind, json_decode($old['data'], true));
        }
      }
      if ($locked) { $skipped++; continue; }
    }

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
