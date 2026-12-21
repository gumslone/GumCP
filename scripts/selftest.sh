#!/bin/bash
# GumCP self-test — runs without a web server or a Raspberry Pi.
#
#   bash scripts/selftest.sh
#
# Covers the logic that is easy to break silently and painful to debug in
# production: the access gate, credential handling, cron validation, the API IP
# allow-list, and PHP 7.0 compatibility. Run it before committing; CI runs it too.

if [ -z "${BASH_VERSION:-}" ]; then exec bash "$0" "$@"; fi
set -u

cd "$(dirname "$0")/.." || exit 1
ROOT="$(pwd)"
FAIL=0
pass() { echo "  ✓ $1"; }
fail() { echo "  ✗ $1"; FAIL=1; }

# ── 1. Syntax ─────────────────────────────────────────────────────────────────
echo "PHP syntax"
while IFS= read -r -d '' f; do
    php -l "$f" >/dev/null 2>&1 || fail "syntax error in $f"
done < <(find . -name '*.php' -not -path './modules/*' -print0)
[ $FAIL -eq 0 ] && pass "all first-party PHP parses"

# ── 2. PHP 7.0 compatibility ──────────────────────────────────────────────────
echo "PHP 7.0 compatibility"
if bash scripts/check-php70.sh >/dev/null 2>&1; then
    pass "no 7.1+ syntax"
else
    fail "7.1+ syntax found (run scripts/check-php70.sh)"
fi

