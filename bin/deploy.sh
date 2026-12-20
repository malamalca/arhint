#!/usr/bin/env bash
#
# Post-update steps of ARHINT on the production server.
#
# Run in the application root as the deploy user (the owner of the checkout,
# not root and not www-data), after `git pull` or with --pull:
#
#   bin/deploy.sh            # after a manual git pull
#   bin/deploy.sh --pull     # git pull --ff-only first
#
# Steps: composer install, stop the app's services, migrations of the app and
# of every plugin in PLUGINS, cache clear_all, schema_cache clear, php-fpm
# reload (opcache), start the services.
#
# Services are the installed systemd units APP_NAME.service and
# APP_NAME-*.service that are not oneshot (a oneshot belongs to a timer;
# restarting it would run its job), or exactly the units listed in WORKERS.
#
# Timers APP_NAME.timer and APP_NAME-*.timer (such as arhint-hourly.timer) are
# paused for the deployment, so no job starts during the migrations, and are
# started again at the end; a timer catches up on a run it missed. A job that
# is already running is left to finish, with a warning: it keeps the old code.
#
# The bin/cake commands run as APP_USER, so cache and queue files keep the
# owner of the web server. systemctl and `sudo -u` need sudo rights.
#
# Settings (environment variables):
#   APP_USER=www-data  PHP_BIN=/usr/bin/php  PHP_FPM=php8.4-fpm
#   COMPOSER=composer  APP_NAME=arhint  WORKERS=
#   PLUGINS="Crm Expenses"  (default: every plain plugin of config/plugins.php)

set -Eeuo pipefail

APP_USER="${APP_USER:-www-data}"
# The PHP the worker unit (arhint.service) runs.
PHP_BIN="${PHP_BIN:-/usr/bin/php}"
PHP_FPM="${PHP_FPM:-php8.4-fpm}"
COMPOSER="${COMPOSER:-composer}"
APP_NAME="${APP_NAME:-arhint}"
WORKERS="${WORKERS:-}"
# Default is read from config/plugins.php at the Migrations step, after the
# pull, so a new plugin needs no change here. PLUGINS overrides the order.
PLUGINS="${PLUGINS:-}"

DO_PULL=0
DO_COMPOSER=1
DO_RESTART=1

usage() {
    sed -n '3,/^$/p' "$0" | sed 's/^# \{0,1\}//'
    cat <<'EOF'
Options:
  --pull           git pull --ff-only before the other steps
  --no-composer    skip composer install
  --no-restart     do not stop/start the services and do not reload php-fpm
  -h, --help       this help
EOF
}

while [ $# -gt 0 ]; do
    case "$1" in
        --pull) DO_PULL=1 ;;
        --no-composer) DO_COMPOSER=0 ;;
        --no-restart) DO_RESTART=0 ;;
        -h | --help) usage; exit 0 ;;
        *) echo "Unknown option: $1" >&2; usage >&2; exit 64 ;;
    esac
    shift
