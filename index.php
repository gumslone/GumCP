<?php
declare(strict_types=1);

$active_page = 'index';
require_once('./include/init.php');
require_once('./include/dashboard.php');


// ── Data collection ───────────────────────────────────────────────────────────

function get_system_info(): array {
    return [
        'hostname'     => gethostname() ?: 'Unknown',
        'os'           => function_exists('php_uname') ? php_uname('s') . ' ' . php_uname('r') : 'Unknown',
        'kernel'       => function_exists('php_uname') ? php_uname('v') : 'Unknown',
        'uptime'       => get_uptime(),
        'load_average' => get_load_average(),
        'cpu_usage'    => get_cpu_usage(),
        'cpu_temp'     => get_cpu_temp(),
        'cpu_info'     => get_cpu_info(),
        'processes'    => get_process_count(),
        'date'         => date('Y-m-d H:i:s'),
        'memory'       => get_memory_info(),
        'disk'         => get_disk_info(),
        'top'          => (string)(@shell_exec('ps aux | sort -rk 4,4 | head -n 11') ?: ''),
        'users'        => (string)(@shell_exec('who') ?: ''),
        'disks'        => (string)(@shell_exec('df -h') ?: ''),
        'usb'          => (string)(@shell_exec('lsusb 2>/dev/null') ?: ''),
        'blk'          => (string)(@shell_exec('lsblk 2>/dev/null') ?: ''),
    ];
}

// Uptime, CPU usage, temperature and meminfo readers are shared with ajax.php —
// see include/dashboard.php (read_uptime, read_cpu_usage, read_cpu_temp,
// read_meminfo). Using the same snapshot-based CPU reader here also means the
// initial page render shows a real value instead of a 100 ms guess.

function get_uptime(): string {
    return read_uptime();
}

function get_load_average(): array {
    $load = function_exists('sys_getloadavg') ? (sys_getloadavg() ?: [0, 0, 0]) : [0, 0, 0];
    return [round($load[0], 2), round($load[1], 2), round($load[2], 2)];
}

function get_cpu_usage(): int {
    return read_cpu_usage();
}

function get_cpu_temp(): float {
    return read_cpu_temp();
}

function get_cpu_info(): string {
    $raw = @file_get_contents('/proc/cpuinfo');
    if ($raw === false) return 'Unknown';
    if (preg_match('/model name\s+:\s+(.+)/i', $raw, $m)) return trim($m[1]);
    if (preg_match('/Hardware\s+:\s+(.+)/i',    $raw, $m)) return trim($m[1]);
    return 'Unknown';
}

function get_process_count(): int {
    $out = @shell_exec('ps ax | wc -l');
    return $out ? max(0, (int)trim($out) - 1) : 0;
}

function get_memory_info(): array {
    $m    = read_meminfo();
    $used = $m['total'] - $m['available'];
    return [
        'total'   => $m['total'],
        'used'    => $used,
        'free'    => $m['available'],
        'percent' => $m['total'] > 0 ? (int)round($used / $m['total'] * 100) : 0,
        'buffers' => $m['buffers'],
        'cached'  => $m['cached'],
    ];
}

function get_disk_info(): array {
    $def  = ['total' => 0.0, 'used' => 0.0, 'free' => 0.0, 'percent' => 0];
    $tot  = @disk_total_space('/');
    $free = @disk_free_space('/');
    if ($tot === false || $free === false || $tot == 0) return $def;
    $used = $tot - $free;
    return [
        'total'   => round($tot  / (1024 ** 3), 2),
        'used'    => round($used / (1024 ** 3), 2),
        'free'    => round($free / (1024 ** 3), 2),
        'percent' => (int)round($used / $tot * 100),
    ];
}

function fmt_kb(int $kb): string {
    return gumcp_fmt_bytes((float)($kb * 1024));
}

function bar_color(int $pct): string {
    return $pct >= 90 ? 'danger' : ($pct >= 70 ? 'warning' : 'success');
}

// ── Render prep ───────────────────────────────────────────────────────────────

$sys  = get_system_info();
$mem  = $sys['memory'];
$disk = $sys['disk'];

