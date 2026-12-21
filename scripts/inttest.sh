#!/usr/bin/env bash
# GumCP integration test.
#
# scripts/selftest.sh calls functions directly; this drives a real HTTP server
# with real cookies. That distinction matters — the bugs that reached users were
# wiring bugs, not logic bugs: an access gate that was never invoked, session
# hardening placed after something had already started the session, a CSRF check
# that a GET simply walked around. None of those are visible from a unit test.
#
# Runs against PHP's built-in server on a throwaway copy of the tree, so it
# never touches the working config or logs.
set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${GUMCP_TEST_PORT:-8929}"
BASE="http://127.0.0.1:$PORT"
PASS=0
FAIL=0

pass() { echo "  ✓ $1"; PASS=$((PASS + 1)); }
fail() { echo "  ✗ $1"; FAIL=$((FAIL + 1)); }

TDIR="$(mktemp -d)"
JAR="$TDIR/cookies.txt"
cleanup() {
    [ -n "${SRV:-}" ] && kill "$SRV" 2>/dev/null
    rm -rf "$TDIR"
}
trap cleanup EXIT

# ── Throwaway install ─────────────────────────────────────────────────────────
cp -R "$ROOT/." "$TDIR/app" 2>/dev/null
rm -rf "$TDIR/app/.git"
# Start from empty runtime state: the working tree's logs, buttons and throttle
# counters must not leak into a test run (or the other way round).
rm -rf "$TDIR/app/command_logs" "$TDIR/app/buttons"
mkdir -p "$TDIR/app/command_logs" "$TDIR/app/buttons"

cat > "$TDIR/app/include/config.php" <<'CFG'
<?php
declare(strict_types=1);
define('SSH_PORT', '22');
define('SSH_USER', 'pi');
define('SSH_PASS', 'raspberry');
define('LOGIN_REQUIRED', true);
define('LOGIN_USER', 'tester');
define('LOGIN_PASS', '__PASS_HASH__'); // replaced below with a bcrypt hash
define('SESSION_IDLE_TIMEOUT', 2);
define('SESSION_ABSOLUTE_TIMEOUT', 0);
define('GUMCP_UPDATE_KEY', 'recovery-key-for-tests');
define('LOGIN_MAX_FAILURES', 3);
// The Button API runs a command with no login, so it stays off here.
$gumcp_modules = [
    'button_api' => ['module_active' => 0],
    'docker'     => ['module_title' => 'Docker', 'module_index_file_relative_path' => './docker.php', 'module_active' => 0],
];
CFG

# The login password is stored hashed, exactly as setup.php writes it — so the
# whole login flow is exercised through password_verify(), not string equality.
php -r "
    \$f = '$TDIR/app/include/config.php';
    file_put_contents(\$f, str_replace('__PASS_HASH__',
        password_hash('correct-horse', PASSWORD_DEFAULT), file_get_contents(\$f)));
"

php -S "127.0.0.1:$PORT" -t "$TDIR/app" >"$TDIR/server.log" 2>&1 &
SRV=$!

ready=""
for _ in 1 2 3 4 5 6 7 8 9 10; do
    curl -s -o /dev/null "$BASE/login.php" && { ready=1; break; }
    sleep 0.5
done

# A leftover server on this port would answer every request from a stale copy of
# the tree and quietly turn the whole run into nonsense. Refuse to guess.
if [ -z "$ready" ] || ! kill -0 "$SRV" 2>/dev/null; then
    echo "Could not start the test server on port $PORT:"
    cat "$TDIR/server.log"
    echo "Set GUMCP_TEST_PORT to a free port, or stop whatever is listening there."
    exit 1
fi
if ! curl -s "$BASE/login.php" | grep -q 'name="csrf_token"'; then
    echo "Port $PORT is answering, but not with this GumCP copy — something else"
    echo "is listening there. Set GUMCP_TEST_PORT to a free port."
    exit 1
fi

code()  { curl -s -o /dev/null -w '%{http_code}' "$@"; }

# The hidden input's value sits on the next line, so flatten before matching.
login_token() {
    curl -s "$@" "$BASE/login.php" | tr '\n' ' ' \
        | grep -o 'name="csrf_token"[^>]*value="[a-f0-9]*' \
        | head -1 | sed 's/.*value="//'
}
loc()   { curl -s -o /dev/null -w '%{redirect_url}' "$@"; }

# ── Access gate ───────────────────────────────────────────────────────────────
echo "Access gate"

[ "$(code "$BASE/index.php")" = "302" ] \
    && pass "unauthenticated dashboard is refused" \
    || fail "unauthenticated dashboard returned $(code "$BASE/index.php"), expected 302"

case "$(loc "$BASE/index.php")" in
    *login.php*) pass "refusal redirects to the login page" ;;
    *)           fail "refusal did not redirect to login.php" ;;