# ── 3. Shell scripts ──────────────────────────────────────────────────────────
echo "Shell syntax"
for s in installer.sh uninstall.sh check.sh scripts/*.sh; do
    [ -f "$s" ] || continue
    bash -n "$s" 2>/dev/null || fail "syntax error in $s"
done
pass "shell scripts parse"

# ── 4. Access gate ────────────────────────────────────────────────────────────
# Each scenario needs its own process: the settings are define()d constants.
echo "Access gate"
gate() {  # gate <label> <expect: allow|deny> <php-config>
    out=$(php -r "
        \$_SERVER['SCRIPT_NAME']='/index.php';
        \$_SESSION=[];
        $3
        require '$ROOT/include/auth.php';
        gumcp_enforce_access();
        echo 'ALLOWED';
    " 2>/dev/null)
    got="deny"; [ "$out" = "ALLOWED" ] && got="allow"
    [ "$got" = "$2" ] && pass "$1" || fail "$1 (expected $2, got $got)"
}
gate "unconfigured auth is refused (fail closed)" deny \
    "define('LOGIN_REQUIRED',false); define('BASIC_AUTH',false); define('GUMCP_ALLOW_UNAUTHENTICATED',false);"
gate "explicit open mode is allowed"              allow \
    "define('LOGIN_REQUIRED',false); define('BASIC_AUTH',false); define('GUMCP_ALLOW_UNAUTHENTICATED',true);"
gate "login required, not signed in, is refused"  deny \
    "define('LOGIN_REQUIRED',true); define('LOGIN_USER','pi'); define('LOGIN_PASS','x'); define('BASIC_AUTH',false); define('GUMCP_ALLOW_UNAUTHENTICATED',false);"
gate "valid session is allowed"                   allow \
    "define('LOGIN_REQUIRED',true); define('LOGIN_USER','pi'); define('LOGIN_PASS','x'); define('BASIC_AUTH',false); define('GUMCP_ALLOW_UNAUTHENTICATED',false); \$_SESSION=['LOGIN_USER'=>md5('pi'),'LOGIN_PASS'=>md5('x')];"
gate "wrong password in session is refused"       deny \
    "define('LOGIN_REQUIRED',true); define('LOGIN_USER','pi'); define('LOGIN_PASS','x'); define('BASIC_AUTH',false); define('GUMCP_ALLOW_UNAUTHENTICATED',false); \$_SESSION=['LOGIN_USER'=>md5('pi'),'LOGIN_PASS'=>md5('nope')];"
gate "api.php bypasses the gate (hash-authenticated)" allow \
    "define('GUMCP_API_REQUEST',true); define('LOGIN_REQUIRED',false); define('BASIC_AUTH',false); define('GUMCP_ALLOW_UNAUTHENTICATED',false);"

# LOGIN_* inherit the system account when a config sets only the SSH credentials.
out=$(php -r "
    define('SSH_USER','oleg'); define('SSH_PASS','pw'); define('SSH_PORT','22');
    \$gumcp_modules=[];
    require '$ROOT/include/config.defaults.php';
    echo LOGIN_USER . ':' . LOGIN_PASS;
" 2>/dev/null)
[ "$out" = "oleg:pw" ] && pass "LOGIN_* inherit SSH_* when unset" \
                       || fail "LOGIN_* inheritance (got '$out')"

# ...but an explicit web login must still override, so the panel password can
# differ from the system account.
out=$(php -r "
    define('SSH_USER','pi'); define('SSH_PASS','systempw'); define('SSH_PORT','22');
    define('LOGIN_USER','webadmin'); define('LOGIN_PASS','webpw');
    \$gumcp_modules=[];
    require '$ROOT/include/config.defaults.php';
    echo LOGIN_USER . ':' . LOGIN_PASS;
" 2>/dev/null)
[ "$out" = "webadmin:webpw" ] && pass "explicit LOGIN_* overrides SSH_* (separate web login)" \
                             || fail "explicit LOGIN_* override (got '$out')"

# System-user checking: off by default, and when on the config password is
# not accepted (only the OS may validate the login).
echo "System-user login flag"
out=$(php -r "
    define('SSH_USER','pi'); define('SSH_PASS','pw'); define('SSH_PORT','22');
    \$gumcp_modules=[];
    require '$ROOT/include/config.defaults.php';
    require '$ROOT/include/auth.php';
    echo gumcp_check_system_user() ? 'on' : 'off';
" 2>/dev/null)
[ "$out" = "off" ] && pass "defaults to off (login is a config credential)" \
                   || fail "should default to off (got '$out')"

out=$(php -r "
    define('LOGIN_CHECK_SYSTEM_USER',true);
    define('SSH_USER','pi'); define('SSH_PASS','pw'); define('SSH_PORT','22');
    define('LOGIN_REQUIRED',true); define('LOGIN_USER','pi'); define('LOGIN_PASS','');
    define('BASIC_AUTH',false);
    require '$ROOT/include/auth.php';
    // empty LOGIN_PASS must still count as configured, and must never authenticate
    echo (gumcp_auth_configured() ? 'configured' : 'unconfigured') . ':' .
         (gumcp_system_login('root','pw') ? 'other-user-allowed' : 'other-user-denied');
" 2>/dev/null)
[ "$out" = "configured:other-user-denied" ] \
    && pass "when on: empty LOGIN_PASS is fine, wrong username refused" \
    || fail "system-user mode (got '$out')"

# LOGIN_USER still decides who may sign in; only the password goes to the OS.
# A username that does not match LOGIN_USER must be rejected before any SSH
# attempt is made (no ssh2 extension is needed to prove that).
out=$(php -r "
    define('LOGIN_CHECK_SYSTEM_USER',true);
    define('SSH_USER','pi'); define('SSH_PASS','pw'); define('SSH_PORT','22');
    define('LOGIN_REQUIRED',true); define('LOGIN_USER','webadmin'); define('LOGIN_PASS','');
    define('BASIC_AUTH',false);
    require '$ROOT/include/auth.php';
    echo gumcp_system_login('somebody-else','pw') ? 'accepted' : 'rejected';
" 2>/dev/null)
[ "$out" = "rejected" ] && pass "when on: only LOGIN_USER may sign in" \
                        || fail "non-LOGIN_USER should be rejected (got '$out')"

# ── Login throttling ──────────────────────────────────────────────────────────
# A successful login is shell access, so password guessing must be rate limited —
# and the limit must be per-address, or an attacker could lock the admin out.
echo "Login throttling"
TDIR=$(mktemp -d)
mkdir -p "$TDIR/include" "$TDIR/command_logs"
cp "$ROOT/include/auth.php" "$TDIR/include/"
out=$(php -r "
    define('LOGIN_MAX_FAILURES',3);
    define('LOGIN_FAILURE_WINDOW',900);
    define('LOGIN_LOCKOUT_TIME',900);
    require '$TDIR/include/auth.php';
    \$r = [];
    \$r[] = gumcp_login_locked_for('10.0.0.1') ? 'locked' : 'open';
    for (\$i=0; \$i<3; \$i++) gumcp_login_record_failure('10.0.0.1');
    \$r[] = gumcp_login_locked_for('10.0.0.1') > 0 ? 'locked' : 'open';
    \$r[] = gumcp_login_locked_for('10.0.0.2') > 0 ? 'locked' : 'open';
    gumcp_login_clear('10.0.0.1');
    \$r[] = gumcp_login_locked_for('10.0.0.1') > 0 ? 'locked' : 'open';
    echo implode(',', \$r);
" 2>/dev/null)
rm -rf "$TDIR"
[ "$out" = "open,locked,open,open" ] \
    && pass "locks after repeated failures, per address, cleared on success" \
    || fail "login throttling (got '$out', want 'open,locked,open,open')"

# Basic Auth uses the same throttle. A request with NO credentials is the normal
# first request from a browser and must never count as a failed guess.
TDIR=$(mktemp -d)
mkdir -p "$TDIR/include" "$TDIR/command_logs"
cp "$ROOT/include/auth.php" "$TDIR/include/"
out=$(php -r "
    define('BASIC_AUTH',true); define('BASIC_AUTH_USER','api'); define('BASIC_AUTH_PASS','s3cret');
    define('LOGIN_MAX_FAILURES',3); define('LOGIN_FAILURE_WINDOW',900); define('LOGIN_LOCKOUT_TIME',900);
    require '$TDIR/include/auth.php';
    \$_SERVER['REMOTE_ADDR'] = '10.1.1.1';
    \$r = [];
    for (\$i=0; \$i<10; \$i++) gumcp_basic_authenticated();          // no credentials sent
    \$r[] = gumcp_login_locked_for('10.1.1.1') ? 'locked' : 'open';
    \$_SERVER['PHP_AUTH_USER']='api'; \$_SERVER['PHP_AUTH_PW']='wrong';
    for (\$i=0; \$i<3; \$i++) gumcp_basic_authenticated();
    \$r[] = gumcp_login_locked_for('10.1.1.1') ? 'locked' : 'open';
    \$_SERVER['PHP_AUTH_PW']='s3cret';
    \$r[] = gumcp_basic_authenticated() ? 'in' : 'refused';           // locked: refuse even if correct
    echo implode(',', \$r);
" 2>/dev/null)
rm -rf "$TDIR"
[ "$out" = "open,locked,refused" ] \
    && pass "Basic Auth throttled; missing credentials are not a failed guess" \
    || fail "Basic Auth throttling (got '$out', want 'open,locked,refused')"

# ── Session hardening ─────────────────────────────────────────────────────────
# A GumCP session grants shell access, so the cookie must not be readable by
# JavaScript, must not ride along on cross-site requests, and the session ID must
# not be client-choosable. Cookie params only apply if set before session_start().
echo "Session cookie"
out=$(php -r "
    require '$ROOT/include/session.php';
    \$_SERVER = ['SERVER_PORT' => 80];
    gumcp_start_session();
    \$p = session_get_cookie_params();
    echo (\$p['httponly'] ? 'h' : '-')
       . (ini_get('session.use_strict_mode') ? 's' : '-')
       . (ini_get('session.use_only_cookies') ? 'c' : '-')
       . (((isset(\$p['samesite']) && \$p['samesite'] !== '')
           || stripos(\$p['path'], 'samesite=lax') !== false) ? 'x' : '-');
" 2>/dev/null)
[ "$out" = "hscx" ] && pass "HttpOnly, strict mode, cookies-only, SameSite" \
                    || fail "session cookie flags (got '$out', want 'hscx')"

out=$(php -r "
    require '$ROOT/include/session.php';
    \$_SERVER = ['HTTPS' => 'on', 'SERVER_PORT' => 443];
    gumcp_start_session();
    \$p = session_get_cookie_params();
    echo \$p['secure'] ? 'secure' : 'not-secure';
" 2>/dev/null)
[ "$out" = "secure" ] && pass "Secure flag set when served over HTTPS" \
                      || fail "Secure flag over HTTPS (got '$out')"

# Response headers. GumCP can run shell commands, so an attacker who can frame
# the panel can trick a logged-in admin into clicking a button that executes
# something. Checked over a real HTTP response, not by reading the source.
docroot="$(mktemp -d)"
printf '%s' "<?php require '$ROOT/include/session.php'; gumcp_start_session(); echo 'ok';" \
    > "$docroot/i.php"
php -S 127.0.0.1:8919 -t "$docroot" >/dev/null 2>&1 &
srv=$!
sleep 1
hdrs=$(curl -sI http://127.0.0.1:8919/i.php 2>/dev/null)
kill $srv 2>/dev/null || true
rm -rf "$docroot"

missing=""
for h in "X-Frame-Options: SAMEORIGIN" "X-Content-Type-Options: nosniff" \
         "Referrer-Policy: same-origin" "frame-ancestors 'self'" "object-src 'none'"; do
    case "$hdrs" in *"$h"*) ;; *) missing="$missing [$h]";; esac
done
[ -z "$missing" ] && pass "clickjacking / sniffing / CSP headers sent" \
                  || fail "missing response headers:$missing"

case "$hdrs" in
    *"SameSite=Lax"*) pass "Set-Cookie carries SameSite=Lax on this PHP version" ;;
    *)                fail "Set-Cookie has no SameSite attribute" ;;
esac

# The hardening only works if it runs before anything starts a session.
for f in include/init.php setup.php update.php; do
    sl=$(grep -n 'gumcp_start_session()' "$ROOT/$f" | head -1 | cut -d: -f1)
    cl=$(grep -n "include/config.php'\|/config.php'" "$ROOT/$f" | head -1 | cut -d: -f1)
    if [ -n "$sl" ] && [ -n "$cl" ] && [ "$sl" -lt "$cl" ]; then :; else
        fail "$f starts the session after loading config.php — cookie flags would be ignored"
    fi
done
pass "session hardening runs before config.php in every entry point"

# ── Session lifetime ──────────────────────────────────────────────────────────
# The cookie lives until the browser closes, so without these limits a signed-in
# tab left open on a shared machine keeps shell access indefinitely.
echo "Session lifetime"
out=$(php -r "
    define('LOGIN_REQUIRED', true);
    define('LOGIN_USER', 'pi'); define('LOGIN_PASS', 'secret');
    define('SESSION_IDLE_TIMEOUT', 100);
    define('SESSION_ABSOLUTE_TIMEOUT', 1000);
    require '$ROOT/include/auth.php';
    \$r = '';

    // fresh login is valid
    \$_SESSION = ['LOGIN_USER'=>md5('pi'), 'LOGIN_PASS'=>md5('secret')];
    gumcp_mark_login_time();
    \$r .= gumcp_session_authenticated() ? 'a' : '-';

    // idle past the limit: signed out, and the credentials are cleared
    \$_SESSION['GUMCP_LAST_SEEN'] = time() - 101;
    \$r .= gumcp_session_authenticated() ? '-' : 'b';
    \$r .= isset(\$_SESSION['LOGIN_USER']) ? '-' : 'c';

    // absolute limit applies even to a continuously active session
    \$_SESSION = ['LOGIN_USER'=>md5('pi'), 'LOGIN_PASS'=>md5('secret'),
                 'GUMCP_AUTH_TIME'=>time()-1001, 'GUMCP_LAST_SEEN'=>time()];
    \$r .= gumcp_session_authenticated() ? '-' : 'd';

    // background polling must not push the idle deadline out
    \$_SESSION = ['LOGIN_USER'=>md5('pi'), 'LOGIN_PASS'=>md5('secret'),
                 'GUMCP_AUTH_TIME'=>time(), 'GUMCP_LAST_SEEN'=>time()-50];
    \$_POST = ['gumcp_background' => 1];
    gumcp_session_authenticated();
    \$r .= (\$_SESSION['GUMCP_LAST_SEEN'] <= time()-50) ? 'e' : '-';
    \$_POST = [];
    gumcp_session_authenticated();
    \$r .= (\$_SESSION['GUMCP_LAST_SEEN'] > time()-50) ? 'f' : '-';
    echo \$r;
" 2>/dev/null)
[ "$out" = "abcdef" ] && pass "idle + absolute timeout, polling does not renew" \
                      || fail "session lifetime (got '$out', want 'abcdef')"

# A session that predates the feature must not be logged out by the upgrade.
out=$(php -r "
    define('LOGIN_REQUIRED', true);
    define('LOGIN_USER', 'pi'); define('LOGIN_PASS', 'secret');
    define('SESSION_IDLE_TIMEOUT', 100);
    define('SESSION_ABSOLUTE_TIMEOUT', 1000);
    require '$ROOT/include/auth.php';
    \$_SESSION = ['LOGIN_USER'=>md5('pi'), 'LOGIN_PASS'=>md5('secret')];  // no stamps
    echo gumcp_session_authenticated() ? 'kept' : 'dropped';
" 2>/dev/null)
[ "$out" = "kept" ] && pass "pre-upgrade sessions are not signed out on deploy" \
                    || fail "upgrade signs existing sessions out (got '$out')"

# ── Authentication log ────────────────────────────────────────────────────────
# GumCP runs every command as one system user, so the web server log cannot tell
# an intruder's session from the owner's. The auth log is the only record.
echo "Authentication log"
out=$(php -r "
    require '$ROOT/include/auth.php';
    \$f = gumcp_auth_log_file();
    \$backup = is_file(\$f) ? file_get_contents(\$f) : null;
    \$_SERVER['REMOTE_ADDR'] = '10.1.2.3';
    \$_SERVER['HTTP_USER_AGENT'] = \"evil\tagent\nnewline\";
    gumcp_auth_log('login_failed', \"user: bo\tb\");
    \$recent = gumcp_auth_log_recent(5);
    \$r = '';
    \$r .= (count(\$recent) >= 1 && \$recent[0]['event'] === 'login_failed') ? 'a' : '-';
    \$r .= \$recent[0]['ip'] === '10.1.2.3' ? 'b' : '-';
    // Injected tabs/newlines must not create extra columns or forged rows.
    \$r .= (strpos(\$recent[0]['detail'], 'bo b') !== false) ? 'c' : '-';
    \$r .= (substr_count(file_get_contents(\$f), \"\\n\") === substr_count(\$backup === null ? '' : \$backup, \"\\n\") + 1) ? 'd' : '-';
    // A password must never reach the log.
    \$r .= (strpos(file_get_contents(\$f), 'hunter2') === false) ? 'e' : '-';
    if (\$backup === null) { @unlink(\$f); } else { file_put_contents(\$f, \$backup); }
    echo \$r;
" 2>/dev/null)
[ "$out" = "abcde" ] && pass "auth events recorded, one line each, no injection" \
                     || fail "auth log (got '$out', want 'abcde')"

# The log records credentials being used, so it must never be web-readable.
grep -q "Deny from all\|Require all denied" "$ROOT/command_logs/.htaccess" \
    && pass "auth log directory is denied to the web server" \
    || fail "command_logs/.htaccess does not deny access"

# ── Button API ────────────────────────────────────────────────────────────────
# api.php runs shell commands with no login — the hash IS the credential.
echo "Button API"
out=$(php -r "
    define('LOGIN_MAX_FAILURES', 2);
    define('LOGIN_FAILURE_WINDOW', 900);
    define('LOGIN_LOCKOUT_TIME', 900);
    require '$ROOT/include/auth.php';
    \$f = gumcp_throttle_file();
    \$backup = is_file(\$f) ? file_get_contents(\$f) : null;
    gumcp_login_clear('api:9.9.9.9'); gumcp_login_clear('9.9.9.9');
    gumcp_login_record_failure('api:9.9.9.9');
    gumcp_login_record_failure('api:9.9.9.9');
    gumcp_login_record_failure('api:9.9.9.9');
    \$r  = gumcp_login_locked_for('api:9.9.9.9') > 0 ? 'a' : '-';
    // Hammering the API must never lock that address out of the web login.
    \$r .= gumcp_login_locked_for('9.9.9.9') === 0 ? 'b' : '-';
    gumcp_login_clear('api:9.9.9.9');
    if (\$backup === null) { @unlink(\$f); } else { file_put_contents(\$f, \$backup); }
    echo \$r;
" 2>/dev/null)
[ "$out" = "ab" ] && pass "unknown API keys are throttled, separately from the login" \
                  || fail "API key throttling (got '$out', want 'ab')"

if grep -qE "'hash' +=> +[$]hash *," "$ROOT/api.php"; then
    fail "api.php logs the full button hash — the log becomes a credential"
else
    pass "API log stores only a hash prefix"
fi

# ── Command logs ──────────────────────────────────────────────────────────────
# The Actions page lists command output and offers a Delete button. If the
# writer, the lister and the deleter disagree on which files those are, output
# goes missing (or the audit trail becomes deletable).
echo "Command logs"
grep -q "'.log';" "$ROOT/execute_command.php" \
    && pass "background command output is written as .log" \
    || fail "execute_command.php does not write .log — output will not be listed"

php -r "
    \$act = file_get_contents('$ROOT/actions.php');
    \$aj  = file_get_contents('$ROOT/ajax.php');
    \$f = 0;
    // Both sides must skip the reserved logs…
    if (strpos(\$act, 'gumcp_reserved_logs()') === false) \$f++;
    if (strpos(\$aj,  'gumcp_reserved_logs()') === false) \$f++;
    // …and both must accept the legacy extension.
    if (strpos(\$act, \".txt\") === false) \$f++;
    if (strpos(\$aj,  \".txt\") === false) \$f++;
    exit(\$f === 0 ? 0 : 1);
" 2>/dev/null && pass "listing and deletion agree, audit logs excluded from both" \
              || fail "actions.php and ajax.php disagree about which logs are command output"

php -r "
    require '$ROOT/include/config.defaults.php';
    \$r = gumcp_reserved_logs();
    exit((in_array('auth.log', \$r, true) && in_array('api_calls.log', \$r, true)) ? 0 : 1);
" 2>/dev/null && pass "auth.log and api_calls.log are reserved" \
              || fail "the audit trail is not in the reserved list"

# ── Password storage ──────────────────────────────────────────────────────────
# config.php sits readable on the SD card, so LOGIN_PASS may hold a
# password_hash() value instead of cleartext. Both must keep working.
echo "Password storage"
out=$(php -r "
    require '$ROOT/include/auth.php';
    \$h = password_hash('correct-horse', PASSWORD_DEFAULT);
    \$r  = gumcp_password_matches('plain-secret', 'plain-secret') ? 'a' : '-';
    \$r .= gumcp_password_matches('plain-secret', 'wrong')        ? '-' : 'b';
    \$r .= gumcp_password_matches(\$h, 'correct-horse')           ? 'c' : '-';
    \$r .= gumcp_password_matches(\$h, 'wrong')                   ? '-' : 'd';
    \$r .= gumcp_password_matches('', '')                         ? '-' : 'e';
    // The literal hash string must not work as the password itself.
    \$r .= gumcp_password_matches(\$h, \$h)                        ? '-' : 'f';
    echo \$r;
" 2>/dev/null)
[ "$out" = "abcdef" ] && pass "cleartext and password_hash() values both verify" \
                      || fail "password matching (got '$out', want 'abcdef')"

grep -q "password_hash(" "$ROOT/setup.php" \
    && pass "setup.php stores a hash, not the password" \
    || fail "setup.php writes the password in cleartext"

# ── No external assets ────────────────────────────────────────────────────────
# The CSP allows styles/scripts/fonts from this origin only, so a CDN <link> or
# <script> is silently blocked by the browser — icons vanish with no PHP error
# anywhere. Everything must ship in static/.
echo "External assets"
if grep -rnE '<(link|script)[^>]+(href|src)="(//|https?://)' --include='*.php' "$ROOT" \
        | grep -v "/modules/" | grep -v 'rel="alternate"' | grep -q .; then
    fail "a page loads CSS/JS from an external host — the CSP will block it"
else
    pass "all stylesheets and scripts are served from this origin"
fi

# ── Script editor ─────────────────────────────────────────────────────────────
# The filename check is the only gate between a POST parameter and a filesystem
# path under user_scripts/ — it must reject traversal, dot-files and odd
# extensions outright.
echo "Script editor"
php -r "
\$src = file_get_contents('$ROOT/ajax.php');
preg_match('/\nfunction gumcp_script_name_valid\(.*?\n}\n/s', \$src, \$m); eval(\$m[0]);
\$f = 0;
foreach ([
    'backup.sh' => true, 'temp_alert.py' => true, 'notes.txt' => true, 'a.b-c_d.sh' => true,
    '../evil.sh' => false, '..' => false, '.htaccess' => false, '.hidden.sh' => false,
    'x.php' => false, 'x.sh.php' => false, 'x' => false, '' => false,
    'dir/x.sh' => false, \"x\\0.sh\" => false, str_repeat('a', 62) . '.sh' => false,
] as \$n => \$want) {
    if (gumcp_script_name_valid((string)\$n) !== \$want) \$f++;
}
exit(\$f === 0 ? 0 : 1);
" 2>/dev/null && pass "script filename validation rejects traversal and odd extensions" \
              || fail "script filename validation"

grep -qE "Deny from all|Require all denied" "$ROOT/user_scripts/.htaccess" \
    && grep -q "user_scripts" "$ROOT/deploy/gumcp-apache.conf" \
    && pass "user_scripts/ denied by .htaccess and the server config" \
    || fail "user_scripts/ is not web-denied"

# ── Module installer ──────────────────────────────────────────────────────────
# Old GumCP versions vendored modules as vendor/*.php — directly executable,
# bypassing the login guard. The installer must clean those up, or an upgraded
# install fails verification forever no matter how often it reinstalls.
echo "Module installer"
grep -q "name '\*.php' -delete" "$ROOT/scripts/install-module.sh" \
    && pass "installer removes stale executable vendor files" \
    || fail "install-module.sh does not clean vendor/*.php from old installs"

# GumCP's guard is the gate; TFM's built-in login (default admin/admin@123)
# must be disabled via its official embed mode, or users face two logins.
grep -q "FM_EMBED" "$ROOT/scripts/install-module.sh" \
    && pass "TinyFileManager entry point disables the redundant second login" \
    || fail "TFM entry point does not define FM_EMBED — users get a second login"

# ── Two-factor login ──────────────────────────────────────────────────────────
echo "Two-factor (TOTP)"
out=$(php -r "
    require '$ROOT/include/totp.php';
    \$s = gumcp_base32_encode('12345678901234567890');     // RFC 6238 test key
    \$r  = gumcp_totp_code(\$s, (int)floor(59 / 30)) === '287082' ? 'a' : '-';
    \$r .= gumcp_totp_code(\$s, (int)floor(1111111109 / 30)) === '081804' ? 'b' : '-';
    \$r .= gumcp_totp_code(\$s, (int)floor(20000000000 / 30)) === '353130' ? 'c' : '-';
    \$now = 1700000000;
    \$good = gumcp_totp_code(\$s, (int)floor(\$now / 30));
    \$r .= gumcp_totp_match(\$s, \$good, \$now) > 0 ? 'd' : '-';
    // one step of clock drift is tolerated, two are not
    \$r .= gumcp_totp_match(\$s, gumcp_totp_code(\$s, (int)floor(\$now / 30) - 1), \$now) > 0 ? 'e' : '-';
    \$r .= gumcp_totp_match(\$s, gumcp_totp_code(\$s, (int)floor(\$now / 30) - 3), \$now) === 0 ? 'f' : '-';
    \$r .= gumcp_totp_match(\$s, 'abcdef', \$now) === 0 ? 'g' : '-';
    echo \$r;
" 2>/dev/null)
[ "$out" = "abcdefg" ] && pass "RFC 6238 vectors, drift window, garbage rejected" \
                       || fail "TOTP (got '$out', want 'abcdefg')"

# ── Alerts ────────────────────────────────────────────────────────────────────
echo "Alerts"
out=$(php -r "
    require '$ROOT/include/alerts.php';
    // Nothing configured: nothing may be sent, anywhere.
    echo gumcp_alert_configured() ? '-' : 'a';
    echo gumcp_alert_once('selftest', 't', 'm') === false ? 'b' : '-';
    echo gumcp_alert_post('file:///etc/passwd', '', []) === false ? 'c' : '-';
" 2>/dev/null)
[ "$out" = "abc" ] && pass "no channel configured means nothing is sent; only http(s) targets" \
                   || fail "alerts (got '$out', want 'abc')"

head -12 "$ROOT/scripts/alert-check.php" | grep -q "PHP_SAPI !== 'cli'" \
    && pass "alert-check.php refuses to run over HTTP" \
    || fail "alert-check.php can be triggered by URL"

# ── Dashboard widgets ─────────────────────────────────────────────────────────
echo "Dashboard widgets"
out=$(php -r "
    require '$ROOT/include/widgets.php';
    \$r = '';
    \$a = gumcp_widget_render('{\"value\":\"21.4\",\"unit\":\"C\",\"status\":\"warn\",\"items\":[{\"label\":\"H\",\"value\":\"48\"}]}', '');
    \$r .= (\$a['value'] === '21.4' && \$a['status'] === 'warn' && \$a['items'][0] === ['H', '48']) ? 'a' : '-';
    \$b = gumcp_widget_render('{\"sensors\":[{\"value\":3},{\"value\":7}]}', 'sensors.1.value');
    \$r .= \$b['value'] === '7' ? 'b' : '-';
    \$c = gumcp_widget_render('Temperature: 41 C', '');
    \$r .= (\$c['kind'] === 'text' && \$c['text'] === 'Temperature: 41 C') ? 'c' : '-';
    \$d = gumcp_widget_render('{\"a\":1}', 'missing');
    \$r .= !empty(\$d['failed']) ? 'd' : '-';
    \$e = gumcp_widget_render('{\"status\":\"BOGUS\",\"value\":1}', '');
    \$r .= \$e['status'] === '' ? 'e' : '-';      // unknown status is dropped, not echoed
    \$r .= is_string(gumcp_widget_normalize(['source' => 'url', 'target' => 'ftp://x/y.json'])) ? 'f' : '-';
    \$r .= is_string(gumcp_widget_normalize(['source' => 'file', 'target' => '/etc/../etc/x.json'])) ? 'g' : '-';
    \$r .= is_string(gumcp_widget_normalize(['source' => 'script', 'target' => '../include/x.sh'])) ? 'h' : '-';
    echo \$r;
" 2>/dev/null)
[ "$out" = "abcdefgh" ] && pass "widget rendering, value paths and source validation" \
                        || fail "widgets (got '$out', want 'abcdefgh')"

# ── Review fixes ──────────────────────────────────────────────────────────────
echo "Review fixes"
# Debian's cron refuses a crontab whose last line has no newline.
grep -q '\$schedule . '"'"' '"'"' . \$command . "\\n"' "$ROOT/ajax.php" \
    && pass "cron_add ends the crontab line with a newline" \
    || fail "cron_add writes a line without a trailing newline — Debian cron rejects it"

# An alert that could not be delivered must not start its cooldown.
out=$(php -r "
    define('ALERT_NTFY_URL', 'http://127.0.0.1:9/unreachable');
    require '$ROOT/include/alerts.php';
    \$f = gumcp_alert_state_file();
    \$before = is_file(\$f) ? file_get_contents(\$f) : null;
    \$r = gumcp_alert_once('selftest-undeliverable', 't', 'm') === false ? 'a' : '-';
    \$s = json_decode((string)@file_get_contents(\$f), true);
    \$r .= empty(\$s['selftest-undeliverable']) ? 'b' : '-';
    if (\$before === null) { @unlink(\$f); } else { file_put_contents(\$f, \$before); }
    echo \$r;
" 2>/dev/null)
[ "$out" = "ab" ] && pass "an undeliverable alert is retried, not silenced" \
                  || fail "alert cooldown started although nothing was delivered (got '$out')"

# Parallel failed logins must each be counted.
TF="$(mktemp -d)"
mkdir -p "$TF/include" "$TF/command_logs"
cp "$ROOT/include/auth.php" "$TF/include/"
for i in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
    php -r "define('LOGIN_MAX_FAILURES', 1000); require '$TF/include/auth.php'; gumcp_login_record_failure('10.9.9.9');" &
done
wait
count=$(php -r "\$d = json_decode(file_get_contents('$TF/command_logs/.login_attempts.json'), true); echo (int)(\$d['10.9.9.9']['count'] ?? 0);")
rm -rf "$TF"
[ "$count" = "20" ] && pass "20 parallel failed logins are all counted" \
                    || fail "parallel failed logins undercounted (counted $count of 20)"

# ── E-paper renderer ──────────────────────────────────────────────────────────
# The palette mapping and the BMP encoder decide what a panel shows; a bit in
# the wrong place means a mirrored or inverted display.
echo "E-paper renderer"
if command -v node >/dev/null 2>&1; then
    out=$(node -e '
        const E = require(process.argv[1]);
        let r = "";
        const bwr = E.PALETTES.bwr;
        r += bwr[E.nearestIndex(120,120,120,bwr)][3] === "black" ? "a" : "-";
        r += bwr[E.nearestIndex(200,30,30,bwr)][3] === "red" ? "b" : "-";
        // 3x2: [black white red] / [white black red]
        const d = new Uint8ClampedArray([0,0,0,255, 255,255,255,255, 250,10,10,255,
                                         255,255,255,255, 10,10,10,255, 255,0,0,255]);
        E.quantize(d, bwr);
        const b = E.bmp1(d, 3, 2, (R,G,B) => !(R<128 && G<128 && B<128));
        r += (b[0] === 0x42 && b[1] === 0x4D && b.length === 70) ? "c" : "-";
        r += (b[62] === 0b10100000 && b[66] === 0b01100000) ? "d" : "-";   // bottom-up rows
        const g = new Uint8ClampedArray(16*16*4).fill(128); for (let i=3;i<g.length;i+=4) g[i]=255;
        E.ditherFS(g, 16, 16, E.PALETTES.bw);
        let w = 0; for (let i=0;i<g.length;i+=4) if (g[i]===255) w++;
        r += (w > 96 && w < 160) ? "e" : "-";                                // ~50 % white
        r += E.formatDate("YYYY-MM-DD HH:mm", new Date(2026,0,2,3,4)) === "2026-01-02 03:04" ? "f" : "-";
        console.log(r);
    ' "$ROOT/static/js/epaper.js" 2>/dev/null)
    [ "$out" = "abcdef" ] && pass "palette mapping, dithering, 1-bit BMP and date format" \
                          || fail "e-paper renderer (got '$out', want 'abcdef')"
else
    echo "  - node not installed, skipping e-paper renderer checks"
fi

# ── E-paper rendering on the Pi ───────────────────────────────────────────────
# The PHP renderer (cron) and the editor (browser) must agree, or a scheduled
# refresh shows something other than what was designed.
echo "E-paper server renderer"
if php -r 'exit(function_exists("imagecreatetruecolor") ? 0 : 1);' 2>/dev/null; then
    out=$(php -r "
        require '$ROOT/include/epaper_render.php';
        \$r = '';
        \$pal = gumcp_epaper_palette('bwr');
        \$r .= \$pal[gumcp_epaper_nearest(120,120,120,\$pal)][3] === 'black' ? 'a' : '-';
        \$r .= \$pal[gumcp_epaper_nearest(200,30,30,\$pal)][3] === 'red' ? 'b' : '-';
        \$im = imagecreatetruecolor(3, 2);
        foreach ([[0,0,[0,0,0]],[1,0,[255,255,255]],[2,0,[250,10,10]],[0,1,[255,255,255]],[1,1,[10,10,10]],[2,1,[255,0,0]]] as \$p)
            imagesetpixel(\$im, \$p[0], \$p[1], imagecolorallocate(\$im, \$p[2][0], \$p[2][1], \$p[2][2]));
        gumcp_epaper_quantize(\$im, \$pal);
        \$bmp = gumcp_epaper_bmp1(\$im, function (\$R,\$G,\$B) { return !(\$R<128 && \$G<128 && \$B<128); });
        echo \$r, ' ', bin2hex(\$bmp);
    " 2>/dev/null)
    js=$(command -v node >/dev/null 2>&1 && node -e '
        const E = require(process.argv[1]);
        const d = new Uint8ClampedArray([0,0,0,255, 255,255,255,255, 250,10,10,255, 255,255,255,255, 10,10,10,255, 255,0,0,255]);
        E.quantize(d, E.PALETTES.bwr);
        console.log(Buffer.from(E.bmp1(d, 3, 2, (R,G,B) => !(R<128 && G<128 && B<128))).toString("hex"));
    ' "$ROOT/static/js/epaper.js" 2>/dev/null)
    case "$out" in "ab "*) pass "PHP palette mapping matches the editor's" ;; *) fail "PHP palette mapping (got '${out%% *}')" ;; esac
    if [ -n "$js" ]; then
        [ "${out#ab }" = "$js" ] && pass "PHP and JavaScript write byte-identical BMPs" \
                                 || fail "the PHP and JavaScript BMP encoders differ"
    fi
    out=$(php -r "
        require '$ROOT/include/epaper_render.php';
        echo gumcp_epaper_format_date('YYYY-MM-DD HH:mm ddd MMM', mktime(3, 4, 0, 1, 2, 2026));
    " 2>/dev/null)
    [ "$out" = "2026-01-02 03:04 Fri Jan" ] && pass "server date format matches the editor's tokens" \
                                            || fail "server date format (got '$out')"
    head -25 "$ROOT/scripts/epaper-render.php" | grep -q "PHP_SAPI !== 'cli'" \
        && pass "epaper-render.php refuses to run over HTTP" \
        || fail "epaper-render.php can be triggered by URL"
else
    echo "  - php-gd not installed, skipping server renderer checks"
fi

# ── Upgrade safety ────────────────────────────────────────────────────────────
# include/config.php is user-owned and never overwritten, so any setting added to
# config.example.php MUST also have a fallback in config.defaults.php — otherwise
# existing installs hit an undefined constant the moment they upgrade.
echo "Upgrade safety"
php -r "
\$ex = file_get_contents('$ROOT/include/config.example.php');
\$df = file_get_contents('$ROOT/include/config.defaults.php');
\$bad = [];
preg_match_all('/^define\(\s*.([A-Z0-9_]+)./m', \$ex, \$m);
foreach (array_unique(\$m[1]) as \$c) {
    if (strpos(\$df, \"defined('\$c')\") === false) \$bad[] = \$c;
}
preg_match_all('/^\\\$(gumcp_[a-z_]+)\s*=/m', \$ex, \$a);
foreach (array_unique(\$a[1]) as \$v) {
    if (strpos(\$df, '\$' . \$v) === false) \$bad[] = '\$' . \$v;
}
if (\$bad) { fwrite(STDERR, implode(', ', \$bad)); exit(1); }
" 2>/tmp/gumcp_missing_defaults && pass "every config.example setting has a fallback in config.defaults" \
    || fail "no upgrade fallback for: $(cat /tmp/gumcp_missing_defaults 2>/dev/null)"

# Defaults must never clobber a value the user already set.
php -r "
\$df = file_get_contents('$ROOT/include/config.defaults.php');
// every define() in defaults must be guarded by defined() || define(...)
preg_match_all('/^\s*define\(\s*.([A-Z0-9_]+)./m', \$df, \$m);
exit(empty(\$m[1]) ? 0 : 1);
" 2>/dev/null && pass "config.defaults never overrides a user setting" \
              || fail "config.defaults has an unguarded define() — it would override config.php"

# ── 5. Pure helpers ───────────────────────────────────────────────────────────
echo "Validators"
php -r "
require '$ROOT/include/auth.php';
\$f=0;
foreach ([
  ['192.168.1.7',  ['192.168.1.0/24'], true ],
  ['192.168.2.7',  ['192.168.1.0/24'], false],
  ['192.168.1.7',  [],                 true ],
  ['192.168.1.7',  ['garbage'],        false],
  ['8.8.8.8',      ['0.0.0.0/0'],      true ],
] as \$t) { if (gumcp_ip_allowed(\$t[0],\$t[1]) !== \$t[2]) \$f++; }
exit(\$f === 0 ? 0 : 1);
" 2>/dev/null && pass "API IP allow-list" || fail "API IP allow-list"

php -r "
\$src=file_get_contents('$ROOT/ajax.php');
foreach (['cron_validate_schedule','cron_field_valid','cron_token_value'] as \$fn) {
    preg_match('/\nfunction '.\$fn.'\(.*?\n}\n/s', \$src, \$m); eval(\$m[0]);
}
\$f=0;
foreach (['0 4 * * *'=>true,'*/15 * * * *'=>true,'@reboot'=>true,'0 9-17 * * mon-fri'=>true,
          '60 * * * *'=>false,'* * * * 8'=>false,'abc'=>false,'* * * *'=>false,
          '*/0 * * * *'=>false,'@bogus'=>false] as \$expr=>\$want) {
    if (cron_validate_schedule((string)\$expr) !== \$want) \$f++;
}
exit(\$f === 0 ? 0 : 1);
" 2>/dev/null && pass "cron schedule validation" || fail "cron schedule validation"

