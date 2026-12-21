<?php
declare(strict_types=1);

// ── E-paper layouts ───────────────────────────────────────────────────────────
// Layouts are designed in the browser (epaper.php) and rendered there to an
// image in the display's own colours. GumCP only stores them: the layout as
// JSON, and the rendered image as files a push script on the Pi can pick up.
//
//   user_scripts/.epaper.json          all layouts
//   user_scripts/epaper/<id>.png       rendered image, exact display colours
//   user_scripts/epaper/<id>.bmp       1-bit, black/white panels
//   user_scripts/epaper/<id>-black.bmp + <id>-color.bmp   3-colour panels
//
// user_scripts/ is denied to the web server by deploy/gumcp-apache.conf.

const GUMCP_EPAPER_MAX_LAYOUTS = 20;
const GUMCP_EPAPER_MAX_JSON    = 1048576;   // one layout, images included
const GUMCP_EPAPER_MAX_IMAGE   = 4194304;   // one rendered file

/**
 * Waveshare panels the push script knows, from their official Python
 * drivers: [label, width, height, palette, partial refresh].
 *   frame  — partial refresh takes a whole frame; the controller redraws only
 *            the pixels that changed
 *   region — partial refresh takes an explicit window (epd2in7_V2)
 *   ''     — full refresh only (colour panels)
 */
function gumcp_epaper_drivers(): array {
    return [
        'epd1in54_V2'  => ['1.54" V2',            200, 200, 'bw',  'frame'],
        'epd2in13_V2'  => ['2.13" V2',            250, 122, 'bw',  'frame'],
        'epd2in13_V3'  => ['2.13" V3',            250, 122, 'bw',  'frame'],
        'epd2in13_V4'  => ['2.13" V4',            250, 122, 'bw',  'frame'],
        'epd2in7_V2'   => ['2.7" V2',             264, 176, 'bw',  'region'],
        'epd2in9_V2'   => ['2.9" V2',             296, 128, 'bw',  'frame'],
        'epd4in2_V2'   => ['4.2" V2',             400, 300, 'bw',  'frame'],
        'epd5in83_V2'  => ['5.83" V2',            648, 480, 'bw',  'frame'],
        'epd7in5_V2'   => ['7.5" V2',             800, 480, 'bw',  'frame'],
        'epd2in13b_V4' => ['2.13" B V4 (red)',    250, 122, 'bwr', ''],
        'epd2in9b_V4'  => ['2.9" B V4 (red)',     296, 128, 'bwr', ''],
        'epd4in2b_V2'  => ['4.2" B V2 (red)',     400, 300, 'bwr', ''],
        'epd7in5b_V2'  => ['7.5" B V2 (red)',     800, 480, 'bwr', ''],
        'epd5in65f'    => ['5.65" F (7 colours)', 600, 448, '7c',  ''],
        'epd7in3f'     => ['7.3" F (7 colours)',  800, 480, '7c',  ''],
    ];
}

function gumcp_epaper_palettes(): array {
    return ['bw', 'bwr', 'bwy', '7c'];
}

function gumcp_epaper_dir(): string {
    return dirname(__DIR__) . '/user_scripts/epaper';
}

function gumcp_epaper_file(): string {
    return dirname(__DIR__) . '/user_scripts/.epaper.json';
}

function gumcp_epaper_layouts(): array {
    $list = json_decode((string)@file_get_contents(gumcp_epaper_file()), true);
    return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
}

