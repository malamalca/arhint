# ARHINT :: a simple ERP and CRM

[![CI](https://github.com/malamalca/arhint/actions/workflows/ci.yml/badge.svg)](https://github.com/malamalca/arhint/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/malamalca/arhint/branch/master/graph/badge.svg?token=x40FDnnbCp)](https://codecov.io/gh/malamalca/arhint)

This is a simple costum ERP/CRM solution for a small company.

The source code can be found here: [malamalca/arhint](https://github.com/malamalca/arhint).

## Installation

1. Download [Composer](https://getcomposer.org/doc/00-intro.md) or update `composer self-update`.
2. Run `composer create-project --prefer-dist --no-dev malamalca/arhint [app_name]`.

You can now either use your machine's webserver to view the default home page, or start
up the built-in webserver with:

```bash
bin/cake server -p 8765
```

Then visit `http://localhost:8765` to see the welcome page.

## Configuration

Read and edit the environment specific `config/app_local.php` and setup the
`'Datasources'` and any other configuration relevant for your application.
Other environment agnostic settings can be changed in `config/app.php`.

## Deployment

After `git pull` on the server, run as the deploy user (owner of the checkout,
not root) `bin/deploy.sh`, or `bin/deploy.sh --pull` to pull first. It runs
`composer install --no-dev -o --no-scripts`, stops the installed systemd units
`arhint.service` and `arhint-*.service` (oneshot units of timers excepted), runs as
`www-data` the migrations of the app and of every plugin (`--no-lock`),
`cache clear_all` and `schema_cache clear`, reloads `php8.4-fpm` (else
`apache2`) for opcache and starts the units again. Settings: `APP_USER`, `PHP_BIN`,
`PHP_FPM`, `COMPOSER`, `APP_NAME`, `WORKERS` (units to restart instead of the
discovered ones), `PLUGINS`; options in `bin/deploy.sh --help`. A
queue worker started outside systemd must be restarted by hand.
