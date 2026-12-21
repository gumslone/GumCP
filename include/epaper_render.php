<?php
declare(strict_types=1);

// ── E-paper rendering on the Pi ───────────────────────────────────────────────
// The same drawing rules as static/js/epaper.js, in PHP with GD, so a layout
// can be re-rendered with fresh data from cron — no browser involved. Keep the
// two in step: palette weights, text placement, dithering and the BMP bit order
// must match, or the panel shows something other than the editor did.
//
// Needs php-gd and the DejaVu fonts (Debian: php-gd fonts-dejavu-core). The
// editor loads the same font files (epaper-font.php), so text measures and
// wraps identically in both.

require_once(__DIR__ . '/epaper.php');

function gumcp_epaper_palette(string $name): array {
    $p = [
        'bw'  => [[0, 0, 0, 'black'], [255, 255, 255, 'white']],
        'bwr' => [[0, 0, 0, 'black'], [255, 255, 255, 'white'], [255, 0, 0, 'red']],
        'bwy' => [[0, 0, 0, 'black'], [255, 255, 255, 'white'], [255, 255, 0, 'yellow']],
        '7c'  => [[0, 0, 0, 'black'], [255, 255, 255, 'white'], [0, 255, 0, 'green'], [0, 0, 255, 'blue'],
                  [255, 0, 0, 'red'], [255, 255, 0, 'yellow'], [255, 128, 0, 'orange']],
    ];
    return $p[$name] ?? $p['bw'];
}

/** Font files for each family and weight. DejaVu first: the editor uses it too. */
function gumcp_epaper_font_file(string $family, bool $bold): string {
    $dirs = ['/usr/share/fonts/truetype/dejavu'];
    $names = [
        'sans'  => $bold ? 'DejaVuSans-Bold.ttf'     : 'DejaVuSans.ttf',
        'serif' => $bold ? 'DejaVuSerif-Bold.ttf'    : 'DejaVuSerif.ttf',
        'mono'  => $bold ? 'DejaVuSansMono-Bold.ttf' : 'DejaVuSansMono.ttf',
    ];
    $name = $names[$family] ?? $names['sans'];
    foreach ($dirs as $d) {
        if (is_file($d . '/' . $name)) return $d . '/' . $name;
    }
    // Development machines without DejaVu (macOS): close enough for testing.
    $mac = '/System/Library/Fonts/Supplemental/';
    $alt = [
        'sans'  => $bold ? 'Arial Bold.ttf' : 'Arial.ttf',
        'serif' => $bold ? 'Times New Roman Bold.ttf' : 'Times New Roman.ttf',
        'mono'  => $bold ? 'Courier New Bold.ttf' : 'Courier New.ttf',
    ];
    $f = $mac . ($alt[$family] ?? $alt['sans']);
    return is_file($f) ? $f : '';
}

/** What is missing for server-side rendering, or [] when it works. */
function gumcp_epaper_render_problems(): array {
    $p = [];
    if (!function_exists('imagettftext') || !function_exists('imagecreatetruecolor')) $p[] = 'php-gd (with FreeType)';
    if (gumcp_epaper_font_file('sans', false) === '') $p[] = 'fonts-dejavu-core';
    return $p;
}

function gumcp_epaper_nearest(int $r, int $g, int $b, array $pal): int {
    $best = 0; $bestD = INF;
    foreach ($pal as $i => $c) {
        $dr = $r - $c[0]; $dg = $g - $c[1]; $db = $b - $c[2];
        $d = $dr * $dr * 0.30 + $dg * $dg * 0.59 + $db * $db * 0.11;
        if ($d < $bestD) { $bestD = $d; $best = $i; }
    }
    return $best;
}

/** Map every pixel of a truecolor image to the palette (alpha → white). */
function gumcp_epaper_quantize($im, array $pal) {
    $w = imagesx($im); $h = imagesy($im);
    $cache = [];
    $cols = [];
    foreach ($pal as $i => $c) $cols[$i] = imagecolorallocate($im, $c[0], $c[1], $c[2]);
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $rgba = imagecolorat($im, $x, $y);
            if (!isset($cache[$rgba])) {
                $a = 1 - (($rgba >> 24) & 0x7F) / 127;
                $r = (int)round((($rgba >> 16) & 0xFF) * $a + 255 * (1 - $a));
                $g = (int)round((($rgba >> 8) & 0xFF) * $a + 255 * (1 - $a));
                $b = (int)round(($rgba & 0xFF) * $a + 255 * (1 - $a));
                $cache[$rgba] = $cols[gumcp_epaper_nearest($r, $g, $b, $pal)];
            }
            imagesetpixel($im, $x, $y, $cache[$rgba]);
        }
    }
}