esac

# Every page must be gated, not just the dashboard — one ungated page is the
# whole vulnerability back again.
ungated=""
for page in index.php buttons.php actions.php check.php gpio.php docker.php \
            rpi.php packages.php logs.php cron.php users.php iframe.php scripts.php; do
    [ -f "$TDIR/app/$page" ] || continue
    c=$(code "$BASE/$page")
    [ "$c" = "302" ] || [ "$c" = "401" ] || ungated="$ungated $page($c)"
done
[ -z "$ungated" ] && pass "every page requires authentication" \
                  || fail "reachable without a login:$ungated"

# ── Login flow ────────────────────────────────────────────────────────────────
echo "Login"

rm -f "$JAR"
token=$(login_token -c "$JAR")
[ -n "$token" ] && pass "login page issues a CSRF token" \
                || fail "no CSRF token on the login page"

# Wrong password must not authenticate.
curl -s -o /dev/null -b "$JAR" -c "$JAR" -X POST "$BASE/index.php" \
     -d "gumcp_login_user=tester" -d "gumcp_login_pass=wrong" -d "csrf_token=$token"
[ "$(code -b "$JAR" "$BASE/index.php")" = "302" ] \
    && pass "wrong password does not sign in" \
    || fail "wrong password was accepted"

# A valid password without a CSRF token must not authenticate either.
curl -s -o /dev/null -b "$JAR" -c "$JAR" -X POST "$BASE/index.php" \
     -d "gumcp_login_user=tester" -d "gumcp_login_pass=correct-horse"
[ "$(code -b "$JAR" "$BASE/index.php")" = "302" ] \
    && pass "login without a CSRF token is refused" \
    || fail "login succeeded with no CSRF token"

rm -f "$JAR"
token=$(login_token -c "$JAR")
sid_before=$(grep -o 'PHPSESSID[[:space:]]*[a-z0-9]*' "$JAR" | awk '{print $2}')

curl -s -o /dev/null -b "$JAR" -c "$JAR" -X POST "$BASE/index.php" \
     -d "gumcp_login_user=tester" -d "gumcp_login_pass=correct-horse" \
     -d "csrf_token=$token"

[ "$(code -b "$JAR" "$BASE/index.php")" = "200" ] \
    && pass "correct credentials sign in" \
    || fail "correct credentials did not sign in"

sid_after=$(grep -o 'PHPSESSID[[:space:]]*[a-z0-9]*' "$JAR" | awk '{print $2}')
[ -n "$sid_before" ] && [ "$sid_before" != "$sid_after" ] \
    && pass "session ID is regenerated on login (no fixation)" \
    || fail "session ID unchanged across login — fixation is possible"

# ── Response headers ──────────────────────────────────────────────────────────
echo "Headers"
hdrs=$(curl -sI -b "$JAR" "$BASE/index.php")
missing=""
for h in "X-Frame-Options: SAMEORIGIN" "X-Content-Type-Options: nosniff" \
         "Referrer-Policy: same-origin" "frame-ancestors 'self'"; do
    case "$hdrs" in *"$h"*) ;; *) missing="$missing [$h]";; esac
done
[ -z "$missing" ] && pass "security headers present on a signed-in page" \
                  || fail "missing headers:$missing"

# ── AJAX ──────────────────────────────────────────────────────────────────────
echo "AJAX"

[ "$(code -b "$JAR" "$BASE/ajax.php?action=pkg_upgrade")" = "405" ] \
    && pass "GET to ajax.php is rejected (405)" \
    || fail "ajax.php answered a GET — CSRF check bypassable"

[ "$(code -b "$JAR" -X POST "$BASE/ajax.php" -d "action=server_info")" = "403" ] \
    && pass "POST without a CSRF token is rejected (403)" \
    || fail "ajax.php accepted a POST with no CSRF token"

atoken=$(curl -s -b "$JAR" "$BASE/index.php" | tr '\n' ' ' \
         | grep -o "CSRF_TOKEN *= *['\"][a-f0-9]*" | head -1 | sed "s/.*['\"]//")
body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" \
       -d "action=server_info" -d "csrf_token=$atoken")
case "$body" in
    *uptime*|*memory*) pass "POST with a valid CSRF token is served" ;;
    *)                 fail "valid AJAX POST failed: ${body:0:120}" ;;
esac

# An unauthenticated caller must get JSON 401, never data.
[ "$(code -X POST "$BASE/ajax.php" -d "action=server_info")" = "401" ] \
    && pass "unauthenticated AJAX is refused (401)" \
    || fail "unauthenticated AJAX was not refused"