$cpu_color  = bar_color($sys['cpu_usage']);
$mem_color  = bar_color($mem['percent']);
$disk_color = bar_color($disk['percent']);
$temp_color = $sys['cpu_temp'] >= 80 ? 'danger' : ($sys['cpu_temp'] >= 70 ? 'warning' : 'success');

// Extra dashboard data
$swap       = gumcp_swap_info();
$swap_color = bar_color($swap['percent']);
$network    = gumcp_network_info();
$throttled  = gumcp_throttled_info();
$services   = gumcp_service_status(
    is_array($gumcp_dashboard_services ?? null) ? $gumcp_dashboard_services : []
);

// Map a systemd state to a Bootstrap label class.
function service_label_class(string $state): string {
    switch ($state) {
        case 'active':   return 'label-success';
        case 'inactive': return 'label-default';
        case 'failed':   return 'label-danger';
        default:         return 'label-warning';
    }
}

// Format Wi-Fi signal (dBm) to a short quality word.
function signal_quality($dbm): string {
    if ($dbm === null) return '';
    if ($dbm >= -50) return 'excellent';
    if ($dbm >= -60) return 'good';
    if ($dbm >= -70) return 'fair';
    return 'weak';
}


$page_title = 'System Dashboard';
$show_menu_reorder = true;
require_once('./include/header.php');
?>

