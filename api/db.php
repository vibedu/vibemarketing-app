<?php
/* Shared helpers: DB connection, auth, JSON body, CORS. */
require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
// App is same-origin (app.vibemarketing.in), but allow the headers we use.
/* Only our own app may call the API from a browser. This was '*', which let any
   website on the internet issue requests with the public app key. */
$ALLOWED_ORIGINS = ['https://app.vibemarketing.in', 'https://vibemarketing.in'];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $ALLOWED_ORIGINS, true)) {
  header('Access-Control-Allow-Origin: ' . $origin);
  header('Vary: Origin');
} elseif ($origin === '') {
  // Same-origin requests and non-browser callers (Razorpay's webhook) send no Origin.
  header('Access-Control-Allow-Origin: https://app.vibemarketing.in');
}
header('Access-Control-Allow-Headers: Content-Type, X-Api-Key, X-Admin-Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

function db() {
  static $pdo = null;
  if ($pdo === null) {
    $pdo = new PDO(
      'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
      DB_USER, DB_PASS,
      [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
       PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
  }
  return $pdo;
}

function require_key() {
  $key = $_SERVER['HTTP_X_API_KEY'] ?? ($_GET['key'] ?? '');
  if (!is_string($key) || !hash_equals(API_KEY, $key)) {
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized']);
    exit;
  }
}

function body() {
  $raw = file_get_contents('php://input');
  $d = json_decode($raw, true);
  return is_array($d) ? $d : [];
}

/* Returns the admin row for a valid, unexpired session token, or null.
   Extends the session (sliding 30-day expiry) on each valid use. */
function current_admin() {
  $t = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
  if (!is_string($t) || strlen($t) < 32) return null;
  $stmt = db()->prepare(
    'SELECT a.id, a.email, a.name, a.role
       FROM admin_sessions s JOIN admins a ON a.id = s.admin_id
      WHERE s.token = ? AND s.expires_at > UTC_TIMESTAMP() LIMIT 1'
  );
  $stmt->execute([$t]);
  $row = $stmt->fetch();
  if (!$row) return null;
  db()->prepare('UPDATE admin_sessions SET expires_at = ? WHERE token = ?')
      ->execute([gmdate('Y-m-d H:i:s', time() + 30 * 24 * 3600), $t]);
  return $row;
}

/* Admin-only endpoints: baseline key AND a valid admin session token. */
function require_admin() {
  require_key();
  if (!current_admin()) {
    http_response_code(401);
    echo json_encode(['error' => 'admin auth required']);
    exit;
  }
}

/* Access levels: Super Admin > Admin > staff (Manager, Finance, Salesperson).
   Accounts made before these existed are stored as 'Director' (or blank) and
   'Field manager'; they are read as Super Admin and Manager, so nothing has to
   be changed in the database for them to keep working. */
const STAFF_ROLES = ['Manager', 'Finance', 'Salesperson'];
function role_norm($r) {
  $r = trim((string) $r);
  if ($r === '' || $r === 'Director') return 'Super Admin';
  if ($r === 'Field manager') return 'Manager';
  return in_array($r, ['Super Admin', 'Admin', 'Manager', 'Finance', 'Salesperson'], true) ? $r : 'Salesperson';
}
function role_of($a) { return role_norm($a['role'] ?? ''); }

/* The signed-in account, if its level is one of $roles; otherwise stop. */
function require_role(array $roles) {
  $a = current_admin();
  if (!$a) { http_response_code(401); echo json_encode(['error' => 'admin auth required']); exit; }
  if (!in_array(role_of($a), $roles, true)) {
    http_response_code(403);
    echo json_encode(['error' => 'your login is not allowed to do this']);
    exit;
  }
  return $a;
}
function require_director() { return require_role(['Super Admin']); }   // older name, kept for callers

function fail($msg, $code = 400) {
  http_response_code($code);
  echo json_encode(['error' => $msg]);
  exit;
}
