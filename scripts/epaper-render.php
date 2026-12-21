<?php
declare(strict_types=1);

// Re-render an e-paper layout with fresh data and save it — for cron, e.g.:
//   0 * * * *   php /var/www/html/GumCP/scripts/epaper-render.php <layout-id>
//   * * * * *   php /var/www/html/GumCP/scripts/epaper-render.php <layout-id> --partial
// --partial redraws only the widgets marked "partial refresh"; everything else
// keeps what the last full refresh showed. An unchanged frame is not pushed.
// The E-Paper designer's "Schedule" button adds this line for you. When the
// layout names a push script, it runs afterwards with the layout id as its
// argument, so one job both refreshes and pushes the image.
//
// CLI only: this file sits under the web root.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

$root = dirname(__DIR__);
$id = (string)($argv[1] ?? '');
$mode = in_array('--partial', array_slice($argv, 2), true) ? 'partial' : 'full';
if (!preg_match('/^[a-z0-9]{8,16}$/', $id)) {
    fwrite(STDERR, "Usage: php scripts/epaper-render.php <layout-id> [--partial]\n");
    exit(2);
}

define('GUMCP_API_REQUEST', true);                 // no web access gate on the CLI
if (is_readable($root . '/include/config.php')) @require_once($root . '/include/config.php');
require_once($root . '/include/config.defaults.php');
require_once($root . '/include/widgets.php');
require_once($root . '/include/epaper_render.php');

$missing = gumcp_epaper_render_problems();
if ($missing) {
    fwrite(STDERR, 'Missing: ' . implode(', ', $missing) . " — sudo apt-get install php-gd fonts-dejavu-core\n");
    exit(1);
}
$layout = gumcp_epaper_find($id);
if ($layout === null) {
    fwrite(STDERR, "No layout with id $id\n");
    exit(1);
}

// Cron already runs as the SSH user, so widget scripts run locally rather
// than through an SSH login to ourselves.
$run_local = function (string $cmd) {
    $out = [];
    $rc = 0;
    exec($cmd, $out, $rc);
    return ['success' => true, 'output' => implode("\n", $out), 'exit' => $rc];
};
$cache = [];
$result = gumcp_epaper_run($layout, $mode, function ($wid) use ($run_local, &$cache) {
    if (!array_key_exists($wid, $cache)) {
        $w = gumcp_widget_find((string)$wid);
        $cache[$wid] = $w === null ? null : gumcp_widget_collect($w, $run_local);
    }
    return $cache[$wid];
});
if ($result['error'] !== '') {
    fwrite(STDERR, $result['error'] . "\n");
    exit(1);
}
if ($result['mode'] === 'unchanged') {
    echo 'Unchanged: ' . $layout['name'] . " — nothing to push\n";
    exit(0);
}
echo ucfirst($result['mode']) . ' render of ' . $layout['name'] . ' → ' . gumcp_epaper_dir() . '/' . $id . ".*\n";

$push = (string)($layout['push'] ?? '');
if ($push !== '') {
    $script = $root . '/user_scripts/' . $push;
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,60}\.(sh|py)$/', $push) || !is_file($script) || is_link($script)) {
        fwrite(STDERR, "Push script $push not found in user_scripts/\n");
        exit(1);
    }
    $interp = substr($push, -3) === '.py' ? 'python3' : 'bash';
    // The refresh details (full/partial, window, driver) are in <id>.json.
    passthru($interp . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($id) . ' ' . escapeshellarg($result['mode']), $rc);
    exit((int)$rc);
}