# ── Protected directories ─────────────────────────────────────────────────────
# buttons/buttons.json holds each button's API hash — a credential that runs a
# command with no login. The built-in server ignores .htaccess, exactly like
# Apache with AllowOverride None, so this checks the case users actually hit.
echo "Runtime data"
# This server, like Apache with AllowOverride None, ignores .htaccess — so a
# 200 here is expected and is exactly why the server-level config must ship.
# What is testable is that the shipped rules actually deny these paths.
denied=""
for f in "$ROOT/buttons/.htaccess" "$ROOT/command_logs/.htaccess" "$ROOT/user_scripts/.htaccess"; do
    grep -qE "Deny from all|Require all denied" "$f" || denied="$denied $f"
done
for path in buttons command_logs user_scripts "include" ; do
    grep -q "$path" "$ROOT/deploy/gumcp-apache.conf" || denied="$denied conf:$path"
done
[ -z "$denied" ] && pass "runtime data denied by both .htaccess and the server config" \
                 || fail "no deny rule for:$denied"

# ── Button API ────────────────────────────────────────────────────────────────
echo "Button API"
[ "$(code "$BASE/api.php?hash=deadbeefdeadbeefdeadbeefdeadbeef")" = "403" ] \
    && pass "Button API is disabled unless switched on" \
    || fail "api.php answered while the module is disabled"

# ── Script editor ─────────────────────────────────────────────────────────────
echo "Script editor"

body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" \
       -d "action=script_save" -d "name=int-test.sh" -d "csrf_token=$atoken" \
       --data-urlencode "content=#!/bin/bash
echo hello")
case "$body" in *success*) pass "script saves" ;; *) fail "script save failed: ${body:0:100}" ;; esac

body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" \
       -d "action=script_load" -d "name=int-test.sh" -d "csrf_token=$atoken")
case "$body" in *"echo hello"*) pass "script loads back" ;; *) fail "script load failed" ;; esac

# Traversal must be refused by name validation, not by luck.
body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" \
       -d "action=script_load" -d "name=../include/config.php" -d "csrf_token=$atoken")
case "$body" in *error*) pass "path traversal in a script name is refused" ;; *) fail "traversal was accepted" ;; esac

# The bundled examples are listed as templates and load read-only.
body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" \
       -d "action=script_list" -d "csrf_token=$atoken")
case "$body" in *system-info.sh*) pass "Raspberry Pi examples are offered" ;; *) fail "no examples in script_list" ;; esac

body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" \
       -d "action=script_delete" -d "name=int-test.sh" -d "csrf_token=$atoken")
case "$body" in *success*) pass "script deletes" ;; *) fail "script delete failed" ;; esac

# A symlink planted inside user_scripts/ must not become a read or write
# primitive against files outside it.
mkdir -p "$TDIR/app/user_scripts"
ln -sf "$TDIR/app/include/config.php" "$TDIR/app/user_scripts/evil.sh"
body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" \
       -d "action=script_load" -d "name=evil.sh" -d "csrf_token=$atoken")
case "$body" in
    *LOGIN_PASS*) fail "script_load followed a symlink out of user_scripts/" ;;
    *)            pass "a planted symlink cannot read files outside user_scripts/" ;;
esac
before=$(cat "$TDIR/app/include/config.php")
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/ajax.php" \
     -d "action=script_save" -d "name=evil.sh" -d "csrf_token=$atoken" \
     --data-urlencode "content=clobbered"
after=$(cat "$TDIR/app/include/config.php")
[ "$before" = "$after" ] && pass "a planted symlink cannot overwrite files outside user_scripts/" \
                         || fail "script_save wrote through a symlink and clobbered config.php"
rm -f "$TDIR/app/user_scripts/evil.sh"

# ── Disabled modules ──────────────────────────────────────────────────────────
# module_active => 0 must switch the page AND its endpoints off, not just hide
# the navbar link.
echo "Disabled modules"
[ "$(code -b "$JAR" "$BASE/docker.php")" = "403" ] \
    && pass "a disabled module's page is refused (403)" \
    || fail "docker.php loads although the module is disabled"
[ "$(code -b "$JAR" -X POST "$BASE/ajax.php" -d "action=docker_ps" -d "csrf_token=$atoken")" = "403" ] \
    && pass "a disabled module's AJAX actions are refused" \
    || fail "docker_ps answered although the module is disabled"
[ "$(code -b "$JAR" "$BASE/scripts.php")" = "200" ] \
    && pass "enabled modules still load" \
    || fail "scripts.php was refused"

# ── Command log viewer ────────────────────────────────────────────────────────
echo "Command logs"
echo "hello from a log" > "$TDIR/app/command_logs/2026-01-01_test.log"
body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" \
       -d "action=command_log_view" -d "log_file=2026-01-01_test.log" -d "csrf_token=$atoken")
