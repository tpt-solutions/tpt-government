# Database migrations

Run with `php src/php/migrations/migrate.php`. The runner reads `.env` (or the process environment), applies every `*.sql` file here in name order, and records each file in `schema_migrations` after it succeeds.

## When a migration fails

The runner prints the file name and the MySQL error, then exits with status 1. It does not record the failed file, and it does not run the files after it.

MySQL DDL statements (`CREATE`, `ALTER`, `DROP`) commit as they run and cannot be rolled back. A file with several statements can therefore leave some of its changes in place. Re-running the same file then fails on the first object that already exists.

To recover:

1. Read the error. It names the failed statement.
2. Inspect the database for objects the file creates. Use `SHOW TABLES` and `SHOW CREATE TABLE`.
3. Choose one:
   - Make the file safe to re-run (`CREATE TABLE IF NOT EXISTS`, and guard `ALTER` steps), then run the migrator again; or
   - Drop the partial objects by hand, fix the file, and run the migrator again.
4. Run the migrator a second time. It should report "Database is up to date".

Do not add a row to `schema_migrations` by hand unless you have confirmed that the file's full effect is in place.

## Writing a new migration

- Name it with the next number, for example `0007_something.sql`.
- Prefer statements that can run twice. The runner's second pass is a no-op only when every earlier file was recorded.
- Keep one logical change per file, so a failure is easy to locate.
