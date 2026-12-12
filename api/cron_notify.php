<?php
/* GET /api/cron_notify.php?key=CRON_SECRET   (POST works too)

   The background delivery worker. A scheduler (Hostinger cron) hits this on a
   fixed interval and it actually SENDS the due queued notifications — WhatsApp
   and email — with retries. This is what makes a reminder reliable: it goes out
   even when nobody has the app open. The endpoint is public, authenticated only
   by the secret, the same idea as the Razorpay webhook.

   Set up:
     1. Run db/db-notifications.sql once in phpMyAdmin.
     2. In api/config.php set CRON_SECRET, and the NOTIFY_* / WHATSAPP_* values
        for whichever channels you use (email works through PHP mail() with just
        a From address; WhatsApp needs a provider URL + key).
     3. hPanel -> Advanced -> Cron Jobs, every 5 minutes:
          wget -q -O /dev/null "https://app.vibemarketing.in/api/cron_notify.php?key=YOUR_CRON_SECRET"

   It is safe to run before step 2: with nothing configured it simply reports
   that it sent nothing. Each run processes a bounded batch, so it never ties up
   the server; the next run picks up the rest. */
require __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

function cn_done($o) { echo json_encode($o); exit; }

$key = $_GET['key'] ?? ($_SERVER['HTTP_X_CRON_KEY'] ?? '');
if (!defined('CRON_SECRET') || CRON_SECRET === '' || strpos(CRON_SECRET, 'REPLACE') !== false) {
  http_response_code(503); cn_done(['error' => 'cron secret not configured in api/config.php']);
}
if (!is_string($key) || !hash_equals(CRON_SECRET, $key)) {
  http_response_code(401); cn_done(['error' => 'unauthorized']);
}

require __DIR__ . '/db.php';
try { db()->query('SELECT 1 FROM notifications LIMIT 1'); }
catch (Throwable $e) { http_response_code(503); cn_done(['error' => 'notifications table missing — run db/db-notifications.sql']); }

$MAX_ATTEMPTS = 5;
$BATCH        = 40;

$stmt = db()->prepare(
  "SELECT * FROM notifications
    WHERE status = 'queued' AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
    ORDER BY created_at ASC LIMIT $BATCH"
);
$stmt->execute();
$rows = $stmt->fetchAll();

$sent = 0; $retry = 0; $failed = 0; $skipped = 0;
$failedNotes = [];   // genuine delivery failures this run, for the health alert
foreach ($rows as $r) {
  list($ok, $err, $skip) = cn_send($r);

  if ($skip) {
    db()->prepare("UPDATE notifications SET status = 'skipped', last_error = ?, attempts = attempts + 1 WHERE id = ?")
        ->execute([substr((string) $err, 0, 250), $r['id']]);
    $skipped++;
    continue;
  }
  if ($ok) {
    db()->prepare("UPDATE notifications SET status = 'sent', sent_at = UTC_TIMESTAMP(), attempts = attempts + 1, last_error = '' WHERE id = ?")
        ->execute([$r['id']]);
    $sent++;
  } else {
    $att = (int) $r['attempts'] + 1;
    $fin = $att >= $MAX_ATTEMPTS ? 'failed' : 'queued';   // keep retrying until the cap, then give up
    db()->prepare("UPDATE notifications SET status = ?, attempts = ?, last_error = ? WHERE id = ?")
        ->execute([$fin, $att, substr((string) $err, 0, 250), $r['id']]);
    if ($fin === 'failed') {
      $failed++;
      // A health alert that itself failed must never raise another one, or one
      // broken channel would loop forever. Those carry a 'health-' dedupe key.
      if (strpos((string) $r['dedupe_key'], 'health-') !== 0) {
        $failedNotes[] = $r['channel'] . ' to ' . $r['recipient'] . ' (' . substr((string) $err, 0, 60) . ')';
      }
    } else {
      $retry++;
    }
  }
}

// A message that exhausted its retries is otherwise dropped in silence — tell the
// office, so a broken provider or a bad number is noticed in minutes, not when a
// customer complains. One alert per day; it is sent on the next run.
if ($failedNotes) cn_raise_health($failedNotes);

cn_done(['ok' => true, 'picked' => count($rows), 'sent' => $sent, 'retrying' => $retry, 'failed' => $failed, 'skipped' => $skipped]);

/* ---- health alert -------------------------------------------------------- *
   When automatic messages can't be delivered, raise ONE alert to the office's
   ops contact (ALERT_EMAIL / ALERT_WHATSAPP in config.php), deduped per day. If
   no ops contact is set, nothing is raised — the feature is opt-in like the rest.
   The alert goes through the same queue and is sent on the next run. */
