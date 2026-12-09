-- Outbound notification queue for the background delivery worker
-- (api/cron_notify.php). Run once in phpMyAdmin with the app database
-- selected. Safe to re-run.
--
-- Reminders used to fire only as a browser pop-up while someone had the app
-- open. A row here is a message the server promises to actually send (WhatsApp
-- or email), on its own schedule, whether or not anyone is looking.
CREATE TABLE IF NOT EXISTS notifications (
  id            VARCHAR(64) PRIMARY KEY,
  created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  scheduled_at  DATETIME NULL,                   -- send at/after this UTC time (NULL = as soon as possible)
  channel       VARCHAR(16)  NOT NULL,           -- whatsapp | email
  recipient     VARCHAR(190) NOT NULL,           -- phone digits (WhatsApp) or email address
  subject       VARCHAR(255) DEFAULT '',         -- email subject (ignored for WhatsApp)
  body          TEXT NOT NULL,
  template      VARCHAR(80)  DEFAULT '',          -- WhatsApp template name, if the provider needs one
  meta          TEXT,                             -- JSON: order_id, kind, etc. (audit only)
  dedupe_key    VARCHAR(190) DEFAULT NULL,        -- the same reminder is queued once; NULL = never deduped
  status        VARCHAR(16)  DEFAULT 'queued',    -- queued | sent | failed | skipped
  attempts      INT          DEFAULT 0,
  last_error    VARCHAR(255) DEFAULT '',
  sent_at       DATETIME NULL,
  UNIQUE KEY uq_notify_dedupe (dedupe_key),       -- MySQL allows many NULLs, so un-keyed rows never collide
  INDEX idx_notify_due (status, scheduled_at)
);