# ── AJAX CSRF coverage ────────────────────────────────────────────────────────
# The CSRF token is the only thing separating a genuine request from one a
# malicious page made an authenticated browser send. If ajax.php ever reads its
# action (or an action parameter) from $_REQUEST, a GET can reach the dispatcher
# without a token — that is how pkg_upgrade once became CSRF-triggerable.
echo "AJAX CSRF coverage"
php -r "
\$src = file_get_contents('$ROOT/ajax.php');
\$src = preg_replace('!//.*!', '', \$src);           // ignore comments
exit(strpos(\$src, '\$_REQUEST') === false ? 0 : 1);
" 2>/dev/null && pass "ajax.php never reads \$_REQUEST" \
              || fail "ajax.php reads \$_REQUEST — GET would bypass the CSRF check"

php -r "
\$src = file_get_contents('$ROOT/ajax.php');
exit(preg_match('/REQUEST_METHOD..\s*!==\s*.POST./', \$src) ? 0 : 1);
" 2>/dev/null && pass "ajax.php rejects non-POST requests" \
              || fail "ajax.php does not require POST"

# The dashboard poller is the one caller that used to be GET.
if grep -q "type: 'GET'" "$ROOT/static/js/gumcp.js"; then
    fail "static/js/gumcp.js still issues a GET to ajax.php"
else
    pass "no frontend GET calls to ajax.php"
fi

echo ""
if [ $FAIL -eq 0 ]; then
    echo "All self-tests passed."
else
    echo "SELF-TESTS FAILED."
fi
exit $FAIL
