Written for: system administrators installing the platform for a council or agency.

# Installation

This guide covers a production-style installation. For a first try on a laptop, follow
[getting-started.md](../getting-started.md), which takes about ten minutes.

## Before you start

- PHP 8.4 (CI tests on 8.4; `composer.json` allows 8.2 and later, but 8.2 and 8.3 are untested). Needs the `pdo_mysql` extension.
- Composer 2.
- MySQL 8.0 with a user that can create tables in the target database.
- HTTPS for the public address. Serve the portal only over HTTPS.

## Option A: the setup wizard

```
composer install --no-dev --optimize-autoloader
export DB_PASSWORD='choose-a-strong-password'
export TPT_PASSWORD='choose-the-admin-password'
php bin/tpt setup --agency="Example City Council" --app-url=https://portal.example.gov.nz \
  --env=production --db-host=db.internal --db-name=tpt_gov --db-user=tpt_gov \
  --admin-email=admin@example.gov.nz --admin-name="Platform admin"
```

The wizard writes `.env`, runs the migrations, and creates the first administrator. It refuses to
overwrite an existing `.env` unless you pass `--force`. Passwords come from environment variables or
`--password-stdin`; they are never accepted as command-line arguments, so they do not end up in shell
history.

Remove `DB_PASSWORD` and `TPT_PASSWORD` from the shell afterwards.

## Option B: by hand

1. Copy `.env.example` to `.env` and fill in the values in the table below.
2. Apply the migrations: `php src/php/migrations/migrate.php`. It records each file it has applied, so
   running it again is safe. If a file fails, the output says which statement failed; fix the cause
   and run it again. It resumes from that statement.
3. Create the first administrator: `php bin/tpt user:create --email=... --name=... --role=admin`
   with the password in `TPT_PASSWORD`.

## Option C: Docker Compose

```
DB_PASSWORD=... DB_ROOT_PASSWORD=... docker compose up -d db redis
docker compose --profile demo run --rm migrate
```

The `demo` profile is for evaluation only. Its `demo-seed` service loads fake data, including a demo
administrator whose password is printed once in the logs. Do not use the demo profile with real data
or on a public address.

## Settings the code reads

Other keys in `.env.example` are not read by the application yet. Setting them has no effect.

| Key | Set to | Why |
|---|---|---|
| `APP_ENV` | `production` | Hides error detail. Enables no test accounts. Only `local` and `development` allow the built-in test sign-in. |
| `APP_DEBUG` | `false` | Errors are shown to users when `true`. |
| `APP_URL` | the public HTTPS address | Used in links that are sent out. |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | your database | Database connection. |
| `CORS_ALLOWED_ORIGINS` | a comma-separated list of origins | Origins that may call the API from a browser. Only listed origins are allowed. |
| `TRUSTED_PROXIES` | the addresses of your load balancer or reverse proxy | Only trusted proxies may set `X-Forwarded-For`. Leave empty if clients connect directly. Without it, rate limits see the proxy's address for everyone. |

## After installation

- Sign in as the administrator and change the password.
- Check `https://portal.example.gov.nz/api/health` returns 200.
- Check that `/admin` returns 403 for an ordinary account and 200 for the administrator.
- Run the smoke tests against the live address: `php scripts/smoke-test.php https://portal.example.gov.nz`. Set `TPT_SMOKE_EMAIL` and `TPT_SMOKE_PASSWORD` for an account to test sign-in. Use a test account, not the administrator.
- Confirm `APP_DEBUG=false` by requesting a page that does not exist. The response should not show a stack trace.

## Upgrading

1. Back up the database.
2. Deploy the new code.
3. Run `php src/php/migrations/migrate.php`.
4. Run the smoke tests.

Read the release notes before upgrading. Migrations are applied in file-name order and each one is
recorded, so the same command is safe to run on every upgrade.