case "$body" in *"hello from a log"*) pass "command logs are readable through the panel" ;; *) fail "command_log_view failed: ${body:0:100}" ;; esac
body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" \
       -d "action=command_log_view" -d "log_file=auth.log" -d "csrf_token=$atoken")
case "$body" in *error*) pass "the audit log is not served by the log viewer" ;; *) fail "auth.log was served" ;; esac
body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" \
       -d "action=command_log_view" -d "log_file=../include/config.php" -d "csrf_token=$atoken")
case "$body" in *LOGIN_USER*) fail "log viewer read a file outside command_logs/" ;; *) pass "log viewer cannot leave command_logs/" ;; esac

# ── Backup & restore ──────────────────────────────────────────────────────────
echo "Backup & restore"
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/ajax.php" \
     -d "action=script_save" -d "name=keep-me.sh" -d "csrf_token=$atoken" \
     --data-urlencode "content=echo original"
curl -s -b "$JAR" -X POST "$BASE/backup.php" -d "action=download" -d "csrf_token=$atoken" \
     -o "$TDIR/backup.json"
grep -q '"gumcp_backup":1' "$TDIR/backup.json" && grep -q 'user_scripts' "$TDIR/backup.json" \
    && pass "backup downloads and contains the scripts" \
    || fail "backup download is not a bundle"
[ "$(code -X POST "$BASE/backup.php" -d "action=download")" = "302" ] \
    && pass "backup refuses an anonymous request" \
    || fail "backup.php answered without a login"

# Change the script, restore, and expect the original back.
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/ajax.php" \
     -d "action=script_save" -d "name=keep-me.sh" -d "csrf_token=$atoken" \
     --data-urlencode "content=echo CHANGED"
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/backup.php" \
     -F "action=restore" -F "csrf_token=$atoken" -F "bundle=@$TDIR/backup.json"
grep -q "echo original" "$TDIR/app/user_scripts/keep-me.sh" \
    && pass "restore brings the saved script back" \
    || fail "restore did not restore the script"

# config.php is only replaced when explicitly asked for.
cfg_before=$(cat "$TDIR/app/include/config.php")
echo "// marker-after-backup" >> "$TDIR/app/include/config.php"
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/backup.php" \
     -F "action=restore" -F "csrf_token=$atoken" -F "bundle=@$TDIR/backup.json"
grep -q "marker-after-backup" "$TDIR/app/include/config.php" \
    && pass "restore leaves config.php alone unless asked" \
    || fail "restore replaced config.php without the checkbox"
printf '%s\n' "$cfg_before" > "$TDIR/app/include/config.php"

# A hostile bundle must not write outside the whitelist.
php -r "
    echo json_encode(['gumcp_backup' => 1, 'files' => [
        '../evil.php'            => base64_encode('<?php echo 1;'),
        'include/auth.php'       => base64_encode('<?php // PWNED-MARKER-7731'),
        'user_scripts/x.php'     => base64_encode('<?php echo 1;'),
        'user_scripts/../../y.sh'=> base64_encode('echo'),
    ]]);
" > "$TDIR/evil.json"
curl -s -o /dev/null -b "$JAR" -X POST "$BASE/backup.php" \
     -F "action=restore" -F "csrf_token=$atoken" -F "bundle=@$TDIR/evil.json"
if [ -e "$TDIR/evil.php" ] || [ -e "$TDIR/app/user_scripts/x.php" ] || [ -e "$TDIR/y.sh" ] \
   || grep -q "PWNED-MARKER-7731" "$TDIR/app/include/auth.php"; then
    fail "a crafted backup wrote outside the allowed paths"
else
    pass "a crafted backup cannot write outside the allowed paths"
fi

# ── Dashboard widgets ─────────────────────────────────────────────────────────
echo "Dashboard widgets"
RPORT=$((PORT + 1))
mkdir -p "$TDIR/remote"
echo '{"value":"21.4","unit":"°C","status":"warn","items":[{"label":"Humidity","value":"48 %"}]}' > "$TDIR/remote/contract.json"
echo '{"main":{"temp":12.5,"humidity":80},"name":"Berlin"}' > "$TDIR/remote/weather.json"
printf '<?php header("Location: file:///etc/passwd"); http_response_code(302);' > "$TDIR/remote/redirect.php"
php -r 'echo json_encode(["blob" => str_repeat("x", 70000)]);' > "$TDIR/remote/big.json"
php -S "127.0.0.1:$RPORT" -t "$TDIR/remote" >/dev/null 2>&1 &
RSRV=$!
sleep 1
RBASE="http://127.0.0.1:$RPORT"

wpost() { curl -s -b "$JAR" -X POST "$BASE/ajax.php" -d "csrf_token=$atoken" "$@"; }