/** Floyd–Steinberg dithering of a truecolor image to the palette. */
function gumcp_epaper_dither($im, array $pal) {
    $w = imagesx($im); $h = imagesy($im);
    $buf = [];
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $rgba = imagecolorat($im, $x, $y);
            $a = 1 - (($rgba >> 24) & 0x7F) / 127;
            $i = ($y * $w + $x) * 3;
            $buf[$i]     = (($rgba >> 16) & 0xFF) * $a + 255 * (1 - $a);
            $buf[$i + 1] = (($rgba >> 8) & 0xFF) * $a + 255 * (1 - $a);
            $buf[$i + 2] = ($rgba & 0xFF) * $a + 255 * (1 - $a);
        }
    }
    $cols = [];
    foreach ($pal as $k => $c) $cols[$k] = imagecolorallocate($im, $c[0], $c[1], $c[2]);
    $spread = function ($px, $py, $er, $eg, $eb, $f) use (&$buf, $w, $h) {
        if ($px < 0 || $px >= $w || $py >= $h) return;
        $j = ($py * $w + $px) * 3;
        $buf[$j] += $er * $f; $buf[$j + 1] += $eg * $f; $buf[$j + 2] += $eb * $f;
    };
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $k = ($y * $w + $x) * 3;
            $r = $buf[$k]; $g = $buf[$k + 1]; $b = $buf[$k + 2];
            $n = gumcp_epaper_nearest((int)round($r), (int)round($g), (int)round($b), $pal);
            $c = $pal[$n];
            imagesetpixel($im, $x, $y, $cols[$n]);
            $er = $r - $c[0]; $eg = $g - $c[1]; $eb = $b - $c[2];
            $spread($x + 1, $y,     $er, $eg, $eb, 7 / 16);
            $spread($x - 1, $y + 1, $er, $eg, $eb, 3 / 16);
            $spread($x,     $y + 1, $er, $eg, $eb, 5 / 16);
            $spread($x + 1, $y + 1, $er, $eg, $eb, 1 / 16);
        }
    }
}

