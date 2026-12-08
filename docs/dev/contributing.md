Written for: developers contributing code or documentation to this repository.

# Contributing

## Set up

```
composer install
npm install
cp .env.example .env   # or use: php bin/tpt setup, for a database you control
```

Requires PHP 8.4 with `pdo_sqlite` and `pdo_mysql`, Composer 2 and Node.js (see `package.json` for the version).

## Run the checks

| What | Command |
|---|---|
| PHP unit tests | `php -d extension=pdo_sqlite vendor/bin/phpunit --testsuite Unit` |
| One test file | `php -d extension=pdo_sqlite vendor/bin/phpunit tests/Unit/Declarative` |
| JavaScript tests | `npx jest` |
| JavaScript lint | `npm run lint` |
| PHP syntax | `php -l <file>` on each changed file |
| Migrations, against MySQL | `php src/php/migrations/migrate.php` on a scratch database |
| HTTP smoke tests | `php -S 127.0.0.1:8089 -t public` in one terminal, then `php scripts/smoke-test.php http://127.0.0.1:8089` |

Run the unit tests and the JavaScript tests before you open a pull request. CI also runs the
secret scanner (gitleaks), so do not commit `.env` files, keys or database dumps.

## Tests that need a real database

SQLite tests use `tests/Support/SqliteDatabase.php`. A few features use MySQL-only syntax, and SQLite
tests cannot prove those work. If you change a migration, apply it to a MySQL 8.0 database before you
merge.

## Adding a feature

- Put new PHP code under `src/php/core/<Area>/` with the `Core\<Area>` namespace.
- Add tests next to similar tests under `tests/Unit/<Area>/`.
- Add a migration file to `src/php/migrations/` with a name that sorts after the existing ones. Read
  [src/php/migrations/README.md](../../src/php/migrations/README.md) first: do not use `DELIMITER` or
  `SET GLOBAL`.
- Document behaviour a user or administrator will see in `docs/`.
- Do not add a module to live routing without a decision recorded in `todo.md`. Modules under
  `src/php/experimental/` are not routed.

## Security

Report a vulnerability privately to the maintainers instead of opening a public issue. Do not include
real personal data, passwords or database hostnames in issues, tests or sample files. Sample data must
use `example.test` or `example.gov` addresses.

## Commit and pull request

- Keep a pull request to one change. Describe what changed and how you checked it.
- Make a commit message say what changed and why, in the imperative mood.
- A pull request needs passing CI and one review before it is merged into `master`.
