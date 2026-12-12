<?php
declare(strict_types=1);

// Where the TeHyBug sensor database lives.
//
// It used to be modules/tehybug/tehybug.sqlite — inside the web root, so on a
// default Raspberry Pi OS Apache (where .htaccess is ignored) anyone could
// download it, sensor keys included. That file is also tracked in git, so a
// tag update (git reset --hard) reset it to the empty committed copy and wiped
// the sensor history. The live database now sits in command_logs/, which the
// server-level config denies and git ignores. The tracked file stays as an
// unused empty template so `git pull` keeps working on existing installs.
function tehybug_db_path(): string {
    $new = dirname(__DIR__, 2) . '/command_logs/tehybug.sqlite';
    $old = __DIR__ . '/tehybug.sqlite';
    if (!is_file($new) && is_file($old) && filesize($old) > 0 && is_writable(dirname($new))) {
        // One-time migration of an existing install's data.
        @copy($old, $new);
    }
    return is_writable(dirname($new)) || is_file($new) ? $new : $old;
}
