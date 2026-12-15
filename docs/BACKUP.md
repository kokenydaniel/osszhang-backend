# Backup and restore

Status checked read-only on 2026-12-15 (no production data was dumped,
no new resources were created):

- The Fly.io app `osszhang-backend` runs a single existing machine
  (shared-cpu-1x, 256 MB, auto-stop) with **no attached volume**.
- There is **no Fly Postgres cluster** (`flyctl postgres list` is
  empty), so Fly's Postgres backup/snapshot features do not apply.
- The database is external: the app only holds `DATABASE_URL` /
  `DB_*` secrets. Which provider hosts it, and whether that provider
  takes automatic backups, cannot be seen from Fly — that has to be
  confirmed in the database provider's own dashboard. Until that is
  confirmed, treat automatic backups as **unproven**.
- Uploaded files live in S3-compatible object storage configured via
  environment variables (`FILESYSTEM_DISK`, `SUPABASE_STORAGE_*`), not
  on the Fly machine. They need their own backup/retention; a
  database backup alone does not restore attachments.

## What must be backed up

1. **Database** — all tables, not a subset.
2. **Object storage bucket** — the encrypted attachment/document files.
3. **Secrets and configuration** — above all `APP_KEY`: household
   data and files are encrypted with keys derived from it, so a
   database restored without the original `APP_KEY` is unreadable.
   Keep a copy of the secret *names* and values in a password manager,
   never in this repository.

## Backup procedure (database)

If the external database is PostgreSQL (the `pgsql` connection in
`config/database.php`), a logical backup is:

```bash
pg_dump --format=custom --no-owner "$DATABASE_URL" > osszhang-$(date +%F).dump
```

Store the dump encrypted, outside both Fly.io and the database
provider (for example in a separate storage account), and keep a
rotation such as 7 daily + 4 weekly copies. Do not add a Fly volume,
machine or scheduler for this without an explicit cost decision.

> Warning: `php artisan db:export-json` exists in this codebase, but
> it exports only a subset of tables (households, users,
> transactions, utilities, meters, debts, savings, ledger entries,
> business orders, settings). It is a data-export helper, **not** a
> full backup, and must not be relied on for disaster recovery.

## Restore procedure

1. Provision a **separate, empty** database — never restore over the
   live one first.
2. Restore: `pg_restore --no-owner -d "$RESTORE_DATABASE_URL" osszhang-YYYY-MM-DD.dump`
3. Point a throwaway copy of the app at it with the **same `APP_KEY`**
   and run `php artisan migrate --force` (should be a no-op or only
   apply newer migrations).
4. Verify: log in with a known account, open the household, check
   balances and download one attachment (this proves the object
   storage copy and the encryption key line up).
5. Only after that, decide about switching the live `DATABASE_URL`.

## Restore test

A backup that was never restored is a hope, not a backup. Repeat the
restore above monthly into a scratch database and record the date and
result.

Synthetic test performed on 2026-12-15 (no production data involved):
a fresh local SQLite database was migrated with the full migration
set, seeded with one synthetic household and one synthetic waitlist
entry, backed up with `sqlite3 .backup`, emptied, and restored from
the backup file. `PRAGMA integrity_check` returned `ok` and both
synthetic rows were present after restore.

Honest limits of that test: it proves the migration set and the
backup/restore *procedure shape* work on SQLite. It does **not**
prove that the production (external) database can be restored —
that requires one real restore of a production backup into a scratch
database at the provider, which has not been done yet.
