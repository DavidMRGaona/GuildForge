# Deployment guide

> Core 3.5.1

Complete guide to deploy, operate, and monitor GuildForge in production.

---

## Production architecture

### Container stack

The production environment is based on a multi-stage Docker image that includes Nginx, PHP-FPM, a queue worker, the scheduler and, when the site turns real time on, the Reverb WebSocket server, all managed by Supervisord within a single container.

The table below is prod-local (`docker-compose.prod.yml`). Production runs the same image on a deployment platform, with its own PostgreSQL and Redis: see [Deployment](#deployment).

| Container | Image | Port | Function |
|-----------|-------|------|----------|
| `guildforge_app_prod` | Dockerfile.prod (PHP 8.5 FPM Alpine) | 8000 | Application (Nginx + PHP-FPM + queue worker + scheduler + Reverb when real time is on) |
| `guildforge_db_prod` | postgres:17-alpine | - | PostgreSQL database |
| `guildforge_redis_prod` | redis:7.2-alpine | - | Redis (available for cache, sessions and queues) |

In the development environment, the following are also included:

| Container | Image | Port | Function |
|-----------|-------|------|----------|
| `guildforge_elasticsearch` | elasticsearch:9.2.4 | 9200 | Log storage |
| `guildforge_kibana` | kibana:9.2.4 | 5601 | Log visualization |
| `guildforge_mailpit` | axllent/mailpit:v1.31 | 8025 | Development mail server |

### Network diagram

```
                         Internet
                            |
              [Reverse proxy :443 (TLS)]
                            |
                            v :8000
            +---------------+-----+
            | guildforge_app_prod |
            |  +--------------+   |
            |  |    Nginx     |   |
            |  |   :8000      |   |
            |  +------+-------+   |
            |         |           |
            |  +------+-------+   |
            |  |   PHP-FPM    |   |
            |  |   :9000      |   |
            |  +--------------+   |
            |                     |
            |  +--------------+   |
            |  | Queue worker |   |
            |  +--------------+   |
            |  +--------------+   |
            |  |  Scheduler   |   |
            |  +--------------+   |
            +----------+----------+
                       |
            +----------+----------+
            |                     |
  +---------+----------+  +-----+-----------------+
  | guildforge_db_prod |  | guildforge_redis_prod |
  |     PostgreSQL     |  |         Redis         |
  |       :5432        |  |         :6379         |
  +--------------------+  +-----------------------+
```

All containers communicate through the `guildforge_prod` Docker network (bridge driver). Only the application container exposes its port to the host.

---

## Docker

### Production Dockerfile

The `Dockerfile.prod` file uses a multi-stage build to optimize image size and security:

**Stage 0a: `vendor` (Composer 2.10)**
- Installs the production PHP dependencies (`composer install --no-dev --no-scripts --no-autoloader --ignore-platform-reqs`), cached while `composer.json` and `composer.lock` do not change
- Extracts the CSS the admin panel theme imports from `vendor/filament` (`resources/css` and the prebuilt `dist/*.css`), so a Filament release that changes no CSS keeps the cached asset build

**Stage 0b: `frontend-sources` (Alpine)**
- Keeps only the files the frontend build reads (`resources`, `modules`, the npm and Vite configuration, and `app/Filament` for the panel theme's `@source`), so commits that only touch other PHP code reuse the cached asset build

**Stage 1: `assets` (Node 24 Alpine)**
- Installs npm dependencies (`npm ci`)
- Compiles frontend assets and the admin panel theme (`resources/css/filament/admin/theme.css`) with `npx vite build`, using Filament's CSS from the `vendor` stage; types are checked by CI, which every deployment waits for
- Compiles module assets with the core's toolchain (`sh scripts/build-module.sh`, for a `vite.config.ts` on `defineModuleConfig`), after `npm ci` of the module's runtime libraries when it has a `package.json`; any other `vite.config.ts`, or a module that fails to install or build, fails the image. Production builds from the repository carry no modules (they live outside the host repository), so this only does work in prod-local
- Consolidates module build artifacts for copying to the final stage

**Stage 2: `final` (PHP 8.5 FPM Alpine 3.24)**
- The base image is pinned to the patch release (`php:8.5.12-fpm-alpine3.24`): a floating tag such as `8.5-fpm-alpine3.24` lets the build host reuse an older base from its cache. Bump it by hand for each PHP security release
- Installs system dependencies (Nginx, Supervisor, image libraries)
- Installs PHP extensions: `pdo_pgsql`, `pgsql`, `gd`, `zip`, `bcmath`, `intl`, `mbstring`, `exif`, `pcntl`, plus `redis` 6.3.0 and `imagick` 3.8.1 built from their GitHub release tags, checked against a pinned sha256 (not PECL: pecl.php.net going down would break every build). A version bump changes the URL, the hash and, for imagick, the version written into `php_imagick.h`, in both `Dockerfile.prod` and `docker/php/Dockerfile` (which also builds Xdebug this way)
- OPcache is compiled into PHP 8.5, so it is not in that list. Do not add `zend_extension=opcache`: PHP would print "Failed loading Zend extension" on every start. The build fails if `php -m` or `php-fpm -m` does not list `Zend OPcache`
- `icu-data-full` comes with `icu-libs`, which on Alpine only brings English locale data: without it `intl` (`Number::format(..., locale: 'es')`, `NumberFormatter`, `IntlDateFormatter`) silently falls back to the root locale, with "1.36" instead of "1,36" and English month names. The build fails if `es` does not format with a decimal comma; `docker/php/Dockerfile` installs and checks it the same way, and `IntlLocaleDataTest` fails in any environment without the data
- Copies the PHP dependencies from the `vendor` stage and runs `composer check-platform-reqs --no-dev` against this PHP build; after copying the source, `composer dump-autoload --optimize` publishes Filament's assets
- Copies source code and compiled assets from stage 1
- Copies compiled module assets to their corresponding directories
- Backs up modules to `/opt/modules-image` (Docker volumes mask the modules directory)
- Configures Nginx, Supervisord, and PHP with production files
- Exposes port 8000

### docker-compose.prod.yml

Defines three services for local production simulation:

```bash
make prod-up       # Start (http://localhost:8000)
make prod-down     # Stop
make prod-logs     # View logs
make prod-ps       # Status
```

`app-prod` reads `.env.prod.local` at the repository root, which is not versioned and has no template: without it `make prod-up` fails. Start from `src/.env.example` and set at least:

```env
APP_ENV=production
APP_KEY=base64:...            # docker exec guildforge_app php artisan key:generate --show
APP_URL=http://localhost:8000
DB_HOST=db-prod
DB_DATABASE=guildforge_prod
DB_USERNAME=guildforge_prod
DB_PASSWORD=secret_prod
REDIS_HOST=redis-prod
```

**Services:**

| Service | Configuration |
|---------|---------------|
| `app-prod` | Image from `Dockerfile.prod`, env from `.env.prod.local`, volumes for storage and modules |
| `db-prod` | PostgreSQL 17 Alpine, database `guildforge_prod`, healthcheck with `pg_isready` |
| `redis-prod` | Redis 7.2 Alpine, healthcheck with `redis-cli ping` |

**Persistent volumes** (Docker prefixes them with the Compose project name, by default the checkout directory, e.g. `<project>_guildforge_prod_db_data`):
- `guildforge_prod_db_data` - PostgreSQL data
- `guildforge_prod_storage` - Laravel storage (logs, cache, sessions, uploads, copies of personal data waiting to be downloaded)
- `guildforge_prod_redis_data` - Redis data
- `guildforge_prod_modules` - installed modules

### Production entrypoint

The `docker/prod/entrypoint.sh` script runs when the container starts. It runs as root, but every `artisan` command goes through its `artisan()` function, which runs it as `www-data` with `su-exec`: the app runs as `www-data` and must be able to rewrite what the boot writes (compiled views, the config cache, logs). It also runs it with `-d error_log=`, so PHP's own errors during the start go to the container output: a fatal error there would otherwise only be in a file inside a container that stops. The image build fails if the script calls `artisan` any other way.

1. Creates required directories (storage, bootstrap/cache, modules, public/build/modules)
2. Sets permissions (775 and owner `www-data` for storage, bootstrap/cache, modules, public/build), which also repairs files a boot run as root left in the volumes
3. Syncs modules from the image (`module:sync-from-image`)
4. Publishes module build assets (`module:publish-build-assets`)
5. Creates the storage symbolic link if it does not exist
6. Opens the deployment log entry (`core:record-deployment start`)
7. Runs pending migrations (`migrate --force`); on failure it records `fail` and stops
8. Discovers modules (`module:discover`) and syncs permissions (`permissions:sync`)
   - then syncs the knowledge base (`knowledge:sync`) and the site search (`search:sync`); a failure only logs a warning and never stops the start
9. Caches configuration, clears routes and caches views; on failure it records `fail` and stops
10. Decides whether the Reverb server starts: `realtime:status` (on the cached configuration, the application's own rule) sets `SUPERVISOR_REVERB_AUTOSTART` to `true` or `false`
11. Closes the deployment log entry (`core:record-deployment finish`)
12. Lists any file in `storage/framework`, `storage/logs` or `bootstrap/cache` not owned by `www-data` as a warning and hands it back to `www-data` (the start goes on)
13. Starts Supervisord

### Supervisord

Manages six processes inside the production container:

| Process | Command | Configuration |
|---------|---------|---------------|
| nginx | `nginx -g "daemon off;"` | Auto-start, auto-restart |
| php-fpm | `php-fpm` | Auto-start, auto-restart |
| queue-worker | `php /var/www/html/artisan queue:work --sleep=3 --tries=3 --max-time=3600` | 1 process, www-data user, stop timeout 3600s, no `--force` (pauses under `artisan down`) |
| scheduler | `php /var/www/html/artisan schedule:work` | www-data user (runs `CheckModuleUpdatesJob` daily at 04:00 and module tasks) |
| logrotate | `logrotate /etc/logrotate.guildforge.conf`, every hour | root; rotates the error logs once a day. See [Technical logs](#technical-logs-and-how-long-they-are-kept) |
| reverb | `php /var/www/html/artisan reverb:start --host=127.0.0.1 --port=8080` | www-data user, auto-restart; starts only when real time is on (`SUPERVISOR_REVERB_AUTOSTART`, set by the entrypoint), otherwise `STOPPED`. See [Real time](./realtime.md) |

`supervisorctl` talks to supervisord through `/run/supervisord.sock`:

```bash
docker exec <container> supervisorctl status
docker exec <container> supervisorctl restart php-fpm
docker exec <container> supervisorctl stop 'queue-worker:*' scheduler   # e.g. before a database dump
docker exec <container> supervisorctl start 'queue-worker:*' scheduler
```

At startup supervisord logs `CRIT Server 'unix_http_server' running without any HTTP authentication checking`. This is expected, not a failure: the socket is owned by root with mode `0700`, so only root inside the container can use it.

### Technical logs and how long they are kept

No access log is kept: nginx and PHP-FPM have theirs turned off, so the container records nothing about each visit.

| Log | Where | What it holds | Kept |
|-----|-------|---------------|------|
| Application | `storage/logs/laravel-<date>.log` | Warnings and errors of the application. With `BOT_LOG_BLOCKED` on, also the address of each blocked bot | 14 days (`LOG_DAILY_DAYS`) |
| Web server errors | `/var/log/nginx/error.log` | Requests that failed (level `error` and above), with the address of whoever connected and the request line | 14 days, rotated daily |
| PHP errors | `/var/log/php_errors.log` | Errors PHP reports itself in PHP-FPM, the queue worker, the scheduler and the real-time server | 14 days, rotated daily |
| Process supervisor | `/var/log/supervisord.log` | Processes starting and stopping, no addresses | Rotated by size |
| Container output | stdout and stderr | Start-up messages, PHP errors of the start-up, process events, names of scheduled tasks and queued jobs, what a command prints when it fails, PHP-FPM notices, and no access lines | Its retention does not depend on the software |

"14 days" is today's file and the 13 before it. An error log that passes 10 MB rotates at the next hourly run instead of waiting for the day to end, so during a storm of errors fewer than 14 days are kept. The files under `/var/log` live inside the container, so replacing it removes them sooner. `docker/prod/logrotate.conf` holds the rotation, which supervisord asks for every hour, the first time a minute after it starts.

If `LOG_CHANNELS` also sends the application log elsewhere (`elasticsearch`, `stderr`), its retention there does not depend on the software. Neither does that of whatever sits in front of the container and keeps logs of its own.

---

## CI/CD

### GitHub Actions

The project uses two main workflows, a dependency audit and one reusable workflow:

#### 1. CI (`ci.yml`)

Runs on every push or pull request to `main`, weekly (Mondays at 05:00 UTC) and by hand (`workflow_dispatch`). The ruleset of `main` requires the `test` and `lint` checks. Scheduled and manual runs never deploy: `deploy.yml` starts only after the CI of a push.

**Job `gate`:**
- Runs first and decides whether the suite has to run; `test`, `test (Madrid storage)` and `lint` are skipped only when it answers exactly `reuse=true`, so any failure of `gate` runs everything
- On a pull request it records the tree of the merge commit it tests (`refs/pull/N/merge`) in the `ci-tested-tree` artifact (kept 30 days), since the runs API only gives the head of the pull request
- On a push to `main` it skips the suite when the commit is the merge commit of a pull request and a successful CI run of that pull request tested the same tree. When another pull request was merged in between, the tree differs and the suite runs
- On a pull request that only changes `src/VERSION` (a release) it skips the suite when CI of the base commit on `main` passed; while that run is still going, or after it failed, the suite runs
- The run summary says which result was reused, or why the suite runs
- It decides which jobs the diff needs, from the paths it changes (`.github/scripts/ci-blocks.sh`, whose header lists the blocks; its cases are in `ci-blocks-test.sh`, run by `quality`): `docs/**` and the root `README.md` run nothing; `src/resources/js/**` and `src/resources/css/**` run `lint` and, in one part, the PHP tests whose code reads the front end (`phpunit-part.php --select=front`); the PHP folders run `quality` and the suite, plus `lint` for `src/app/Filament/**` and `src/resources/views/**`; any other path, and any diff under `.github/`, runs everything. A job is skipped only when `gate` answers exactly `false` (or `none` for the suite), and `test` accepts a skipped job only then; the schedule and manual runs run everything. The rules and how to change them: [What CI and local checks run](ci-and-tests.md)
- It also decides the storage zones the suite runs in (output `zones`): UTC alone on pull requests and pushes, every zone on the weekly and manual runs and when the diff touches the date base (`src/app/Infrastructure/Time/`, the `StoresInstantsInStorageTimezone` trait, `TimezoneService`, the storage zone converter and its command, `config/app.php`, `bootstrap/app.php`, the migrations that record the storage zone, `tests/Support/Time/` and `ci.yml` itself). If it cannot decide, every zone runs
- Skipped jobs report `skipped`, which counts as passed for the required checks, and the run ends in `success`, so `deploy.yml` starts as usual

**Job `test`:**
- Services: PostgreSQL 17, Redis 7.2
- Steps: checkout, setup PHP 8.5, composer install, Rector (`vendor/bin/rector process --dry-run`), Pint (`vendor/bin/pint --test`), PHPStan (`vendor/bin/phpstan analyse`), setup Node 24, npm ci, build assets, check the module import map (`npm run verify:build`), prepare `.env`, run migrations, run tests (`php artisan test --parallel`, on PostgreSQL, instants stored in UTC)

**Job `test (Madrid storage)`:**
- Runs in parallel with `test`: the same suite, without the static checks, with `APP_STORAGE_TIMEZONE_DEFAULT=Europe/Madrid` (sites not converted to UTC yet, and `timezone:convert-storage --reverse`)
- Only when `gate` chose every zone: weekly, by hand, or on a diff that touches the date base. A failure of the weekly run reaches whoever last edited the schedule through GitHub's notification

> **Note on PostgreSQL versions:** CI, development and prod-local use PostgreSQL 17, the major version production runs. Migrations use Laravel's schema builder, so they also run on SQLite (local tests); CI runs migrations and tests on PostgreSQL 17.

**Job `lint`:**
- Runs in parallel with `test`
- Steps: checkout, actionlint (with shellcheck) on the workflows, setup Node 24, npm ci, TypeScript type checking, public API report (`npm run check:public-api`), ESLint, Prettier, Vitest

#### 2. Deploy (`deploy.yml`)

Runs automatically when the CI workflow of a push to `main` completes successfully, and on demand from the Actions tab (`workflow_dispatch` on `main`). Runs never overlap (`concurrency: deploy-production`, without cancelling the one in progress): a new run waits for the running one to finish, and only one run can wait; if another arrives meanwhile, it replaces the waiting run, which shows up as cancelled. That is harmless, since each run deploys only its own commit, and only while it is still the head of `main` (see below).

**Only the commit that passed CI is deployed.** The deployment platform deploys the head of `main`, not a given commit, so the workflow pins the commit that passed CI (the CI run's commit; for a manual run, the head of `main` when it starts) and checks it three times:
- Before the canary: if `main` has moved on, the run deploys nothing and ends with a notice; the run for the newer commit deploys it once its CI passes
- When the canary deployment finishes: the deployed commit reported by the platform must be that commit, or the run fails and the other targets are not deployed
- Before the rollout: if `main` has moved on during the canary, the rollout deploys nothing and ends with a warning (the run still succeeds); the run for the newer commit deploys it

**Strategy (canary first):**
- **`canary` job.** Picks the target whose deploy URL has `uuid=<CANARY_RESOURCE_UUID>` (it fails if the repository secrets are missing or do not match exactly one target; it never deploys blindly), triggers its deployment through the platform's API (a POST to the deploy URL with `DEPLOY_API_TOKEN` as bearer token), polls the deployment status every 10 s until it is `finished` (20 min at most; `failed` or cancelled stops the run) and then requires 5 consecutive HTTP 200 responses from `CANARY_HEALTH_URL`, 6 s apart (5 min at most)
- **`rollout` job.** Runs only once the canary is healthy and triggers the deployment of every other target, without waiting for them
- Deploy URLs, the platform host and the token are masked in the logs

**If the canary fails,** the other targets keep the previous version; only the canary runs the broken one. Fix the problem and merge to `main` (CI deploys again), or roll the canary back from the deployment platform's history. If the failure was transient (platform hiccup, slow start), rerun the workflow from the Actions tab (`Run workflow` on `main`, `skip_canary` unchecked), which deploys the current `main` canary first again.

**Emergency (`skip_canary`).** Running the workflow by hand with `skip_canary` checked skips the canary and the commit checks, and deploys the head of `main` to every target at once, as before the canary existed. Use it only when the canary itself is the problem (for example, the canary target is down for reasons unrelated to the release, or the token cannot read deployment status).

**Full pipeline:**

```
Push to main
    ↓
CI: gate (same tree as its pull request's CI? then skip the rest)
    ↓
CI: test, test (Madrid storage)    ←── in parallel ──→    CI: lint (TypeScript + ESLint)
    ↓                                                              ↓
    +──────────── All succeed (or skipped by gate) ────────────────+
                              ↓
                Deploy (canary): deploy, wait for "finished",
                5 consecutive 200s from CANARY_HEALTH_URL
                              ↓
                Deploy (rollout): every other target
```

#### 3. Dependency audit (`dependency-audit.yml`)

Checks both lock files for security advisories, without installing anything:
- Job `composer`: `composer audit --locked` on `src/composer.lock`; abandoned packages are listed without failing
- Job `npm`: `npm audit --package-lock-only --audit-level=moderate` on `src/package-lock.json`; moderate, high and critical advisories fail it, low ones are listed

It runs:
- On pull requests to `main` that change `src/composer.json`, `src/composer.lock`, `src/package.json`, `src/package-lock.json` or the workflow itself: the locks they bring must be clean
- Every day at 06:17 UTC on `main`, to catch advisories published after the locks last changed; GitHub mails a failed scheduled run to whoever last edited the workflow's schedule
- On demand from the Actions tab (`workflow_dispatch`)

It is not a required check and Deploy does not wait for it, on purpose: a new advisory must not block unrelated pull requests or deployments. When it fails, update the affected packages in a pull request of their own: `composer update <packages> --no-install` (only `composer.lock` changes), or `npm install --package-lock-only` with the npm of the Node container. A dependency that pins a vulnerable version exactly can be lifted with `overrides` in `package.json`, scoped to that dependency and within the same major (as `@tailwindcss/typography` → `postcss-selector-parser`).

`package.json` also overrides `minimatch` (`^11.0.5`) and `glob` (`^14.0.4`) for every package, because their advisories are only fixed in majors that ESLint, `@eslint/config-array`, typescript-eslint, `editorconfig` and `js-beautify` do not accept yet. They only run in tooling: ESLint (which files it checks and the configuration each one gets), and the `js-beautify` and `editorconfig` CLIs. Before they were forced, ESLint's list of checked files, its ignored files and the configuration computed for every file under the core's and the modules' JavaScript paths were compared with the previous versions and came out identical. Remove both overrides once those packages accept these majors; if an override ever has to move to another major, compare ESLint's files and configurations the same way first, since a change in glob matching does not raise any error.

#### 4. Module release (`reusable-module-release.yml`)

Reusable workflow for publishing modules as ZIP packages in GitHub Releases.

**Stages:**
1. **Validate**: verifies that `module.json` exists, the version is valid semver and matches the tag, and `requires.core` (and any `filament`, `php`, `laravel` constraint) is present and valid
2. **Test**: runs the module's PHPUnit suite inside the host application checked out at `host_ref` (default `main`); see `docs/module-ci-cd.md`
3. **Release**: compiles Vue assets (if the module has them), creates ZIP, generates changelog, publishes GitHub Release with ZIP, SHA-256 checksum and `module.json`

### Required secrets

| Secret | Description |
|--------|-------------|
| `WEBHOOK_URL_SERVER_1` | Deploy URL (deployment platform API) of the first target |
| `WEBHOOK_URL_SERVER_2` | Deploy URL (deployment platform API) of the second target |
| `DEPLOY_API_TOKEN` | Deployment platform API token, sent as bearer token; it must be allowed to read deployments, since the canary job polls their status |

### Canary secrets

Configure in GitHub → Settings → Secrets and variables → Actions → Secrets, next to the deploy URLs (secrets, so they stay masked in the run logs):

| Secret | Description |
|----------|-------------|
| `CANARY_RESOURCE_UUID` | Resource identifier of the canary target, as it appears in its deploy URL (`uuid=` parameter); it must match exactly one of the deploy URLs |
| `CANARY_HEALTH_URL` | Public health URL of the canary (its `/up` endpoint) |

To add a target, add its secret and a line to `WEBHOOKS` in `deploy.yml`; it is deployed in the rollout.

`GITHUB_TOKEN`, used by `reusable-module-release.yml` in the module repositories, is provided by GitHub Actions; there is nothing to configure.

---

## Environment variables

### Required variables in production

| Variable | Description | Example |
|----------|-------------|---------|
| `APP_NAME` | Application name | `GuildForge` |
| `APP_ENV` | Runtime environment | `production` |
| `APP_KEY` | Encryption key (generate with `php artisan key:generate`) | `base64:...` |
| `APP_DEBUG` | Debug mode (always `false` in production) | `false` |
| `APP_URL` | Public application URL | `https://guildforge.example.com` |
| `APP_LOCALE` | Language of the site: `es` or `en`, and the browser shows any other in Spanish. A region (`en_GB`) keeps its date formats in the browser, but the server has no texts of its own for it, so set `APP_FALLBACK_LOCALE` to its language (`en`) too | `es` |
| `DB_CONNECTION` | Database driver | `pgsql` |
| `DB_HOST` | PostgreSQL host | `db-prod` |
| `DB_PORT` | PostgreSQL port | `5432` |
| `DB_DATABASE` | Database name | `guildforge_prod` |
| `DB_USERNAME` | Database user | `guildforge_prod` |
| `DB_PASSWORD` | Database password | (secret) |
| `REDIS_HOST` | Redis host | `redis-prod` |
| `REDIS_PORT` | Redis port | `6379` |
| `REDIS_PASSWORD` | Redis password | (secret or `null`) |
| `REDIS_PREFIX` | Redis key prefix | `guildforge_` |
| `REDIS_CACHE_DB` | Redis database of the cache store; each tenant sharing a Redis needs a different value | `1` |
| `CACHE_STORE` | Cache driver | `database` |
| `QUEUE_CONNECTION` | Queue driver | `database` |
| `SESSION_DRIVER` | Session driver | `database` |
| `SESSION_SECURE_COOKIE` | HTTPS-only cookies | `true` |
| `TRUSTED_PROXIES` | Proxies between the visitor and the application, separated by commas. `*` trusts only the last one: enough with a single proxy, wrong with more (see [The visitor's address](#the-visitors-address-behind-proxies)) | `192.168.1.0/24` |
| `MAIL_MAILER` | Mail driver | `resend` or `ses` |
| `MAIL_FROM_ADDRESS` | Sender address | `noreply@guildforge.example.com` |
| `MAIL_FROM_NAME` | Sender name | `GuildForge` |
| `CLOUDINARY_URL` | Cloudinary connection URL | `cloudinary://KEY:SECRET@CLOUD` |
| `VITE_CLOUDINARY_CLOUD_NAME` | Cloudinary cloud name sent to the frontend at runtime (optional: defaults to `CLOUDINARY_CLOUD_NAME`, then to the host of `CLOUDINARY_URL`) | `your-cloud-name` |
| `CLOUDINARY_PREFIX` | Cloudinary file prefix | `guildforge` |
| `LOG_CHANNELS` | Channels of the `stack` logger; add `elasticsearch` to ship logs | `daily,elasticsearch` |
| `ELASTICSEARCH_ENABLED` | Enable the `elasticsearch` log channel | `true` |
| `ELASTICSEARCH_HOST` | Elasticsearch host | `elasticsearch` |
| `ELASTICSEARCH_PORT` | Elasticsearch port | `9200` |
| `ELASTICSEARCH_INDEX` | Log index name | `guildforge-logs` |
| `ELASTICSEARCH_SSL` | Use SSL for Elasticsearch | `true` or `false` |
| `BOT_PROTECTION_ENABLED` | Bot protection | `true` |
| `BCRYPT_ROUNDS` | Hashing rounds (12 recommended for production) | `12` |
| `MODULES_PATH` | Module path relative to the application | `modules` |
| `GITHUB_TOKEN` | GitHub token for update checks (`config/updates.php`; 60 requests/hour without it, 5000 with it) | `ghp_…` |
| `RESEND_API_KEY` | Resend API key when `MAIL_MAILER=resend` | (secret) |
| `SES_SNS_TOPIC_ARN` | SNS topic whose bounce and complaint notices the site takes; empty takes any signed one | `arn:aws:sns:eu-west-1:123456789012:mail` |
| `SOURCE_COMMIT` | Deployed commit, injected by the deployment platform; do not set by hand (see `config/updates.php`) | - |
| `CORE_GITHUB_BRANCH` | Branch the application deploys from, compared on the core updates page | `main` |

> **Push notifications (optional):** `WEB_PUSH_PUBLIC_KEY`, `WEB_PUSH_PRIVATE_KEY` and `WEB_PUSH_SUBJECT` (from `php artisan web-push:keys`, one pair per installation) turn on browser push notifications; they need the queue worker, the scheduler and outgoing HTTPS to the browsers' push services. See [Push notifications](./web-push.md).

> **Real time (optional):** `BROADCAST_CONNECTION=reverb` and the `REVERB_*` variables turn on WebSockets. The production image then starts the Reverb process and already sends `/app/` to it; set `REVERB_HOST=127.0.0.1` (and keep `REVERB_PORT` at `8080`). Without them the site polls. See [Real time](./realtime.md).

> **Note on Redis vs database:** the default configuration uses `database` for cache, queues, and sessions, which simplifies deployment and does not require Redis to be available. For better performance in production, you can switch to `redis` for all three variables (`CACHE_STORE`, `QUEUE_CONNECTION`, `SESSION_DRIVER`), since Redis is part of the production stack.

### Secret management

- **Never** commit `.env` files to the repository
- Use system environment variables or the deployment platform's variables
- For local production, use `.env.prod.local` at the repository root (excluded from Git, no template; see [docker-compose.prod.yml](#docker-composeprodyml))
- Use different credentials for each environment (development, staging, production)
- `APP_DEBUG=false` always in production

---

## Database

### PostgreSQL 17 configuration

The prod-local container uses `postgres:17-alpine` with the following configuration:

- **Database**: `guildforge_prod`
- **User**: `guildforge_prod`
- **Healthcheck**: `pg_isready` every 5 seconds with 5 retries
- **Persistent volume**: `guildforge_prod_db_data`

### Backup and restore

**Production:** backups are the responsibility of the hosting infrastructure (database volumes, the `storage` and `modules` bind mounts); the application ships no backup cron. Before a one-off dump, stop `queue-worker` and `scheduler` if you need a quiet database (see [Supervisord](#supervisord)).

**Development:** `make db-backup` writes `./backups/backup_<Ymd_His>.sql` from `guildforge_db`, and `make db-restore` loads the newest file in `./backups/`. They do not touch prod-local or production.

**Manual backup in prod-local:**

```bash
docker exec guildforge_db_prod pg_dump -U guildforge_prod guildforge_prod > backup.sql
```

**Manual restore in prod-local:**

```bash
cat backup.sql | docker exec -i guildforge_db_prod psql -U guildforge_prod -d guildforge_prod
```

### Migration strategy

- Migrations run automatically when the production container starts (in `entrypoint.sh` with `--force`)
- All migrations must be compatible with PostgreSQL (CI and production) and SQLite (local tests)
- Use Laravel's schema builder, not raw SQL
- UUID primary keys: `$table->uuid('id')->primary()`
- In development, roll back with `make migrate-rollback`. In production, write migrations the previous release can run against: redeploying an older image does not roll migrations back

---

## External services

### Cloudinary (images)

Cloudinary handles image storage, transformation, and delivery.

**Configuration:**

| Variable | Description |
|----------|-------------|
| `CLOUDINARY_URL` | Full connection URL (`cloudinary://API_KEY:API_SECRET@CLOUD_NAME`) |
| `VITE_CLOUDINARY_CLOUD_NAME` | Cloud name sent to the frontend at runtime (optional: defaults to `CLOUDINARY_CLOUD_NAME`, then to the host of `CLOUDINARY_URL`) |
| `CLOUDINARY_PREFIX` | Prefix for organizing files (`guildforge`) |
| `VITE_CLOUDINARY_PREFIX` | Same prefix for the frontend |

**Image optimization:**

| Variable | Default value |
|----------|---------------|
| `IMAGE_OPTIMIZATION_ENABLED` | `true` |
| `IMAGE_OPTIMIZATION_MAX_WIDTH` | `2048` |
| `IMAGE_OPTIMIZATION_MAX_HEIGHT` | `2048` |
| `IMAGE_OPTIMIZATION_QUALITY` | `85` |

Uploaded JPEG, PNG and WebP images are stored without EXIF (GPS position included), IPTC, XMP and comments, whatever these settings say (core#962). An image that cannot be cleaned, or with more than 64 megapixels (25 if it is not a JPEG, or without the `imagick` extension), is refused with a message on its field instead of being stored (core#1096). Images stored by an earlier version keep theirs until `php artisan media:strip-metadata` cleans them: run it once without `--apply` to see how many there are, back up the Cloudinary folder of the site, then run it with `--apply`, which asks for confirmation naming the cloud and the prefix (`--folder=` and `--limit=` split the work; it resumes where it stopped). A version with core#1096 checks more than earlier ones did, so run it again after updating to it: files already checked are read once more, and those it cannot clean are counted as failed and left as they are. Details in [Media sources → Image metadata](./modules/media-sources.md#image-metadata).

Modules that keep private files (minutes, accounts, photos of receipts) store them in the same account as private `raw` resources, images included and always without their metadata (core#1025), and read them on the server through the download API with an address signed for a few minutes (core#1015, [Private files](./modules/private-files.md)). Cloudinary's «Allow delivery of PDF and ZIP files» setting (*Settings → Security*, off on free accounts) does not affect that download, so it can stay off. If a download fails, the log says `[PrivateFiles] The store refused to hand over a private file.` with the HTTP status and Cloudinary's reason. Setting a turned photo upright takes some 30 bytes of memory per pixel, outside PHP's `memory_limit` with Imagick: about 700 MB at 24 megapixels, and the store refuses turned photos over 25.

The `DeletesCloudinaryImages` trait automatically deletes old Cloudinary images when the fields configured in `$cloudinaryImageFields` are updated.

**After deploying a new core version, run `php artisan media:sync`** (`docker exec guildforge_app php artisan media:sync`, or the **Actualizar** button of **Contenido → Biblioteca de medios**). The media library shows an image only while its index rows were written by the version of each source running now (core#837): until the first sync after a new release, every image of the core sources is listed with the «Imagen oculta» placeholder and is not offered in «Elegir de la biblioteca». The daily sync settles it if nobody runs it. Module updates from the panel queue it on their own.

### Email (Resend / SES)

GuildForge supports two mail providers for production:

**Resend** (package `resend/resend-laravel`):

```env
MAIL_MAILER=resend
RESEND_API_KEY=re_xxxxx
```

**Amazon SES** (package `aws/aws-sdk-php`):

```env
MAIL_MAILER=ses
AWS_ACCESS_KEY_ID=xxxxx
AWS_SECRET_ACCESS_KEY=xxxxx
AWS_DEFAULT_REGION=eu-west-1
```

In development, Mailpit captures all emails at http://localhost:8025.

### Elasticsearch (logging)

Elasticsearch stores application logs for search and analysis in Kibana (the site's search does not use it).

**Configuration:**

```env
ELASTICSEARCH_ENABLED=true
ELASTICSEARCH_HOST=elasticsearch
ELASTICSEARCH_PORT=9200
ELASTICSEARCH_INDEX=guildforge-logs
ELASTICSEARCH_SSL=false       # true when using HTTPS
ELASTICSEARCH_USER=            # user, if authentication is enabled
ELASTICSEARCH_PASSWORD=        # password, if authentication is enabled
LOG_CHANNELS=daily,elasticsearch
```

**Verify connection:**

```bash
make es-test       # Connection test and test log submission
make es-health     # Cluster health
make es-indices    # Index list
```

### Knowledge base search (Meilisearch)

The in-app help (knowledge base) searches its guides with [Meilisearch](https://www.meilisearch.com) when it is configured. It is optional: without it the built-in fallback searches the guides in PHP and everything works, only with simpler ranking and without typo tolerance.

| Variable | Description | Example |
|----------|-------------|---------|
| `SCOUT_DRIVER` | `meilisearch` to use the search service, `null` (default) for the built-in fallback | `meilisearch` |
| `SCOUT_PREFIX` | Prefix of the index names; unique per site when several share one Meilisearch | `site1_` |
| `MEILISEARCH_HOST` | URL of the Meilisearch service | `http://meilisearch:7700` |
| `MEILISEARCH_KEY` | API key of the site | (secret) |

**One key per site.** Do not give a site the master key. Create an API key for each site restricted to its prefix (`indexes: ["site1_*"]`) with the actions the site needs (documents, indexes and settings, search). A key limited to its prefix cannot read or delete another site's indexes.

**Indexing.** `knowledge:sync` runs on every container start (see [Production entrypoint](#production-entrypoint)): it loads the guides of the core and the enabled modules into the database and refreshes the index. Run it by hand after changing the search variables.

**The index can be rebuilt.** It is derived from the guides and the database, so it needs no backup: if the volume is lost, start Meilisearch again and run `php artisan knowledge:sync`.

**Failures never reach visitors.** If Meilisearch is down or the key is wrong, searches fall back to the built-in search and a warning is logged; the deploy does not fail either.

### Redis

Redis serves the cache, sessions and queues when `CACHE_STORE`, `SESSION_DRIVER` and `QUEUE_CONNECTION` are set to `redis` (the defaults are `database`).

**Configuration:**

```env
REDIS_CLIENT=phpredis
REDIS_HOST=redis-prod
REDIS_PASSWORD=null           # set in production if Redis requires one
REDIS_PORT=6379
REDIS_PREFIX=guildforge_
REDIS_CACHE_DB=1              # one value per tenant when tenants share a Redis
```

When several instances (tenants) share one Redis, each needs its own `REDIS_PREFIX` and its own `REDIS_CACHE_DB` (for example `1` and `2`).

**Never run `php artisan cache:clear` or `php artisan optimize:clear` in production.** With the Redis store they run `FLUSHDB` on the cache database, which drops every cache entry and the `queue:restart` signal of every tenant using that database. Cache locks (unique jobs, `withoutOverlapping` tasks) are not there: `lock_connection` is `default`, so they live in database 0, which every instance sharing that Redis uses, separated only by `REDIS_PREFIX`. To refresh compiled files on a live site, run `php artisan module:refresh-caches` (hidden from `artisan list`): it rebuilds in place the caches in use without touching the data cache. The individual `config:clear`, `route:clear` and `event:clear` commands also leave the data cache alone, but a request arriving between the clear and the next cache build may fail to load the file.

---

## Monitoring

### Logging with Elasticsearch

Logs reach Elasticsearch when `ELASTICSEARCH_ENABLED=true` **and** `elasticsearch` is one of the `LOG_CHANNELS` (e.g. `LOG_CHANNELS=daily,elasticsearch`). The default logger is a `stack` of the channels in `LOG_CHANNELS` (`daily` by default); `ELASTICSEARCH_ENABLED` only turns the `elasticsearch` channel from a no-op into a real handler.

**Verify that Elasticsearch is running:**

```bash
# Cluster health
curl -s http://localhost:9200/_cluster/health?pretty

# List indices
curl -s http://localhost:9200/_cat/indices?v

# View recent container logs
docker logs guildforge_elasticsearch --tail 50
```

### Kibana

Kibana provides a web interface for visualizing and searching logs stored in Elasticsearch.

- **URL**: http://localhost:5601 (development)
- Connects automatically to Elasticsearch
- Create an index pattern `guildforge-logs*` to start visualizing logs

### Mail monitoring (Filament widget)

The admin panel includes widgets for monitoring the mail system:

- **MailHealthWidget**: shows the mail system status (visible to administrators only)
- **MailStatsOverviewWidget**: mail delivery statistics (visible to administrators only)

These widgets are configured from the dashboard settings page at `/admin/configuracion/dashboard-settings`.

### Health endpoint

Nginx exposes a `/health` endpoint that returns `200 OK` with the text "healthy". This endpoint can be used for load balancer health checks or monitoring services:

```bash
curl http://localhost:8000/health
# healthy
```

`/health` is answered by Nginx alone and does not boot Laravel. The container healthcheck must use Laravel's `/up` instead (see [Deployment](#deployment)).

---

## Operational notes

### OPcache, module updates and maintenance mode

`docker/prod/php.ini` sets `opcache.validate_timestamps=1` and `opcache.revalidate_freq=2`: PHP-FPM checks file timestamps at most every two seconds, so a module installed from a ZIP or updated from the admin panel takes effect without restarting the container or reloading PHP-FPM. A deployment always starts a new container, so its OPcache starts empty.

Installing a module from a ZIP and applying module updates require maintenance mode. It is a site setting (*Configuración del sitio → Mantenimiento*, keys `maintenance_enabled` and `maintenance_message`), not `php artisan down`: the queue worker runs without `--force`, so `artisan down` would pause it and queued updates would never run. The setting only closes the public site: `/admin`, Livewire requests, `/up`, `/iniciar-sesion`, the web app manifest and service worker (`/manifest.webmanifest`, `/sw.js`) and users who can access the panel keep working, and the queue worker and scheduler keep writing to the database.

A module update runs as a queued job (`UpdateModuleJob`, one per module at a time):

1. Backs up the installed module, downloads the release ZIP, verifies its `.sha256`, extracts it into `modules/.staging-<name>-*` and swaps it with the installed copy (kept as `modules/.previous-<name>-*`); publishes the module's `public/build`.
2. Runs `php artisan module:finish-update <name> <version>` (hidden from `artisan list`) in a new PHP process: the health check first, then migrations, new seeders and the recorded version in one database transaction. The commit is the point of no return.
3. Runs `php artisan module:refresh-caches` (also run after a module is enabled, disabled or installed). Each config, route or event cache in use is rebuilt by its `*:cache` command in a child process that writes to a new file beside the current one, which then replaces it with a single rename: requests keep loading the old cache until the new one is complete, and are never left without one. If a build fails, that cache is removed (the site reads the sources) and a warning is logged. Caches not in use stay that way: the deploy does not cache routes, and a module change does not start caching them. With the config cached, every Blade view is recompiled over its compiled file (Blade also writes through a rename); otherwise compiled views are cleared. Blade icon and Filament component caches are cleared. The data cache and `clear-compiled` are never touched.
4. On a failure between the swap and the commit, restores the previous files. Finally runs `php artisan queue:restart` so the worker drops the old module classes.

**Queue workers and module changes (core#624).** A worker loads the module classes once, when it starts: a job of a module enabled or updated after that would be unserialized there as an incomplete object and fail. So every change to the modules (enable, disable, install or update from a ZIP, uninstall, `module:discover`, and an update from the swap until it ends or is reverted; not the download) runs inside a *module change window* (`ModuleChangeWindowInterface`): while it is open (cache key `modules:change-in-progress`, at most 900 s if the process that opened it dies) workers take no job; when it closes it records the enabled modules (`modules:fingerprint`, names and versions). Before reserving each job (`Looping`), a worker booted with other modules stops, and supervisord starts a fresh one that loads the current modules and takes the jobs left waiting. Both keys live in the data cache next to the `queue:restart` signal; without them (cold cache, unreachable Redis) workers carry on as before. A worker that stops for this logs «The modules changed since this queue worker started» at `info`.

Sending `USR2` to PID 1 does not reload PHP-FPM: PID 1 is supervisord. To restart PHP-FPM or the workers by hand, use `supervisorctl` (see [Supervisord](#supervisord)).

### Core version and module compatibility

`src/VERSION` is the version modules declare compatibility against (`requires.core`). Bump it whenever the contract modules see changes: a minor version for compatible additions, a major version for breaking changes (core classes modules import, `BaseResource`, `ModuleServiceProvider`, or a major version of Filament, Livewire, Laravel or PHP). Other deployments leave it alone.

The core can also reject old releases of a module that would break on it, whatever their `requires.core` says: `App\Domain\Modules\CoreModuleMinimumVersions` lists the oldest version of each such module (today `game-tables` 2.2.0, because the core no longer declares `EventModel::gameTables()`). Update those modules on every tenant before deploying a core that raises their minimum.

Every boot (each request and each `artisan` command, entrypoint included) loads only the enabled modules whose `module.json` this core satisfies, and that are not older than its minimum for them; the others stay enabled in the database, are not loaded, and the panel shows a banner. Only compatible modules register migrations, so an incompatible module's migrations wait until it is compatible again. After deploying a core version, check on each tenant:

- `php artisan core:version`
- `php artisan module:list`: the `Compatible` column
- `php artisan module:check-updates --force`: available updates and releases blocked by the new core

If a module's version changed while it was incompatible (`module:discover` records the new version but skips its migrations and seeders), the entrypoint's `migrate` runs its pending migrations once the module is compatible, but nothing reruns its seeders: run `php artisan module:seed <name>`, which only runs the seeders that have not run yet.

### Rich text written with Trix (core 3.0)

Core 2 edited rich text with Trix; core 3 uses Filament 5's TipTap editor, which would restructure Trix HTML (empty paragraphs, image captions) on its first save. The migration `2026_10_08_000001_convert_trix_rich_text` converts it once, when the entrypoint's `migrate --force` runs, before anyone can edit:

- It reads `articles.content`, `events.description` and the settings `about_history` and `legal_{privacy,notice,cookies,terms}_content` (a setting that was never saved is skipped), and writes only the values that change. Tables are written directly, without touching `updated_at` or firing model events; settings go through the settings service.
- Before writing, it saves the original and the converted value of every changed field to `storage/app/backups/rich-text/trix-<Ymd-His>-<hex>.json` (in the storage volume). Nothing deletes these files: remove them once the converted content has been reviewed.
- It is idempotent: converted HTML comes back unchanged, so a second run changes nothing and writes no backup.

`php artisan content:convert-trix --dry-run` lists the values a conversion would change (`<table>.<column>#<id>` or `settings#<key>`) without writing anything. `php artisan content:convert-trix --restore=<backup>` (the file name, or its path under `storage/app/backups/rich-text`; a file elsewhere is refused) puts back the original values that nobody edited after the conversion, and only for the columns and settings the conversion covers; the restored HTML is in Trix format again, so use it only before rolling back to core 2.8, never on a site that stays on core 3.

The migration runs once: after a rollback to core 2.8 that keeps the database, it stays recorded, and deploying core 3 again does not convert what was restored or saved with Trix in the meantime. After that redeploy, and before anyone edits, run `php artisan content:convert-trix --dry-run` and, if it lists anything, `php artisan content:convert-trix` (as root, or as `www-data` once the backup directory belongs to it: the first conversion creates `storage/app/backups/rich-text` as root, after the entrypoint's `chown`).

Modules convert their own rich text fields in a migration of their first release for core 3, with the same converter (see [Panel code for core 3](modules/README.md#panel-code-for-core-3-filament-5)).

### Images of the rich text editors (core#481)

Until the release with #481 the rich editors of the panel (events, articles, the site's own help guides, legal pages and «Nosotros») stored their images on the local `public` disk (`storage/app/public`, served under `/storage`). They now upload to Cloudinary, in `<origin>/content/<Y>/<m>/<uuid>.<ext>` (`events`, `articles`, `knowledge`, `legal`, `about`), and the HTML keeps the full delivery URL. Images stored before keep showing from the local disk until they are moved. Once after deploying, on each site:

```bash
php artisan content:move-editor-images-to-cloudinary --dry-run   # lists "<value>: <local URL> → <Cloudinary path>", changes nothing
php artisan content:move-editor-images-to-cloudinary
```

- It reads `events.description`, `articles.content`, the bodies of the site's own guides and the settings `about_history` and `legal_{privacy,notice,cookies,terms}_content`, and finds the images served from the local disk (a `/storage/…` URL, relative or on the site's host, or a `data-id` of a file on that disk).
- Each one is uploaded to the content folder of its origin and the month of the local file, and its `src` and `data-id` are rewritten. Values are written directly (no `updated_at`, no model events), and only if nobody saved them meanwhile; settings go through the settings service.
- The local copy is deleted only once every value using it is saved. A failed upload or save leaves that value and its local copy as they were and makes the command end with an error: run it again.
- It is idempotent: images already on Cloudinary are skipped, and a moved file is named after its content, so an upload repeated after an interrupted run overwrites the same image. It is isolated by default: a second run started while one is going stops at once.
- Local images that are missing or point outside the disk are listed as broken references and left untouched.
- A site that changed domain keeps `/storage/…` URLs with its previous host in the HTML. They are listed under «On other hosts», each saying whether its file is on the local disk (`file found here: pass --host=<host>`), and left untouched; pass every previous host with `--host` (repeatable, e.g. `--host=old.example --host=www.old.example`) to move them too. A `/storage/` URL of another host whose file is not here is never touched.
- In the media library, editor images (moved or uploaded) count as used «En el texto» by the record whose text shows them (`RichTextMediaSource`). The column sources leave `content/` folders alone; since the release with #838 every one of them has a source: `RichTextMediaSource` claims `events/content/`, `knowledge/content/` and `legal/content/`, `ArticleTextImageMediaSource` claims `articles/content/`, and `about/content/` and `footer/content/` belong to the settings and footer sources. Their files are deleted like any other once no text names them (after the 7-day grace and the usual checks). The unused images of `articles/content/` are concealed, since the web editor of the article proposals stores there too, and so are the images of a site guide with conditions and of a proposal draft never submitted. Run `php artisan media:sync` after deploying it, so the library learns the new sources.

### Member role and email verification (core 3.8)

Core 3.8 gives every account the base role `member`, adds the association member role setting and enforces the required email verification on the server (see [Base role and association member role](architecture.md#base-role-and-association-member-role) and [Required email verification](architecture.md#required-email-verification)). The entrypoint's `migrate --force` runs three data migrations, each of them once:

- `2026_10_14_100001_create_association_member_role` creates the role `socio` when no role has that name;
- `2026_10_14_100002_create_member_role` creates `member` when it is missing;
- `2026_10_14_100003_record_email_verification_cutoff` records the deployment time as `email_verification_enforced_since`.

None of them changes an existing role or user. After deploying 3.8.0, on each site:

1. Give `member` to the accounts created before (new accounts get it on creation). The command never removes a role, skips accounts that already have it, includes soft-deleted accounts and leaves out anonymized ones, so it can be run again safely:

   ```bash
   php artisan users:assign-member-role --dry-run   # counts only, e.g. "12 usuarios se actualizarían"
   php artisan users:assign-member-role             # e.g. "12 usuarios actualizados"
   ```

   `--chunk=<n>` sets how many users are handled per batch (500 by default). The command fails if the `member` role does not exist.
2. Open *Configuración del sitio → Autenticación* and check *Rol de socio*. It defaults to `socio`; a site that used another role for its association members selects it there. While the saved role is missing, or is `admin`, `editor` or `member`, nobody is an association member and the field shows a warning.
3. If *Requerir verificación de email* is on, only accounts created from the deployment onwards must verify before using pages that require login; existing accounts keep working. Do not delete the `email_verification_enforced_since` setting: without it, every unverified account would have to verify.

### Animated avatars (core 3.10.1)

From core 3.10.1 avatars are stored with the extension of their bytes, and animated ones (GIF, APNG, animated WebP) keep every frame and are named `<uuid>-animated.<ext>`, so the frontend asks for animated delivery (see [Cloudinary](architecture.md#cloudinary-images)). Before, the profile stored `users/<id>/<uuid>.jpg` and the panel `avatars/<Y>/<m>/<uuid>.<extension sent by the browser>`, whatever the bytes, so an animated avatar is shown still in some browsers. Once after deploying, on each site:

```bash
php artisan users:mark-animated-avatars --dry-run   # lists "<user id>: <old path> -> <new path>", changes nothing
php artisan users:mark-animated-avatars
```

The command checks every user with an avatar and renames only the animated ones. For each it stores a copy of the original bytes under the marked name (the marker is part of the public id), points the user at it and then deletes the old file; static avatars are left untouched and soft-deleted users skipped. It is idempotent: marked avatars are skipped without being read.

- Run it once per site, never two at a time. It is isolated by default: a second run started while one is going stops at once with an error. A copy is only removed when the user does not point at it, so even overlapping runs never delete an avatar.
- It downloads every avatar that is not marked yet (one Admin API call and one download each), `--dry-run` included and on every run, since static avatars are never marked. On a site with many avatars, mind the Admin API rate limit of the image service plan.
- It exits with an error when an avatar cannot be read or copied (those users keep their avatar as it was) or when an old file cannot be deleted (the user already has the copy; the old file is listed and left unused).

### Profile pictures without the account id (core#1176)

The address of a picture uploaded from the profile page used to contain the id of the account (`users/<id>/<file>`), and it reached whoever saw the picture. New ones are stored under `avatars/<Y>/<m>/` with a random name. The existing ones keep working until they are moved. Once after deploying, on each site:

```bash
php artisan users:move-profile-pictures --dry-run   # lists "<user id>: <old path>", reads and changes nothing
php artisan users:move-profile-pictures
```

For each picture it stores a copy under a new address, reads the copy back, points the account at it and then lets the queue delete the old file. **The queue worker must be running before you start.** The command also queues each deletion for an hour later beforehand, so a run killed half way leaves no file behind. That job keeps the file if an account has it. A picture that does not arrive whole counts as not read, and stays as it is. The copy is stored like any upload, so one of more than 50 KB may be compressed again. Deactivated accounts and bots are included, and an account whose picture changes meanwhile keeps the new one. It can be run again: pictures already moved are not looked at.

- **Never run it on a copy of the site** (staging, a developer's machine) that shares the image service account and prefix with the real one: it would delete the pictures of the real site, whose accounts still point at them.
- Run it once per site, never two at a time. It is isolated by default: a second run started while one is going stops at once with an error. If the process is killed, that lock can last up to an hour, and until then the command says it is already running.
- Every picture is downloaded, uploaded and downloaded again: two Admin API requests each. On a site with many, mind the rate limit of the image service plan. If it stops half way, run it again.
- It exits with an error when a picture cannot be read or copied, or when the queue does not take a deletion: that account keeps the one it had. Run it again for those. It also does when an account was moved but its old file may still be published, and names the account.
- Anonymized accounts are not moved. If any still names a picture under `users/`, the command says how many: those files may still be published.
- A page already open that shows the old address loses the picture until it is loaded again.

**Check it at the end.** The queue deletes the old files and tries again for some hours if the image service fails (what it gives up on shows in the panel's «Errores» and among the failed jobs). Once it is idle, and at least an hour after the command ended, look at the folder `<prefix>/users` in the image service: it must be empty. A file left there is one the queue gave up on, or belongs to an anonymized account. Nothing else looks for it and it is still published, so delete it by hand after checking that no account names it.

### Texts in the requests of event proposals (core#1198)

Erasing an account now empties what the person wrote in the module requests of their event proposals. Accounts anonymized or deleted before that keep those texts until this runs, once per site:

```bash
php artisan proposals:forget-request-texts --dry-run   # counts only, e.g. "Would empty: 3"
php artisan proposals:forget-request-texts
```

- It **refuses to change anything**, `--dry-run` included, while any of those requests holds a value it cannot tell from a text: it lists the request and its fields and exits with an error. That happens when the module is not running, when it offers no fields for now (venue-bookings without an active space, tournaments without game profiles), or when a field or an option is gone. Emptying those values would lose the space or the places asked for, and it cannot be undone. Enable the module, or give it back what its fields need, and run it again.
- Only for a module, a field or an option that is gone for good: `--retired=<request key>` (repeatable) accepts losing them in the requests with that key.
- It covers event proposals whose proposer is anonymized or no longer exists, and never those of an active or deactivated account. A second run changes nothing.

### Production PHP configuration

The `docker/prod/php.ini` file sets:

| Setting | Value | Description |
|---------|-------|-------------|
| `opcache.enable` | `1` | OPcache enabled |
| `opcache.validate_timestamps` | `1` | Revalidate file timestamps (module updates apply without a restart) |
| `opcache.revalidate_freq` | `2` | Check timestamps at most every 2 seconds |
| `opcache.memory_consumption` | `128` (MB) | Memory for cached bytecode |
| `expose_php` | `Off` | Do not expose PHP version |
| `session.upload_progress.enabled` | `0` | No upload progress tracking; the app uses Laravel sessions, not PHP's |
| `fatal_error_backtraces` | `0` | No backtraces attached to fatal errors |
| `zend.exception_ignore_args` | `On` | Stack traces leave out call arguments, so logged exceptions (`laravel.log`, `failed_jobs.exception`) never carry the emails, tokens or keys passed to the functions in the trace |
| `memory_limit` | `256M` | Memory limit per process |
| `post_max_size` | `20M` | Maximum POST size |
| `upload_max_filesize` | `20M` | Maximum upload size |
| `max_execution_time` | `60` (seconds) | Execution timeout |
| `display_errors` | `Off` | Do not display errors to users |
| `date.timezone` | `Europe/Madrid` | Timezone |

The image does not load `php.ini-production`: only this file is added to PHP's built-in defaults, so any hardening setting from that template has to be written here. An installation that runs the core without this image should set `zend.exception_ignore_args=On` in its own `php.ini` too.

### Production Nginx

Relevant configuration from `docker/prod/nginx.conf`:

- Listens on port 8000
- Security headers: only `X-Content-Type-Options: nosniff`, once on every answer (the PHP location hides the application's copy, and the locations with an `add_header` of their own repeat it). The application sends the rest on the site and the panel (`SecurityHeadersMiddleware`, core#932), so nginx never adds a second, conflicting `X-Frame-Options`
- Gzip compression enabled
- Static assets with 1-year cache (`Cache-Control: public, immutable`)
- Laravel routes whose URL ends like a static asset get an exact `location =` ahead of that rule: `/correos/logo.png`, the web app manifest `/manifest.webmanifest` and the service worker `/sw.js`, which keeps its URL and must be revalidated on every check. A custom proxy in front of the site must not cache `/sw.js` either
- Module assets served from `/build/modules/`
- Maximum upload size: 20MB
- Hidden files denied (except `.well-known`)
- `/health` endpoint for health checks
- `/app/` (the real-time WebSocket) goes to the Reverb process on `127.0.0.1:8080`, with the upgrade headers and a 120 s read timeout; it answers 502 while real time is off. Reverb's publishing API (`/apps/…`) is not exposed

### The visitor's address behind proxies

Several limits count requests by the visitor's address (`Request::ip()`): signing in, the contact form, the search and, since core#1351, the Livewire requests of whoever cannot open the panel, signed in or not (120 a minute). When the application reads the address of a proxy instead, every visitor shares one count and a busy moment, or one person on purpose, keeps the others out.

The address comes from `X-Forwarded-For`, read from the end: each trusted proxy is skipped and the first address that is not one is the visitor's.

| Between the visitor and the application | `TRUSTED_PROXIES` | Address read |
|---|---|---|
| One proxy | `*` or its address | The visitor's |
| Two or more (a CDN and a reverse proxy, two reverse proxies) | `*` | **The second-to-last proxy's**: `*` trusts only the one that calls the application |
| Two or more | All of them, by address or range | The visitor's |
| Any | Not set to the one that calls | The proxy's, the same for everybody |

To check an installation, reading only:

1. **Count the proxies**: where the domain's DNS records point (the server itself, or a CDN), and what passes the request on from there to the container.
2. **Compare with the `TRUSTED_PROXIES` the process has**, a real environment variable of the container: web requests never read it from `.env`, since the proxies are set before that file is loaded.
3. **Look at an address the site wrote**: the newest rows of `impersonation_log`, those of `sessions` when they are kept in the database, or the `ip` of a refused bot in the log (with `bot-protection.log_blocks` on). It must be the public address of whoever it was. A private address (`10.…`, `172.16.…` to `172.31.…`, `192.168.…`), the server's own or one of the CDN's means the proxies are not all trusted.
4. **The first proxy must not pass on the `X-Forwarded-For` a visitor sends as it came.** Replacing it is safe, and so is adding the visitor's address at the end, since it is read from there. The application must not be reachable without going through it either. Otherwise anybody writes the address they like and no limit by address holds.

In IPv6 the Livewire limit counts by the first 64 bits, since one line has that many addresses to use.

### Modules as separate repositories

Modules in `src/modules/` are independent Git repositories (`DavidMRGaona/guildforge-<name>`; venue-bookings: `guildforge-venue-booking`), ignored by the core repository (not submodules). Key points:

- Tags and releases go to the module's own repository (e.g., `DavidMRGaona/guildforge-game-tables`)
- The `reusable-module-release.yml` workflow generates automatic releases when a tag is created
- Release ZIP files include precompiled Vue assets
- The module update system can install ZIPs from GitHub Releases

### Volumes and persistence

In prod-local, Docker volumes persist data between restarts (production keeps storage and modules in bind mounts, see [Deployment](#deployment)). Docker prefixes the names with the Compose project name (e.g. `<project>_`):

| Volume | Content | Caution |
|--------|---------|---------|
| `guildforge_prod_db_data` | PostgreSQL data | Regular backup recommended |
| `guildforge_prod_storage` | Logs, cache, sessions, uploads | Can be cleaned with caution |
| `guildforge_prod_redis_data` | Redis data | Can be flushed without risk |
| `guildforge_prod_modules` | Installed modules | Entrypoint syncs from image |

**Update without data loss:**

```bash
make prod-update     # Rebuilds image + restarts containers (preserves volumes)
```

**Full reset (deletes all data):**

```bash
make prod-reset      # Deletes volumes and rebuilds everything
```

### Deployment

Production runs `Dockerfile.prod` on a deployment platform, with PostgreSQL 17 and Redis 7.2 provided outside the image, and keeps `storage` and `modules` in bind mounts. `docker-compose.prod.yml` does not describe production; it is only prod-local.

The automatic deployment flow is:

1. Push to the `main` branch (or merge a pull request)
2. GitHub Actions runs CI (tests + linting)
3. If CI passes, `deploy.yml` deploys the canary target through the platform's API, waits until its deployment finishes and its health URL answers 200 five times in a row, and only then triggers the other targets; see [Deploy](#2-deploy-deployyml) and `.github/workflows/deploy.yml`
4. The platform builds `Dockerfile.prod` and starts a new container; the image carries no modules, which stay in the bind mount
5. The entrypoint records the deployment, runs migrations, discovers modules, syncs permissions and caches configuration (see [Production entrypoint](#production-entrypoint))

The deployment platform injects `SOURCE_COMMIT` (deployed commit) into the container environment; the image does not set it. `core:record-deployment` and the core updates page (`CoreUpdatesPage`) read it through `config/updates.php`: without `SOURCE_COMMIT` (or `GIT_COMMIT`) the deployment is not recorded and the page shows an error. The page compares the deployed commit with the branch the application deploys from, `CORE_GITHUB_BRANCH` (`main` by default); set it when deploying from another branch.

Required settings for each instance on the deployment platform:

| Setting | Value | Why |
|---------|-------|-----|
| Container healthcheck path | `/up` | With `/`, maintenance mode answers 503, the container turns unhealthy and the proxy takes the whole instance down, admin panel included |
| `REDIS_CACHE_DB` | A different value per instance sharing a Redis (`1`, `2`) | Separate cache databases keep each instance's cache and `queue:restart` signal apart (locks live in database 0, separated by `REDIS_PREFIX`) |
| `REDIS_PREFIX` | A different value per instance sharing a Redis | Keeps session and queue keys apart in the shared database |

To roll back, redeploy the previous image from the deployment platform's history. Modules are not part of the image, so rolling back the core does not roll back modules. It does not roll migrations back either (see [Migration strategy](#migration-strategy)).