/** 1-bit BMP, identical in layout to bmp1() in static/js/epaper.js. */
function gumcp_epaper_bmp1($im, callable $is_white): string {
    $w = imagesx($im); $h = imagesy($im);
    $row_bytes = (int)(ceil($w / 32) * 4);
    $size = 62 + $row_bytes * $h;
    $head = 'BM' . pack('V', $size) . pack('v', 0) . pack('v', 0) . pack('V', 62)
          . pack('V', 40) . pack('V', $w) . pack('V', $h) . pack('v', 1) . pack('v', 1)
          . pack('V', 0) . pack('V', $row_bytes * $h) . pack('V', 2835) . pack('V', 2835)
          . pack('V', 2) . pack('V', 0)
          . "\x00\x00\x00\x00" . "\xFF\xFF\xFF\x00";
    $pixels = '';
    for ($y = $h - 1; $y >= 0; $y--) {
        $row = array_fill(0, $row_bytes, 0);
        for ($x = 0; $x < $w; $x++) {
            $rgb = imagecolorat($im, $x, $y);
            if ($is_white(($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF)) {
                $row[$x >> 3] |= (0x80 >> ($x & 7));
            }
        }
        $pixels .= pack('C*', ...$row);
    }
    return $head . $pixels;
}

function gumcp_epaper_format_date(string $fmt, int $ts, string $lang = 'en'): string {
    $dayLong = date('l', $ts); $dayShort = date('D', $ts); $mon = date('M', $ts);
    if ($lang !== 'en' && class_exists('IntlDateFormatter')) {
        $f = function ($pattern) use ($ts, $lang) {
            $fmt = new IntlDateFormatter($lang, IntlDateFormatter::NONE, IntlDateFormatter::NONE,
                                         date_default_timezone_get(), null, $pattern);
            $out = $fmt->format($ts);
            return $out === false ? '' : $out;
        };
        $dayLong = $f('EEEE') ?: $dayLong;
        $dayShort = $f('EEE') ?: $dayShort;
        $mon = $f('MMM') ?: $mon;
    }
    return (string)preg_replace_callback('/YYYY|dddd|ddd|MMM|MM|DD|HH|mm|ss/', function ($m) use ($ts, $dayLong, $dayShort, $mon) {
        switch ($m[0]) {
            case 'YYYY': return date('Y', $ts);
            case 'dddd': return $dayLong;
            case 'ddd':  return $dayShort;
            case 'MMM':  return $mon;
            case 'MM':   return date('m', $ts);
            case 'DD':   return date('d', $ts);
            case 'HH':   return date('H', $ts);
            case 'mm':   return date('i', $ts);
            case 'ss':   return date('s', $ts);
        }
        return $m[0];
    }, $fmt);
}

/**
 * PHP falls back to UTC when php.ini sets no timezone — the default on
 * Raspberry Pi OS — so a clock rendered on the Pi would be off by the UTC
 * offset. Use the system's timezone instead, as the rest of the Pi does.
 */
function gumcp_epaper_use_system_timezone() {
    // get_cfg_var(), not ini_get(): since PHP 8.2 ini_get() answers "UTC"
    // even when php.ini sets nothing, which would hide the problem.
    $cfg = get_cfg_var('date.timezone');
    if (is_string($cfg) && trim($cfg) !== '') return;      // the admin chose one
    $tz = trim((string)@file_get_contents('/etc/timezone'));          // Debian
    if ($tz === '') {
        $link = @readlink('/etc/localtime');                             // most others, macOS
        if (is_string($link) && preg_match('#zoneinfo/(.+)$#', $link, $m)) $tz = $m[1];
    }
    if ($tz === '' && getenv('TZ')) $tz = ltrim((string)getenv('TZ'), ':');
    if ($tz !== '' && in_array($tz, timezone_identifiers_list(), true)) date_default_timezone_set($tz);
}

/** System values the editor offers, read directly (no SSH needed). */
function gumcp_epaper_stats(): array {
    require_once(__DIR__ . '/dashboard.php');
    $mem = read_meminfo();
    $used = $mem['total'] - $mem['available'];
    $total = (float)(@disk_total_space('/') ?: 0);
    $free  = (float)(@disk_free_space('/') ?: 0);
    $load = function_exists('sys_getloadavg') ? (sys_getloadavg() ?: [0, 0, 0]) : [0, 0, 0];
    return [
        'temp'   => read_cpu_temp(),
        'cpu'    => read_cpu_usage(),
        'mem'    => $mem['total'] > 0 ? (int)round($used / $mem['total'] * 100) : 0,
        'disk'   => $total > 0 ? (int)round(($total - $free) / $total * 100) : 0,
        'load'   => round((float)$load[0], 2),
        'uptime' => read_uptime(),
    ];
}

/** Same text as valueText() in the editor. */
function gumcp_epaper_value_text(array $e, array $stats, callable $widget_data): string {
    $src = (string)($e['source'] ?? '');
    if (strpos($src, 'stat:') === 0) {
        $k = substr($src, 5);
        $v = $stats[$k] ?? null;
        if ($v === null) return '—';
        switch ($k) {
            case 'temp': return $v . '°C';
            case 'cpu': case 'mem': case 'disk': return $v . '%';
        }
        return (string)$v;
    }
    if (strpos($src, 'widget:') === 0) {
        $d = $widget_data(substr($src, 7));
        if (!is_array($d)) return '—';
        if (($d['kind'] ?? '') === 'json') {
            if (isset($d['value']) && $d['value'] !== null) return $d['value'] . (!empty($d['unit']) ? ' ' . $d['unit'] : '');
            if (!empty($d['items'])) return (string)$d['items'][0][1];
            return '—';
        }
        return explode("\n", (string)($d['text'] ?? ''))[0];
    }
    return '—';
}

/* ── Drawing primitives (on a per-element layer) ───────────────────────────── */

function gumcp_epaper_rgb($im, array $pal, string $name) {
    foreach ($pal as $c) {
        if ($c[3] === $name) return imagecolorallocatealpha($im, $c[0], $c[1], $c[2], 0);
    }
    return imagecolorallocatealpha($im, 0, 0, 0, 0);
}

function gumcp_epaper_text_width(float $size, string $font, string $s): float {
    if ($s === '') return 0.0;
    $b = imagettfbbox($size * 0.75, 0, $font, $s);
    return (float)($b[2] - $b[0]);
}

/** Word wrap matching wrapLines() in the editor. */
function gumcp_epaper_wrap(string $text, float $size, string $font, float $max_w): array {
    $out = [];
    foreach (explode("\n", $text) as $para) {
        $parts = preg_split('/(\s+)/u', $para, -1, PREG_SPLIT_DELIM_CAPTURE);
        $line = '';
        foreach ($parts as $w) {
            $test = $line . $w;
            if (gumcp_epaper_text_width($size, $font, $test) > $max_w && trim($line) !== '') {
                $out[] = rtrim($line);
                $line = ltrim($w);
            } else {
                $line = $test;
            }
        }
        $out[] = $line;
    }
    return $out;
}

/**
 * Text with its top at $y0 inside a $w-wide box. Canvas places text by the top
 * of the em box ("top" baseline); GD places it by the baseline, which sits
 * about 0.8 em lower for the fonts used here.
 */
function gumcp_epaper_draw_text($layer, array $e, string $text, float $size, float $y0, array $pal) {
    $font = gumcp_epaper_font_file((string)($e['font'] ?? 'sans'), !empty($e['bold']));
    if ($font === '') return;
    $col = gumcp_epaper_rgb($layer, $pal, (string)($e['color'] ?? 'black'));
    $w = (float)$e['w'];
    $y = $y0;
    foreach (gumcp_epaper_wrap($text, $size, $font, $w) as $ln) {
        $tw = gumcp_epaper_text_width($size, $font, $ln);
        $align = $e['align'] ?? 'left';
        $x = $align === 'center' ? ($w - $tw) / 2 : ($align === 'right' ? $w - $tw : 0);
        imagettftext($layer, $size * 0.75, 0, (int)round($x), (int)round($y + $size * 0.80), $col, $font, $ln);
        $y += $size * 1.18;
    }
}

function gumcp_epaper_round_rect($im, int $x1, int $y1, int $x2, int $y2, int $r, $col, bool $fill, int $t) {
    $r = max(0, min($r, (int)floor(($x2 - $x1) / 2), (int)floor(($y2 - $y1) / 2)));
    if ($fill) {
        if ($r === 0) { imagefilledrectangle($im, $x1, $y1, $x2, $y2, $col); return; }
        imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $col);
        imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $col);
        foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as $c) {
            imagefilledellipse($im, $c[0], $c[1], $r * 2, $r * 2, $col);
        }
        return;
    }
    // Outline: filled outer shape, then clear the inner one on this layer.
    $tmp = imagecreatetruecolor(imagesx($im), imagesy($im));
    imagealphablending($tmp, false);
    imagesavealpha($tmp, true);
    $clear = imagecolorallocatealpha($tmp, 0, 0, 0, 127);
    imagefilledrectangle($tmp, 0, 0, imagesx($im), imagesy($im), $clear);
    $c = imagecolorsforindex($im, $col);
    $solid = imagecolorallocatealpha($tmp, $c['red'], $c['green'], $c['blue'], 0);
    gumcp_epaper_round_rect($tmp, $x1, $y1, $x2, $y2, $r, $solid, true, 0);
    if ($x2 - $x1 > 2 * $t && $y2 - $y1 > 2 * $t) {
        gumcp_epaper_round_rect($tmp, $x1 + $t, $y1 + $t, $x2 - $t, $y2 - $t, max(0, $r - $t), $clear, true, 0);
    }
    imagealphablending($im, true);
    imagecopy($im, $tmp, 0, 0, 0, 0, imagesx($im), imagesy($im));
    imagedestroy($tmp);
}

