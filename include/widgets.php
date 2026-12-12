<?php
declare(strict_types=1);

// ── Dashboard widgets ─────────────────────────────────────────────────────────
// A widget shows data on the dashboard from one of three sources:
//
//   script — a saved Script Editor script, run over SSH (15 s cap)
//   url    — an http(s) address the Pi fetches itself (5 s cap)
//   file   — a local .json file, typically written by a cron job, for data that
//            is too slow to produce while the dashboard waits
//
// Every source just produces text. JSON in this shape renders as a widget:
//   {"value": "21.4", "unit": "°C", "status": "ok|warn|error",
//    "items": [{"label": "Humidity", "value": "48 %"}]}
// Other JSON is shown as a label/value list of its top-level fields, and an
// optional dot path ("main.temp", "sensors.0.value") picks one value out of a
// third-party API. Anything that is not JSON is shown as plain text, which is
// how the older pinned script tiles behaved.

const GUMCP_WIDGET_MAX       = 12;
const GUMCP_WIDGET_MAX_BYTES = 65536;

/** UTF-8-safe truncation without requiring mbstring (often absent on a Pi). */
function gumcp_wsub(string $s, int $start, int $len): string {
    if (function_exists('mb_substr')) return mb_substr($s, $start, $len, 'UTF-8');
    if (preg_match_all('/./us', $s, $m)) return implode('', array_slice($m[0], $start, $len));
    return substr($s, $start, $len);
}

function gumcp_widgets_file(): string {
    return dirname(__DIR__) . '/user_scripts/.widgets.json';
}

/**
 * All configured widgets. The first call after an upgrade turns the old
 * pinned scripts (.pins.json) into script widgets, so nothing disappears.
 */
function gumcp_widgets(): array {
    $file = gumcp_widgets_file();
    $raw  = @file_get_contents($file);
    if (is_string($raw)) {
        $list = json_decode($raw, true);
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    $pins = json_decode((string)@file_get_contents(dirname($file) . '/.pins.json'), true);
    if (!is_array($pins) || !$pins) return [];
    $list = [];
    foreach ($pins as $name) {
        if (!is_string($name)) continue;
        // The id comes from the script name, not random_bytes: if the migrated
        // list cannot be saved, this conversion reruns on every request, and
        // random ids would never match between listing a widget and loading it.
        $w = gumcp_widget_normalize(['id' => substr(md5('pin:' . $name), 0, 12),
                                     'title' => $name, 'source' => 'script', 'target' => $name]);
        if (is_array($w)) $list[] = $w;
    }
    // Retire the old file only once the new one is safely written.
    if ($list && is_writable(dirname($file)) && gumcp_widgets_save($list)) {
        @unlink(dirname($file) . '/.pins.json');
    }
    return $list;
}

function gumcp_widgets_save(array $list): bool {
    return @file_put_contents(gumcp_widgets_file(),
        json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        LOCK_EX) !== false;
}

function gumcp_widget_find(string $id) {
    foreach (gumcp_widgets() as $w) {
        if (($w['id'] ?? '') === $id) return $w;
    }
    return null;
}

/**
 * Validate a widget from user input. Returns the clean widget array, or an
 * error message string.
 */
function gumcp_widget_normalize(array $in) {
    $source = (string)($in['source'] ?? '');
    $target = trim((string)($in['target'] ?? ''));
    $title  = trim((string)($in['title'] ?? ''));
    $path   = trim((string)($in['path'] ?? ''));
    $unit   = trim((string)($in['unit'] ?? ''));
    $refresh = (int)($in['refresh'] ?? 60);

    if (!in_array($source, ['script', 'url', 'file'], true)) return 'Choose a source: script, url or file';
    if ($target === '') return 'The source is empty';

    if ($source === 'script') {
        $name = basename($target);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,60}\.(sh|py)$/', $name) || $name !== $target) {
            return 'Pick a saved .sh or .py script';
        }
        $p = dirname(__DIR__) . '/user_scripts/' . $name;
        if (!is_file($p) || is_link($p)) return 'Script ' . $name . ' does not exist — save it in the Script Editor first';
    } elseif ($source === 'url') {
        if (strlen($target) > 500 || !preg_match('#^https?://#i', $target)
            || filter_var($target, FILTER_VALIDATE_URL) === false) {
            return 'Enter a full http:// or https:// address';
        }
    } else {
        if ($target[0] !== '/' || substr($target, -5) !== '.json' || strpos($target, '..') !== false) {
            return 'Enter the absolute path of a .json file, e.g. /home/pi/sensor.json';
        }
    }

    if ($path !== '' && !preg_match('/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*$/', $path)) {
        return 'The value path uses dots between keys, e.g. main.temp or sensors.0.value';
    }

    if ($title === '') $title = $source === 'script' ? $target : (parse_url($target, PHP_URL_HOST) ?: basename($target));
    $id = (string)($in['id'] ?? '');
    if (!preg_match('/^[a-z0-9]{8,16}$/', $id)) $id = bin2hex(random_bytes(6));

    return [
        'id'      => $id,
        'title'   => gumcp_wsub($title, 0, 60),
        'source'  => $source,
        'target'  => $target,
        'path'    => $path,
        'unit'    => gumcp_wsub($unit, 0, 12),
        'refresh' => max(10, min(86400, $refresh ?: 60)),
    ];
}