function cn_raise_health($notes) {
  $email = (defined('ALERT_EMAIL') && ALERT_EMAIL && strpos(ALERT_EMAIL, 'REPLACE') === false) ? ALERT_EMAIL : '';
  $wa    = (defined('ALERT_WHATSAPP') && ALERT_WHATSAPP && strpos(ALERT_WHATSAPP, 'REPLACE') === false) ? ALERT_WHATSAPP : '';
  if ($email === '' && $wa === '') return;
  $day  = gmdate('Y-m-d');
  $n    = count($notes);
  $list = implode('; ', array_slice($notes, 0, 8)) . ($n > 8 ? '; and more' : '');
  $body = 'Vibe Marketing: ' . $n . ' automatic message' . ($n === 1 ? '' : 's')
        . ' could not be delivered after repeated tries today (' . $day . '). Affected: ' . $list
        . '. Please check the delivery setup (email From / WhatsApp provider) and the recipients.';
  $subject = 'Vibe Marketing: ' . $n . ' message' . ($n === 1 ? '' : 's') . ' failed to send';
  if ($email !== '') cn_enqueue_health('email', $email, $subject, $body, 'health-faildelivery-em-' . $day);
  if ($wa !== '')    cn_enqueue_health('whatsapp', $wa, '', $body, 'health-faildelivery-wa-' . $day);
}

function cn_enqueue_health($channel, $to, $subject, $body, $dedupe) {
  try {
    $id = 'nt_' . bin2hex(random_bytes(8));
    db()->prepare(
      "INSERT INTO notifications (id, channel, recipient, subject, body, template, meta, dedupe_key, status)
       VALUES (?, ?, ?, ?, ?, '', '{\"kind\":\"health\"}', ?, 'queued')
       ON DUPLICATE KEY UPDATE id = id"
    )->execute([$id, $channel, $to, (string) $subject, (string) $body, $dedupe]);
  } catch (Throwable $e) { /* never let alerting break the worker */ }
}

/* ---- senders ------------------------------------------------------------- *
   Each returns [ok(bool), error(string), skip(bool)]. skip = a permanent reason
   not to send (bad address, channel not configured) — not an error to retry. */
function cn_send($r) {
  $ch = $r['channel'];
  if ($ch === 'email')    return cn_email($r['recipient'], $r['subject'], $r['body']);
  if ($ch === 'whatsapp') return cn_whatsapp($r['recipient'], $r['body'], $r['template']);
  return [false, 'unknown channel', true];
}

function cn_email($to, $subject, $bodyText) {
  $to = trim((string) $to);
  if ($to === '' || strpos($to, '@') === false) return [false, 'not an email address', true];
  $from = (defined('NOTIFY_FROM_EMAIL') && NOTIFY_FROM_EMAIL && strpos(NOTIFY_FROM_EMAIL, 'REPLACE') === false)
    ? NOTIFY_FROM_EMAIL : ('no-reply@' . preg_replace('/[^a-z0-9.\-]/i', '', ($_SERVER['HTTP_HOST'] ?? 'vibemarketing.in')));
  $name = (defined('NOTIFY_FROM_NAME') && NOTIFY_FROM_NAME) ? NOTIFY_FROM_NAME : 'Vibe Marketing';
  $headers = 'From: ' . $name . ' <' . $from . ">\r\n"
           . "MIME-Version: 1.0\r\n"
           . "Content-Type: text/plain; charset=UTF-8\r\n";
  $ok = @mail($to, $subject !== '' ? $subject : 'Vibe Marketing', (string) $bodyText, $headers, '-f' . $from);
  return $ok ? [true, '', false] : [false, 'mail() was refused by the server', false];
}

function cn_whatsapp($to, $bodyText, $template) {
  $to = preg_replace('/\D/', '', (string) $to);
  if ($to === '') return [false, 'not a phone number', true];
  if (strlen($to) === 10) $to = '91' . $to;      // bare Indian mobile -> add country code

  $urlOk = defined('WHATSAPP_API_URL') && WHATSAPP_API_URL !== '' && strpos(WHATSAPP_API_URL, 'REPLACE') === false;
  $keyOk = defined('WHATSAPP_API_KEY') && WHATSAPP_API_KEY !== '' && strpos(WHATSAPP_API_KEY, 'REPLACE') === false;
  if (!$urlOk || !$keyOk) return [false, 'WhatsApp not configured', true];   // skip, don't retry

  // Generic JSON POST. Most providers (and a small middleware over the Meta Cloud
  // API) accept to / message / template; adjust this one function if yours differs.
  $payload = json_encode(['to' => $to, 'message' => (string) $bodyText, 'template' => (string) $template]);
  $ch = curl_init(WHATSAPP_API_URL);
  curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $payload,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . WHATSAPP_API_KEY],
  ]);
  $res  = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $cerr = curl_error($ch);
  curl_close($ch);

  if ($res === false)             return [false, 'curl: ' . $cerr, false];
  if ($code < 200 || $code >= 300) return [false, 'provider returned HTTP ' . $code . ': ' . substr((string) $res, 0, 120), false];
  return [true, '', false];
}