/**
 * The text a clock or value widget shows. A partial run passes the texts of
 * the last full refresh in $ctx['frozen'] and reuses them for every widget not
 * marked partial, so nothing outside the partial widgets changes on the panel.
 * Every text drawn is recorded in $ctx['texts'] for the next partial run.
 */
function gumcp_epaper_dynamic_text(array $e, array $ctx, callable $fresh): string {
    $id = (string)($e['id'] ?? '');
    if ($id !== '' && empty($e['partial']) && isset($ctx['frozen'][$id])) {
        $txt = (string)$ctx['frozen'][$id];
    } else {
        $txt = (string)$fresh();
    }
    if ($id !== '') $ctx['texts']->$id = $txt;
    return $txt;
}

function gumcp_epaper_draw_element($canvas, array $e, array $pal, array $ctx) {
    $w = max(1, (int)round((float)($e['w'] ?? 1)));
    $h = max(1, (int)round((float)($e['h'] ?? 1)));
    // Each element is drawn on its own transparent layer the size of its box,
    // then copied in: that clips it to the box, as the editor does.
    $layer = imagecreatetruecolor($w, $h);
    imagealphablending($layer, false);
    imagesavealpha($layer, true);
    imagefilledrectangle($layer, 0, 0, $w, $h, imagecolorallocatealpha($layer, 255, 255, 255, 127));
    imagealphablending($layer, true);
    $el = $e;
    $el['w'] = $w;

    switch ($e['type'] ?? '') {
        case 'text':
            gumcp_epaper_draw_text($layer, $el, (string)($e['text'] ?? ''), (float)($e['size'] ?? 20), 0, $pal);
            break;
        case 'clock':
            $txt = gumcp_epaper_dynamic_text($e, $ctx, function () use ($e, $ctx) {
                return gumcp_epaper_format_date((string)($e['format'] ?? 'HH:mm'), $ctx['now'], $ctx['lang']);
            });
            gumcp_epaper_draw_text($layer, $el, $txt, (float)($e['size'] ?? 30), 0, $pal);
            break;
        case 'value':
            $y = 0.0;
            $size = (float)($e['size'] ?? 30);
            if (!empty($e['label'])) {
                $ls = max(8, (int)round($size * 0.42));
                $lab = $el; $lab['bold'] = false;
                gumcp_epaper_draw_text($layer, $lab, (string)$e['label'], $ls, $y, $pal);
                $y += $ls * 1.25;
            }
            $txt = gumcp_epaper_dynamic_text($e, $ctx, function () use ($e, $ctx) {
                return gumcp_epaper_value_text($e, $ctx['stats'](), $ctx['widget']);
            });
            gumcp_epaper_draw_text($layer, $el, $txt, $size, $y, $pal);
            break;
        case 'rect':
            $t = max(1, (int)($e['stroke'] ?? 1));
            $col = gumcp_epaper_rgb($layer, $pal, (string)($e['color'] ?? 'black'));
            gumcp_epaper_round_rect($layer, 0, 0, $w - 1, $h - 1, (int)($e['radius'] ?? 0), $col, !empty($e['fill']), $t);
            break;
        case 'line':
            $t = max(1, (int)($e['stroke'] ?? 1));
            $col = gumcp_epaper_rgb($layer, $pal, (string)($e['color'] ?? 'black'));
            if (($e['dir'] ?? 'h') === 'v') {
                $x = (int)round($w / 2 - $t / 2);
                imagefilledrectangle($layer, $x, 0, $x + $t - 1, $h - 1, $col);
            } else {
                $y = (int)round($h / 2 - $t / 2);
                imagefilledrectangle($layer, 0, $y, $w - 1, $y + $t - 1, $col);
            }
            break;
        case 'image':
            $src = (string)($e['src'] ?? '');
            if (strpos($src, 'data:image/') !== 0) break;
            $bin = base64_decode((string)substr($src, strpos($src, ',') + 1), true);
            $img = $bin !== false ? @imagecreatefromstring($bin) : false;
            if (!$img) break;
            $tile = imagecreatetruecolor($w, $h);
            imagefilledrectangle($tile, 0, 0, $w, $h, imagecolorallocate($tile, 255, 255, 255));
            $iw = imagesx($img); $ih = imagesy($img);
            $sr = $iw / $ih; $br = $w / $h;
            if ((($e['fit'] ?? 'contain') === 'cover') === ($sr > $br)) { $dh = $h; $dw = $dh * $sr; } else { $dw = $w; $dh = $dw / $sr; }
            imagecopyresampled($tile, $img, (int)round(($w - $dw) / 2), (int)round(($h - $dh) / 2), 0, 0,
                               (int)round($dw), (int)round($dh), $iw, $ih);
            if (!empty($e['dither'])) gumcp_epaper_dither($tile, $pal);
            imagecopy($layer, $tile, 0, 0, 0, 0, $w, $h);
            imagedestroy($tile);
            imagedestroy($img);
            break;
    }
    imagealphablending($canvas, true);
    imagecopy($canvas, $layer, (int)round((float)$e['x']), (int)round((float)$e['y']), 0, 0, $w, $h);
    imagedestroy($layer);
}