body=$(wpost -d action=widget_test -d source=url --data-urlencode "target=$RBASE/contract.json")
case "$body" in *'"value":"21.4"'*'"status":"warn"'*) pass "a URL in GumCP's format renders value, status and items" ;; *) fail "contract URL: ${body:0:160}" ;; esac

body=$(wpost -d action=widget_test -d source=url --data-urlencode "target=$RBASE/weather.json" -d path=main.temp -d unit=C)
case "$body" in *'"value":"12.5"'*'"unit":"C"'*) pass "a value path picks one field out of third-party JSON, unit applied" ;; *) fail "value path: ${body:0:160}" ;; esac

body=$(wpost -d action=widget_test -d source=url --data-urlencode "target=$RBASE/weather.json")
case "$body" in *'"items":[["main"'*'["name","Berlin"]'*) pass "other JSON shows its top-level fields" ;; *) fail "plain JSON: ${body:0:160}" ;; esac

body=$(wpost -d action=widget_test -d source=url --data-urlencode "target=file:///etc/passwd")
case "$body" in *root:*) fail "a file:// URL was read" ;; *error*) pass "non-http(s) URLs are refused" ;; *) fail "file:// URL: ${body:0:120}" ;; esac

body=$(wpost -d action=widget_test -d source=url --data-urlencode "target=$RBASE/redirect.php")
case "$body" in *root:*) fail "a redirect was followed to file://" ;; *redirects*) pass "redirects are not followed" ;; *) fail "redirect: ${body:0:160}" ;; esac

body=$(wpost -d action=widget_test -d source=url --data-urlencode "target=$RBASE/big.json")
case "$body" in *"64 KB"*) pass "responses over 64 KB are refused" ;; *) fail "size cap: ${body:0:120}" ;; esac

echo '{"value":"1"}' > "$TDIR/remote/local.json"
body=$(wpost -d action=widget_test -d source=file --data-urlencode "target=$TDIR/remote/local.json")
case "$body" in *'"value":"1"'*) pass "a local JSON file is read" ;; *) fail "file source: ${body:0:120}" ;; esac
body=$(wpost -d action=widget_test -d source=file --data-urlencode "target=$TDIR/app/include/config.php")
case "$body" in *LOGIN_PASS*) fail "the file source read config.php" ;; *error*) pass "the file source only accepts .json files" ;; *) fail "file source restriction: ${body:0:120}" ;; esac

# Save, read, and check the cache honours the refresh interval.
wid=$(wpost -d action=widget_save -d title=Local -d source=file --data-urlencode "target=$TDIR/remote/local.json" -d refresh=300 \
      | grep -o '"id":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"//')
[ -n "$wid" ] && pass "a widget saves" || fail "widget_save returned no id"
wpost -d action=widget_data -d id="$wid" >/dev/null
echo '{"value":"2"}' > "$TDIR/remote/local.json"
body=$(wpost -d action=widget_data -d id="$wid")
case "$body" in *'"value":"1"'*'"cached":true'*) pass "data is cached for the refresh interval" ;; *) fail "cache: ${body:0:160}" ;; esac
body=$(wpost -d action=widget_data -d id="$wid" -d force=1)
case "$body" in *'"value":"2"'*) pass "refresh bypasses the cache" ;; *) fail "force refresh: ${body:0:160}" ;; esac
body=$(wpost -d action=widget_delete -d id="$wid")
case "$body" in *success*) pass "a widget is removed" ;; *) fail "widget_delete: ${body:0:120}" ;; esac
[ "$(code -X POST "$BASE/ajax.php" -d action=widget_data -d id="$wid")" = "401" ] \
    && pass "widget data refuses anonymous requests" \
    || fail "widget_data answered without a login"

# Old pinned scripts become script widgets on upgrade.
rm -f "$TDIR/app/user_scripts/.widgets.json"
printf 'echo pinned\n' > "$TDIR/app/user_scripts/old-pin.sh"
echo '["old-pin.sh"]' > "$TDIR/app/user_scripts/.pins.json"
body=$(wpost -d action=widget_list)
case "$body" in *'"source":"script"'*'"target":"old-pin.sh"'*) pass "pinned scripts migrate to script widgets" ;; *) fail "pin migration: ${body:0:160}" ;; esac
[ ! -e "$TDIR/app/user_scripts/.pins.json" ] && pass "the old pins file is retired after migrating" || fail ".pins.json still present"

