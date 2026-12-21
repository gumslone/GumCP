#!/usr/bin/env bash
# GumCP SSH integration test — the parts scripts/inttest.sh cannot reach.
#
# Everything that runs over SSH (scripts, background runs, script widgets,
# crontab edits) was only ever exercised on real hardware, and that is where
# bugs hid: cron_add wrote a line Debian's cron refuses, while ssh_run reported
# success. This test runs those paths against a real sshd, php-ssh2 and
# Debian's crontab.
#
# It changes system state (creates a user, starts sshd), so it refuses to run
# outside a throwaway container. Use scripts/ssh-inttest-docker.sh, which runs
# it in Debian bookworm — the base of Raspberry Pi OS.
set -u

if [ ! -f /.dockerenv ] && [ "${GUMCP_SSH_TEST_I_AM_DISPOSABLE:-}" != "yes" ]; then
    echo "Refusing to run: this test creates a user and starts sshd."
    echo "Run scripts/ssh-inttest-docker.sh instead."
    exit 2
fi

SRC="${1:-/src}"
APP=/srv/gumcp
PORT=8970
NPORT=8971
BASE="http://127.0.0.1:$PORT"
JAR=/tmp/gumcp-cookies.txt
PASS=0
FAIL=0
pass() { echo "  ✓ $1"; PASS=$((PASS + 1)); }
fail() { echo "  ✗ $1"; FAIL=$((FAIL + 1)); }

SSH_USER=gumcptest
SSH_PASS='Ssh-test-pass-1'

# ── System setup ──────────────────────────────────────────────────────────────
id "$SSH_USER" >/dev/null 2>&1 || useradd -m -s /bin/bash "$SSH_USER"
echo "$SSH_USER:$SSH_PASS" | chpasswd
mkdir -p /run/sshd
printf 'PasswordAuthentication yes\nKbdInteractiveAuthentication yes\nUsePAM yes\n' \
    > /etc/ssh/sshd_config.d/00-gumcp-test.conf
/usr/sbin/sshd || { echo "sshd failed to start"; exit 1; }

