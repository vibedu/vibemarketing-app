-- 0001_drivers.sql
-- The drivers roster / driver files: contact, licence, payroll and bank details.
-- This is the table api/drivers.php reads and writes. Historically it was created
-- by hand and later grew the payroll columns (wage, bank_account, ...) and
-- updated_at via one-off ALTERs that were never captured as code, which is how a
-- live database ended up missing them (api/drivers.php now self-heals that too).
--
-- On an existing live database this migration is ADOPTED AS A BASELINE by
-- api/migrate.php (recorded, not run) because the table is already present, so it
-- changes nothing there. On a fresh database it builds the table in full.
-- Keep this in step with the columns api/drivers.php uses.
CREATE TABLE IF NOT EXISTS drivers (
  id           VARCHAR(64)  NOT NULL,
  name         VARCHAR(128) NOT NULL DEFAULT '',
  phone        VARCHAR(20)  NOT NULL DEFAULT '',
  pin          VARCHAR(16)  NOT NULL DEFAULT '',
  emergency    VARCHAR(20)  NOT NULL DEFAULT '',
  dl           VARCHAR(32)  NOT NULL DEFAULT '',
  dl_expiry    DATE         NULL,
  active       TINYINT(1)   NOT NULL DEFAULT 1,
  photo_url    VARCHAR(255) NOT NULL DEFAULT '',
  dl_front_url VARCHAR(255) NOT NULL DEFAULT '',
  dl_back_url  VARCHAR(255) NOT NULL DEFAULT '',
  wage         INT          NOT NULL DEFAULT 0,
  batta        INT          NOT NULL DEFAULT 0,
  joined       DATE         NULL,
  aadhaar      VARCHAR(32)  NOT NULL DEFAULT '',
  pan          VARCHAR(16)  NOT NULL DEFAULT '',
  address      VARCHAR(255) NOT NULL DEFAULT '',
  bank_account VARCHAR(32)  NOT NULL DEFAULT '',
  ifsc         VARCHAR(16)  NOT NULL DEFAULT '',
  bank_name    VARCHAR(64)  NOT NULL DEFAULT '',
  updated_at   DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_drivers_active (active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
