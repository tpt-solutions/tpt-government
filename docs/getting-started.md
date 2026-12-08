# Getting Started

This guide gets a local copy of the TPT Government Platform running with a MySQL database and creates the first administrator. Every command here was run from a clean copy of the repository.

Written for: developers and system administrators setting up the platform for the first time.

## Requirements

- PHP 8.2 or later, with the `pdo_mysql` extension enabled
- Composer 2
- MySQL 8.0 (or Docker, to run it in a container)

Node.js is optional. The front end is plain JavaScript in `public/` and has no build step.

## 1. Get the code and install dependencies

```bash
git clone https://github.com/PhillipC05/tpt-government.git
cd tpt-government
composer install
```

## 2. Start MySQL

Any MySQL 8.0 server works. To use Docker for a throwaway local database:

```bash
docker run -d --name tpt-mysql -p 3306:3306 \
  -e MYSQL_ROOT_PASSWORD=change-me-root \
  -e MYSQL_DATABASE=tpt_gov_db \
  mysql:8.0
```

Wait until `docker exec tpt-mysql mysqladmin ping -uroot -pchange-me-root` reports that the server is alive.

## 3. Configure the environment

```bash
cp .env.example .env
```

Edit `.env` and set the database values:

```ini
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=tpt_gov_db
DB_USER=root
DB_PASSWORD=change-me-root
```

The web app and the command-line tools both read `.env`. Variables already set in the shell take precedence over the file.

For local development, set `APP_ENV=local` and `APP_DEBUG=true`. Keep `APP_ENV=production` and `APP_DEBUG=false` anywhere else.

## 4. Create the database tables

```bash
php src/php/migrations/migrate.php
```

The first run applies every file in `src/php/migrations/`. A second run reports "Database is up to date" and changes nothing.

## 5. Create the first administrator

```bash
TPT_PASSWORD='a-passphrase-of-at-least-12-characters' \
  php bin/tpt user:create --email=ops@agency.example --name="Ops Admin" --role=admin
```

Use `--password-stdin` instead of `TPT_PASSWORD` to pipe the password in. The password is never accepted as a command-line argument.

Run `php bin/tpt help` for the list of commands.

## 6. Start the web server

```bash
php -S localhost:8000 -t public public/index.php
```

Then open:

- http://localhost:8000/health returns `200` when the app and its routing work
- http://localhost:8000/login to sign in with the account from step 5
- http://localhost:8000/admin is available only to accounts with the `admin` role

For production, serve `public/` through Apache (`public/.htaccess` is the front controller) or Nginx (see `nginx/`), with TLS terminated in front of the app. Set `TRUSTED_PROXIES` to the proxy's address so that client IPs and `Secure` cookies are read correctly.

## Cross-origin API access

The API allows no cross-origin requests by default. To let another site call `/api`, list its origin in `.env`:

```ini
CORS_ALLOWED_ORIGINS=https://portal.agency.example
```

Wildcards are ignored.

## Troubleshooting

| Symptom | Likely cause |
|---|---|
| `could not find driver` | `pdo_mysql` is not enabled in PHP. Enable it in `php.ini`. |
| `Database connection failed` in the migration output | `.env` values are wrong, or MySQL is not running. |
| `An account for ... already exists` | The administrator was already created. Sign in instead. |
| Login returns `429` | Login rate limit reached for your IP (6 attempts). Wait for the window to pass. |
| `/admin` returns `403` | The account does not have the `admin` role. |

## What is not covered yet

- Service modules are not routed yet, so the web portal does not offer building consents or traffic tickets.
- `bin/tpt health` is not implemented.
- Installing for production: see [admin/installation.md](admin/installation.md). The setup wizard (`bin/tpt setup`) and demo data (`docker compose --profile demo`) are described there.

[Back to README](../README.md)