# ── Throwaway install, served as www-data like Apache would ───────────────────
rm -rf "$APP"
cp -R "$SRC" "$APP"
rm -rf "$APP/.git" "$APP/graphify-out" "$APP/command_logs" "$APP/buttons" "$APP"/user_scripts/*.sh "$APP"/user_scripts/*.py
mkdir -p "$APP/command_logs" "$APP/buttons" "$APP/user_scripts" /tmp/ntfy
cat > "$APP/include/config.php" <<CFG
<?php
declare(strict_types=1);
define('SSH_PORT', '22');
define('SSH_USER', '$SSH_USER');
define('SSH_PASS', '$SSH_PASS');
define('LOGIN_REQUIRED', true);
define('LOGIN_USER', 'tester');
define('LOGIN_PASS', 'correct-horse');
define('ALERT_NTFY_URL', 'http://127.0.0.1:$NPORT/gumcp-test');
\$gumcp_modules = ['button_api' => ['module_active' => 0]];
CFG
chown -R www-data:www-data "$APP/command_logs" "$APP/buttons" "$APP/user_scripts"
chmod -R a+rX "$APP"

# A stand-in ntfy server that records what it receives.
cat > /tmp/ntfy/index.php <<'NTFY'
<?php
file_put_contents('/tmp/ntfy/received.txt',
    ($_SERVER['HTTP_TITLE'] ?? '') . "\n" . file_get_contents('php://input') . "\n", FILE_APPEND);
echo '{"id":"ok"}';
NTFY
chmod 777 /tmp/ntfy
runuser -u www-data -- php -S "127.0.0.1:$NPORT" /tmp/ntfy/index.php >/dev/null 2>&1 &
runuser -u www-data -- php -S "127.0.0.1:$PORT" -t "$APP" >/tmp/gumcp-server.log 2>&1 &
for _ in 1 2 3 4 5 6 7 8 9 10; do curl -s -o /dev/null "$BASE/login.php" && break; sleep 0.5; done

# ── Sign in ───────────────────────────────────────────────────────────────────
token=$(curl -s -c "$JAR" "$BASE/login.php" | tr '\n' ' ' \
        | grep -o 'name="csrf_token"[^>]*value="[a-f0-9]*' | head -1 | sed 's/.*value="//')
curl -s -o /dev/null -b "$JAR" -c "$JAR" -X POST "$BASE/index.php" \
     -d gumcp_login_user=tester -d gumcp_login_pass=correct-horse -d "csrf_token=$token"
atoken=$(curl -s -b "$JAR" "$BASE/index.php" | tr '\n' ' ' \
         | grep -o "CSRF_TOKEN *= *['\"][a-f0-9]*" | head -1 | sed "s/.*['\"]//")
[ -n "$atoken" ] || { echo "login failed"; tail -20 /tmp/gumcp-server.log; exit 1; }
post() { curl -s -b "$JAR" -X POST "$BASE/ajax.php" -d "csrf_token=$atoken" "$@"; }

# ── The environment really is strict ──────────────────────────────────────────
# Prove the test can catch the original bug: Debian's crontab must refuse a
# file without a trailing newline. If it ever accepts one, the cron checks
# below no longer prove anything.
echo "Environment"
if printf '* * * * * true' | runuser -u "$SSH_USER" -- crontab - 2>/dev/null; then
    fail "this crontab accepts a missing trailing newline — the cron checks cannot catch that bug"
else
    pass "Debian's crontab refuses a line without a trailing newline (as on a Pi)"
fi
runuser -u "$SSH_USER" -- crontab -r 2>/dev/null

# ── ssh_run ───────────────────────────────────────────────────────────────────
echo "SSH"
post -d action=script_save -d name=whoami.sh --data-urlencode 'content=echo "hello-$(whoami)"' >/dev/null
body=$(post -d action=script_run -d name=whoami.sh)
case "$body" in *"hello-$SSH_USER"*) pass "a script runs over SSH as the SSH user" ;; *) fail "script_run: ${body:0:200}" ;; esac

# ── Background runs ───────────────────────────────────────────────────────────
echo "Background runs"
post -d action=script_save -d name=slow.sh --data-urlencode $'content=echo started\nsleep 2\necho finished' >/dev/null
body=$(post -d action=script_run -d name=slow.sh -d background=1)
log=$(printf '%s' "$body" | grep -o '"log":"[^"]*"' | sed 's/.*:"//; s/"//')
case "$body" in *success*) pass "a background run returns at once" ;; *) fail "background start: ${body:0:200}" ;; esac
sleep 4
body=$(post -d action=command_log_view --data-urlencode "log_file=$log")
case "$body" in *started*finished*) pass "its output reaches the log, written by the SSH user" ;; *) fail "background log: ${body:0:200}" ;; esac

# ── Script widgets ────────────────────────────────────────────────────────────
echo "Script widgets"
post -d action=script_save -d name=widget.sh \
     --data-urlencode 'content=echo "{\"value\": \"42\", \"unit\": \"rpm\", \"status\": \"warn\"}"' >/dev/null
wid=$(post -d action=widget_save -d source=script -d target=widget.sh -d title=Fan \
      | grep -o '"id":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"//')
body=$(post -d action=widget_data -d id="$wid" -d force=1)
case "$body" in *'"value":"42"'*'"unit":"rpm"'*'"status":"warn"'*) pass "a script widget renders the script's JSON" ;; *) fail "script widget: ${body:0:200}" ;; esac

# ── Cron ──────────────────────────────────────────────────────────────────────
echo "Cron"
body=$(post -d action=cron_add -d 'schedule=*/5 * * * *' --data-urlencode 'command=echo gumcp-first')
case "$body" in *success*) pass "cron_add succeeds" ;; *) fail "cron_add: ${body:0:200}" ;; esac
body=$(post -d action=cron_add -d 'schedule=0 4 * * *' --data-urlencode 'command=echo gumcp-second')
case "$body" in *success*) pass "a second job is added" ;; *) fail "second cron_add: ${body:0:200}" ;; esac

