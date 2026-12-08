<?php
/* POST /api/lead_check.php {phone, email, skip} -> {ok, matches:[{id, company, stage, ownerName, why}]}

   A salesperson's device holds only their own leads, so it cannot tell that a
   colleague already has the same enquiry. This answers that one question and
   nothing more: it never returns the other lead's phone, email or notes. */
require __DIR__ . '/db.php';
require_admin();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('method not allowed', 405);

$d     = body();
$phone = substr(preg_replace('/\D/', '', (string) ($d['phone'] ?? '')), -10);
$email = strtolower(trim((string) ($d['email'] ?? '')));
$skip  = (string) ($d['skip'] ?? '');
$out   = [];
if (strlen($phone) === 10 || strpos($email, '@') !== false) {
  $rows = db()->query("SELECT id, data FROM records WHERE kind = 'lead' AND deleted = 0")->fetchAll();
  foreach ($rows as $row) {
    if ($row['id'] === $skip) continue;
    $l = json_decode($row['data'], true);
    if (!is_array($l)) continue;
    $why = [];
    if (strlen($phone) === 10 && substr(preg_replace('/\D/', '', (string) ($l['phone'] ?? '')), -10) === $phone) $why[] = 'same mobile';
    if ($email !== '' && strtolower(trim((string) ($l['email'] ?? ''))) === $email) $why[] = 'same email';
    if ($why) {
      $out[] = ['id' => $row['id'], 'company' => (string) ($l['company'] ?? ($l['person'] ?? '')), 'stage' => (string) ($l['stage'] ?? ''),
                'ownerName' => (string) ($l['ownerName'] ?? ''), 'why' => implode(', ', $why)];
    }
    if (count($out) >= 5) break;
  }
}
echo json_encode(['ok' => true, 'matches' => $out]);
