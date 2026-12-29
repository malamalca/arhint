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

## Stylesheets

Use Node.js 24.15 or later in the 24.x series. Run `npm ci --ignore-scripts` from
the repository root to install the development tools. Production serves the
committed CSS directly.

- `npm run lint:css` checks application and plugin CSS and SCSS with Stylelint.
  It excludes vendor styles, minified files and the generated main bundle.
- `npm run build:css` compiles `webroot/sass/main.scss` with Dart Sass.
- `npm run check:css` runs both steps. Commit the regenerated
  `webroot/css/main.css` and `webroot/css/main.css.map` with Sass changes.
  CI rebuilds them and checks for differences.

## Deployment

Run `bin/deploy.sh --pull` as the deploy user who owns the checkout. The script
pauses installed `arhint.timer` and `arhint-*.timer` units, including both
`arhint-marketing.timer` and `arhint-hourly.timer`, before pulling code or
installing dependencies. It waits for their running oneshot jobs to finish.
The shared timeout defaults to 3600 seconds. Set `TIMER_WAIT_SECONDS` to change it.
If you already pulled the code, use `bin/deploy.sh`.

The script runs
`composer install --no-dev -o --no-scripts`, stops the installed systemd units
`arhint.service` and `arhint-*.service` (oneshot units of timers excepted), runs as
`www-data` the migrations of the app and of every plugin (`--no-lock`),
`cache clear_all` and `schema_cache clear`, reloads `php8.4-fpm` (else
`apache2`) for opcache and starts the workers again. It then resumes timers
that were active or are enabled. On timeout or migration failure, timers stay
paused. Fix the issue and rerun the script. Use `--no-restart` only if you
manage the timers, services and PHP reload yourself.

Settings include `APP_USER`, `PHP_BIN`, `PHP_FPM`, `COMPOSER`, `APP_NAME`,
`WORKERS` (explicit worker list, still excluding oneshot jobs) and `PLUGINS`.
See `bin/deploy.sh --help` for options. Restart a queue worker started outside
systemd by hand.
Run `bash tests/deploy.sh` to check the deployment flow with simulated systemd units.

### Hourly heartbeat

`bin/cake hourly` sends hourly emails, runs Marketing delivery, fetches Documents
mail and cleans up MCP data. Install the
timer once, after deployment and configuration. Check `WorkingDirectory` and
the PHP path in the service first.

```sh
sudo install -m 0644 config/systemd/arhint-hourly.service config/systemd/arhint-hourly.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now arhint-hourly.timer
sudo journalctl -u arhint-hourly.service -n 50 --no-pager
```

It runs as `www-data`; never run `bin/cake hourly` as root, or the lock files in
`tmp/` become root's and the hourly work is skipped without a message. The
service is oneshot, so `bin/deploy.sh` does not restart it; it pauses the timer
during the deployment, and a run missed meanwhile follows when the timer resumes.

### CDE scheduled tasks

The Cde plugin has three commands for the timers in `config/systemd/`:

| Timer | Runs | Command |
| --- | --- | --- |
| `arhint-cde-scan.timer` | every minute | `bin/cake cde scan` indexes the export folders on the Synology |
| `arhint-cde-notify.timer` | every minute | `bin/cake cde notify` sends the queued workflow e-mails |
| `arhint-cde-verify.timer` | nightly at 02:30 | `bin/cake cde verify` checks protected copies and releases, read-only |

First set these in `config/app_local.php`: the `Cde` section, the default e-mail
transport, `App.fromEmail` and `App.fullBaseUrl` (`cde notify` fails without it).
The services do not see environment variables of php-fpm. Write the values into
the file, or add an `EnvironmentFile=` to the installed services.

```sh
sudo install -m 0644 config/systemd/arhint-cde-*.service config/systemd/arhint-cde-*.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now arhint-cde-scan.timer arhint-cde-notify.timer arhint-cde-verify.timer
systemctl list-timers --all 'arhint-*.timer'
sudo journalctl -u arhint-cde-scan.service -n 50 --no-pager
```

As with Marketing, adjust the paths, PHP and user in the installed copies first.
The notify timer sends real e-mails. The verify service ends as failed when it
finds issues or when no project is linked; its journal lists the issues.
`bin/deploy.sh` waits for a running job, at most `TIMER_WAIT_SECONDS`, so avoid
deploying during a long verification. The permission sync runs on the NAS, see
[its instructions](plugins/Cde/nas/README.md).

### Marketing campaigns

The Marketing plugin (admins only) sends e-mail campaigns to subscribers chosen
by tags. `bin/cake marketing send` starts the scheduled campaigns that are due
and sends queued e-mails for at most `Marketing.maxSeconds` (50 s), no faster
than the provider allows per second and within its hourly and daily quota. Run
it every minute with the timer in `config/systemd/`; the hourly heartbeat also
sends, so campaigns still go out (slowly) without it. A file lock in `tmp/`
keeps two runs from sending at once.

