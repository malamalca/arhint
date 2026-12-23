#!/usr/bin/env bash
# Run with bash tests/deploy.sh. Only the script under test runs in the fake checkout.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
work="$(mktemp -d)"
cleanup() {
    rm -f -- "$work/bin/deploy.sh" "$work/bin/cake.php" "$work/composer.json" \
        "$work/config/app_local.php" "$work/config/plugins.php" "$work/trace" "$work/log"
    rmdir "$work/plugins/Marketing/config/Migrations" "$work/plugins/Marketing/config" \
        "$work/plugins/Marketing" "$work/plugins" "$work/bin" "$work/config" "$work"
}
trap cleanup EXIT
mkdir -p "$work/bin" "$work/config" "$work/plugins/Marketing/config/Migrations"
cp "$root/bin/deploy.sh" "$work/bin/"
touch "$work/bin/cake.php" "$work/composer.json" "$work/config/app_local.php"
echo "    'Marketing'," > "$work/config/plugins.php"
export TRACE="$work/trace" PHP_BIN="$BASH" APP_USER=www-data APP_NAME=arhint COMPOSER=composer
export PLUGINS="" WORKERS="" TIMER_WAIT_SECONDS=60

id() { echo 1234; }
git() { echo "git $*" >> "$TRACE"; }
composer() { echo "composer install" >> "$TRACE"; }
sleep() { :; }
sudo() {
    if [ "$1" = systemctl ]; then
        shift
        systemctl "$@"
    else
        echo "$*" >> "$TRACE"
        [[ "$*" != *"--plugin Marketing" || "$SCENARIO" != failed ]]
    fi
}
systemctl() {
    echo "$*" >> "$TRACE"
    case "$*" in
        "list-unit-files --type=timer "*)
            [ "$SCENARIO" != unavailable ] || return 1
            echo 'other.timer enabled'
            [ "$SCENARIO" != missing ] || return 0
            echo 'arhint-hourly.timer enabled'
            echo 'arhint-marketing.timer enabled'
            echo 'arhint-manual.timer disabled'
            ;;
        "list-unit-files --type=service "*)
            echo 'other.service enabled'
            echo 'arhint-marketing.service static'
            echo 'arhint-hourly.service static'
            echo 'arhint.service enabled'
            ;;
        "list-unit-files --no-legend "*) echo "$3 static" ;;
        "show -p Unit "*) echo "${5%.timer}.service" ;;
        "show -p Type --value arhint.service") echo simple ;;
        "show -p Type "*) echo oneshot ;;
        "show -p ActiveState --value arhint-manual.timer") echo inactive ;;
        "show -p ActiveState --value "*.timer)
            if [ "$SCENARIO" = recovery ]; then echo inactive; else echo active; fi ;;
        "show -p ActiveState --value arhint-marketing.service")
            if [ "$(grep -c "^$*$" "$TRACE")" -eq 1 ]; then echo activating; else echo inactive; fi ;;
        "show -p ActiveState --value "*.service) echo inactive ;;
        "is-enabled --quiet arhint-manual.timer") return 1 ;;
        "is-enabled "*|"is-active "*|"stop "*|"start "*|"restart "*|"reload "*) ;;
        *) echo "Unexpected systemctl arguments: $*" >&2; return 2 ;;
    esac
}
export -f id git composer sleep sudo systemctl

run() {
    export SCENARIO="$1"
    shift
    : > "$TRACE"
    bash "$work/bin/deploy.sh" "$@" > "$work/log" 2>&1
}
check() {
    if ! "$@"; then
        cat "$work/log" "$TRACE" >&2
        echo "Failed: $*" >&2
        exit 1
    fi
}
absent() { ! grep -Eq "$1" "$TRACE"; }
line() { grep -nF -m 1 -- "$1" "$TRACE" | cut -d: -f1; }

run normal --pull
for timer in arhint-marketing arhint-hourly; do
    check test "$(line "stop $timer.timer")" -lt "$(line 'ActiveState --value arhint-hourly.service')"
    check test "$(line 'schema_cache clear')" -lt "$(line "start $timer.timer")"
done
check test "$(grep -c 'ActiveState --value arhint-marketing.service' "$TRACE")" -eq 2
check test "$(line 'ActiveState --value arhint-marketing.service')" -lt "$(line 'git pull')"
check test "$(line 'git pull')" -lt "$(line 'composer install')"
check test "$(line 'composer install')" -lt "$(line '--plugin Marketing')"
check grep -qx 'restart arhint' "$TRACE"
check absent '^(stop|start|restart) arhint-(hourly|marketing)(\.service)?$|^start arhint-manual'
check absent ' other(\.|$)'

if run unavailable --pull; then exit 1; fi
check absent '^git pull|^composer|migrations'
if TIMER_WAIT_SECONDS=0 run timeout --pull; then exit 1; fi
check absent '^git pull|^composer|migrations|^start '
check grep -q 'Timed out waiting for arhint-marketing.service' "$work/log"
if run failed; then exit 1; fi
check absent '^start |^restart '
check grep -q 'timers are paused' "$work/log"
run recovery
check grep -qx 'start arhint-marketing.timer' "$TRACE"
check grep -qx 'start arhint-hourly.timer' "$TRACE"
check absent '^start arhint-manual'
run missing
check absent '^(start|stop) .*\.timer'
run manual --no-restart
check absent 'list-unit-files|^(start|stop|restart|reload) '
echo "Deploy timer checks passed"