/**
 * Render a layout. $widget_data(id) returns a dashboard widget's data array
 * (gumcp_widget_collect() output). Returns [suffix => bytes] for the files the
 * palette needs, exactly as the editor's buildOutputs() does.
 */
function gumcp_epaper_render(array $layout, callable $widget_data, $now = null, array $frozen = [], &$texts = null): array {
    gumcp_epaper_use_system_timezone();
    $W = (int)$layout['width']; $H = (int)$layout['height'];
    $pal = gumcp_epaper_palette((string)$layout['palette']);
    $im = imagecreatetruecolor($W, $H);
    imagefilledrectangle($im, 0, 0, $W, $H, imagecolorallocate($im, 255, 255, 255));

    $stats = null;
    $ctx = [
        'now'    => $now === null ? time() : (int)$now,
        'lang'   => (string)($layout['lang'] ?? 'en'),
        // Read lazily: a partial run with only a clock never touches /proc.
        'stats'  => function () use (&$stats) {
            if ($stats === null) $stats = gumcp_epaper_stats();
            return $stats;
        },
        'widget' => $widget_data,
        'frozen' => $frozen,
        'texts'  => new stdClass(),
    ];
    foreach ($layout['elements'] as $e) {
        if (is_array($e)) gumcp_epaper_draw_element($im, $e, $pal, $ctx);
    }
    gumcp_epaper_quantize($im, $pal);
    $texts = (array)$ctx['texts'];

    $rot = (int)($layout['rotate'] ?? 0);
    if ($rot) {
        // GD rotates counter-clockwise; the editor rotates clockwise.
        $r = imagerotate($im, 360 - $rot, 0);
        imagedestroy($im);
        $im = $r;
    }

    ob_start();
    imagepng($im);
    $out = ['.png' => (string)ob_get_clean()];
    $p = (string)$layout['palette'];
    if ($p === 'bw') {
        $out['.bmp'] = gumcp_epaper_bmp1($im, function ($r, $g, $b) { return $r > 127 || $g > 127 || $b > 127; });
    } elseif ($p === 'bwr' || $p === 'bwy') {
        $out['-black.bmp'] = gumcp_epaper_bmp1($im, function ($r, $g, $b) { return !($r < 128 && $g < 128 && $b < 128); });
        $out['-color.bmp'] = gumcp_epaper_bmp1($im, function ($r, $g, $b) use ($p) {
            return !($r > 127 && ($p === 'bwr' ? $g < 128 : $g > 127) && $b < 128);
        });
    }
    imagedestroy($im);
    return $out;
}