```sh
sudo install -m 0644 config/systemd/arhint-marketing.service config/systemd/arhint-marketing.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now arhint-marketing.timer
systemctl list-timers --all 'arhint-*.timer'
sudo journalctl -u arhint-marketing.service -n 50 --no-pager
```

The supplied services use `/var/www/arhint`, `/usr/bin/php` and `www-data`.
Adjust the installed copies for your server before enabling the timers. Both
services can send real campaigns. The marketing timer runs every minute.
The optional hourly timer above also runs other ARHINT jobs. Install each pair
once on the same host. The deploy script manages installed units and leaves
their server-specific settings intact.

Tracking and unsubscribe links in e-mails are built from `App.fullBaseUrl`, or
from `Marketing.baseUrl` when it is set (the command runs without a request).
Every e-mail carries `List-Unsubscribe` with one-click unsubscribe (RFC 8058),
as Google and Yahoo require of bulk senders; the sender's domain still needs
SPF, DKIM and DMARC at the provider. Bounce and complaint notifications go to
the URL shown on the provider's page (SNS for SES, webhooks for Mailgun,
SendGrid and Brevo). Limits of CakePHP e-mail without a provider are in
`Marketing.default`.

Marketing retains the original click records. The campaign view shows excluded
clicks under **Bots**. Select the count to see affected subscribers. The regular
click counts, subscriber history, clicker tags and MCP results exclude those
events. A later ordinary visit by the same recipient still counts.

Known automated clients are filtered immediately. The campaign also checks for
the same user agent visiting every tracked link (at least two) within
`Marketing.clickWindowSeconds` (5 seconds) across `Marketing.clickMinMessages`
(at least 2 distinct messages). When the send time is available, the scan must
finish within `Marketing.clickAfterSendSeconds` (30 seconds) of sending.
An empty user agent or a single fast visit alone does not exclude a click.
The stored score is a rule weight, not a probability.

The marketing timer and reports process pending clicks. After changing the
rules, run `bin/cake marketing analyze_clicks` to recalculate historical counts.
This command does not send mail or change previously assigned tags.

For Amazon SES, save the **SNS Topic ARN** in Marketing → Providers → Edit
before subscribing the webhook URL. Use a standard SNS topic in the SES region
for both Bounce and Complaint, an HTTPS subscription and **Raw message delivery**
turned off. Arhint verifies the SNS signature and the exact topic before confirming
the subscription or processing events. Existing SES providers can keep sending
with a blank ARN, but their webhook rejects all notifications until you set it.

Admins can use the [Marketing MCP tools](docs/MCP.md#marketing) to prepare and
preview campaigns and templates, manage subscribers, inspect delivery and click
history, and check provider quotas. Sending, including test messages, and
managing provider credentials stay in the web application.

Run `bin/cake migrations migrate --plugin Marketing` before enabling the timer.
For upgrades, pause the timer, heartbeat and Marketing writes during migration.
The tag migration copies existing names and memberships into `marketing_tags`,
`marketing_subscribers_tags` and `marketing_campaigns_tags` before removing the old
text columns. It stops before creating tables if an individual tag exceeds 700 characters.
Existing campaigns keep their original match mode (any). For Marketing subscribers, an empty tag list
selects all subscribed addresses. Admins can rename and color tags in Marketing → Tags.
Rolling back restores name lists only. Colors and unused tags have no legacy equivalent.

Set an absolute HTTP(S) base URL, including any application subdirectory.
Keep the timer and heartbeat on the same host with access to the same writable
lock file. Sending stops if the lock cannot be opened.

The sender freezes the template HTML and CSS when it queues recipients, then
checks the campaign and subscription again before each delivery. Pausing or
cancelling stops new deliveries. A send already in progress may still finish.
If the provider response is lost, check its delivery log before resuming the
campaign. The next run marks claims older than 15 minutes as unknown. Unknown
messages count towards quota and are never automatically resent. The campaign
shows **Check delivery** when the rest of the queue finishes.

Only drafts can be deleted. Archive completed or cancelled campaigns to keep
clicks, unsubscribe links and quota history. CRM import uses primary addresses
only. Record the consent source and time together if documented. An import
never creates proof of consent from the import time or replaces existing records.

The separate **CRM contacts (individuals)** audience uses the company's current primary addresses
when a campaign starts. Manage names and addresses in CRM and review the group under Marketing →
Subscribers. Selecting this group clears the campaign's tag filters. Verify consent before sending.
Marketing skips duplicates and inactive addresses, and checks the contact again before delivery.
Sending leaves the subscriber list unchanged. Unsubscribes, complaints and permanent bounces create
an inactive Marketing record if one is needed to exclude the address from future campaigns.