# If user_scripts/ is not writable the migration cannot be saved and reruns on
# every request. The ids must still be stable, or every tile says "No such widget".
rm -f "$TDIR/app/user_scripts/.widgets.json"
echo '["old-pin.sh"]' > "$TDIR/app/user_scripts/.pins.json"
chmod a-w "$TDIR/app/user_scripts"
mid=$(wpost -d action=widget_list | grep -o '"id":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"//')
body=$(wpost -d action=widget_data -d id="$mid")
chmod u+w "$TDIR/app/user_scripts"
case "$body" in *"No such widget"*) fail "migrated widget ids change between requests when the migration cannot be saved" ;;
                *) pass "migrated widgets keep stable ids even when user_scripts/ is read-only" ;; esac
[ -e "$TDIR/app/user_scripts/.pins.json" ] && pass "the old pins file is kept when the migration cannot be saved" \
                                           || fail ".pins.json was deleted although nothing was saved"

kill $RSRV 2>/dev/null || true

# ── E-paper designer ──────────────────────────────────────────────────────────
echo "E-paper designer"
[ "$(code -b "$JAR" "$BASE/epaper.php")" = "200" ] && pass "the designer page loads" || fail "epaper.php did not load"
[ "$(code "$BASE/epaper.php")" = "302" ] && pass "the designer needs a login" || fail "epaper.php served anonymously"

body=$(wpost -d action=epaper_save -d name=Kitchen -d width=296 -d height=128 -d palette=bwr -d rotate=90 \
       --data-urlencode 'elements=[{"type":"text","x":4,"y":4,"w":100,"h":20,"text":"Hi"}]')
eid=$(printf '%s' "$body" | grep -o '"id":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"//')
[ -n "$eid" ] && pass "a layout saves" || fail "epaper_save: ${body:0:160}"

body=$(wpost -d action=epaper_save -d name=Bad -d width=99999 -d height=128 -d palette=bw --data-urlencode 'elements=[]')
case "$body" in *error*) pass "an out-of-range display size is refused" ;; *) fail "size validation: ${body:0:120}" ;; esac
body=$(wpost -d action=epaper_save -d name=Bad -d width=296 -d height=128 -d palette=bw --data-urlencode 'elements=[{"type":"script"}]')
case "$body" in *error*) pass "unknown element types are refused" ;; *) fail "element validation: ${body:0:120}" ;; esac

PNG=$(printf '\x89PNG\r\n\x1a\nfake' | base64)
BMP=$(printf 'BMfake' | base64)
body=$(wpost -d action=epaper_store -d id="$eid" --data-urlencode "file_png=$PNG" \
       --data-urlencode "file_black_bmp=$BMP" --data-urlencode "file_color_bmp=$BMP")
case "$body" in *"$eid.png"*"$eid-black.bmp"*"$eid-color.bmp"*) pass "rendered files are stored for the layout" ;; *) fail "epaper_store: ${body:0:200}" ;; esac
[ -f "$TDIR/app/user_scripts/epaper/$eid-color.bmp" ] && pass "they land in user_scripts/epaper/" || fail "no files in user_scripts/epaper/"

body=$(wpost -d action=epaper_store -d id="$eid" --data-urlencode "file_png=$(printf '<?php echo 1;' | base64)")
case "$body" in *"not valid"*) pass "a file that is not really a PNG is refused" ;; *) fail "PNG check: ${body:0:160}" ;; esac
body=$(wpost -d action=epaper_store -d id="../include" --data-urlencode "file_png=$PNG")
case "$body" in *error*) pass "a crafted layout id cannot choose the file path" ;; *) fail "id validation: ${body:0:120}" ;; esac

body=$(wpost -d action=epaper_render -d id="$eid")
case "$body" in
    *"Rendered on the Pi"*) [ -f "$TDIR/app/user_scripts/epaper/$eid-black.bmp" ] \
                                && pass "the layout renders on the server with fresh data" \
                                || fail "server render wrote no files" ;;
    *"needs:"*)             echo "  - php-gd or fonts missing here, skipping server render" ;;
    *)                      fail "epaper_render: ${body:0:160}" ;;
esac
[ "$(code -b "$JAR" "$BASE/epaper-font.php?f=sans")" != "404" ] || echo "  - no font files here"
[ "$(code "$BASE/epaper-font.php?f=sans")" = "302" ] && pass "the font endpoint needs a login" || fail "epaper-font.php served anonymously"
[ "$(code -b "$JAR" "$BASE/epaper-font.php?f=../../etc/passwd")" = "404" ] && pass "the font endpoint serves only its own fonts" || fail "epaper-font.php accepted an unknown font"

body=$(wpost -d action=epaper_delete -d id="$eid")
case "$body" in *success*) [ ! -e "$TDIR/app/user_scripts/epaper/$eid.png" ] && pass "deleting a layout removes its images" || fail "images left behind" ;;
                *) fail "epaper_delete: ${body:0:120}" ;; esac

# ── Recovery updater ──────────────────────────────────────────────────────────
# update.php can run git reset --hard, so it must sit behind the same rules as
# everything else: no anonymous access, throttled key guessing, expiring sessions.
echo "Recovery updater"