tab=$(runuser -u "$SSH_USER" -- crontab -l 2>/dev/null)
case "$tab" in *"*/5 * * * * echo gumcp-first"*"0 4 * * * echo gumcp-second"*) pass "both jobs are really in the user's crontab" ;; *) fail "crontab content: $tab" ;; esac
[ "$(printf '%s\n' "$tab" | grep -c gumcp-)" = "2" ] && pass "each job is on its own line" || fail "jobs not on separate lines"

body=$(post -d action=cron_list)
case "$body" in *gumcp-first*gumcp-second*) pass "the Cron page lists them" ;; *) fail "cron_list: ${body:0:200}" ;; esac

body=$(post -d action=cron_delete -d index=0)
tab=$(runuser -u "$SSH_USER" -- crontab -l 2>/dev/null)
case "$body$tab" in *success*gumcp-second*) case "$tab" in *gumcp-first*) fail "cron_delete left the job" ;; *) pass "cron_delete removes exactly that job" ;; esac ;;
                    *) fail "cron_delete: ${body:0:200}" ;; esac

body=$(post -d action=cron_add -d 'schedule=* * * * *' --data-urlencode $'command=echo a\n* * * * * echo injected')
case "$body" in *"single line"*) pass "a multi-line command is refused" ;; *) fail "multi-line command: ${body:0:200}" ;; esac

# ssh_run now reports the exit status, and crontab failures surface as errors.
chmod 000 /usr/bin/crontab 2>/dev/null
body=$(post -d action=cron_add -d 'schedule=* * * * *' --data-urlencode 'command=echo x')
chmod 2755 /usr/bin/crontab 2>/dev/null
case "$body" in *error*) pass "a crontab failure is reported, not claimed as added" ;; *) fail "crontab failure hidden: ${body:0:200}" ;; esac

# ── E-paper: scheduled rendering as the SSH user ──────────────────────────────
# The web server owns user_scripts/epaper/, but the cron job runs as the SSH
# user. This proves the scheduled path actually works across that boundary.
echo "E-paper on the Pi"
EL='[{"id":"a","type":"rect","x":0,"y":0,"w":296,"h":40,"fill":true,"color":"black"},
     {"id":"b","type":"clock","x":6,"y":4,"w":200,"h":34,"format":"HH:mm","size":28,"font":"sans","bold":true,"align":"left","color":"white"},
     {"id":"c","type":"value","x":6,"y":48,"w":140,"h":70,"source":"stat:disk","label":"Disk","size":30,"font":"sans","bold":true,"align":"left","color":"red"},
     {"id":"d","type":"value","x":150,"y":48,"w":140,"h":70,"source":"widget:'"$wid"'","label":"Fan","size":30,"font":"sans","bold":false,"align":"left","color":"black"}]'
eid=$(post -d action=epaper_save -d name=Pi -d width=296 -d height=128 -d palette=bwr -d rotate=90 --data-urlencode "elements=$EL" \
      | grep -o '"id":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"//')
body=$(post -d action=epaper_render -d id="$eid")
case "$body" in *"Rendered on the Pi"*) pass "the web server renders a layout with php-gd" ;; *) fail "epaper_render: ${body:0:200}" ;; esac
f="$APP/user_scripts/epaper/$eid"
dims=$(php -r '$h = file_get_contents($argv[1], false, null, 18, 8); $u = unpack("Vw/Vh", $h); echo $u["w"], "x", $u["h"];' "$f-black.bmp")
[ "$dims" = "128x296" ] && pass "3-colour layers written, rotated 90° (128×296)" || fail "BMP dimensions: $dims"

# A push script that records what it was given.
post -d action=script_save -d name=push.sh --data-urlencode 'content=echo "pushed $1 $2" > /tmp/gumcp-pushed.txt' >/dev/null
post -d action=epaper_save -d id="$eid" -d name=Pi -d width=296 -d height=128 -d palette=bwr -d rotate=90 \
     -d push=push.sh --data-urlencode "elements=$EL" >/dev/null
