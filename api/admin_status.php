<?php
/* GET /api/admin_status.php -> whether an admin exists yet, and whether setup is enabled.
   The app uses this to decide between the login screen and the first-time setup screen. */
require __DIR__ . '/db.php';
require_key();

$n = (int) db()->query('SELECT COUNT(*) AS c FROM admins')->fetch()['c'];
// When the caller is signed in, say who they are: the app assigns leads by email
// and picks up a changed access level without a fresh login.
$me = current_admin();
echo json_encode([
  'me'            => $me ? ['email' => $me['email'], 'name' => $me['name'] !== '' ? $me['name'] : $me['email'], 'role' => role_of($me)] : null,
  'configured'    => $n > 0,
  'setup_enabled' => defined('ADMIN_SETUP_KEY') && ADMIN_SETUP_KEY !== '' && ADMIN_SETUP_KEY !== 'CHANGE_ME_to_a_secret_only_you_know',
]);