/** Follow a dot path through decoded JSON. Missing keys give null. */
function gumcp_widget_pick($data, string $path) {
    if ($path === '') return $data;
    foreach (explode('.', $path) as $key) {
        if (is_array($data) && array_key_exists($key, $data)) {
            $data = $data[$key];
        } elseif (is_array($data) && ctype_digit($key) && array_key_exists((int)$key, $data)) {
            $data = $data[(int)$key];
        } else {
            return null;
        }
    }
    return $data;
}

function gumcp_widget_scalar($v): string {
    if (is_bool($v)) return $v ? 'yes' : 'no';
    if ($v === null) return '—';
    if (is_array($v)) return gumcp_wsub((string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 120);
    return gumcp_wsub((string)$v, 0, 120);
}

/**
 * Turn raw source output into what the dashboard renders:
 *   ['kind' => 'json', 'value', 'unit', 'status', 'items' => [[label, value]…]]
 *   ['kind' => 'text', 'text']
 */
function gumcp_widget_render(string $raw, string $path): array {
    $trimmed = trim($raw);
    $data = $trimmed === '' ? null : json_decode($trimmed, true);

    if ($data === null && json_last_error() !== JSON_ERROR_NONE || $trimmed === '') {
        if ($path !== '') {
            return ['kind' => 'text', 'text' => 'The output is not JSON, so the value path "' . $path . '" cannot apply.', 'failed' => true];
        }
        return ['kind' => 'text', 'text' => $trimmed === '' ? '(no output)' : gumcp_wsub($trimmed, 0, 4000)];
    }

    $picked = gumcp_widget_pick($data, $path);
    if ($path !== '' && $picked === null) {
        return ['kind' => 'text', 'text' => 'Nothing at "' . $path . '" in the JSON.', 'failed' => true];
    }

    $out = ['kind' => 'json', 'value' => null, 'unit' => '', 'status' => '', 'items' => []];

    if (!is_array($picked)) {
        $out['value'] = gumcp_widget_scalar($picked);
        return $out;
    }

    $is_contract = array_key_exists('value', $picked) || array_key_exists('items', $picked);
    if ($is_contract) {
        if (array_key_exists('value', $picked)) $out['value'] = gumcp_widget_scalar($picked['value']);
        $out['unit'] = isset($picked['unit']) && is_scalar($picked['unit']) ? gumcp_wsub((string)$picked['unit'], 0, 12) : '';
        $status = isset($picked['status']) && is_string($picked['status']) ? strtolower($picked['status']) : '';
        $out['status'] = in_array($status, ['ok', 'warn', 'error'], true) ? $status : '';
        foreach ((array)($picked['items'] ?? []) as $it) {
            if (!is_array($it)) continue;
            $out['items'][] = [gumcp_widget_scalar($it['label'] ?? ''), gumcp_widget_scalar($it['value'] ?? '')];
            if (count($out['items']) >= 12) break;
        }
        return $out;
    }

    // Arbitrary JSON object or list: show its top-level fields.
    foreach ($picked as $k => $v) {
        $out['items'][] = [(string)$k, gumcp_widget_scalar($v)];
        if (count($out['items']) >= 12) break;
    }
    return $out;
}

/**
 * Fetch a URL without following redirects (a redirect could point anywhere,
 * including a non-http scheme) and without reading more than the size cap.
 * Returns [ok, body-or-error].
 */
function gumcp_widget_fetch_url(string $url): array {
    if (function_exists('curl_init')) {
        $body = '';
        $too_big = false;
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        if (defined('CURLOPT_PROTOCOLS')) curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_USERAGENT, 'GumCP-widget');
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$body, &$too_big) {
            $body .= $chunk;
            if (strlen($body) > GUMCP_WIDGET_MAX_BYTES) { $too_big = true; return 0; }
            return strlen($chunk);
        });
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        if (PHP_VERSION_ID < 80000) curl_close($ch);
        if ($too_big) return [false, 'The response is larger than 64 KB'];
        if ($code === 0) return [false, 'Could not reach ' . parse_url($url, PHP_URL_HOST) . ($err !== '' ? ' (' . $err . ')' : '')];
        if ($code >= 300 && $code < 400) return [false, 'The address redirects (HTTP ' . $code . ') — use the final address'];
        if ($code >= 400) return [false, 'HTTP ' . $code];
        return [true, $body];
    }

    $ctx = stream_context_create(['http' => [
        'timeout' => 5, 'follow_location' => 0, 'max_redirects' => 0,
        'ignore_errors' => true, 'user_agent' => 'GumCP-widget',
    ]]);
    $fh = @fopen($url, 'rb', false, $ctx);
    if ($fh === false) return [false, 'Could not reach ' . parse_url($url, PHP_URL_HOST)];
    $body = (string)stream_get_contents($fh, GUMCP_WIDGET_MAX_BYTES + 1);
    $meta = stream_get_meta_data($fh);
    fclose($fh);
    $status = 0;
    foreach ((array)($meta['wrapper_data'] ?? []) as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$h, $m)) $status = (int)$m[1];
    }
    if (strlen($body) > GUMCP_WIDGET_MAX_BYTES) return [false, 'The response is larger than 64 KB'];
    if ($status >= 300) return [false, 'HTTP ' . $status];
    return [true, $body];
}

