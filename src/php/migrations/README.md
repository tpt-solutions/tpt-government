# Database migrations

Run with `php src/php/migrations/migrate.php`. The runner reads `.env` (or the process environment), applies every `*.sql` file here in name order, and records each file in `schema_migrations` after it succeeds.

## How the runner tracks progress

The runner splits each file into statements (`sql_splitter.php`) and records every statement in `schema_migration_steps` as soon as it runs. A file is recorded in `schema_migrations` only after all its statements have run.

MySQL DDL commits each statement when it runs, so a statement either fully applies or fails. When a file fails, the statements before the failure stay recorded, and the next run resumes at the failed statement. Completed statements are never run twice.

## When a migration fails

The runner prints the file name, the statement number, and the MySQL error, then exits with status 1.

1. Read the error. It names the file and statement.
2. Fix the cause. Usually that is the SQL in the file, or a missing privilege or prerequisite table.
3. Run the migrator again. It resumes at the failed statement.

Two cases need a manual step:

- **A file applied before this runner tracked statements.** It has no rows in `schema_migration_steps`, so a re-run starts at its first statement. If its objects already exist, drop them by hand or add a `schema_migrations` row for that file only after confirming its full effect is in place.
- **You changed a statement that already ran.** The runner does not re-run it. Write a new migration for the change.

## Writing a new migration

- Name it with the next number, for example `0007_something.sql`.
- Terminate every statement with `;`. A `CREATE PROCEDURE`, `FUNCTION`, `TRIGGER` or `EVENT` body may contain `;` inside `BEGIN ... END`; the splitter keeps the body whole when it ends with `END;`.
- Do not use `DELIMITER`, which PDO cannot run.
- Do not put privileged statements such as `SET GLOBAL` in a migration. The application user may not have the privilege.
- Keep one logical change per file, so a failure is easy to locate.
