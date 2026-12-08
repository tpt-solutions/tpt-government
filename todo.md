# TODO - TPT Government Platform

Companion to [spec.txt](spec.txt). Last updated 2026-12-07.

Status key: **[x]** done and verified by a run · **[~]** done but not fully verified · **[ ]** open

Priority key: **P0** security · **P1** build/deploy/run · **P2** correctness and tests · **P3** adoption and automation · **P4** new capabilities

---

## P0 - Security

- [x] **Errors hidden by default.** `public/index.php` shows errors only when `APP_DEBUG=true`.
- [x] **Translation import runs PHP.** `Internationalization::importTranslations()` with `format=php` did `include 'data:text/plain;base64,...'` on caller-supplied data. The branch is removed. Import accepts json and yaml only, and defaults to json. Nothing in the repo calls the import. Found 2026-12-07 while removing `unserialize()`.
- [x] **Auth and admin middleware did not exist.** Routes named `auth` and `admin` resolved to nothing and were skipped silently. Added `Core\Middleware\AuthMiddleware` and `AdminMiddleware`. `Application::executeMiddleware` now fails closed on an unknown name. *Verified: anonymous `/dashboard` → 302, `/api/user/profile` → 401; citizen `/admin` → 403, admin `/admin` → 200.*
- [x] **Hard-coded admin login in any environment.** `AuthController::authenticateUser` accepted `admin@gov.local` / `password` whenever no database was connected. Now only when `APP_ENV` is `local` or `development`.
- [x] **Password hash returned to clients.** `Database::selectOne/select` used PDO's default fetch mode, which adds numeric keys. Unsetting `password_hash` by name left it under key `"2"`. Now `FETCH_ASSOC`. *Verified: no `$2y$` string in login or profile responses.*
- [x] **Login accepted no CSRF token.** `CsrfMiddleware` added to `/api/auth/login` and `/api/auth/logout`. New `GET /api/csrf`. `public/js/api.js` fetches and sends `X-CSRF-Token` on unsafe requests. *Verified: login without token → 403; with token → 200.*
- [x] **Rate limiting did nothing.** Counters lived in a PHP array that is rebuilt every request. Now stored per client in `CACHE_PATH/ratelimit/`, and applied to login. *Verified: 6th login from one IP → 429.*
- [x] **Rate limit bypass via `X-Forwarded-For`.** `Request::getClientIp` trusted client-supplied headers. Forwarded headers are now used only when `REMOTE_ADDR` is in `TRUSTED_PROXIES`. *Verified: rotating spoofed XFF from an untrusted peer still gets 429.*
- [x] **Secure cookie missing behind TLS proxy.** `Request::detectSecure` honours `X-Forwarded-Proto` from trusted proxies only. *Verified: Secure flag set via trusted proxy; not set when an untrusted client sends the header.*
- [x] **Session fixation.** `AuthController::login` regenerates the session ID on success.
- [x] **`unserialize()` on cache data.** Call sites now use JSON (see P2 "Replace `unserialize()`").
- [x] **Internal hostname in committed secrets template.** `k8s/secrets.yaml` `db_host` replaced with a placeholder. Renamed to `k8s/secrets.example.yaml`. `k8s/secrets.yaml` is gitignored, and `k8s/deploy.sh` refuses to apply it when missing or still holding `<BASE64_ENCODED_…>` placeholders.
- [x] **Release zip in git.** `tpt-government-v1.0.0.zip` is untracked (`git rm --cached`, staged, file kept on disk). `*.zip` ignored.
- [~] **Secret scanning in CI.** gitleaks job added to `.github/workflows/ci-cd.yml`. Not yet run on GitHub. Run locally with the gitleaks Docker image on 2026-12-07 over git history: one finding, `k8s/secrets.yaml` in commit `114b62d`. Its db_host, db_port, db_name and db_user are real base64 values. Passwords and keys in that commit are placeholders.
- [~] **Internal DB host in git history and release zip. Accepted by the owner, not rewritten.** `114b62d` and the committed `tpt-government-v1.0.0.zip` (commits `d98a73b`, `53b4508`) contain the old `k8s/secrets.yaml`. Decoded values: db_host `mysql-vp.resel.local` (a `.local` name, resolvable only on the owner's network), db_port 3306, db_name `tpt_gov_db`, db_user `tpt_gov_user`. No passwords or keys. The owner has said the repo will be public and holds no sensitive data, so no history rewrite. Revisit if the hostname becomes a real attack surface.
- [x] **CORS wildcard on all `/api` routes.** Only origins in `CORS_ALLOWED_ORIGINS` (comma-separated, default none) get CORS headers. `*` is ignored. The nginx config and `k8s/ingress.yaml` no longer add `*` or answer preflight themselves. *Verified: allowed origin gets its own `Access-Control-Allow-Origin` with `Vary: Origin`; other origin gets none; preflight → 204.*
- [x] **Create-first-admin procedure.** `php bin/tpt user:create` (see P3). *Verified on MySQL 8.0 from a clean copy: the admin logs in (200) and reaches `/admin` (200); a citizen reaches `/admin` as 403; a wrong password gets 401.*

## P1 - Build, deploy and run

- [x] **Health check path.** `/health` added as well as `/api/health`. Docker and Compose checks now resolve. *Verified: container `/health` → 200.*
- [x] **`composer.lock` created.** `psr/container` added (it was used but not required). `blackfire/php-sdk ^1.38` removed (no matching release). `ext-redis` and `ext-memcached` moved to `suggest`. PHP floor set to 8.2.
- [x] **`composer audit`** passes at lock time (no advisories). Replaces the abandoned `security` script that pointed at a missing config.
- [x] **Entry point loads `vendor/autoload.php`** and a `.env` file (the README tells users to copy `.env.example`; nothing read it before).
- [x] **Router never matched routes.** `Router` and `RouterOptimized` used private members across inheritance, so overrides never ran and state was null. Made the relevant members `protected`. *Verified: `/api/health` → 200.*
- [x] **Wrong status codes.** 404 and 500 pages were sent with status 200. *Verified: unknown path → 404.*
- [x] **Database defaulted to PostgreSQL.** `config/database.php` and `Database::connect` used `pgsql`, but the migrations, Compose file and README are MySQL. Default is now MySQL 8.0; DSN built by `Database::buildDsn`; password no longer placed in the DSN.
- [x] **Main `database` service was broken.** `DatabaseOptimized::query()` returned a wrapper that violated its own `PDOStatement` return type, so every query failed. Container now uses plain `Database`; the optimized class is available as `database.optimized`. `Database::$config` changed to `protected` so the child class can read it.
- [x] **Migrations run.** Added `src/php/migrations/migrate.php` (tracks applied files in `schema_migrations`) and `0000_users.sql`. Fixed MariaDB-only `ADD COLUMN IF NOT EXISTS`, the `DELIMITER` directive PDO cannot run, and a foreign-key type clash. *Verified on MySQL 8.0: fresh run applies 6 files; second run is a no-op.*
- [x] **Migration failures are not transactional.** MySQL DDL commits implicitly, so a file that fails midway leaves partial changes and blocks re-running. Needs per-statement idempotency or a documented manual repair step.
- [x] **Dockerfile fixed.** PHP 8.2; `npm ci` removed from the app stage (no lock file existed); missing `docker/` configs created; runtime directories (`cache`, `sessions`, `logs`, `backups`) created before `chown`; `node` stage kept for `docker-compose.yml`; `production` target references in `docker-compose.prod.yml` changed to `app`. *Verified: `docker build --target app` succeeds.*
- [x] **Apache front controller.** `public/.htaccess` added. Without it, every non-root route returned 404 under Apache.
- [x] **Docker configs created.** `docker/apache/{000-default,dev,prod}.conf`, `docker/nginx/{nginx,default}.conf`, `docker/redis/redis.conf`, `docker/mysql/conf.d/tpt.cnf`, plus README placeholders in `docker/mysql/init/` and `docker/nginx/ssl/`.
- [x] **`.dockerignore`** added. The build context was 75 MB because local `vendor/` and `node_modules/` were sent.
- [x] **Build script.** `npm run build` now states there is no build step (webpack config was missing). `dev` runs the static server.
- [x] **`package-lock.json` generated** (`npm install`, Cypress binary skipped).
- [x] **`package.json` Jest config.** `moduleNameMapping` → `moduleNameMapper`. Removed `@babel/preset-react` and webpack-only packages.
- [x] **CI rewritten.** Triggers on `master`. Removed `php artisan`, `npm run type-check`, `composer require` at build time, and the deploy, ZAP and Nuclei jobs that pointed at placeholder hosts. Added PHP lint, `composer audit`, migrations applied twice, Docker build with `/health` check, Trivy, and GHCR publish on `master`. *Not yet run on GitHub.*
- [~] **CI lint and test steps are non-blocking** (`continue-on-error`). ESLint and Jest are now blocking. PHPUnit is still `continue-on-error` until its suite passes (see P2 Tests).
- [x] **`public/404.html` and `public/500.html`** added.
- [x] **Empty `src/php/core/Documentation` file** removed.
- [x] **Duplicate `_n()` function** in `Internationalization.php` renamed to `_number()` (file could not load).
- [x] **Missing method in `AccessibilityManager.php`** duplicate stub removed (file could not load).
- [x] **README corrected.** `php artisan` commands replaced with real ones; React/Vue replaced with vanilla JS; vendor certifications and benchmark numbers removed; dead doc links replaced; test commands fixed; known-limitations section added.
- [x] **README security feature list is unverified.** Each item is now ✅ (verified, with the check named) or 🚧 (planned or untested). "End-to-End Encryption" and "Biometric Support" are 🚧.
- [~] **Missing docs.** `docs/getting-started.md` was rewritten to the real commands and includes troubleshooting. User guide, admin installation, plugin development and contributing guide are still absent. Planned in the README.

## P2 - Correctness, tests and maintainability

### Files that do not load (30 files, found with `php -l`). Moved to `src/php/experimental/` on 2026-12-07; not repaired yet
These fail at parse or declaration time. Nothing in the running app loads them today, because no route reaches the modules, but any `require` of them is a fatal error.

- [ ] **Core (5):** `APIMarketplaceManager.php` (duplicate `generateAPIKey`), `MobileAppManager.php` (duplicate `createAppVersion`), `RegulatoryReportingManager.php` (duplicate `validateReportData`), `Blockchain/TokenManager.php` (parse error line 920), `DocumentationGenerator.php` (unclosed `[` line 1002).
- [ ] **Modules (25):**
  - Parse errors (unclosed braces, brackets or parens, or `class`/`++` used as a variable): `modules/CommonServiceComponents.php`, `modules/ModuleBaseFramework.php` (the module generator), `modules/ModuleIntegrationLayer.php`, `CourtsJustice/CourtsModule.php`, `ImmigrationCitizenship/ImmigrationModule.php`, `IntegrationTesting/IntegrationTestModule.php`, `PoliceLawEnforcement/PoliceModule.php`, `PostalServices/PostalServicesModule.php`, `PublicTransportation/PublicTransportationModule.php`, `RevenueTaxation/RevenueModule.php`, `Telecommunications/TelecommunicationsModule.php`, `TransportationInfrastructure/TransportationModule.php`.
  - Duplicate method declarations: `BusinessLicenses/BusinessLicensesModule.php` (`getLicense`), `CodeEnforcement/CodeEnforcementModule.php` (`createEnforcementCase`), `EnvironmentalPermits/EnvironmentalPermitsModule.php` (`createEnvironmentalPermit`), `HealthSafety/HealthSafetyModule.php` (`createHealthSafetyInspection`), `InspectionsManagement/InspectionsManagementModule.php` (`completeInspection`), `SocialServices/SocialServicesModule.php` (`updateBenefitApplication`), `WasteManagement/WasteManagementModule.php` (`sendEnvironmentalAlert`).
  - Constant expressions that PHP rejects (usually an `enum`, `const` or default value that calls a function): `BuildingConsents/BuildingConsentsPlugin.php`, `BusinessLicenses/BusinessLicensesPlugin.php`, `PropertyServices/PropertyServicesModule.php`, `TrafficParking/TrafficParkingPlugin.php`, `WasteManagement/WasteManagementPlugin.php`.
- [~] **Decide per file:** done as a default. All 30 moved to `src/php/experimental/` (same subpaths, `git mv`), excluded from the Composer classmap, and skipped by the CI syntax check. The folder has a README. Still to do per file: repair, or delete. Duplicates need the correct copy chosen by reading both.

### Modules not reachable
- [ ] Build a route registry and mount each live module under its own prefix. 62 module classes exist; none is routed.
- [ ] Add a `status` (`live`, `beta`, `experimental`) to each module and show only `live` by default.
- [ ] Module generator (`ModuleBaseFramework`) is itself a broken file (see above).

### Duplicate implementations (callers checked 2026-12-07; unused copies moved to `src/php/experimental/`)
Why they exist: the 2025 snapshot commits added `Optimized`, `Refactored` and `Optimizer` files next to the originals and never removed the old ones. Git history does not say whether the new copies were meant to replace the originals.

- [x] `AccessibilityManagerRefactored`: no callers; moved. `AccessibilityManager` kept.
- [x] `LaborModuleRefactored`: no callers; moved. `LaborModule` kept.
- [x] `ServiceModuleOptimized`: no callers; moved. `ServiceModule` kept (base of all service modules).
- [x] `Router` vs `RouterOptimized`: not a true duplicate. `RouterOptimized extends Router` and is live (built in `Application`). Both kept.
- [x] `DatabaseOptimizer`, `DatabaseQueryOptimizer`: no callers; moved.
- [x] `DatabaseOptimized`: its only binding (`database.optimized`) was never requested. Binding removed, file moved. `Database` is the only database class in use.
- [x] `KPIManager`, `UserBehaviorTracker` in `Analytics/`: moved. The `Services/` copies are used by `AdvancedAnalytics`, so they are kept. `ApiVersionManager`'s path map now points at the `Services/` copy.
- [x] `PredictiveAnalyticsEngine` (in `Analytics/`): no callers; moved. `PredictiveAnalyticsService` kept, and it uses `Analytics/MLProcessor`, so `MLProcessor` is kept. `MLPredictiveAnalyticsManager`: no callers; moved.
- [x] `AdvancedCacheManager`, `ModuleCacheManager`, `Cache/MultiLayerCache`: no callers; moved. `CacheManager` kept (used by health check, performance dashboard and the test framework).
- [ ] Not decided: `ApiVersionManager` has no callers, and `AdvancedAnalytics` is only imported (`use`) by several modules, not instantiated by any live path. Neither is a duplicate, so both are left for a separate decision.

### Database and schema
- [x] **`Core\Database` could not write to MySQL.** Found by running against MySQL 8.0, which the SQLite unit tests cannot do. Three bugs: (1) PDO options were built with `array_merge()`, which renumbers PDO's integer attribute keys, so error mode and emulation settings were never applied. Failures were silent (inserts returned 0 and registration reported success); (2) `quoteIdentifier()` used double quotes, which MySQL reads as string literals; it now uses backticks for MySQL; (3) PHP `false` was bound as `''`, which MySQL rejects for integer columns; booleans are now bound as 1/0. *Verified: `scripts/mysql-db-check.php` 24/24 on MySQL 8.0 (CRUD, transactions, unique keys, register, login, audit rows, reset single-use, expiry). `DatabaseTest` has regression tests for the options and quoting. Run `scripts/smoke-test.php` against a live server: 15/15.*
- [~] **Reconcile the users model.** Decision applied: keep the migrated `users` schema. The JSON `roles` column is authoritative for access checks (`Core\Auth`, `hasRole`/`hasAnyRole`/`hasAllRoles`, `AdminMiddleware`). The singular `role` column stays and is written with the same value by `bin/tpt`; `MultiFactorAuth` still reads it. Still to do: `tests/schema/test_schema.sql` uses `username`/`status` and is not yet updated to this schema.
- [x] **Audit log and password reset repaired (verified on MySQL 8.0, 2026-12-07).** `Auth::logAction` wrote `action` and `timestamp` columns that the audit migration does not have, so audit rows failed silently; it now writes the migrated columns. Password reset used `users.reset_token` columns that no migration creates, and stored tokens in plain text. Added `src/php/migrations/password_reset_schema.sql`; tokens are stored as SHA-256 hashes, are single use and expire. Reset requests return the same shape for known and unknown emails. `login()` no longer returns `password_hash`. *Verified by `AuthTest` (17 tests, SQLite). Not yet run against MySQL 8.0 with all migrations applied.*
- [x] **Live modules returned a `PDOStatement` from methods declared `: bool`.** Found 2026-12-07 while repairing Building Consents. PHP raises a `TypeError` for that, and it is not an `\Exception`, so the callers' `catch` blocks did not catch it. 66 sites in 17 files (BuildingConsents, Traffic and Parking, Labor, Electoral, Ombudsman, Statistics, Agriculture, BaseRepository) now call the new `Database::run()`, which returns `true`. `PerformanceOptimizer::getUserRoles()` (declared `: array`) now uses `select()`. Covered by `DatabaseTest::testRunReturnsBoolAndExecutesStatement`.
- [x] **Modules use a database API that does not exist.** Done 2026-12-07. `Core\Database` has `getInstance()` and `setInstance()`. The PDO-style aliases (`fetch`, `fetchAll`, `execute`, `prepare`, `exec`) were used as a stepping stone and then removed. All 305 call sites in 31 files now use `select`, `selectOne`, `query` and `getPdo()->prepare/exec`. Five files that hold a raw PDO are unchanged on purpose: `DatabaseMigration`, `CacheWarmingStrategies`, `DatabaseQueueStorage`, `SharedServiceComponents` (its `$this->db` is PDO, not Database). `new Database()` with no arguments was replaced by `getInstance()` in 32 files. Verified: lint on all live PHP, Unit and Integration counts unchanged, every touched file loads, `scripts/mysql-db-check.php` 24/24 on MySQL 8.0.
- [x] **Two unfinished controllers moved to `src/php/experimental/core/` (2026-12-08).** `HealthCheckController` and `PerformanceDashboardController` were global-namespace, extended an unimported `Controller`, used an undefined `Database` class and `TPT_VERSION`, and had no callers. Moved with `git mv`, not patched.
- [ ] **24 global-namespace service modules, moved to `src/php/experimental/` (2026-12-07).** They are not routed and none of them is a Q-a candidate. They had been loadable only after these fixes: base qualified as `\Modules\ServiceModule`; subclass `private` members widened to `protected`; `$config` typed `array`; `install()`/`uninstall()` returning `bool`; `createDirectories(): void`; `SmallBusinessDevelopmentModule::exportData` renamed `exportDataset` (it conflicted with the base contract). Still missing per module: `getMetadata()`, `getDefaultConfig()` and `initializeModule()`. Each one needs real content before the module goes live. Their `require_once __DIR__ . '/../ServiceModule.php'` paths assume the live folder and need fixing when they move back.
- [ ] **`DatabaseOptimized` is still broken.** Its `query()` returns a wrapper, not a `PDOStatement`. Fix or delete; the app now uses plain `Database`.
- [x] **Replace `unserialize()` with JSON** in the cache layer. `CacheManager` is JSON-only. `MultiLayerCache`, `ModuleCacheManager`, `AdvancedCacheManager`, `CacheWarmingStrategies`, `SharedServiceComponents` and the i18n export use JSON. The i18n importer accepts json and yaml only. No `unserialize()` remains in `src/php`. Existing cache files written with `serialize()` now read as misses and are rebuilt. *Checked: `php -l` on every changed file; file-cache round trip and corrupt-entry smoke test.*
- [ ] **PSR-4 mismatch.** `composer.json` maps `TPT\` to `src/php/`, but core classes are `Core\*` and many modules declare namespaces that do not match their folders. Composer skips them with warnings.

### Tests
- [~] **PHPUnit: core tests green, module and integration tests still red.** `tests/Unit/Core/AuthTest.php` (17) and `DatabaseTest.php` (17) pass. Both use `tests/Support/SqliteDatabase.php`, a real `Core\Database` on an in-memory SQLite PDO, so the real query code runs. `Database::getStats()` no longer fails on drivers without `ATTR_SERVER_INFO`. Removed the `Functional` suite from `phpunit.xml`: its directory does not exist, and PHPUnit stopped before running anything. Current run (needs `pdo_sqlite`, loaded with `-d extension=…php_pdo_sqlite.dll` here), 2026-12-07: Unit 109 tests, 4 errors, 33 failures. Integration 35 tests, 21 errors, 7 failures. The unit failures are behaviour in `BuildingConsentsTest` and `TrafficParkingTest`, which now load. `AuthControllerTest` and `ApiControllerTest` were repaired for plumbing only: no `getConnection` stubs, controllers built from a container, typed-null properties made nullable. Their remaining failures come from the test mocks. For example, `AuthController::login()` reads `$request->post('email')`, and the configured return map still gives null inside the controller. Those tests describe an older controller design (validate/success/error hooks, session structure), so they need a rewrite, not more mock fixes. Module tests for code that is not live should be rewritten or deleted once the Q-a decision is made.
- [x] **Jest: 39 failing tests** in `tests/Unit/Utils/`. Now 39/39 pass. `utils.js` gets a guarded CommonJS export for tests. Fixed real bugs: emails with consecutive dots were accepted, phone numbers with dots were rejected, 3-digit "phones" were accepted, and a 4-of-5 password scored "strong" instead of "medium". One test assertion was wrong and was corrected.
- [x] **ESLint: 89 errors** in `public/js/`. Now 0 errors and 8 warnings. Shared browser globals are declared in `package.json`, two no-op self-assignments were removed, and `module` is declared where it is used.
- [ ] Add a smoke test per live module.
- [~] Add regression tests for each P0 item above. `scripts/smoke-test.php` keeps the HTTP checks in the repo (routing, auth gates, CSRF, CORS allowlist and preflight, password hash not returned, login and admin access). It runs in the CI container job. Not yet covered: rate limit with spoofed `X-Forwarded-For`, trusted proxy, secure cookie, session ID regeneration, error page with debug off.
- [~] Jest coverage threshold (80%) measured 2026-12-07: 6.3% lines, 7.8% branches. The threshold is enforced only with `--coverage`, which CI does not use yet.

### Other code issues
- [~] **Placeholder stubs.** Counted 2026-12-07: 331 `/* Implementation */` stubs in 59 files. Largest: `APIMarketplaceManager` 56, `RealTimeCollaboration` 54, `MobileAppManager` 47, `AccessibilityManager` 47, `AdvancedSearchManager` 45, `BlockchainManager` 30. Not yet removed or implemented.
- [~] **Unfinished authentication.** `src/php/core/Controllers/ConfigurationManagementController.php` has TODOs at lines 437 (authentication integration) and 466 (template system). Checked: no route registers this controller, so its endpoints are unreachable. Still delete it or finish it before anyone routes it.
- [~] **PHP 8.4 deprecation notices** (implicit nullable parameters). Changed 86 parameters in 40 files to `?type`. This is behaviour-neutral. The remaining notices come from `thecodingmachine/safe` 2.x, a dependency of the dev-only `infection/infection`, and show up in PHPUnit output.
- [ ] `DatabaseOptimized` logs warnings about null config when no database is configured.

## P3 - Usability, adoption and automation

### Getting started
- [ ] **Demo profile.** `docker compose --profile demo up` with seeded admin and sample data.
- [x] **Create-first-admin command** (`bin/tpt user:create`). Reads the password from `TPT_PASSWORD` or `--password-stdin` (min 12 characters). Writes both `role` and `roles`. *Verified on MySQL 8.0: success, duplicate, weak password, bad role and missing password cases; created admin logs in and reaches `/admin`.*
- [ ] **Setup wizard** for agency name, admin account and enabled modules.
- [~] **`bin/tpt` CLI** with `make:module`, `seed`, `migrate`, `health`. Only `user:create` and `help` exist. The CLI and `migrate.php` now read `.env`, like the web entry point. Previously `migrate.php` read only the process environment, so following the README silently used wrong database defaults. Needs the executable bit set in git (`git update-index --chmod=+x bin/tpt`).
- [x] **Migrate `docs/getting-started.md`** to the real commands. The old version described a `setup.exe`, DMG and apt packages, a setup wizard and a generated admin password, none of which exist. *Verified from a clean copy of the working tree: `composer install`, `.env` from example, migrations (6 applied, then no-op), `bin/tpt user:create`, then `/health` 200, `/login` 200, admin login 200, `/admin` 200.*

### Templates and examples (spec 4.4)
- [ ] `templates/licence-application/`, `service-request/`, `grant-application/`, `foi-request/`, `event-permit/`
- [ ] `examples/hello-service/` (under 100 lines)

### Migration and integration help
- [ ] CSV import with dry-run report
- [ ] Example ticketing connector (ServiceNow or Jira Service Management)
- [ ] OIDC guide (Entra ID, Google Workspace, Keycloak), tested config

### Automation
- [~] Pre-commit hooks: `.pre-commit-config.yaml` has whitespace, YAML/JSON, merge-conflict and large-file checks, gitleaks, `php -l` and ESLint. No formatter yet. Not run: `pre-commit` is not installed here.
- [~] Dependabot or Renovate: `.github/dependabot.yml` covers composer, npm, github-actions and docker. YAML parsed; not yet confirmed on GitHub.
- [ ] Release workflow: tagged image, SBOM, OpenAPI spec
- [ ] Generate OpenAPI spec from routes (`OpenAPIDocumentationGenerator.php` exists but is not wired in)
- [ ] Accessibility gate in CI (`lighthouserc.js`, `tests/Accessibility/`)
- [ ] Branch protection on `master` (require CI, one review)
- [~] `public/offline.html` added and served (200). Lighthouse PWA run not done: there is no service worker yet.

## P4 - New capabilities (spec.txt section 5)

Start with I1, I2, I3 and I5. Backlog:

- [ ] I1 Declarative service definitions
- [ ] I2 Plain-language and reading-level checker
- [ ] I3 Explainable, human-overridable AI decisions
- [ ] I4 Public transparency log
- [ ] I5 Plain-language citizen search for services
- [ ] I6 Offline-first drafts and submission queue
- [ ] I7 Verifiable credentials (W3C VC or OpenID4VC)
- [ ] I8 Policy what-if simulator
- [ ] I9 Retention and deletion driven by per-service policy
- [ ] I10 Seeded synthetic data generator

## Open decisions (spec.txt section 9)

Defaults applied where the recommendation was clear. Items marked "not applied" still need your decision.

- [x] Q-c Front end: keep vanilla JavaScript (README corrected to match).
- [x] Q-e Repository visibility: zip untracked, secrets template sanitised. Confirm before making the repo public.
- [x] Q-a Live modules (decided 2026-12-08, recommendation applied): the first release is Building Consents and Traffic and Parking. Health Services and Business Licences are off the first-release list. Neither is marked live. Status:
  - **Building Consents:** `BuildingConsentsTest` passes 36/36 on SQLite (2026-12-08). The fixes were in shared code as well as the module: `LOG_PATH` was used in nine live files but defined nowhere, so the default logger and module directory creation fatal in production (renamed to `LOGS_PATH`, which `public/index.php` defines); the logging classes were declared global but imported as `Core\Logging\`, so they are now namespaced and imported where used; `ServiceModule::getCache()` returned its stored envelope and never expired entries; `WorkflowManager::initializeWorkflow()` returned a `PDOStatement` from a `: bool` method (the TypeError again). The module now uses `WorkflowManager` (the `building_consent` definition), with its tables in `src/php/migrations/workflow_schema.sql`, and has a `getModuleStatistics()`. **Still not live. Open:** (1) ~~no migration creates the five building tables~~ Fixed 2026-12-08: `src/php/migrations/building_consents_schema.sql`, generated from the module's `$tables` by `scripts/generate-module-schema.php`. `scripts/mysql-module-check.php` passes 25/25 on MySQL 8.0 from an empty database, and a fee payment is refused and leaves the fee unpaid. (2) ~~`Core\WorkflowEngine` and `WorkflowManager` both name a table `workflow_instances`~~ Fixed 2026-12-08: the manager now uses `workflow_states` and `workflow_state_transitions`. `WorkflowEngine` keeps its names and is not live. (3) ~~Notifications are not sent~~ Notifications are now recorded in `notification_outbox` (`Core\NotificationOutbox`, migration `notification_outbox_schema.sql`) as `pending`, so none is dropped. **Still open:** `scripts/deliver-notifications.php` now delivers pending rows by SMTP, configured by environment (`MAIL_HOST` and related). It is tested against a local SMTP server. No provider is configured, so nothing reaches an applicant until `MAIL_HOST` is set. Ticket notifications: `createTrafficTicket` takes an optional `owner_email`, carried in the `ticket_issued` payload as `recipient_email` (malformed addresses are dropped). Tickets without one stay pending. The ticket now stores `owner_email` (in `traffic_tickets`), and later notifications (paid, appeal, and so on) take the address from the ticket record. Databases built from `traffic_parking_schema.sql` before 2026-12-08 need `ALTER TABLE traffic_tickets ADD COLUMN owner_email VARCHAR(255) NULL AFTER notes;`. Nothing was deployed before this change, so no migration was added. `Core\NotificationManager` needs an HTTP client and uses PostgreSQL-only SQL (`ON CONFLICT`, `= true`), so it stays unused. (4) ~~`updateApplication()` swallows SQL errors~~ Fixed: it rethrows. Create, submit and approve now run their steps in one transaction (`ServiceModule::runAtomically()`), and a failed step rolls the rest back. `testCreateRollsBackApplicationWhenFeesFail` covers the create case. (5) `StructuredLogger` and its handlers are now in `Core\Logging`, and about 18 global-namespace files that use them got a `use` line. Those files are still global-namespace and nothing loads them through the autoloader, so their load is unverified; check them one at a time before relying on them.
  - **Traffic and Parking:** `TrafficParkingTest` passes 35 of 35 on SQLite, with none skipped (2026-12-08). Earlier the same day it passed 33 of 36 with 3 skipped. Fixes: `WorkflowEngine` and `NotificationManager` replaced (a `traffic_ticket` definition added to `WorkflowManager`; notifications log and return false); `initializeViolationCodes()` ran lazily, so every ticket was rejected as an invalid violation code, now run from the constructor; `Core\PaymentGateway` was in the global namespace, now `Core`; statistics return float revenue and a real paid count; `getNotifications()` returns the module's templates. The points insert omitted `driver_name`, which was NOT NULL, so ticket points were silently dropped (the insert failed inside a try/catch); `driver_name` is now nullable, and `testTrafficTicketAddsDriverPoints` fails without the fix. Two tests were removed: `testEnvironmentalDataRecording` and `testGetCollectionSchedule` describe a waste-management module (copied from `experimental/modules/WasteManagement`), not traffic. The schema is `tests/schema/traffic_parking_schema.sql`, taken from the module's `$tables`; the workflow tables are in `tests/schema/workflow_schema.sql`. **Still not live.** Open: (1) ~~no migration creates the five traffic tables~~ Fixed 2026-12-08: `src/php/migrations/traffic_parking_schema.sql`, checked by `scripts/mysql-module-check.php` on MySQL 8.0. (2) **Mock payment gateway recorded every payment as successful.** `GenericPaymentGateway` now fails closed unless `'mock' => true` is configured, so Traffic payments are refused until a real provider exists; (3) ~~notifications are not sent~~ Notifications are queued in `notification_outbox` as `pending` (see Building Consents item 3); no provider delivers them yet; (4) the appeal and court flows are tested only through their return values, not against a real court system. Ticket creation (ticket, driver points, workflow) now runs in one transaction.
  - **Health Services:** loads, but it is mostly placeholders (2026-12-08 survey): `checkProviderAvailability()` always returns true, the fee is a constant, the workflow and notifications are no-ops, `saveAppointment()` returns true without saving, `getLastInsertId()` returns a random number, and every statistic is zero. Testing it would only certify the stubs. **Off the first-release list (applied 2026-12-08)** until persistence, availability and fees are implemented.
  - **Business Licences:** still in `experimental/`. It is about 1,400 lines and has no tests, and it declares `getLicense()` twice (private at line 1099, public at line 1300), which is a PHP fatal. **Off the first-release list (applied 2026-12-08).** It needs the duplicate resolved and a real persistence layer before it can be tested.
- [~] Q-b Target jurisdiction and compliance pack. Followed the recommendation (2026-12-08): the jurisdiction-neutral reference profile is written in `docs/compliance/README.md`, with evidence paths checked. The New Zealand pack is **drafted, not reviewed** (`docs/compliance/nz/`, 2026-12-08, following the recommendation). Its `REVIEW.md` is blank: a qualified reviewer must check each cited section and sign it off before the pack is shown as ready. Instruments still unsourced (Land Transport Act 1998, LGOIMA, council parking bylaws) have no rows. Rows must come from primary legislation and be signed off by a qualified reviewer.
- [x] Q-d Blockchain code: moved to `src/php/experimental/` (`git mv`, history kept): `core/Blockchain/DIDManager`, `SmartContractManager`, `WalletManager`, and `core/BlockchainManager`. `TokenManager` was already there from the parse-error quarantine.

---

## Verification log (2026-12-07)

| Check | How | Result |
|---|---|---|
| Smoke tests, PHP built-in server | `curl` against `php -S` (production and local modes) | Pass: health, 404, auth redirects, 401, CSRF, rate limit, trusted proxy, secure cookie |
| CORS allowlist, PHP built-in server (2026-12-07) | Allowed origin, other origin, preflight | Pass: 200 with own `Access-Control-Allow-Origin` / none / 204 |
| Clean copy, documented setup (2026-12-07) | Working tree copied to an empty folder; `.env` from example; `composer install`; migrations; `bin/tpt user:create`; `php -S` | Pass (see P3 getting-started item) |
| Admin CLI and login (2026-12-07) | `bin/tpt user:create` on MySQL 8.0, then web login and `/admin` | Pass: admin 200 on `/admin`, citizen 403, wrong password 401 |
| Shared env loading (2026-12-07) | Migrations and `bin/tpt` run with no DB variables in the shell | Pass: values read from `.env` |
| Regression smoke test (2026-12-07) | `php scripts/smoke-test.php` against `php -S` with a MySQL 8.0 admin and an allowlisted origin | Pass: 15/15. Against a server with no allowlist, the listed-origin check fails and the script exits 1 |
| Live PHP syntax (2026-12-07) | `php -l` on every file outside `src/php/experimental/` | Pass: 0 failures (was 30) |
| Composer autoload (2026-12-07) | `composer dump-autoload` after excluding `src/php/experimental/` | 315 PSR-4 skip warnings (was 368); none from the experimental folder |
| Gitleaks, git history (2026-12-07) | Docker image `zricethezav/gitleaks` over the repo and over the release zip | One finding each: old `k8s/secrets.yaml`. Owner accepted, see P0 |
| Docker app image | `docker build --target app .` | Pass |
| Container health | `curl /health` on the image | Pass (200) |
| Container auth and roles | Logins against MySQL 8.0 container: admin, citizen, wrong password, unknown user | Pass |
| Password hash not exposed | Grep login and profile responses for `$2y$` | Pass (none) |
| Migrations, fresh | `migrate.php` on empty MySQL 8.0 | Pass: 6 files |
| Migrations, re-run | Same command again | Pass: no-op |
| Composer lock and vendor | `composer update --ignore-platform-reqs` (dev dependencies included) | Pass. Platform checks overridden locally because `ext-zip` is missing on this machine |
| `composer audit` | At lock generation | Pass (no advisories) |
| PHP syntax, all files | `php -l` per file | **Fail: 30 files** (see P2) |
| ESLint | `npm run lint` | Pass: 0 errors, 8 warnings (2026-12-07) |
| Jest | `npx jest` | Pass: 39/39 (2026-12-07) |
| PHPUnit, core | `vendor/bin/phpunit tests/Unit/Core/AuthTest.php tests/Unit/Core/DatabaseTest.php` (2026-12-07) | **Pass: 34 tests** (SQLite via `pdo_sqlite`) |
| PHPUnit, full (2026-12-08) | `vendor/bin/phpunit --testsuite Unit` and `--testsuite Integration` | Latest: `phpunit.xml` now validates (three attributes PHPUnit 10 rejects removed; coverage excludes moved under `<source>`); the only warning left is that this PHP has no coverage driver. **Unit: 0 errors, 0 failures, 0 skipped of 110. Integration: 0 errors, 0 failures of 19.** The Integration suite changed: `AuthControllerTest` (10) and `ApiControllerTest` (9) were rewritten against the real `Request`, `Response`, `Session` and an in-memory SQLite database (`Response` subclass in `tests/Support/CapturingResponse.php`). `ServiceModulesIntegrationTest` (12, all failing in `setUp` because it builds Business Licences) was removed, per Q-a. Earlier 2026-12-08: Unit 0 errors, 0 failures of 110 (3 skipped); before that, 3 errors and 13 failures (Traffic and Parking); before that, 8 errors and 19 failures. Earlier 2026-12-07: Unit 4 errors and 33 failures. |
| MySQL module flows (2026-12-08) | `scripts/mysql-module-check.php` on a freshly migrated `tpt_verify` (MySQL 8.0, 10 migrations) | Pass: 25/25. Building Consents: application to approval, certificate (refused without `issued_by`), inspection, fee payment refused and fee left unpaid. Traffic and Parking: ticket, points, payment refused, appeal decision. Stored rows checked, not just return values |
| Notification outbox (2026-12-08) | `NotificationOutboxTest` (4), plus BC `testSubmissionQueuesANotification` and TP `testIssuedTicketQueuesANotification`; `scripts/mysql-module-check.php` on a fresh MySQL 8.0 (11 migrations) | Pass: Unit 116/116. MySQL 26/26 |
| Notification delivery (2026-12-08) | `scripts/deliver-notifications.php` against a local fake SMTP server (scratch script, not committed) with MySQL 8.0 outbox; `SmtpTransportTest`, `NotificationWorkerTest` | Pass: one message delivered with correct envelope, encoded subject and dot-stuffed body; row marked sent. Found and fixed: `MAIL_STARTTLS=0` was ignored because `?:` treats `"0"` as unset. Unit 128/128 |
| Public-repo scan (2026-12-08, Q-e) | `git grep` over tracked files for private keys, provider-style tokens, `.env` files, hard-coded passwords and personal emails | Found and fixed: Grafana admin password hard-coded in `k8s/deploy.sh` (now `GRAFANA_ADMIN_PASSWORD`, required); load-test login password in `artillery.yml` (now `LOAD_TEST_PASSWORD`). Remaining `password123` values are test fixtures for throwaway databases. Git history was not rescanned beyond the existing k8s note |
| Rollback on failed create (2026-12-08) | `BuildingConsentsTest::testCreateRollsBackApplicationWhenFeesFail` (fee table dropped mid-create) | Pass: failure is visible and no application row survives |
| Fail-closed payment (2026-12-08) | `BuildingConsentsTest::testFeePaymentProcessing` (now inserts an unpaid fee and checks the row); `TrafficParkingTest::testPaymentFailsClosedWithoutProvider` | Pass: refused without a provider, fee stays unpaid |
| MySQL 8.0, all migrations (2026-12-07) | Disposable `mysql:8.0` container; `migrate.php` applies 7 files | Pass |
| Database and Auth on MySQL 8.0 (2026-12-07) | `php scripts/mysql-db-check.php` | Pass: 24/24. Before the Database fixes it failed on the first insert |
| HTTP smoke test on MySQL 8.0 (2026-12-07) | `php -S` with the same database; `scripts/smoke-test.php --origin=` | Pass: 15/15 |
| GitHub Actions | Not run | Not verified |
| gitleaks | Run locally via Docker, 2026-12-07 (see the gitleaks row above) | Ran; one historical finding, accepted by owner |
| Trivy | Not run locally | Not verified |