/**
 * Produce a widget's data now. $run_script is the SSH runner (injected so the
 * rest of this file works without SSH, e.g. in tests).
 * Returns the render array plus 'failed' and 'time'.
 */
function gumcp_widget_collect(array $w, callable $run_script): array {
    $raw = '';
    $failed = false;

    if ($w['source'] === 'script') {
        $path = dirname(__DIR__) . '/user_scripts/' . $w['target'];
        if (!is_file($path) || is_link($path)) {
            $raw = 'Script ' . $w['target'] . ' no longer exists';
            $failed = true;
        } else {
            $interp = substr($w['target'], -3) === '.py' ? 'python3' : 'bash';
            $r = $run_script('timeout 15 ' . $interp . ' ' . escapeshellarg($path) . ' 2>&1');
            $failed = empty($r['success']);
            $raw = $failed ? (string)($r['error'] ?? 'Run failed') : (string)($r['output'] ?? '');
        }
    } elseif ($w['source'] === 'url') {
        list($ok, $raw) = gumcp_widget_fetch_url($w['target']);
        $failed = !$ok;
    } else {
        $p = $w['target'];
        if (!is_file($p) || !is_readable($p)) {
            $raw = 'Cannot read ' . $p . ' (missing, or not readable by the web server)';
            $failed = true;
        } elseif ((int)filesize($p) > GUMCP_WIDGET_MAX_BYTES) {
            $raw = 'The file is larger than 64 KB';
            $failed = true;
        } else {
            $raw = (string)file_get_contents($p);
        }
    }

    if (strlen($raw) > GUMCP_WIDGET_MAX_BYTES) $raw = substr($raw, 0, GUMCP_WIDGET_MAX_BYTES);
    if (!preg_match('//u', $raw)) {
        $raw = function_exists('iconv') ? (string)@iconv('UTF-8', 'UTF-8//IGNORE', $raw) : '(binary output)';
    }

    $render = $failed ? ['kind' => 'text', 'text' => trim($raw) ?: 'Failed'] : gumcp_widget_render($raw, $w['path']);
    // The widget's own unit fills in when the data has none (e.g. a bare number
    // picked out of a weather API).
    if ($render['kind'] === 'json' && ($render['unit'] ?? '') === '' && ($w['unit'] ?? '') !== '') {
        $render['unit'] = (string)$w['unit'];
    }
    $render['failed'] = $failed || !empty($render['failed']);
    $render['time']   = time();
    return $render;
}