<style>
        body { background-color: #f5f5f5; }
        .stat-box { text-align:center; padding:20px; background:#fff; border-radius:4px;
                    box-shadow:0 2px 4px rgba(0,0,0,.1); margin-bottom:20px; }
        .stat-box h3 { margin:10px 0 6px; font-size:36px; font-weight:bold; }
        .stat-box p  { margin:0; color:#777; }
        .progress { height:30px; margin-bottom:10px; }
        .progress-bar { line-height:30px; font-size:14px; }
        pre { background:#f8f8f8; border:1px solid #ddd; border-radius:4px;
              padding:10px; font-size:12px; max-height:400px; overflow-y:auto; }
        .info-table { margin-bottom:0; }
        .info-table td { padding:8px; border-top:1px solid #ddd; }
        .info-table td:first-child { font-weight:bold; width:30%; }
    </style>
    <div class="row">
        <div class="col-md-12">
            <h1 class="page-header">
                <i class="fa fa-dashboard"></i> <?php echo htmlspecialchars(t('dash.title', 'System Dashboard'), ENT_QUOTES, 'UTF-8'); ?>
                <small><?php echo htmlspecialchars($sys['hostname'], ENT_QUOTES, 'UTF-8'); ?></small>
            </h1>
        </div>
    </div>

    <!-- Quick stat boxes -->
    <div class="row">
        <div class="col-md-3 col-sm-6">
            <div class="stat-box">
                <i class="fa fa-tachometer fa-3x text-primary"></i>
                <h3 id="stat-cpu" class="text-<?php echo $cpu_color; ?>"><?php echo $sys['cpu_usage']; ?>%</h3>
                <p><?php echo htmlspecialchars(t('dash.cpu', 'CPU Usage'), ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="stat-box">
                <i class="fa fa-server fa-3x text-info"></i>
                <h3 id="stat-mem" class="text-<?php echo $mem_color; ?>"><?php echo $mem['percent']; ?>%</h3>
                <p><?php echo htmlspecialchars(t('dash.memory', 'Memory Usage'), ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="stat-box">
                <i class="fa fa-hdd-o fa-3x text-warning"></i>
                <h3 id="stat-disk" class="text-<?php echo $disk_color; ?>"><?php echo $disk['percent']; ?>%</h3>
                <p><?php echo htmlspecialchars(t('dash.disk', 'Disk Usage'), ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
        </div>
        <div class="col-md-3 col-sm-6">
            <div class="stat-box">
                <i class="fa fa-thermometer-half fa-3x text-danger"></i>
                <h3 id="stat-temp" class="text-<?php echo $temp_color; ?>"><?php echo $sys['cpu_temp']; ?>&deg;C</h3>
                <p><?php echo htmlspecialchars(t('dash.temp', 'CPU Temperature'), ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
        </div>
    </div>

    <!-- Service badges + power/throttle status -->
    <div class="row">
        <div class="col-md-6">
            <div class="panel panel-default">
                <div class="panel-heading"><i class="fa fa-heartbeat"></i> <?php echo htmlspecialchars(t('dash.service_status', 'Service Status'), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="panel-body" id="service-badges">
                    <?php if (empty($services)): ?>
                        <span class="text-muted"><?php echo htmlspecialchars(t('dash.services_none', 'No services configured.'), ENT_QUOTES, 'UTF-8'); ?>
                            Set <code>$gumcp_dashboard_services</code> in <code>config.php</code>.</span>
                    <?php else: foreach ($services as $svc): ?>
                        <span class="label <?php echo service_label_class($svc['state']); ?>"
                              style="display:inline-block; margin:3px; padding:6px 10px; font-size:13px"
                              title="<?php echo htmlspecialchars($svc['state'], ENT_QUOTES, 'UTF-8'); ?>">
                            <i class="fa fa-circle"></i>
                            <?php echo htmlspecialchars($svc['name'], ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                    <?php endforeach; endif; ?>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="panel panel-default">
                <div class="panel-heading"><i class="fa fa-bolt"></i> <?php echo htmlspecialchars(t('dash.power', 'Power & Throttling'), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="panel-body" id="throttle-status">
                    <?php if (!$throttled['available']): ?>
                        <span class="text-muted">
                            <i class="fa fa-question-circle"></i>
                            <?php echo htmlspecialchars($throttled['reason'] ?? t('dash.power_na', 'Not available'), ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                    <?php elseif ($throttled['healthy']): ?>
                        <span class="text-success">
                            <i class="fa fa-check-circle"></i> <?php echo htmlspecialchars(t('dash.healthy', 'Healthy — no under-voltage or throttling.'), ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                    <?php else: ?>
                        <?php foreach ($throttled['messages'] as $msg): ?>
                            <div class="text-danger">
                                <i class="fa fa-exclamation-triangle"></i>
                                <?php echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Dashboard widgets (filled by gumcp.js) -->
    <div class="row" id="widget-row"></div>
    <p style="margin:-6px 0 18px">
        <button type="button" class="btn btn-xs btn-default" onclick="widgetEdit(null)">
            <i class="fa fa-plus"></i> <?php echo htmlspecialchars(t('widget.add', 'Add widget'), ENT_QUOTES, 'UTF-8'); ?>
        </button>
        <small class="text-muted" style="margin-left:6px">
            <?php echo htmlspecialchars(t('widget.hint', 'Show data from a script, a JSON URL or a JSON file.'), ENT_QUOTES, 'UTF-8'); ?>
        </small>
    </p>

    <div class="modal fade" id="widget-modal" tabindex="-1" role="dialog">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                    <h4 class="modal-title"><i class="fa fa-th-large"></i> <span id="widget-modal-title">Widget</span></h4>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="widget-id">
                    <div class="form-group">
                        <label for="widget-title">Title</label>
                        <input type="text" class="form-control" id="widget-title" maxlength="60" placeholder="Garden sensor">
                    </div>
                    <div class="form-group">
                        <label for="widget-source">Source</label>
                        <select class="form-control" id="widget-source" onchange="widgetSourceChanged()">
                            <option value="script">Script from the Script Editor</option>
                            <option value="url">JSON from a URL</option>
                            <option value="file">JSON file on this Pi</option>
                        </select>
                    </div>
                    <div class="form-group" id="widget-target-script-group">
                        <label for="widget-target-script">Script</label>
                        <select class="form-control" id="widget-target-script"></select>
                        <small class="help-block">Runs over SSH (15 s limit). Print JSON like
                            <code>{"value": "21.4", "unit": "°C", "status": "ok"}</code> — or any text.</small>
                    </div>
                    <div class="form-group" id="widget-target-text-group" style="display:none">
                        <label for="widget-target-text" id="widget-target-label">Address</label>
                        <input type="text" class="form-control" id="widget-target-text" maxlength="500">
                        <small class="help-block" id="widget-target-help"></small>
                    </div>
                    <div class="row">
                        <div class="col-sm-5 form-group">
                            <label for="widget-path">Value path <small class="text-muted">(optional)</small></label>
                            <input type="text" class="form-control" id="widget-path" placeholder="main.temp" maxlength="100">
                        </div>
                        <div class="col-sm-3 form-group">
                            <label for="widget-unit">Unit</label>
                            <input type="text" class="form-control" id="widget-unit" placeholder="°C" maxlength="12">
                        </div>
                        <div class="col-sm-4 form-group">
                            <label for="widget-refresh">Refresh</label>
                            <select class="form-control" id="widget-refresh">
                                <option value="30">30 s</option>
                                <option value="60" selected>1 min</option>
                                <option value="300">5 min</option>
                                <option value="900">15 min</option>
                                <option value="3600">1 hour</option>
                            </select>
                        </div>
                    </div>
                    <small class="help-block" style="margin-top:-8px">The value path picks one value out of
                        JSON that is not in GumCP's format, using dots: <code>main.temp</code>,
                        <code>sensors.0.value</code>.</small>
                    <div id="widget-preview" style="display:none; margin-top:12px"></div>
                    <p class="text-danger" id="widget-error" style="display:none; margin:10px 0 0"></p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-danger pull-left" id="widget-delete-btn" onclick="widgetDelete()">
                        <i class="fa fa-trash"></i> Remove
                    </button>
                    <button type="button" class="btn btn-default" id="widget-test-btn" onclick="widgetTest()">
                        <i class="fa fa-flask"></i> Test
                    </button>
                    <button type="button" class="btn btn-primary" id="widget-save-btn" onclick="widgetSave()">
                        <i class="fa fa-save"></i> Save
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- System info + resource bars -->
    <div class="row">
        <div class="col-md-6">
            <div class="panel panel-primary">
                <div class="panel-heading"><i class="fa fa-info-circle"></i> <?php echo htmlspecialchars(t('dash.sysinfo', 'System Information'), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="panel-body">
                    <table class="table info-table">
                        <tbody>
                            <tr><td><?php echo htmlspecialchars(t('dash.hostname', 'Hostname'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($sys['hostname'],  ENT_QUOTES, 'UTF-8'); ?></td></tr>
                            <tr><td><?php echo htmlspecialchars(t('dash.os', 'Operating System'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($sys['os'],        ENT_QUOTES, 'UTF-8'); ?></td></tr>
                            <tr><td><?php echo htmlspecialchars(t('dash.kernel', 'Kernel'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($sys['kernel'],    ENT_QUOTES, 'UTF-8'); ?></td></tr>
                            <tr><td><?php echo htmlspecialchars(t('dash.cpu_label', 'CPU'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($sys['cpu_info'],  ENT_QUOTES, 'UTF-8'); ?></td></tr>
                            <tr><td><?php echo htmlspecialchars(t('dash.uptime', 'Uptime'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td id="info-uptime"><?php echo htmlspecialchars($sys['uptime'], ENT_QUOTES, 'UTF-8'); ?></td></tr>
                            <tr><td><?php echo htmlspecialchars(t('dash.datetime', 'Date / Time'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td id="info-date"><?php echo htmlspecialchars($sys['date'],   ENT_QUOTES, 'UTF-8'); ?></td></tr>
                            <tr><td><?php echo htmlspecialchars(t('dash.processes', 'Processes'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td id="info-processes"><?php echo (int)$sys['processes']; ?></td></tr>
                            <tr><td><?php echo htmlspecialchars(t('dash.load', 'Load Average'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td id="info-load"><?php echo implode(', ', $sys['load_average']); ?></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="panel panel-success">
                <div class="panel-heading"><i class="fa fa-area-chart"></i> <?php echo htmlspecialchars(t('dash.resource', 'Resource Usage'), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="panel-body">

                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('dash.cpu', 'CPU Usage'), ENT_QUOTES, 'UTF-8'); ?></label>
                        <div class="progress">
                            <div id="bar-cpu" class="progress-bar progress-bar-<?php echo $cpu_color; ?>"
                                 role="progressbar"
                                 aria-valuenow="<?php echo $sys['cpu_usage']; ?>"
                                 aria-valuemin="0" aria-valuemax="100"
                                 style="width:<?php echo $sys['cpu_usage']; ?>%">
                                <?php echo $sys['cpu_usage']; ?>%
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('dash.memory', 'Memory Usage'), ENT_QUOTES, 'UTF-8'); ?></label>
                        <div class="progress">
                            <div id="bar-mem" class="progress-bar progress-bar-<?php echo $mem_color; ?>"
                                 role="progressbar"
                                 aria-valuenow="<?php echo $mem['percent']; ?>"
                                 aria-valuemin="0" aria-valuemax="100"
                                 style="width:<?php echo $mem['percent']; ?>%">
                                <?php echo $mem['percent']; ?>%
                                (<?php echo fmt_kb($mem['used']); ?> / <?php echo fmt_kb($mem['total']); ?>)
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('dash.swap', 'Swap Usage'), ENT_QUOTES, 'UTF-8'); ?></label>
                        <div class="progress">
                            <div id="bar-swap" class="progress-bar progress-bar-<?php echo $swap_color; ?>"
                                 role="progressbar"
                                 aria-valuenow="<?php echo $swap['percent']; ?>"
                                 aria-valuemin="0" aria-valuemax="100"
                                 style="width:<?php echo $swap['percent']; ?>%">
                                <?php if ($swap['total'] > 0): ?>
                                    <?php echo $swap['percent']; ?>%
                                    (<?php echo fmt_kb($swap['used']); ?> / <?php echo fmt_kb($swap['total']); ?>)
                                <?php else: ?>
                                    <?php echo htmlspecialchars(t('dash.no_swap', 'No swap'), ENT_QUOTES, 'UTF-8'); ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('dash.disk', 'Disk Usage'), ENT_QUOTES, 'UTF-8'); ?></label>
                        <div class="progress">
                            <div id="bar-disk" class="progress-bar progress-bar-<?php echo $disk_color; ?>"
                                 role="progressbar"
                                 aria-valuenow="<?php echo $disk['percent']; ?>"
                                 aria-valuemin="0" aria-valuemax="100"
                                 style="width:<?php echo $disk['percent']; ?>%">
                                <?php echo $disk['percent']; ?>%
                                (<?php echo $disk['used']; ?> GB / <?php echo $disk['total']; ?> GB)
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label><?php echo htmlspecialchars(t('dash.temp', 'CPU Temperature'), ENT_QUOTES, 'UTF-8'); ?></label>
                        <div class="progress">
                            <div id="bar-temp" class="progress-bar progress-bar-<?php echo $temp_color; ?>"
                                 role="progressbar"
                                 aria-valuenow="<?php echo $sys['cpu_temp']; ?>"
                                 aria-valuemin="0" aria-valuemax="100"
                                 style="width:<?php echo min($sys['cpu_temp'], 100); ?>%">
                                <?php echo $sys['cpu_temp']; ?>&deg;C
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <!-- Memory breakdown -->
    <div class="row">
        <div class="col-md-12">
            <div class="panel panel-info">
                <div class="panel-heading"><i class="fa fa-server"></i> <?php echo htmlspecialchars(t('dash.mem_details', 'Memory Details'), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="panel-body">
                    <div class="row">
                        <div class="col-md-3 col-sm-6 text-center">
                            <h4><?php echo htmlspecialchars(t('dash.total', 'Total'), ENT_QUOTES, 'UTF-8'); ?></h4>
                            <p class="text-muted" id="mem-total"><?php echo fmt_kb($mem['total']); ?></p>
                        </div>
                        <div class="col-md-3 col-sm-6 text-center">
                            <h4><?php echo htmlspecialchars(t('dash.used', 'Used'), ENT_QUOTES, 'UTF-8'); ?></h4>
                            <p class="text-<?php echo $mem_color; ?>" id="mem-used"><?php echo fmt_kb($mem['used']); ?></p>
                        </div>
                        <div class="col-md-3 col-sm-6 text-center">
                            <h4><?php echo htmlspecialchars(t('dash.buffers', 'Buffers'), ENT_QUOTES, 'UTF-8'); ?></h4>
                            <p class="text-muted" id="mem-buffers"><?php echo fmt_kb($mem['buffers']); ?></p>
                        </div>
                        <div class="col-md-3 col-sm-6 text-center">
                            <h4><?php echo htmlspecialchars(t('dash.cached', 'Cached'), ENT_QUOTES, 'UTF-8'); ?></h4>
                            <p class="text-muted" id="mem-cached"><?php echo fmt_kb($mem['cached']); ?></p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Network -->
    <div class="row">
        <div class="col-md-12">
            <div class="panel panel-info">
                <div class="panel-heading"><i class="fa fa-sitemap"></i> <?php echo htmlspecialchars(t('dash.network', 'Network'), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="panel-body" style="padding:0">
                    <table class="table table-condensed" style="margin-bottom:0" id="network-table">
                        <thead>
                            <tr>
                                <th style="padding-left:15px"><?php echo htmlspecialchars(t('net.interface', 'Interface'), ENT_QUOTES, 'UTF-8'); ?></th>
                                <th><?php echo htmlspecialchars(t('net.ipv4', 'IPv4'), ENT_QUOTES, 'UTF-8'); ?></th>
                                <th><?php echo htmlspecialchars(t('net.state', 'State'), ENT_QUOTES, 'UTF-8'); ?></th>
                                <th><?php echo htmlspecialchars(t('net.signal', 'Signal'), ENT_QUOTES, 'UTF-8'); ?></th>
                                <th class="text-right"><?php echo htmlspecialchars(t('net.received', 'Received'), ENT_QUOTES, 'UTF-8'); ?></th>
                                <th class="text-right" style="padding-right:15px"><?php echo htmlspecialchars(t('net.transmitted', 'Transmitted'), ENT_QUOTES, 'UTF-8'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($network)): ?>
                                <tr><td colspan="6" class="text-muted" style="padding-left:15px"><?php echo htmlspecialchars(t('net.none', 'No network interfaces found.'), ENT_QUOTES, 'UTF-8'); ?></td></tr>
                            <?php else: foreach ($network as $n):
                                $up = $n['state'] === 'up';
                                $sig = $n['signal'] !== null
                                    ? $n['signal'] . ' dBm (' . signal_quality($n['signal']) . ')'
                                    : ($n['wireless'] ? '—' : '');
                            ?>
                                <tr>
                                    <td style="padding-left:15px">
                                        <i class="fa <?php echo $n['wireless'] ? 'fa-wifi' : 'fa-exchange'; ?> text-muted"></i>
                                        <strong><?php echo htmlspecialchars($n['iface'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                    </td>
                                    <td><?php echo $n['ip'] !== '' ? htmlspecialchars($n['ip'], ENT_QUOTES, 'UTF-8') : '<span class="text-muted">—</span>'; ?></td>
                                    <td>
                                        <span class="label <?php echo $up ? 'label-success' : 'label-default'; ?>">
                                            <?php echo htmlspecialchars($n['state'], ENT_QUOTES, 'UTF-8'); ?>
                                        </span>
                                    </td>
                                    <td><?php echo htmlspecialchars($sig, ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td class="text-right"><?php echo gumcp_fmt_bytes((float)$n['rx']); ?></td>
                                    <td class="text-right" style="padding-right:15px"><?php echo gumcp_fmt_bytes((float)$n['tx']); ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Disk list -->
    <div class="row">
        <div class="col-md-12">
            <div class="panel panel-warning">
                <div class="panel-heading"><i class="fa fa-hdd-o"></i> <?php echo htmlspecialchars(t('dash.disk_info', 'Disk Information'), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="panel-body">
                    <pre id="info-disks"><?php echo htmlspecialchars($sys['disks'], ENT_QUOTES, 'UTF-8'); ?></pre>
                </div>
            </div>
        </div>
    </div>

    <!-- Connected USB devices -->
    <div class="row">
        <div class="col-md-12">
            <div class="panel panel-default">
                <div class="panel-heading"><i class="fa fa-usb"></i> <?php echo htmlspecialchars(t('dash.usb', 'Connected USB Devices'), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="panel-body">
                    <?php if (trim($sys['usb']) === ''): ?>
                        <pre id="info-usb" class="text-muted">No USB devices listed (<code>lsusb</code> not installed? <code>sudo apt-get install usbutils</code>)</pre>
                    <?php else: ?>
                        <pre id="info-usb"><?php echo htmlspecialchars($sys['usb'], ENT_QUOTES, 'UTF-8'); ?></pre>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Block devices -->
    <div class="row">
        <div class="col-md-12">
            <div class="panel panel-default">
                <div class="panel-heading"><i class="fa fa-hdd-o"></i> <?php echo htmlspecialchars(t('dash.block', 'Block Devices'), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="panel-body">
                    <?php if (trim($sys['blk']) === ''): ?>
                        <pre id="info-blk" class="text-muted">No block devices listed (<code>lsblk</code> not available?)</pre>
                    <?php else: ?>
                        <pre id="info-blk"><?php echo htmlspecialchars($sys['blk'], ENT_QUOTES, 'UTF-8'); ?></pre>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Top processes -->
    <div class="row">
        <div class="col-md-12">
            <div class="panel panel-default">
                <div class="panel-heading"><i class="fa fa-tasks"></i> <?php echo htmlspecialchars(t('dash.top', 'Top Processes (by Memory)'), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="panel-body">
                    <pre id="info-top"><?php echo htmlspecialchars($sys['top'], ENT_QUOTES, 'UTF-8'); ?></pre>
                </div>
            </div>
        </div>
    </div>

    <!-- Active users -->
    <div class="row">
        <div class="col-md-12">
            <div class="panel panel-default">
                <div class="panel-heading"><i class="fa fa-users"></i> <?php echo htmlspecialchars(t('dash.users', 'Active Users'), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="panel-body">
                    <pre id="info-users"><?php echo htmlspecialchars($sys['users'], ENT_QUOTES, 'UTF-8'); ?></pre>
                </div>
            </div>
        </div>
    </div>

</div><!-- /.container -->

<script>
var CSRF_TOKEN = <?php echo json_encode($_SESSION['csrf_token']); ?>;
var GUMCP_I18N = {
    healthy:  <?php echo json_encode(t('dash.healthy', 'Healthy — no under-voltage or throttling.')); ?>,
    power_na: <?php echo json_encode(t('dash.power_na', 'Not available')); ?>,
    no_swap:  <?php echo json_encode(t('dash.no_swap', 'No swap')); ?>
};
</script>

<?php
// Build ordered active-module list for the reorder modal
$menu_order_file = __DIR__ . '/include/menu_order.json';
$saved_menu_order = [];
if (is_readable($menu_order_file)) {
    $decoded = json_decode(file_get_contents($menu_order_file), true);
    if (is_array($decoded)) $saved_menu_order = $decoded;
}
$modal_modules = [];
if (!empty($saved_menu_order)) {
    foreach ($saved_menu_order as $k) {
        if (isset($gumcp_modules[$k]) && ($gumcp_modules[$k]['module_active'] ?? 0) == 1
            && empty($gumcp_modules[$k]['module_no_nav'])
            && empty($gumcp_modules[$k]['module_group'])) {
            $modal_modules[$k] = $gumcp_modules[$k];
        }
    }
}
foreach ($gumcp_modules as $k => $m) {
    if (($m['module_active'] ?? 0) == 1 && !isset($modal_modules[$k])
        && empty($m['module_no_nav']) && empty($m['module_group'])) {
        $modal_modules[$k] = $m;
    }
}
?>

<!-- Menu Reorder Modal -->
<div class="modal fade" id="menu-reorder-modal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-sm" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                <h4 class="modal-title"><i class="fa fa-bars"></i> Reorder Menu</h4>
            </div>
            <div class="modal-body">
                <p class="text-muted" style="font-size:12px; margin-bottom:8px">
                    Drag items to reorder. Dashboard is always first.
                </p>
                <ul id="menu-sortable-list">
                    <li class="menu-item-fixed">
                        <i class="fa fa-home fa-fw"></i> Dashboard
                    </li>
                    <?php foreach ($modal_modules as $key => $mod): ?>
                    <li data-key="<?php echo htmlspecialchars($key, ENT_QUOTES, 'UTF-8'); ?>"
                        draggable="true">
                        <i class="fa fa-bars fa-fw text-muted"></i>
                        <?php echo htmlspecialchars($mod['module_title'] ?? $key, ENT_QUOTES, 'UTF-8'); ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="menu-reorder-save-btn"
                        onclick="saveMenuOrder()">
                    <i class="fa fa-save"></i> Save
                </button>
            </div>
        </div>
    </div>
</div>

<?php require_once('./include/footer.php'); ?>
