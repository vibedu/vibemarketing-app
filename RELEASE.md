# Vibe Marketing ERP 2.0 — Release & go-live checklist (Phase 9)

This is the deployment checklist for the ERP 2.0 rebuild (blueprint phases 3–8:
Sales, Payments, Fleet, Operations, Finance, Intelligence), built and tested on
the `erp2` branch. Work through it before merging `erp2` to `main`.

## Architecture (as deployed)

- **Frontend**: a single self-contained `index.html` (React + Babel compiled in the
  browser; libraries self-hosted in `vendor/`). Served static at
  **app.vibemarketing.in**.
- **Backend**: PHP + MySQL in `api/`. The app keeps its data in the browser
  (localStorage) and syncs it to the server through a generic `records` table
  (`api/sync.php`), last-write-wins with tombstones. Role and ownership rules are
  enforced server-side in `api/sync.php`, `api/db.php` and `api/admin_users.php`.
- **PWA**: `sw.js` is a **network-first** service worker — an online user always
  gets the latest `index.html`; the cache is only an offline fallback. `skipWaiting`
  + `clients.claim` mean a new version activates on the next load.
- **Server-only files** (never committed, never overwritten by a deploy):
  `api/config.php` (DB credentials) and `uploads/`.

## Deploy model

- Pushing to `main` deploys via **Hostinger Git deployment** (hPanel → Git), which
  pulls this repository. There is no build step — the files are served as-is.
- **Database schema changes are NOT automatic** — the matching script in `db/` is
  run by hand in phpMyAdmin.

## ⚠️ Current blocker

`erp2` has **not been pushed**. Delivery is blocked on a GitHub access issue, so
nothing from phases 3–8 is in `main` or live yet. Resolving GitHub push access is the
first go-live task. Until then this is a local-only build.

## Pre-deploy checklist

- [ ] Resolve GitHub push access; merge `erp2` → `main`.
- [ ] **Database**: phases 3–8 add **no new tables or columns** — every new data kind
      (campaigns, payments, stock items, stock moves, fabrication jobs, etc.) rides the
      existing generic `records` table, so **no phpMyAdmin migration is required**.
      Confirm the `records` table and `api/sync.php` are already live (they are, from
      earlier phases). If any `db/` script is newer than production, run it first.
- [ ] Confirm `api/config.php` exists on the server with the correct DB credentials
      (env/`config.php` names only — never commit the values).
- [ ] Confirm `uploads/` exists and is writable on the server.
- [ ] Razorpay: verify **live** keys are set server-side and that payment status is
      confirmed server-side (webhook signature / API), not trusted from the client.
      Keep test keys out of production. (Payment flow was validated against the
      Razorpay **sandbox** in Phase 4.)
- [ ] Back up the production MySQL database (see Backup & restore) before the deploy.
- [ ] Review the security findings below and clear anything marked blocking.

## Deploy steps

1. Merge `erp2` → `main` and push.
2. Let Hostinger Git pull (hPanel → Git → Deploy), or trigger the pull.
3. Load app.vibemarketing.in in a fresh tab and hard-reload once (network-first SW
   picks up the new `index.html`; installed PWAs get it on next open).
4. Smoke-test on the live site (see Regression).

## Rollback

- The app is static files behind Hostinger Git. To roll back, redeploy the previous
  `main` commit (hPanel → Git → deploy the earlier commit, or revert and push).
- Data is unaffected by a frontend rollback — it lives in the server `records` table.
  A bad **data** change is recovered from the MySQL backup, not from a code rollback.

## Backup & restore

- **Server data** (leads, customers, campaigns, payments, stock, fab jobs — everything
  synced): backed up at the database level (Hostinger/MySQL dump). Take one before
  every deploy and on a schedule. This is the source of truth and the real backup.
- **Device-only data** (app settings, photos, workshop jobs, renewal history live on
  the device): Settings → **Back up everything / Back up records only** writes a
  `vibe-backup-YYYYMMDD.json`; **Restore from a backup file** reads it back. The admin
  token is stripped from the export. Keep a weekly local backup per office device.
- Verified in Phase 9: export runs cleanly; restore validates the file signature
  (`app: "vibe-marketing"`) and confirms before replacing local data.

## Regression (Phase 9 smoke pass — local dev)

All screens render with no runtime errors (only the benign Babel ">500KB" console
note). Verified: Home, Leads, Customers, Orders, Field, Fleet, Money, and the three
Phase-8 Intelligence screens (Business overview, Sales performance, Ask). Phase-7
campaign profitability and the Phase-6 fabrication-cost flow tie out. Re-run the same
pass on the live site after deploy.

## Security review

A Phase-9 read-only review of `api/*.php` and `index.html`. The server-side boundary is
in good shape — all SQL is parameterized (PDO prepared statements), sessions use 32-byte
random tokens with sliding expiry, login is bcrypt + rate-limited, admin-user creation
bounds who each role may create, the generic sync blocks a client from writing its own
role/audit, and **Razorpay is verified correctly** (webhook HMAC checked with
`hash_equals` before any DB write, idempotent, never trusts client-supplied status).
No SQL injection or XSS sink was found.

Two broken-access-control issues were found and **fixed** (commit after the Phase-9
checkpoint; see "Security: close two server-side access-control gaps"):

- **[HIGH — FIXED] A Salesperson could read the company's payment records.**
  `api/sync.php` enforces ownership only for `lead`/`leadact` (CRM_OWNED). `SALES_READ`
  also includes `order, payment, vendor, followup, vehicle, kmlog, crmcfg, approval`
  with **no owner scoping**, so a logged-in Salesperson calling `GET /api/sync.php`
  directly receives every order, **payment**, vendor and followup in the business; and
  `SALES_WRITE` lets them overwrite another salesperson's `order`/`followup` by id.
  Hidden frontend buttons don't protect this — it's at the API. **Fixed**: removed
  `payment` from `SALES_READ`, so payments are no longer synced to a salesperson's
  device. Orders and vendors stay readable as a shared sales book by design; only money
  and owned-lead data are scoped.
- **[MEDIUM — FIXED] "Admin only" payment endpoints accepted any authenticated role.**
  `api/razorpay_link.php` and `api/payments.php` called `require_admin()`, which only
  checks for a valid session token, not the role. A Salesperson could create real
  Razorpay links and list/cancel all payment links. **Fixed**: both now require the
  baseline app key AND `require_role(['Super Admin','Admin','Manager','Finance'])`.

Lower / by-design, noted for completeness: the public app key is committed and sent in
the GET query string (non-secret by design, but it lands in access logs — prefer the
`X-Api-Key` header); `api/proofs.php` POST is gated only by that public key (leftover
driver module, mitigated by an image-type allowlist + size cap).

**Go/no-go:** the two findings above were directly exploitable by an authenticated
low-role insider against the server; both are now fixed. The lower/by-design items can
be addressed later. No remaining blocking security item.

## Known limitations (documented)

- **Sales performance** attributes campaigns/revenue by `order.createdBy` (a name) and
  CRM metrics by lead `ownerEmail`; per-salesperson rows populate only once a CRM sales
  team is set up. Revenue excludes GST throughout.
- **Ask** answers a fixed, curated set of questions computed from live records; it does
  not free-form reason and will say so rather than guess. It is read-only.
- **Estimated campaign cost** falls back to an admin percentage of revenue when a
  campaign has no cost budget; fabrication cost uses the real fab-job cost when a job is
  costed, otherwise the charged amount.
- Background push depends on the device; the in-app bell and WhatsApp/email reminders
  are the reliable channels.