/**
 * Write rendered files for a layout. Overwrites in place rather than
 * replacing: the cron job runs as the SSH user, who can write a file the web
 * server made world-writable but cannot create files in its directory.
 * Returns '' or an error.
 */
function gumcp_epaper_write_outputs(string $id, array $files): string {
    $dir = gumcp_epaper_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return 'Could not create ' . $dir;
    foreach (['.png', '.bmp', '-black.bmp', '-color.bmp'] as $suffix) {
        $p = $dir . '/' . $id . $suffix;
        if (!isset($files[$suffix])) {
            if (is_file($p)) @unlink($p);     // left over from another palette
            continue;
        }
        if (is_link($p)) return 'Refusing to write through a symlink: ' . $p;
        if (@file_put_contents($p, $files[$suffix], LOCK_EX) === false) {
            return 'Could not write ' . $p . (is_file($p) ? ' (permissions — save the image once from the editor)' : '');
        }
        @chmod($p, 0666);
    }
    return '';
}

/**
 * The panel window a partial refresh covers: the union of the partial widgets'
 * boxes, in the coordinates of the saved (rotated) image, with x widened to
 * whole bytes as 1-bit panels require. [x0, y0, x1, y1] (end exclusive) or null.
 */
function gumcp_epaper_partial_region(array $layout) {
    $W = (int)$layout['width']; $H = (int)$layout['height'];
    $x0 = $W; $y0 = $H; $x1 = 0; $y1 = 0;
    foreach ($layout['elements'] as $e) {
        if (!is_array($e) || empty($e['partial'])) continue;
        $x0 = min($x0, max(0, (int)floor((float)$e['x'])));
        $y0 = min($y0, max(0, (int)floor((float)$e['y'])));
        $x1 = max($x1, min($W, (int)ceil((float)$e['x'] + (float)$e['w'])));
        $y1 = max($y1, min($H, (int)ceil((float)$e['y'] + (float)$e['h'])));
    }
    if ($x1 <= $x0 || $y1 <= $y0) return null;

    // Same clockwise rotation as the saved image.
    switch ((int)($layout['rotate'] ?? 0)) {
        case 90:  $r = [$H - $y1, $x0, $H - $y0, $x1]; $OW = $H; break;
        case 180: $r = [$W - $x1, $H - $y1, $W - $x0, $H - $y0]; $OW = $W; break;
        case 270: $r = [$y0, $W - $x1, $y1, $W - $x0]; $OW = $H; break;
        default:  $r = [$x0, $y0, $x1, $y1]; $OW = $W;
    }
    $r[0] = (int)(floor($r[0] / 8) * 8);
    $r[2] = (int)min($OW, ceil($r[2] / 8) * 8);
    return $r;
}

