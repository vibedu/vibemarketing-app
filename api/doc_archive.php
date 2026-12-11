<?php
/* Immutable archive of issued customer documents (quotations, proforma & tax
   invoices, credit/debit notes) — an audit copy of exactly what was sent.

   POST /api/doc_archive.php            (JSON, admin)  -> archive one PDF
     { id, kind, doc_no, order_id, vendor_name, title, file_name, total,
       pdf_data: "data:application/pdf;base64,..." }
     First copy per (kind, doc_no, order_id) wins and is never overwritten, so a
     later price change can't rewrite a document the customer already holds.
   GET  /api/doc_archive.php            (admin)        -> list (newest first)
     optional: ?since=ISO  ?order_id=..  ?kind=..
   GET  /api/doc_archive.php?file=<id>  (admin)        -> stream that PDF

   PDFs live under uploads/docs with an .htaccess deny, so the bytes are only ever
   served back through this authed endpoint, never by a public /uploads URL. */
require __DIR__ . '/db.php';

const DOC_KINDS = ['quotation', 'proforma', 'invoice', 'credit-note', 'debit-note', 'receipt'];

function da_dir() {
  $dir = UPLOAD_DIR . '/docs';
  if (!is_dir($dir)) {
    @mkdir($dir, 0755, true);
    // Block direct web access; the authed GET below is the only way in.
    @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
  }
  return $dir;
}

function da_ensure_table() {
  db()->exec(
    'CREATE TABLE IF NOT EXISTS doc_archive (
       id           VARCHAR(40)   NOT NULL,
       at           DATETIME      NOT NULL,
       kind         VARCHAR(32)   NOT NULL,
       doc_no       VARCHAR(64)   NOT NULL,
       order_id     VARCHAR(64)   NOT NULL DEFAULT "",
       vendor_name  VARCHAR(190)  NOT NULL DEFAULT "",
       title        VARCHAR(190)  NOT NULL DEFAULT "",
       file_name    VARCHAR(190)  NOT NULL DEFAULT "",
       path         VARCHAR(190)  NOT NULL,
       sha256       CHAR(64)      NOT NULL DEFAULT "",
       total        DECIMAL(14,2) NOT NULL DEFAULT 0,
       issued_by    VARCHAR(190)  NOT NULL DEFAULT "",
       issued_by_id VARCHAR(40)   NOT NULL DEFAULT "",
       PRIMARY KEY (id),
       UNIQUE KEY uniq_doc (kind, doc_no, order_id)
     ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
  );
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* ---- stream one archived PDF (authed) --------------------------------- */
if ($method === 'GET' && isset($_GET['file'])) {
  require_admin();
  da_ensure_table();
  $stmt = db()->prepare('SELECT path, file_name FROM doc_archive WHERE id = ? LIMIT 1');
  $stmt->execute([(string) $_GET['file']]);
  $row = $stmt->fetch();
  if (!$row) fail('not found', 404);
  $full = da_dir() . '/' . basename($row['path']);
  if (!is_file($full)) fail('file missing', 410);
  header_remove('Content-Type');
  header('Content-Type: application/pdf');
  header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $row['file_name'] ?: 'document.pdf') . '"');
  header('Content-Length: ' . filesize($full));
  header('X-Content-Type-Options: nosniff');
  readfile($full);
  exit;
}

/* ---- list the archive (authed) ---------------------------------------- */
if ($method === 'GET') {
  require_admin();
  da_ensure_table();
  $sql = 'SELECT id, at, kind, doc_no, order_id, vendor_name, title, file_name, total, issued_by
            FROM doc_archive WHERE 1=1';
  $params = [];
  if (!empty($_GET['since']))    { $sql .= ' AND at > ?';       $params[] = gmdate('Y-m-d H:i:s', strtotime($_GET['since'])); }
  if (!empty($_GET['order_id'])) { $sql .= ' AND order_id = ?'; $params[] = (string) $_GET['order_id']; }
  if (!empty($_GET['kind']))     { $sql .= ' AND kind = ?';     $params[] = (string) $_GET['kind']; }
  $sql .= ' ORDER BY at DESC LIMIT 500';
  $stmt = db()->prepare($sql);
  $stmt->execute($params);
  echo json_encode($stmt->fetchAll());
  exit;
}

/* ---- archive one issued document (authed) ----------------------------- */
if ($method === 'POST') {
  $admin = current_admin();        // require_admin, but keep the row for issued_by
  require_admin();
  da_ensure_table();
  $d = body();

  $kind = (string) ($d['kind'] ?? '');
  if (!in_array($kind, DOC_KINDS, true)) fail('unknown document kind');
  $docNo   = substr(trim((string) ($d['doc_no'] ?? '')), 0, 64);
  $orderId = substr((string) ($d['order_id'] ?? ''), 0, 64);
  if ($docNo === '') fail('missing document number');

  // Immutable: first copy per (kind, doc_no, order_id) stays. A re-send is a no-op.
  $stmt = db()->prepare('SELECT id FROM doc_archive WHERE kind = ? AND doc_no = ? AND order_id = ? LIMIT 1');
  $stmt->execute([$kind, $docNo, $orderId]);
  $existing = $stmt->fetchColumn();
  if ($existing) { echo json_encode(['ok' => true, 'existed' => true, 'id' => $existing]); exit; }

  $data = (string) ($d['pdf_data'] ?? '');
  if (!preg_match('#^data:application/pdf;base64,#', $data)) fail('expected a PDF data URL');
  $bin = base64_decode(substr($data, strpos($data, ',') + 1));
  if ($bin === false || strlen($bin) < 100) fail('bad PDF data');
  if (strlen($bin) > 8 * 1024 * 1024) fail('PDF too large');

  $name = 'd_' . bin2hex(random_bytes(10)) . '.pdf';
  if (file_put_contents(da_dir() . '/' . $name, $bin) === false) fail('cannot save document', 500);

  $id = substr((string) ($d['id'] ?? ''), 0, 40);
  if ($id === '') $id = 'da_' . bin2hex(random_bytes(10));

  try {
    $stmt = db()->prepare(
      'INSERT INTO doc_archive
         (id, at, kind, doc_no, order_id, vendor_name, title, file_name, path, sha256, total, issued_by, issued_by_id)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
    );
    $stmt->execute([
      $id,
      gmdate('Y-m-d H:i:s'),
      $kind,
      $docNo,
      $orderId,
      substr((string) ($d['vendor_name'] ?? ''), 0, 190),
      substr((string) ($d['title'] ?? ''), 0, 190),
      substr((string) ($d['file_name'] ?? ''), 0, 190),
      $name,
      hash('sha256', $bin),
      round((float) ($d['total'] ?? 0), 2),
      substr((string) ($admin['name'] ?? ''), 0, 190),
      substr((string) ($admin['id'] ?? ''), 0, 40),
    ]);
  } catch (Throwable $e) {
    // A race lost the unique-key contest: another request archived it first.
    @unlink(da_dir() . '/' . $name);
    echo json_encode(['ok' => true, 'existed' => true]);
    exit;
  }

  echo json_encode(['ok' => true, 'existed' => false, 'id' => $id]);
  exit;
}

fail('method not allowed', 405);
