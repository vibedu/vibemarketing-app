<?php
/* POST /api/razorpay_webhook.php
   Called by Razorpay when a payment link is paid. This endpoint is public
   (Razorpay has no app key), so the ONLY thing that authenticates it is the
   HMAC signature — an unverified request is rejected outright.

   Set up: Razorpay Dashboard → Settings → Webhooks → add
     URL:    https://app.vibemarketing.in/api/razorpay_webhook.php
     Secret: the same string as RAZORPAY_WEBHOOK_SECRET in api/config.php
     Events: payment_link.paid, payment_link.cancelled, payment_link.expired,
             payment.captured, payment.failed
     (paid/captured record the payment; cancelled/expired/failed raise a
      follow-up alert in the app. Subscribe whichever you want to act on.) */
require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

function wh_done($msg, $code = 200) { http_response_code($code); echo json_encode(['status' => $msg]); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') wh_done('method not allowed', 405);

$raw = file_get_contents('php://input');
$sig = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';

if (!defined('RAZORPAY_WEBHOOK_SECRET') || RAZORPAY_WEBHOOK_SECRET === ''
    || strpos(RAZORPAY_WEBHOOK_SECRET, 'REPLACE') !== false) {
  wh_done('webhook secret not configured', 503);
}
if (!is_string($sig) || $sig === '' || !hash_equals(hash_hmac('sha256', $raw, RAZORPAY_WEBHOOK_SECRET), $sig)) {
  wh_done('invalid signature', 401);
}

// Signature is good — only now do we touch the database.
require __DIR__ . '/db.php';

$d     = json_decode($raw, true);
$event = $d['event'] ?? '';
$ent   = $d['payload'] ?? [];

$linkId  = $ent['payment_link']['entity']['id']           ?? '';
$refId   = $ent['payment_link']['entity']['reference_id'] ?? '';
$payId   = $ent['payment']['entity']['id']                ?? '';
$method  = $ent['payment']['entity']['method']            ?? '';
$amount  = isset($ent['payment']['entity']['amount']) ? (int) round($ent['payment']['entity']['amount'] / 100) : null;
$errDesc = trim((string) ($ent['payment']['entity']['error_description'] ?? ''));

const PAID_EVENTS = ['payment_link.paid', 'payment.captured'];
const FAIL_EVENTS = ['payment.failed', 'payment_link.cancelled', 'payment_link.expired'];

/* ---- a payment landed ---------------------------------------------------- */
if (in_array($event, PAID_EVENTS, true)) {
  if ($linkId === '' && $refId === '') wh_done('nothing to match');

  // Mark our row paid. Only rows still 'created' are updated, so a repeated
  // webhook (Razorpay retries) cannot double-record a payment.
  $sql = $refId !== ''
    ? 'UPDATE payments SET status = "paid", payment_id = ?, method = ?, paid_at = UTC_TIMESTAMP()'
      . ($amount !== null ? ', amount = ?' : '') . ' WHERE id = ? AND status <> "paid"'
    : 'UPDATE payments SET status = "paid", payment_id = ?, method = ?, paid_at = UTC_TIMESTAMP()'
      . ($amount !== null ? ', amount = ?' : '') . ' WHERE link_id = ? AND status <> "paid"';

  $args = [$payId, $method];
  if ($amount !== null) $args[] = $amount;
  $args[] = $refId !== '' ? $refId : $linkId;

  $stmt = db()->prepare($sql);
  $stmt->execute($args);

  wh_done($stmt->rowCount() ? 'recorded' : 'already recorded');
}

/* ---- a payment failed, or its link was cancelled / expired --------------- *
   The office needs to know a customer tried to pay and couldn't (or that a
   link is now dead), so they can follow up. We DON'T write this into the
   payments table's status column — that is created/paid/cancelled only — we
   drop a one-line alert into the generic records table (kind "payfail"), which
   the app pulls and surfaces like any other synced record. A failed ATTEMPT
   leaves the link still payable, so only an actual cancel marks our row. */
if (in_array($event, FAIL_EVENTS, true)) {
  if ($linkId === '' && $refId === '' && $payId === '') wh_done('nothing to match');

  // Fill in the customer / campaign from our own row — Razorpay's failure
  // payload may carry only the id.
  $row = null;
  if ($refId !== '' || $linkId !== '') {
    $q = db()->prepare('SELECT id, order_id, order_no, vendor_name, amount FROM payments WHERE '
      . ($refId !== '' ? 'id' : 'link_id') . ' = ? LIMIT 1');
    $q->execute([$refId !== '' ? $refId : $linkId]);
    $row = $q->fetch() ?: null;
  }
  $amt   = $amount !== null ? $amount : ($row ? (int) $row['amount'] : null);
  $label = $event === 'payment.failed' ? 'Payment attempt failed'
         : ($event === 'payment_link.expired' ? 'Payment link expired' : 'Payment link cancelled');

  // Stable id from the attempt/link so a Razorpay retry of the SAME event
  // dedupes instead of raising the alert twice.
  $pfId = 'pf_' . substr(hash('sha256', ($payId !== '' ? $payId : ($linkId !== '' ? $linkId : $refId)) . '|' . $event), 0, 20);
  $data = json_encode([
    'id' => $pfId, 'event' => $event, 'label' => $label, 'reason' => $errDesc,
    'paymentId' => $payId, 'linkId' => $linkId, 'ref' => $refId,
    'orderId' => $row['order_id'] ?? '', 'orderNo' => $row['order_no'] ?? '',
    'vendorName' => $row['vendor_name'] ?? '', 'amount' => $amt, 'at' => gmdate('c'),
  ]);

  // Insert once. ON DUPLICATE ... id = id is a no-op, so a retry never bumps
  // updated_at — which would otherwise resurrect an alert the office already
  // dismissed (a dismissal is a newer tombstone; last-write-wins keeps it gone).
  $ins = db()->prepare(
    'INSERT INTO records (kind, id, updated_at, deleted, data)
     VALUES ("payfail", ?, UTC_TIMESTAMP(), 0, ?)
     ON DUPLICATE KEY UPDATE id = id'
  );
  $ins->execute([$pfId, $data]);

  if ($event === 'payment_link.cancelled' && ($refId !== '' || $linkId !== '')) {
    $sqlC = 'UPDATE payments SET status = "cancelled" WHERE '
      . ($refId !== '' ? 'id' : 'link_id') . ' = ? AND status = "created"';
    db()->prepare($sqlC)->execute([$refId !== '' ? $refId : $linkId]);
  }

  wh_done($ins->rowCount() ? 'failure recorded' : 'already recorded');
}

wh_done('ignored');
