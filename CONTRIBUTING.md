# Contributing to Vibe Marketing

This app runs a live business (app.vibemarketing.in). Anything that lands on `main`
goes to production, so we work through pull requests with one person as the merge gate.

## Who does what

- **Owner** (`vibedu`) — has write access to this repo. Reviews pull requests, **merges**
  them, and is the only one who deploys (merging to `main` deploys automatically).
- **Collaborators** (e.g. `vibedubenazir-cyber`) — work in their **own fork** and open
  pull requests. They do **not** have write access and do **not** merge.

## Workflow (for collaborators)

1. **Sync first.** Before starting, update your fork's `main` from this repo's `main`, so
   you build on the latest live code and avoid conflicts.
2. **One branch per change.** Make a new, descriptively named branch (e.g. `invoice-fixes`,
   `access-levels`) — don't pile unrelated work onto one branch.
3. **Keep PRs focused and reviewable.** Small, single-purpose PRs get reviewed and merged
   faster than one large mixed change.
4. **Open a pull request into `vibedu:main`.** Then **stop — do not merge.** The owner merges.
5. **Tell the owner it's ready**, with the real PR number (e.g. "PR #12 is ready for review").

## What every pull request must state

- **What changed and why**, in plain terms.
- **Database:** does it need a script in `db/` run by hand in phpMyAdmin? Schema changes are
  **not** automatic. If a `db/*.sql` file is required, say so.
- **Config / secrets:** anything the owner must set in `api/config.php` on the server —
  e.g. Razorpay keys. Note **live vs test** keys explicitly. **Never commit the values.**
- **How you tested it**, and any **known gaps or limitations**.

## Never commit

- `api/config.php` (DB password, Razorpay secret), any passwords, live API keys, or `uploads/`.
  These live only on the server and are git-ignored. If you need one set, ask the owner — don't
  put the value in a commit, PR, or comment.

## Deploy model (for the owner)

- Merging to `main` is published by **Hostinger's native Git deployment** (hPanel → Git),
  which pulls `main` and serves it at **app.vibemarketing.in** (~1 min, no build step).
- Keep **one** deploy mechanism. Don't also enable a GitHub Actions FTP deploy — two paths
  would both fire on every push.
- **Database schema changes are manual** — run the matching `db/*.sql` in phpMyAdmin before or
  right after the deploy, as the change requires.

## Review & merge (for the owner)

- **Only the owner merges.** There is no automated CI, so review the diff before merging —
  especially server-side `api/*.php` (auth, money, sync) and anything touching payments.
- After deploy, smoke-test on the live site (hard-refresh to get past the service-worker cache).
- To roll back a bad frontend, redeploy the previous `main` commit; server data is unaffected.
  A bad **data** change is recovered from the MySQL backup, not a code rollback — so back up the
  database before a significant deploy.
