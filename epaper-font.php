<?php
declare(strict_types=1);

// Serves the font files the Pi renders e-paper layouts with, so the editor
// draws text with exactly the same glyphs, widths and line breaks.
$active_page = 'epaper';
require_once('./include/init.php');
require_once('./include/epaper_render.php');

$map = ['sans' => ['sans', false], 'sans-bold' => ['sans', true],
        'serif' => ['serif', false], 'serif-bold' => ['serif', true],
        'mono' => ['mono', false], 'mono-bold' => ['mono', true]];
$key = (string)($_GET['f'] ?? '');
$file = isset($map[$key]) ? gumcp_epaper_font_file($map[$key][0], $map[$key][1]) : '';
if ($file === '' || !is_readable($file)) {
    http_response_code(404);
    exit();
}
header('Content-Type: font/ttf');
header('Cache-Control: private, max-age=86400');
header('Content-Length: ' . filesize($file));
readfile($file);