[ "$(code "$BASE/update.php")" = "302" ] \
    && pass "update.php refuses an anonymous request" \
    || fail "update.php served without a login ($(code "$BASE/update.php"))"

[ "$(code -b "$JAR" "$BASE/update.php")" = "200" ] \
    && pass "a signed-in session reaches the updater" \
    || fail "signed-in session was refused by update.php"

[ "$(code "$BASE/update.php?key=recovery-key-for-tests")" = "200" ] \
    && pass "the emergency key works without a session" \
    || fail "valid emergency key was refused"

# Three wrong keys → locked; the right key must then be refused too.
for k in wrong1 wrong2 wrong3; do
    curl -s -o /dev/null "$BASE/update.php?key=$k"
done
[ "$(code "$BASE/update.php?key=wrong4")" = "429" ] \
    && pass "key guessing is throttled (429 after repeated failures)" \
    || fail "update.php key guessing is not throttled"
[ "$(code "$BASE/update.php?key=recovery-key-for-tests")" = "429" ] \
    && pass "lockout applies even to the correct key" \
    || fail "lockout can be bypassed by guessing correctly"

# ── Session expiry ────────────────────────────────────────────────────────────
# SESSION_IDLE_TIMEOUT is 2s in this install, so this is a real wait, not a stub.
echo "Session lifetime"
sleep 3
# One request only: it both proves the timeout and carries the explanation.
# A second request would just look unauthenticated, with nothing left to report.
read -r c target <<<"$(curl -s -o /dev/null -b "$JAR" \
    -w '%{http_code} %{redirect_url}' "$BASE/index.php")"
[ "$c" = "302" ] && pass "idle session is signed out" \
                 || fail "idle session still served (HTTP $c)"
case "$target" in
    *session_expired*) pass "expiry is explained on the login page" ;;
    *)                 fail "expiry did not redirect to ?action=session_expired (got '$target')" ;;
esac

# ── Audit log ─────────────────────────────────────────────────────────────────
echo "Authentication log"
log="$TDIR/app/command_logs/auth.log"
if [ -f "$log" ]; then
    grep -q "login_ok" "$log"     && pass "successful sign-in recorded" || fail "no login_ok in the auth log"
    grep -q "login_failed" "$log" && pass "failed attempt recorded"     || fail "no login_failed in the auth log"
    grep -q "expired" "$log"      && pass "session expiry recorded"     || fail "no expired entry in the auth log"
    grep -q "correct-horse" "$log" && fail "the auth log contains a password" \
                                   || pass "no password written to the auth log"
else
    fail "command_logs/auth.log was never created"
fi

# ── Review fixes ──────────────────────────────────────────────────────────────
echo "Review fixes"
# The session-timeout test above expired the previous session.
rm -f "$JAR"; token=$(login_token -c "$JAR")
curl -s -o /dev/null -b "$JAR" -c "$JAR" -X POST "$BASE/index.php" \
     -d "gumcp_login_user=tester" -d "gumcp_login_pass=correct-horse" -d "csrf_token=$token"
atoken=$(curl -s -b "$JAR" "$BASE/index.php" | tr '\n' ' ' \
         | grep -o "CSRF_TOKEN *= *['\"][a-f0-9]*" | head -1 | sed "s/.*['\"]//")
# Logout needs the session token, so another site cannot sign the admin out.
curl -s -o /dev/null -b "$JAR" "$BASE/logout.php"
[ "$(code -b "$JAR" "$BASE/index.php")" = "200" ] \
    && pass "logout without the token does not sign out" \
    || fail "a bare GET to logout.php signed the admin out"
curl -s -o /dev/null -b "$JAR" "$BASE/logout.php?token=$atoken"
[ "$(code -b "$JAR" "$BASE/index.php")" = "302" ] \
    && pass "logout with the token signs out" \
    || fail "logout with a valid token did not sign out"

# Sign back in for what follows (the logout test signed out).
rm -f "$JAR"; token=$(login_token -c "$JAR")
curl -s -o /dev/null -b "$JAR" -c "$JAR" -X POST "$BASE/index.php" \
     -d "gumcp_login_user=tester" -d "gumcp_login_pass=correct-horse" -d "csrf_token=$token"
atoken=$(curl -s -b "$JAR" "$BASE/index.php" | tr '\n' ' ' \
         | grep -o "CSRF_TOKEN *= *['\"][a-f0-9]*" | head -1 | sed "s/.*['\"]//")

# TeHyBug: a disabled module accepts nothing, and the database is not in the web root.
[ "$(code "$BASE/modules/tehybug/track.php?bug_key=x&t=1")" = "404" ] \
    && pass "a disabled TeHyBug module refuses sensor posts" \
    || fail "track.php answered while the module is disabled"