before=$(md5sum "$f.png" | cut -d' ' -f1)
sleep 61                                   # the clock must change for the image to change
out=$(runuser -u "$SSH_USER" -- php "$APP/scripts/epaper-render.php" "$eid" 2>&1); rc=$?
after=$(md5sum "$f.png" | cut -d' ' -f1)
[ "$rc" = "0" ] && pass "the cron job (as the SSH user) re-renders: ${out%%$'\n'*}" || fail "epaper-render.php as SSH user (exit $rc): $out"
[ "$before" != "$after" ] && pass "and really overwrote the web server's file with a fresh image" || fail "the image was not updated"
grep -q "pushed $eid full" /tmp/gumcp-pushed.txt 2>/dev/null \
    && pass "then ran the push script with the layout id and refresh mode" \
    || fail "push script did not get the layout id and mode: $(cat /tmp/gumcp-pushed.txt 2>/dev/null)"

# Partial refresh: a clock marked partial updates; a value NOT marked partial
# keeps what the last full refresh showed, even though its data changed.
echo '{"value":"111"}' > /tmp/gumcp-val.json; chmod 644 /tmp/gumcp-val.json
vid=$(post -d action=widget_save -d source=file -d target=/tmp/gumcp-val.json -d title=Val -d refresh=10 \
      | grep -o '"id":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"//')
PEL='[{"id":"clk","type":"clock","x":0,"y":0,"w":200,"h":40,"format":"HH:mm:ss","size":30,"font":"sans","bold":true,"align":"left","color":"black","partial":true},
      {"id":"val","type":"value","x":0,"y":60,"w":200,"h":60,"source":"widget:'"$vid"'","label":"","size":40,"font":"sans","bold":true,"align":"left","color":"black"}]'
pid=$(post -d action=epaper_save -d name=Part -d width=296 -d height=128 -d palette=bw -d driver=epd2in9_V2 -d push=push.sh \
      --data-urlencode "elements=$PEL" | grep -o '"id":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"//')
post -d action=epaper_render -d id="$pid" >/dev/null                      # creates the files (web server)
runuser -u "$SSH_USER" -- php "$APP/scripts/epaper-render.php" "$pid" >/dev/null 2>&1
cp "$APP/user_scripts/epaper/$pid.png" /tmp/part-full.png
echo '{"value":"999"}' > /tmp/gumcp-val.json
sleep 1.2
out=$(runuser -u "$SSH_USER" -- php "$APP/scripts/epaper-render.php" "$pid" --partial 2>&1)
meta=$(cat "$APP/user_scripts/epaper/$pid.json")
case "$out$meta" in *"Partial render"*'"mode":"partial"'*'"val":"111"'*) pass "a partial run keeps the non-partial value from the last full refresh" ;;
                    *) fail "partial run: $out ${meta:0:200}" ;; esac
grep -q "pushed $pid partial" /tmp/gumcp-pushed.txt && pass "and tells the push script it is a partial refresh" || fail "push mode: $(cat /tmp/gumcp-pushed.txt)"
chg=$(php -r '$a=imagecreatefrompng($argv[1]);$b=imagecreatefrompng($argv[2]);$n=0;
    for($y=0;$y<imagesy($a);$y++)for($x=0;$x<imagesx($a);$x++) if(imagecolorat($a,$x,$y)!==imagecolorat($b,$x,$y) && $y>=40) $n++; echo $n;' \
    /tmp/part-full.png "$APP/user_scripts/epaper/$pid.png")
[ "$chg" = "0" ] && pass "no pixel outside the partial widget changed" || fail "$chg pixels changed outside the partial widget"
case "$meta" in *'"region":[0,0,200,40]'*) pass "the refresh window covers exactly the partial widget" ;; *) fail "region: ${meta:0:200}" ;; esac
out=$(runuser -u "$SSH_USER" -- php "$APP/scripts/epaper-render.php" "$pid" 2>&1)
case "$(cat "$APP/user_scripts/epaper/$pid.json")" in *'"mode":"full"'*'"val":"999"'*) pass "the next full refresh picks up the new value" ;; *) fail "full refresh did not update the value" ;; esac

