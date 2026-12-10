# Database migrations

`api/migrate.php` applies the `*.sql` files in this folder **in filename order** and
records which have run (in a `schema_migrations` table), so a schema change ships
with the code instead of being a manual "paste this SQL into phpMyAdmin" step.

## How it behaves
- **Fresh database** → every migration runs in order and builds the schema.
- **A database that already exists** from the old manual `db/db-*.sql` setup → on the
  first run the current migrations are **adopted as a baseline**: recorded as applied
  **without being run**, so the one-off `ALTER`s are never re-applied. Only migrations
  added **later** actually run on it.
- Safe to run **repeatedly** — it only applies what hasn't run yet.

## Running it
Set `MIGRATE_SECRET` in `api/config.php`, then after each deploy:
```
wget -q -O /dev/null "https://app.vibemarketing.in/api/migrate.php?key=YOUR_MIGRATE_SECRET"
```
(Or just open that URL in a browser. It can also be a cron job.)

## Adding a migration
Create `NNNN_name.sql` with the **next** zero-padded number. Keep it idempotent where
you can (`CREATE TABLE IF NOT EXISTS`, guarded inserts) so a re-run after a mid-file
error is safe. **Plain DDL/DML only** — no stored routines, and no `;` inside string
literals (the runner splits statements on `;`).

## Baseline
`0001`–`0012` are the frozen snapshot of the schema as it stood when this system was
introduced — exact copies of the original `db/db-*.sql` files, in dependency order.
The originals are kept in `db/` for reference but **`db/migrations/` is now canonical**;
put all new schema here.

## Note for the notifications table (PR #16)
The `notifications` table (`db/db-notifications.sql`, from the server-delivery PR) is
**not** in this baseline, because it isn't part of `main` yet. Once both this PR and
#16 are merged, add that file here as **`0013_notifications.sql`** (a normal migration,
not a baseline). `migrate.php` will then create it on any database that doesn't have it,
and treat it as a no-op (it's `CREATE TABLE IF NOT EXISTS`) on one that does.