grep -q "command_logs/tehybug.sqlite" "$ROOT/modules/tehybug/db.php" \
    && grep -q 'sqlite|sqlite3|db' "$ROOT/deploy/gumcp-apache.conf" \
    && pass "sensor database lives in command_logs/ and SQLite files are denied" \
    || fail "sensor database is still web-reachable"

# An install with no login configured must not open the updater to everyone.
cp "$TDIR/app/include/config.php" "$TDIR/config.bak"
sed -i.tmp "s/define('LOGIN_REQUIRED', true);/define('LOGIN_REQUIRED', false);/" "$TDIR/app/include/config.php"
c=$(code "$BASE/update.php")
cp "$TDIR/config.bak" "$TDIR/app/include/config.php"
[ "$c" != "200" ] && pass "update.php stays closed when no login is configured (HTTP $c)" \
                  || fail "update.php is open to anyone on an unconfigured install"

# ── Two-factor login, end to end ──────────────────────────────────────────────
# Last, because it changes what a login needs.
echo "Two-factor login"
rm -f "$JAR"
token=$(login_token -c "$JAR")
curl -s -o /dev/null -b "$JAR" -c "$JAR" -X POST "$BASE/index.php" \
     -d "gumcp_login_user=tester" -d "gumcp_login_pass=correct-horse" -d "csrf_token=$token"
atoken=$(curl -s -b "$JAR" "$BASE/index.php" | tr '\n' ' ' \
         | grep -o "CSRF_TOKEN *= *['\"][a-f0-9]*" | head -1 | sed "s/.*['\"]//")
secret=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" -d "action=totp_new" -d "csrf_token=$atoken" \
         | grep -o '"secret":"[A-Z2-7]*' | sed 's/.*"//')
totp_now() { php -r "require '$ROOT/include/totp.php'; echo gumcp_totp_code('$secret', (int)floor(time()/30));"; }

body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" -d "action=totp_enable" -d "code=000000" -d "csrf_token=$atoken")
case "$body" in *error*) pass "a wrong code does not enable 2FA" ;; *) fail "2FA enabled with a wrong code" ;; esac

# The failed attempt consumed the pending secret's attempt, not the secret.
body=$(curl -s -b "$JAR" -X POST "$BASE/ajax.php" -d "action=totp_enable" -d "code=$(totp_now)" -d "csrf_token=$atoken")
case "$body" in *success*) pass "a correct code enables 2FA" ;; *) fail "2FA enable failed: ${body:0:120}" ;; esac
grep -q "LOGIN_TOTP_SECRET', '$secret'" "$TDIR/app/include/config.php" \
    && pass "the secret is saved to config.php" \
    || fail "config.php has no LOGIN_TOTP_SECRET"

curl -s "$BASE/login.php" | grep -q 'name="gumcp_login_totp"' \
    && pass "the login form now asks for a code" \
    || fail "login form has no code field"

rm -f "$JAR"; token=$(login_token -c "$JAR")
curl -s -o /dev/null -b "$JAR" -c "$JAR" -X POST "$BASE/index.php" \
     -d "gumcp_login_user=tester" -d "gumcp_login_pass=correct-horse" -d "csrf_token=$token"
[ "$(code -b "$JAR" "$BASE/index.php")" = "302" ] \
    && pass "the password alone no longer signs in" \
    || fail "signed in without a 2FA code"

rm -f "$JAR"; token=$(login_token -c "$JAR"); codeval=$(totp_now)
curl -s -o /dev/null -b "$JAR" -c "$JAR" -X POST "$BASE/index.php" \
     -d "gumcp_login_user=tester" -d "gumcp_login_pass=correct-horse" \
     -d "gumcp_login_totp=$codeval" -d "csrf_token=$token"
[ "$(code -b "$JAR" "$BASE/index.php")" = "200" ] \
    && pass "password + code signs in" \
    || fail "correct password and code were refused"

rm -f "$JAR"; token=$(login_token -c "$JAR")
curl -s -o /dev/null -b "$JAR" -c "$JAR" -X POST "$BASE/index.php" \
     -d "gumcp_login_user=tester" -d "gumcp_login_pass=correct-horse" \
     -d "gumcp_login_totp=$codeval" -d "csrf_token=$token"
[ "$(code -b "$JAR" "$BASE/index.php")" = "302" ] \
    && pass "a code cannot be used twice" \
    || fail "a used 2FA code was accepted again"

echo ""
echo "$PASS passed, $FAIL failed."
if [ "$FAIL" -ne 0 ]; then
    echo "--- server log ---"
    tail -30 "$TDIR/server.log"
fi
exit $([ "$FAIL" -eq 0 ] && echo 0 || echo 1)
