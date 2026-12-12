<?php
/* TEMPLATE ONLY. The real config.php lives only on the server (never in git).
   To set up a fresh server, copy this to config.php and fill in the DB values. */

define('DB_HOST', 'localhost');
define('DB_NAME', 'REPLACE_WITH_DB_NAME');   // e.g. u350687320_vibeapp
define('DB_USER', 'REPLACE_WITH_DB_USER');
define('DB_PASS', 'REPLACE_WITH_DB_PASSWORD');

// Shared key the app sends with every request (already baked into the app — NOT secret).
define('API_KEY', '4e6447365c464425131eddf1291d83a5ceff9d40c5cf29f9');

// One-time setup code for creating the FIRST admin account. Pick something only you
// know. It is only usable until an admin exists, then it stops working. Server-only.
define('ADMIN_SETUP_KEY', 'CHANGE_ME_to_a_secret_only_you_know');

define('UPLOAD_DIR', __DIR__ . '/../uploads');
define('UPLOAD_URL', '/uploads');

/* ---- Razorpay ----------------------------------------------------------
   From the Razorpay Dashboard → Settings → API Keys. The SECRET must never
   leave the server (this file is not in git). Start with TEST keys
   (rzp_test_...), confirm a payment end to end, then switch to LIVE.
   The webhook secret is the one you type when creating the webhook at
   Dashboard → Settings → Webhooks. */
define('RAZORPAY_KEY_ID',         'rzp_test_REPLACE_ME');
define('RAZORPAY_KEY_SECRET',     'REPLACE_WITH_RAZORPAY_KEY_SECRET');
define('RAZORPAY_WEBHOOK_SECRET', 'REPLACE_WITH_WEBHOOK_SECRET');

/* ---- Database migrations ------------------------------------------------
   Powers api/migrate.php, which applies the db/migrations/*.sql files and records
   which have run — so a schema change ships with the code instead of a manual
   "paste this SQL into phpMyAdmin" step. Set this to a long random string known
   only to you and the migrate URL, then hit migrate.php once after each deploy
   (see the header of api/migrate.php). The first run against the existing live
   database just baselines it (records the current schema, changes nothing). */
define('MIGRATE_SECRET', 'REPLACE_WITH_A_LONG_RANDOM_STRING');

/* ---- Background notification delivery -----------------------------------
   Powers api/cron_notify.php, the worker that actually sends queued reminders
   (WhatsApp + email) on a schedule, so they go out even when nobody has the
   app open. See db/db-notifications.sql and the header of api/cron_notify.php.

   CRON_SECRET: a long random string ONLY you and the cron job know. The worker
   refuses to run without it. Generate one and paste it into the cron URL too. */
define('CRON_SECRET', 'REPLACE_WITH_A_LONG_RANDOM_STRING');

/* Email goes out through PHP mail(), which works on Hostinger with no extra
   service — just set the From address and name shown to recipients. */
define('NOTIFY_FROM_EMAIL', 'no-reply@vibemarketing.in');
define('NOTIFY_FROM_NAME',  'Vibe Marketing');

/* WhatsApp needs a provider (a BSP, or a thin middleware over the Meta Cloud
   API). Leave these as-is to keep WhatsApp OFF — the worker then skips WhatsApp
   rows cleanly and still sends email. When ready, point the URL at your
   provider's send endpoint and paste its API key; adjust the JSON shape in
   cn_whatsapp() inside api/cron_notify.php if the provider expects something
   different from { to, message, template }. */
define('WHATSAPP_API_URL', 'REPLACE_WITH_PROVIDER_SEND_URL');
define('WHATSAPP_API_KEY', 'REPLACE_WITH_PROVIDER_API_KEY');

/* ---- Failure alerts (optional) ------------------------------------------
   Where to tell the office when an automatic message can't be delivered after
   its retries — so a broken provider or a wrong number is noticed in minutes,
   not when a customer complains. The worker raises at most one alert per day.
   Leave these as REPLACE to keep failure alerts OFF. Set the email (works via
   mail() like the rest), and the WhatsApp number too if you want it on WhatsApp
   — put the office/developer's own contact here, not a customer's. */
define('ALERT_EMAIL',    'REPLACE_WITH_OPS_ALERT_EMAIL');
define('ALERT_WHATSAPP', 'REPLACE_WITH_OPS_ALERT_WHATSAPP_NUMBER');