done

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33mWARN: %s\033[0m\n' "$*" >&2; }
fail() { printf '\033[1;31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }

STOPPED=()
PAUSED=()

on_error() {
    local code=$?
    printf '\n\033[1;31mDeployment failed (exit %s) at line %s.\033[0m\n' "$code" "$1" >&2
    if [ ${#STOPPED[@]} -gt 0 ] || [ ${#PAUSED[@]} -gt 0 ]; then
        echo "Services are stopped: ${STOPPED[*]:-none}; timers are paused: ${PAUSED[*]:-none}" >&2
        echo "After fixing the cause, run bin/deploy.sh again, or start them with:" >&2
        echo "  sudo systemctl start ${STOPPED[*]} ${PAUSED[*]}" >&2
    fi
    exit "$code"
}
trap 'on_error $LINENO' ERR

# bin/cake as the web server user (directly when we already are that user).
cake() {
    if [ "$(id -un)" = "$APP_USER" ]; then
        "$PHP_BIN" bin/cake.php "$@"
    else
        sudo -u "$APP_USER" -- "$PHP_BIN" bin/cake.php "$@"
    fi
}

unit_exists() {
    [ -n "$(systemctl list-unit-files --no-legend "$1" 2>/dev/null)" ]
}

discover_workers() {
    local file unit
    systemctl list-unit-files --type=service --no-legend "$APP_NAME.service" "$APP_NAME-*.service" 2>/dev/null |
        while read -r file _; do
            unit="${file%.service}"
            # Templates (name@.service) run only as instances, which WORKERS must name.
            [[ "$unit" == *@ ]] && continue
            [ "$(systemctl show -p Type --value "$unit" 2>/dev/null)" = oneshot ] || echo "$unit"
        done || true
}

discover_timers() {
    local file
    systemctl list-unit-files --type=timer --no-legend "$APP_NAME.timer" "$APP_NAME-*.timer" 2>/dev/null |
        while read -r file _; do
            [[ "$file" == *@.timer ]] && continue
            echo "${file%.timer}"
        done || true
}

[ "$(id -u)" -ne 0 ] || fail "Do not run as root: composer and git would leave root-owned files. Run as the deploy user."
[ -f bin/cake.php ] && [ -f composer.json ] || fail "Not an ARHINT checkout: $ROOT"
[ -x "$PHP_BIN" ] || fail "PHP not found: $PHP_BIN (set PHP_BIN)"
[ -f config/app_local.php ] || fail "config/app_local.php is missing: database and Security.salt live there."

step "Code ($ROOT)"
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    warn "The working tree has local changes:"
    git status --short --untracked-files=no >&2
fi
if [ "$DO_PULL" -eq 1 ]; then
    git pull --ff-only
fi
git log -1 --format='%h %ad %s' --date=format:'%Y-%m-%d %H:%M'
[ -f VERSION.txt ] && echo "version $(cat VERSION.txt)"

if [ "$DO_COMPOSER" -eq 1 ]; then
    step "composer install --no-dev"
    if ! git ls-files --error-unmatch composer.lock >/dev/null 2>&1; then
        warn "composer.lock is not in git: the server installs from its own copy, not the one used in development."
    fi
    # --no-scripts: Installer::postInstall is for development checkouts; it makes
    # tmp/ and logs/ world-writable and would copy the development app_local.php.
    "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts
fi

if [ "$DO_RESTART" -eq 1 ]; then
    step "Pause timers"
    TIMERS="$(discover_timers | tr '\n' ' ')"
    [ -n "${TIMERS// /}" ] || echo "no $APP_NAME.timer or $APP_NAME-*.timer units installed"
    for timer in $TIMERS; do
        if systemctl is-active --quiet "$timer.timer"; then
            sudo systemctl stop "$timer.timer"
            PAUSED+=("$timer.timer")
            echo "paused $timer.timer"
        else
            echo "$timer.timer is not active"
        fi
        # The job of the timer (by default the service of the same name) may be running now.
        job="$(systemctl show -p Unit --value "$timer.timer" 2>/dev/null || true)"
        job="${job:-$timer.service}"
        if systemctl is-active --quiet "$job"; then
            warn "$job is running; it finishes with the old code (left running, a stop could break its work)."
        fi
    done

    step "Stop services"
    [ -n "$WORKERS" ] || WORKERS="$(discover_workers | tr '
' ' ')"
    [ -n "${WORKERS// /}" ] || echo "no $APP_NAME.service or $APP_NAME-*.service units installed"
    for unit in $WORKERS; do
        if unit_exists "$unit.service"; then
            if systemctl is-active --quiet "$unit"; then
                sudo systemctl stop "$unit"
                STOPPED+=("$unit")
                echo "stopped $unit"
            else
                echo "$unit is not running"
            fi
        else
            echo "$unit is not installed, skipped"
        fi
    done
fi

step "Migrations"
# --no-lock: the schema dump (config/Migrations/schema-dump-*.lock) only serves
# `bake migration_diff` in development, and APP_USER may not write config/.
cake migrations migrate --no-lock
# Plain plugins of config/plugins.php ('Name', lines; vendor plugins have =>).
plugins="$PLUGINS"
if [ -z "$plugins" ]; then
    plugins="$(sed -nE "s/^    '([A-Za-z]+)',$/\1/p" config/plugins.php)"
fi
for plugin in $plugins; do
    if [ -d "plugins/$plugin/config/Migrations" ]; then
        echo "-- $plugin"
        cake migrations migrate --no-lock --plugin "$plugin"
    fi
done

step "Caches"
cake cache clear_all
cake schema_cache clear

if [ "$DO_RESTART" -eq 1 ]; then
    step "Reload PHP (opcache)"
    if systemctl is-active --quiet "$PHP_FPM"; then
        sudo systemctl reload "$PHP_FPM"
        echo "reloaded $PHP_FPM"
    elif systemctl is-active --quiet apache2; then
        sudo systemctl reload apache2
        echo "reloaded apache2"
    else
        warn "Neither $PHP_FPM nor apache2 is active; reload the web server yourself (set PHP_FPM)."
    fi

    step "Start services"
    STARTED=()
    for unit in $WORKERS; do
        if [[ " ${STOPPED[*]} " == *" $unit "* ]] ||
            { unit_exists "$unit.service" && systemctl is-enabled --quiet "$unit"; }; then
            sudo systemctl restart "$unit"
            STARTED+=("$unit")
            echo "started $unit"
        fi
    done
    STOPPED=()
    if [ ${#STARTED[@]} -gt 0 ]; then
        sleep 3
        for unit in "${STARTED[@]}"; do
            systemctl is-active --quiet "$unit" || warn "$unit is not active: journalctl -u $unit -n 50"
        done
    else
        # A worker started by hand or from cron keeps the old code until it exits.
        warn "No queue worker unit was restarted; restart \`bin/cake queue worker\` yourself if it runs outside systemd."
    fi

    step "Resume timers"
    for timer in $TIMERS; do
        # Also an enabled timer that a failed earlier run of this script left paused.
        if [[ " ${PAUSED[*]} " == *" $timer.timer "* ]] || systemctl is-enabled --quiet "$timer.timer"; then
            sudo systemctl start "$timer.timer"
            echo "resumed $timer.timer"
        fi
    done
    PAUSED=()
fi

trap - ERR
step "Done"
