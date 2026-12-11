-- Immutable archive of issued customer documents (quotations, proforma & tax
-- invoices, credit/debit notes). Written by api/doc_archive.php, which also
-- creates this table on first use (CREATE TABLE IF NOT EXISTS), so a fresh server
-- needs no manual step. Kept here for the record and for a from-scratch setup.
CREATE TABLE IF NOT EXISTS doc_archive (
  id           VARCHAR(40)   NOT NULL,
  at           DATETIME      NOT NULL,
  kind         VARCHAR(32)   NOT NULL,
  doc_no       VARCHAR(64)   NOT NULL,
  order_id     VARCHAR(64)   NOT NULL DEFAULT '',
  vendor_name  VARCHAR(190)  NOT NULL DEFAULT '',
  title        VARCHAR(190)  NOT NULL DEFAULT '',
  file_name    VARCHAR(190)  NOT NULL DEFAULT '',
  path         VARCHAR(190)  NOT NULL,
  sha256       CHAR(64)      NOT NULL DEFAULT '',
  total        DECIMAL(14,2) NOT NULL DEFAULT 0,
  issued_by    VARCHAR(190)  NOT NULL DEFAULT '',
  issued_by_id VARCHAR(40)   NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  UNIQUE KEY uniq_doc (kind, doc_no, order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
