# Wardtech Laravel Connector

A lightweight, standalone Laravel package that reports an application's status to
the Wardtech central dashboard at **apps.wardtech.co.uk**.

It is intentionally simple and safe to open-source: the only secret it ever
handles is your `WARDTECH_TOKEN`, which lives in `.env` and is never committed.

## What it reports

| Signal | Detail |
| --- | --- |
| **Laravel version** | `app()->version()` |
| **Installed packages** | Every package + exact version from `composer.lock` and `package-lock.json`, each flagged `direct` (declared in `composer.json` / `package.json`) or transitive. The dashboard correlates these against the security-advisory database to surface **CVE warnings** — so no `composer` binary is needed on the client and the CVE logic lives in one place you control. |
| **Queue status** | Default connection, driver, pending job count and failed job count (best-effort per driver). |
| **Environment posture** | `env`, `APP_DEBUG` state, maintenance mode, and config/route/event cache flags. `debug=true` in production is a high-value flag. |
| **PHP & server** | PHP version, OS, hostname, SAPI, memory limit, loaded extensions. Spot EOL PHP across the fleet. |
| **Migrations** | Count of run vs. pending migrations — flags half-deployed apps. |
| **Scheduler heartbeat** | When this app last successfully reported, so you can detect apps whose cron has silently died. |
| **Mail failures** | Every email the app fails to send (sync, queued or notification), reported at the end of the request or job it failed in, plus an hourly mail-health heartbeat. See *Mail failures* below. |

### What it does **not** send

No `APP_KEY`, no database credentials, no `.env` values, no user data. Only the
non-sensitive operational signals listed above.

## Installation

This package is hosted on GitHub, not Packagist, so add it as a VCS repository
in your application's `composer.json` first:

```json
"repositories": [
    {
        "type": "vcs",
        "url": "https://github.com/WardTech-Consultants/laravel-apps-connector.git",
        "no-api": true
    }
]
```

> `"no-api": true` tells Composer to clone the repository over git directly
> instead of going through the GitHub API. This bypasses GitHub's API rate
> limits and works without an OAuth token for public repos.

Then require it:

```bash
composer require wardtech/laravel-connector
```

> If the repository is private, Composer needs a GitHub token to read it:
> `composer config --global github-oauth.github.com <your-token>`.
>
> To track the unreleased `main` branch instead of a tagged release, require
> `wardtech/laravel-connector:dev-main`.

Publish the config (optional — sensible defaults ship with the package):

```bash
php artisan vendor:publish --tag=wardtech-config
```

Add your token to `.env`:

```dotenv
WARDTECH_TOKEN=your-token-here
# WARDTECH_URL=https://apps.wardtech.co.uk   # override only if needed
```

## Usage

Verify connectivity and credentials:

```bash
php artisan wardtech:ping
# → Connected to Wardtech as: My Application
```

Send a report on demand:

```bash
php artisan wardtech:report
```

Preview the exact payload without sending anything:

```bash
php artisan wardtech:report --dry-run
```

Send queued mail failures (or the mail-health heartbeat when there are none):

```bash
php artisan wardtech:mail-report
php artisan wardtech:mail-report --dry-run
```

## Mail failures

The package listens to Laravel's `MessageSending` / `MessageSent` events. A
message that starts sending but is never confirmed as sent has failed; its error
is taken from the transport exception when the app reports it, or when a queued
job throws. Failures are posted to `POST /api/smtp/mail-failure`, the same
endpoint (and payload) as the WardTech SMTP WordPress plugin, using the same
`WARDTECH_TOKEN`.

- **Metadata only:** recipients (to, cc, bcc), subject, error, SMTP host and
  time. Never the body, headers or attachments.
- **Never in the user's way:** failures are posted after the response has been
  sent (or between queue jobs) with a 5 second timeout, and any error in the
  monitoring itself is swallowed.
- **Survives outages:** failures are queued in the cache (up to 100, newest kept)
  until the dashboard accepts them. After a refused or failed post the package
  backs off for 5 minutes; the scheduled `wardtech:mail-report` retries.
- **Counts are best-effort:** Laravel keeps no mail log, so `sent_24h`,
  `failed_24h`, `failed_7d` and `failed_total` come from counters in the cache
  and reset on `cache:clear`. Use a persistent cache store (not `array`).
- Each failed attempt of a queued mailable is reported, so a job with
  `--tries=3` that never gets through reports three failures.
- A `MessageSending` listener in your app that returns `false` to cancel a
  message will be reported as a failure.

## Scheduling

Once installed, the package automatically registers a daily report on Laravel's
scheduler (default `03:00`) — you only need the framework scheduler running:

```
* * * * * cd /path-to-app && php artisan schedule:run >> /dev/null 2>&1
```

Disable the auto-schedule (e.g. to trigger from a deploy hook instead) via
`WARDTECH_SCHEDULE=false`, or change the time with `WARDTECH_SCHEDULE_TIME=02:30`.

## Configuration reference

| Env var | Default | Purpose |
| --- | --- | --- |
| `WARDTECH_TOKEN` | `null` | Bearer token (required to send). |
| `WARDTECH_URL` | `https://apps.wardtech.co.uk` | Central server base URL. |
| `WARDTECH_ENABLED` | `true` | Master on/off switch. |
| `WARDTECH_TIMEOUT` | `15` | HTTP timeout in seconds. |
| `WARDTECH_SCHEDULE` | `true` | Register the daily scheduled report. |
| `WARDTECH_SCHEDULE_TIME` | `03:00` | Time of day for the scheduled report. |
| `WARDTECH_MAIL` | `true` | Watch outgoing mail and report failures. |
| `WARDTECH_MAIL_TIMEOUT` | `5` | HTTP timeout in seconds for mail failure posts. |
| `WARDTECH_MAIL_SCHEDULE` | `0 * * * *` | Cron expression for `wardtech:mail-report`. |

## Payload shape

`POST /api/status-report`

```json
{
  "type": "laravel",
  "core_version": "11.9.0",
  "reported_at": "2026-07-08T03:00:00+00:00",
  "application": { "name": "My App", "url": "https://myapp.com", "locale": "en", "timezone": "UTC" },
  "environment": { "env": "production", "debug": false, "maintenance_mode": false, "config_cached": true, "routes_cached": true, "events_cached": false },
  "server": { "php_version": "8.3.6", "os": "Linux 6.5.0", "hostname": "web-01", "sapi": "fpm-fcgi", "memory_limit": "512M", "max_execution_time": "30", "extensions": ["Core", "..."] },
  "components": [ { "name": "laravel/framework", "version": "v11.9.0", "direct": true, "active": true } ],
  "node_components": [ { "name": "vite", "version": "5.4.0", "dev": true, "direct": true, "active": true } ],
  "queue": { "default_connection": "redis", "driver": "redis", "pending_jobs": 3, "failed_jobs": 0 },
  "migrations": { "status": "ok", "ran": 42, "pending": 0, "pending_migrations": [] },
  "schedule": { "schedule_enabled": true, "last_reported_at": "2026-07-07T03:00:01+00:00" }
}
```

## Extending

Report collectors implement `Wardtech\Connector\Contracts\Collector` and are
listed in `Wardtech\Connector\StatusReport`. A failure in any single collector
is isolated and replaced with an `{ "error": "..." }` marker, so one broken
signal never blocks the whole report.

## License

MIT