function gumcp_epaper_save_layouts(array $list): bool {
    return @file_put_contents(gumcp_epaper_file(),
        json_encode(array_values($list), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        LOCK_EX) !== false;
}

function gumcp_epaper_id_valid(string $id): bool {
    return (bool)preg_match('/^[a-z0-9]{8,16}$/', $id);
}

/**
 * Validate a layout from the editor. Returns the clean layout or an error
 * message. Elements are kept as the editor sent them (they are only ever read
 * back by the editor), but bounded in number and size.
 */
function gumcp_epaper_normalize(array $in) {
    $name    = trim((string)($in['name'] ?? ''));
    $width   = (int)($in['width'] ?? 0);
    $height  = (int)($in['height'] ?? 0);
    $palette = (string)($in['palette'] ?? 'bw');
    $rotate  = (int)($in['rotate'] ?? 0);
    $raw     = (string)($in['elements'] ?? '[]');

    if ($name === '') return 'Give the layout a name';
    if ($width < 32 || $width > 2000 || $height < 32 || $height > 2000) {
        return 'Display size must be between 32 and 2000 pixels on each side';
    }
    if (!in_array($palette, gumcp_epaper_palettes(), true)) return 'Unknown colour mode';
    if (!in_array($rotate, [0, 90, 180, 270], true)) return 'Rotation must be 0, 90, 180 or 270';
    if (strlen($raw) > GUMCP_EPAPER_MAX_JSON) return 'The layout is too large (1 MB max) — use smaller images';

    $elements = json_decode($raw, true);
    if (!is_array($elements)) return 'The layout data is not valid';
    if (count($elements) > 200) return 'At most 200 elements per layout';
    foreach ($elements as $el) {
        if (!is_array($el) || !in_array($el['type'] ?? '', ['text', 'clock', 'value', 'rect', 'line', 'image'], true)) {
            return 'The layout contains an unknown element';
        }
    }

    $id = (string)($in['id'] ?? '');
    if (!gumcp_epaper_id_valid($id)) $id = bin2hex(random_bytes(6));

    // Language for day/month names when rendering on the Pi.
    $lang = preg_match('/^[a-z]{2}$/', (string)($in['lang'] ?? '')) ? (string)$in['lang'] : 'en';
    // The panel's Waveshare driver, used by the push script ('' = not listed).
    $driver = (string)($in['driver'] ?? '');
    if ($driver !== '' && !isset(gumcp_epaper_drivers()[$driver])) return 'Unknown panel driver';
    // Optional script run after each scheduled render, to push the image.
    $push = trim((string)($in['push'] ?? ''));
    if ($push !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,60}\.(sh|py)$/', $push)) {
        return 'Pick a saved .sh or .py script to push the image';
    }

    return [
        'id'       => $id,
        'name'     => function_exists('mb_substr') ? mb_substr($name, 0, 60, 'UTF-8') : substr($name, 0, 60),
        'width'    => $width,
        'height'   => $height,
        'palette'  => $palette,
        'rotate'   => $rotate,
        'elements' => array_values($elements),
        'lang'     => $lang,
        'push'     => $push,
        'driver'   => $driver,
        'updated'  => time(),
    ];
}

/**
 * Decode one rendered file sent as base64 and check it is the type it claims
 * to be. Returns the bytes, or null.
 */
function gumcp_epaper_decode(string $b64, string $kind) {
    if ($b64 === '' || strlen($b64) > GUMCP_EPAPER_MAX_IMAGE * 4 / 3 + 4) return null;
    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) > GUMCP_EPAPER_MAX_IMAGE) return null;
    if ($kind === 'png' && substr($bin, 0, 8) !== "\x89PNG\r\n\x1a\n") return null;
    if ($kind === 'bmp' && substr($bin, 0, 2) !== 'BM') return null;
    return $bin;
}

/** Rendered files that exist for a layout, as name => [size, mtime]. */
function gumcp_epaper_find(string $id) {
    foreach (gumcp_epaper_layouts() as $l) {
        if (($l['id'] ?? '') === $id) return $l;
    }
    return null;
}

function gumcp_epaper_outputs(string $id): array {
    $out = [];
    if (!gumcp_epaper_id_valid($id)) return $out;
    foreach (['.png', '.bmp', '-black.bmp', '-color.bmp'] as $suffix) {
        $p = gumcp_epaper_dir() . '/' . $id . $suffix;
        if (is_file($p) && !is_link($p)) $out[$id . $suffix] = [(int)filesize($p), (int)filemtime($p)];
    }
    return $out;
}