# epaper-push.py against stand-in Waveshare drivers that record each call:
# proves it picks the right init/refresh calls per panel and turns the window
# for panels that take one. (The real drivers need the hardware.)
mkdir -p /tmp/stub/waveshare_epd
touch /tmp/stub/waveshare_epd/__init__.py
cp "$SRC/scripts/test-stubs/waveshare_epd/"*.py /tmp/stub/waveshare_epd/
cp "$SRC/scripts/examples/epaper-push.py" "$APP/user_scripts/epaper-push.py"
push() {
    rm -f /tmp/epd-calls.txt
    PYTHONPATH=/tmp/stub python3 "$APP/user_scripts/epaper-push.py" "$@" >/dev/null 2>&1
    tr '\n' ';' < /tmp/epd-calls.txt 2>/dev/null
}

c=$(push "$pid" full)
[ "$c" = "init;getbuffer 296 128;display_Base;sleep;" ] && pass "push, full refresh on a 2.9\" V2: init + base image + sleep" || fail "2.9\" full: $c"
c=$(push "$pid" partial)
[ "$c" = "getbuffer 296 128;init;display_Partial;sleep;" ] && pass "push, partial refresh on a 2.9\" V2: init + display_Partial, no flash" || fail "2.9\" partial: $c"

wid7=$(post -d action=epaper_save -d name=P27 -d width=264 -d height=176 -d palette=bw -d driver=epd2in7_V2 \
       --data-urlencode "elements=$PEL" | grep -o '"id":"[a-z0-9]*"' | head -1 | sed 's/.*:"//; s/"//')
post -d action=epaper_render -d id="$wid7" >/dev/null
runuser -u "$SSH_USER" -- php "$APP/scripts/epaper-render.php" "$wid7" >/dev/null 2>&1
sleep 1.2
runuser -u "$SSH_USER" -- php "$APP/scripts/epaper-render.php" "$wid7" --partial >/dev/null 2>&1
c=$(push "$wid7" partial)
# landscape 264x176 image, window x 0..200 y 0..40 -> portrait panel window
[ "$c" = "getbuffer 264 176;init;display_Partial 0 64 40 264;sleep;" ] \
    && pass "push, 2.7\" V2: the window is turned with the image into panel coordinates" \
    || fail "2.7\" partial window: $c"

body=$(post -d action=cron_add -d 'schedule=*/15 * * * *' --data-urlencode "command=php '$APP/scripts/epaper-render.php' $eid >/dev/null 2>&1")
tab=$(runuser -u "$SSH_USER" -- crontab -l 2>/dev/null)
case "$tab" in *"epaper-render.php' $eid"*) pass "the schedule lands in the SSH user's crontab" ;; *) fail "schedule not in crontab: ${body:0:120}" ;; esac

# ── Alerts ────────────────────────────────────────────────────────────────────
echo "Alerts"
body=$(post -d action=alert_test)
sleep 1
case "$body" in *success*) pass "the test alert reports success" ;; *) fail "alert_test: ${body:0:200}" ;; esac
grep -q "working" /tmp/ntfy/received.txt 2>/dev/null \
    && pass "and the ntfy endpoint actually received it" \
    || fail "nothing arrived at the ntfy endpoint"

# The periodic check runs from cron as the SSH user, not the web server.
out=$(runuser -u "$SSH_USER" -- php "$APP/scripts/alert-check.php" 2>&1)
case "$out" in *"Nothing delivered"*|*"Alerts delivered"*) pass "alert-check.php runs as the SSH user: ${out%%$'\n'*}" ;;
               *) fail "alert-check.php as SSH user: ${out:0:200}" ;; esac

echo ""
echo "$PASS passed, $FAIL failed."
[ "$FAIL" -eq 0 ] || { echo "--- server log ---"; tail -30 /tmp/gumcp-server.log; }
exit $([ "$FAIL" -eq 0 ] && echo 0 || echo 1)
