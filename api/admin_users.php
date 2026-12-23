<?php
/* Office logins. A Super Admin may add, see and remove any login; an Admin may
   add and remove staff logins (Manager, Finance, Salesperson) only. Passwords are never returned or logged — only the hash is
   stored, and a forgotten one is fixed by deleting the account and making it
   again.

   GET    /api/admin_users.php                          -> [{id,email,name,role,created_at}]
   POST   /api/admin_users.php {email,password,name,role}-> create
   POST   /api/admin_users.php {rename_id,name}          -> change a login's display name
   POST   /api/admin_users.php {username_id,username}     -> change a login's username (sign-in id)
   POST   /api/admin_users.php {delete_id}               -> remove that account
*/
require __DIR__ . '/db.php';
$me      = require_role(['Super Admin', 'Admin']);
$myRole  = role_of($me);
// the levels this account may create or remove
$canSet  = $myRole === 'Super Admin' ? array_merge(['Super Admin', 'Admin'], STAFF_ROLES) : STAFF_ROLES;

/* Say plainly when the role column hasn't been added yet, rather than dying
   with an empty 500 that reaches the app as "could not load". */
try { db()->query('SELECT role FROM admins LIMIT 1'); }
catch (Throwable $e) {
  http_response_code(503);
  echo json_encode(['error' => 'Run db/db-admin-roles.sql in phpMyAdmin first.']);
  exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
  $rows = db()->query('SELECT id, email, name, role, created_at FROM admins ORDER BY id ASC')->fetchAll();
  foreach ($rows as &$r) { $r['id'] = (int) $r['id']; $r['role'] = role_norm($r['role']); }
  echo json_encode($rows);
  exit;
}

