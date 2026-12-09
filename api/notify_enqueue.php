<?php
/* POST /api/notify_enqueue.php
   { channel, recipient, body, subject?, template?, scheduledAt?, dedupeKey?, meta? }

   Queues ONE message for the background worker (api/cron_notify.php) to deliver.
   Admin only — queueing a send is a staff action, never something the public app
   key alone may do. Deduplicated on dedupeKey, so the same reminder queued twice
   (two devices, a reload) becomes a single row and is sent once. */
require __DIR__ . '/db.php';
require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('method not allowed', 405);

try { db()->query('SELECT 1 FROM notifications LIMIT 1'); }
catch (Throwable $e) { fail('The notifications table does not exist yet — run db/db-notifications.sql in phpMyAdmin.', 503); }

$d         = body();
$channel   = strtolower(trim((string) ($d['channel'] ?? '')));
$recipient = trim((string) ($d['recipient'] ?? ''));
$bodyText  = (string) ($d['body'] ?? '');
$subject   = (string) ($d['subject'] ?? '');
$template  = (string) ($d['template'] ?? '');
$sched     = trim((string) ($d['scheduledAt'] ?? ''));
$dedupe    = trim((string) ($d['dedupeKey'] ?? ''));
$meta      = isset($d['meta']) ? json_encode($d['meta']) : null;

if (!in_array($channel, ['whatsapp', 'email'], true)) fail('channel must be whatsapp or email');
if ($recipient === '')        fail('missing recipient');
if (trim($bodyText) === '')   fail('missing body');
if (strlen($bodyText) > 20000) fail('message too long');

$schedSql = $sched !== '' ? gmdate('Y-m-d H:i:s', strtotime($sched)) : null;
$id = 'nt_' . bin2hex(random_bytes(8));

// A dedupe key makes re-queuing a no-op (the UNIQUE key catches it); without one
// every call is a fresh row.
$sql = 'INSERT INTO notifications (id, scheduled_at, channel, recipient, subject, body, template, meta, dedupe_key)
        VALUES (?,?,?,?,?,?,?,?,?)'
     . ($dedupe !== '' ? ' ON DUPLICATE KEY UPDATE id = id' : '');

$stmt = db()->prepare($sql);
$stmt->execute([$id, $schedSql, $channel, $recipient, $subject, $bodyText, $template, $meta, $dedupe !== '' ? $dedupe : null]);

echo json_encode(['ok' => true, 'queued' => $stmt->rowCount() > 0, 'id' => $id]);