function gumcp_epaper_meta_file(string $id): string {
    return gumcp_epaper_dir() . '/' . $id . '.json';
}

/** Write the refresh instructions the push script reads. World-writable, like the images. */
function gumcp_epaper_write_meta(string $id, array $meta): string {
    $p = gumcp_epaper_meta_file($id);
    if (is_link($p)) return 'Refusing to write through a symlink: ' . $p;
    if (@file_put_contents($p, json_encode($meta, JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
        return 'Could not write ' . $p;
    }
    @chmod($p, 0666);
    return '';
}

function gumcp_epaper_read_meta(string $id): array {
    $m = json_decode((string)@file_get_contents(gumcp_epaper_meta_file($id)), true);
    return is_array($m) ? $m : [];
}

/**
 * Render and save a layout. $mode is 'full' or 'partial'.
 *
 * A full run renders everything fresh and records the texts it drew. A
 * partial run reuses those texts for every widget not marked partial, so the
 * new frame differs from the panel's current one only inside the partial
 * widgets; it falls back to a full run when there is nothing to build on.
 * An identical frame is reported as 'unchanged', so nothing is pushed.
 *
 * Returns ['mode' => full|partial|unchanged, 'error' => '', 'files' => […]].
 */
function gumcp_epaper_run(array $layout, string $mode, callable $widget_data): array {
    $id = (string)$layout['id'];
    $meta = gumcp_epaper_read_meta($id);
    $drivers = gumcp_epaper_drivers();
    $driver = (string)($layout['driver'] ?? '');
    $support = isset($drivers[$driver]) ? $drivers[$driver][4] : 'frame';   // unlisted: leave it to the push script
    $region = gumcp_epaper_partial_region($layout);

    $partial = $mode === 'partial'
        && $region !== null
        && $support !== ''
        && isset($meta['texts']) && is_array($meta['texts'])
        && ($meta['layout_updated'] ?? null) === ($layout['updated'] ?? null);   // layout edited: full first

    $texts = [];
    $files = gumcp_epaper_render($layout, $widget_data, null, $partial ? $meta['texts'] : [], $texts);

    if ($partial) {
        $current = @file_get_contents(gumcp_epaper_dir() . '/' . $id . '.png');
        if ($current === $files['.png']) {
            return ['mode' => 'unchanged', 'error' => '', 'files' => $files];
        }
    }

    $err = gumcp_epaper_write_outputs($id, $files);
    if ($err !== '') return ['mode' => $partial ? 'partial' : 'full', 'error' => $err, 'files' => $files];

    $new_meta = [
        'mode'           => $partial ? 'partial' : 'full',
        'driver'         => $driver,
        'palette'        => (string)$layout['palette'],
        'region'         => $partial ? $region : null,
        'partial_region' => $region,          // where partial widgets sit, for custom push scripts
        'rendered'       => time(),
        // Texts of the last FULL refresh: what the panel shows outside the
        // partial widgets until the next full refresh.
        'texts'          => $partial ? $meta['texts'] : $texts,
        'layout_updated' => $layout['updated'] ?? null,
    ];
    $err = gumcp_epaper_write_meta($id, $new_meta);
    return ['mode' => $new_meta['mode'], 'error' => $err, 'files' => $files];
}