if ($method === 'POST') {
  $d  = body();

  // ---- remove an account ----
  if (isset($d['delete_id'])) {
    $id = (int) $d['delete_id'];
    if ($id <= 0) fail('which account?');
    if ($id === (int) $me['id']) fail('you cannot delete the account you are signed in with');
    // Never leave the business with no way in.
    $dirs = (int) db()->query("SELECT COUNT(*) AS c FROM admins WHERE role IN ('Director', '', 'Super Admin')")->fetch()['c'];
    $row  = db()->prepare('SELECT role FROM admins WHERE id = ? LIMIT 1');
    $row->execute([$id]);
    $victim = $row->fetch();
    if (!$victim) fail('no such account', 404);
    if (!in_array(role_norm($victim['role']), $canSet, true)) fail('only a Super Admin can remove that login', 403);
    if (role_norm($victim['role']) === 'Super Admin' && $dirs <= 1) fail('that is the only Super Admin account left');
    db()->prepare('DELETE FROM admin_sessions WHERE admin_id = ?')->execute([$id]);
    db()->prepare('DELETE FROM admins WHERE id = ?')->execute([$id]);
    echo json_encode(['ok' => true]);
    exit;
  }

  // ---- rename an account (display name only) ----
  if (isset($d['rename_id'])) {
    $id   = (int) $d['rename_id'];
    $name = trim((string) ($d['name'] ?? ''));
    if ($id <= 0) fail('which account?');
    if ($name === '') fail('enter a name');
    if (mb_strlen($name) > 60) fail('name is too long (60 characters max)');
    $row = db()->prepare('SELECT role FROM admins WHERE id = ? LIMIT 1');
    $row->execute([$id]);
    $target = $row->fetch();
    if (!$target) fail('no such account', 404);
    // You may rename your own account, or any login whose level you manage.
    if ($id !== (int) $me['id'] && !in_array(role_norm($target['role']), $canSet, true)) fail('only a Super Admin can rename that login', 403);
    db()->prepare('UPDATE admins SET name = ? WHERE id = ?')->execute([$name, $id]);
    echo json_encode(['ok' => true]);
    exit;
  }

  // ---- change an account's username (the sign-in id) ----
  // The username lives in the `admins.email` column (see the create note below).
  // Same validation as create, and it must stay unique. The display name and role
  // are untouched. Sessions are keyed by admin id, not username, so the account
  // stays signed in and simply uses the new username at the next sign-in.
  if (isset($d['username_id'])) {
    $id       = (int) $d['username_id'];
    $username = strtolower(trim((string) ($d['username'] ?? '')));
    if ($id <= 0) fail('which account?');
    if (!preg_match('/^[a-z0-9._-]{2,40}$/', $username)) fail('username must be 2–40 characters: letters, numbers and . _ - only (no spaces or @)');
    $row = db()->prepare('SELECT role FROM admins WHERE id = ? LIMIT 1');
    $row->execute([$id]);
    $target = $row->fetch();
    if (!$target) fail('no such account', 404);
    // You may change your own username, or that of any login whose level you manage.
    if ($id !== (int) $me['id'] && !in_array(role_norm($target['role']), $canSet, true)) fail('only a Super Admin can change that login', 403);
    // Usernames must be unique across all accounts.
    $q = db()->prepare('SELECT id FROM admins WHERE email = ? AND id <> ? LIMIT 1');
    $q->execute([$username, $id]);
    if ($q->fetch()) fail('that username is already taken', 409);
    db()->prepare('UPDATE admins SET email = ? WHERE id = ?')->execute([$username, $id]);
    echo json_encode(['ok' => true, 'username' => $username]);
    exit;
  }

  // ---- change an account's role (level) ----
  if (isset($d['setrole_id'])) {
    $id   = (int) $d['setrole_id'];
    $role = role_norm((string) ($d['role'] ?? ''));
    if ($id <= 0) fail('which account?');
    if (!in_array($role, $canSet, true)) fail('your login cannot set the ' . $role . ' level', 403);
    $row = db()->prepare('SELECT role FROM admins WHERE id = ? LIMIT 1');
    $row->execute([$id]);
    $target = $row->fetch();
    if (!$target) fail('no such account', 404);
    // You may change a login whose current level you manage.
    if (!in_array(role_norm($target['role']), $canSet, true)) fail('only a Super Admin can change that login', 403);
    // Never leave the business with no Super Admin.
    if (role_norm($target['role']) === 'Super Admin' && $role !== 'Super Admin') {
      $dirs = (int) db()->query("SELECT COUNT(*) AS c FROM admins WHERE role IN ('Director', '', 'Super Admin')")->fetch()['c'];
      if ($dirs <= 1) fail('that is the only Super Admin account left');
    }
    db()->prepare('UPDATE admins SET role = ? WHERE id = ?')->execute([$role, $id]);
    // Drop their sessions so the new level takes effect at the next sign-in.
    db()->prepare('DELETE FROM admin_sessions WHERE admin_id = ?')->execute([$id]);
    echo json_encode(['ok' => true]);
    exit;
  }

  // ---- create an account ----
  // NOTE: logins are USERNAMES, not emails. The identifier is still stored in the
  // `admins.email` column and carried as `email` in the API (kept to avoid a risky
  // rename across every endpoint), but it holds a username like "admin" or "vm01".
  $email = strtolower(trim((string) ($d['email'] ?? '')));   // the username (lower-cased)
  $pass  = (string) ($d['password'] ?? '');
  $name  = trim((string) ($d['name'] ?? ''));
  $role  = role_norm((string) ($d['role'] ?? 'Salesperson'));

  if (!preg_match('/^[a-z0-9._-]{2,40}$/', $email)) fail('username must be 2–40 characters: letters, numbers and . _ - only (no spaces or @)');
  if (strlen($pass) < 8) fail('password must be at least 8 characters');
  if (!in_array($role, $canSet, true)) fail('your login cannot create a ' . $role . ' login', 403);

  $q = db()->prepare('SELECT id FROM admins WHERE email = ? LIMIT 1');
  $q->execute([$email]);
  if ($q->fetch()) fail('that email already has an account', 409);

  db()->prepare('INSERT INTO admins (email, pass_hash, name, role) VALUES (?,?,?,?)')
      ->execute([$email, password_hash($pass, PASSWORD_DEFAULT), $name !== '' ? $name : $email, $role]);

  echo json_encode(['ok' => true]);
  exit;
}

fail('method not allowed', 405);
