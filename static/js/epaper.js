/* GumCP — e-paper layout designer (epaper.php)
 *
 * Layouts are drawn onto a canvas at the display's native resolution, then
 * every pixel is mapped to the panel's palette. What the editor shows is
 * therefore exactly what gets saved — no surprise when it reaches the panel.
 *
 * The pure functions (palettes, quantising, dithering, BMP encoding, date
 * formatting) are exported for Node so scripts/selftest.sh can check them.
 */
(function (root) {
'use strict';

/* ── Pure helpers ──────────────────────────────────────────────────────────── */

var PALETTES = {
    bw:  [[0, 0, 0, 'black'], [255, 255, 255, 'white']],
    bwr: [[0, 0, 0, 'black'], [255, 255, 255, 'white'], [255, 0, 0, 'red']],
    bwy: [[0, 0, 0, 'black'], [255, 255, 255, 'white'], [255, 255, 0, 'yellow']],
    // Waveshare ACeP 7-colour panels
    '7c': [[0, 0, 0, 'black'], [255, 255, 255, 'white'], [0, 255, 0, 'green'], [0, 0, 255, 'blue'],
           [255, 0, 0, 'red'], [255, 255, 0, 'yellow'], [255, 128, 0, 'orange']]
};

function nearestIndex(r, g, b, pal) {
    var best = 0, bestD = Infinity;
    for (var i = 0; i < pal.length; i++) {
        // Weighted for perceived brightness, so mid greys go to black/white
        // rather than to a colour that happens to be close in plain RGB.
        var dr = r - pal[i][0], dg = g - pal[i][1], db = b - pal[i][2];
        var d = dr * dr * 0.30 + dg * dg * 0.59 + db * db * 0.11;
        if (d < bestD) { bestD = d; best = i; }
    }
    return best;
}

/* Map each pixel to its nearest palette colour. Transparent counts as white. */
function quantize(data, pal) {
    for (var i = 0; i < data.length; i += 4) {
        var a = data[i + 3] / 255;
        var r = data[i] * a + 255 * (1 - a), g = data[i + 1] * a + 255 * (1 - a), b = data[i + 2] * a + 255 * (1 - a);
        var c = pal[nearestIndex(r, g, b, pal)];
        data[i] = c[0]; data[i + 1] = c[1]; data[i + 2] = c[2]; data[i + 3] = 255;
    }
    return data;
}

/* Floyd–Steinberg dithering to the palette — for photos and gradients. */
function ditherFS(data, w, h, pal) {
    var buf = new Float32Array(w * h * 3), i, x, y;
    for (i = 0; i < w * h; i++) {
        var a = data[i * 4 + 3] / 255;
        buf[i * 3]     = data[i * 4] * a + 255 * (1 - a);
        buf[i * 3 + 1] = data[i * 4 + 1] * a + 255 * (1 - a);
        buf[i * 3 + 2] = data[i * 4 + 2] * a + 255 * (1 - a);
    }
    function spread(px, py, er, eg, eb, f) {
        if (px < 0 || px >= w || py >= h) return;
        var j = (py * w + px) * 3;
        buf[j] += er * f; buf[j + 1] += eg * f; buf[j + 2] += eb * f;
    }
    for (y = 0; y < h; y++) {
        for (x = 0; x < w; x++) {
            var k = (y * w + x) * 3;
            var r = buf[k], g = buf[k + 1], b = buf[k + 2];
            var c = pal[nearestIndex(r, g, b, pal)];
            var er = r - c[0], eg = g - c[1], eb = b - c[2];
            var o = (y * w + x) * 4;
            data[o] = c[0]; data[o + 1] = c[1]; data[o + 2] = c[2]; data[o + 3] = 255;
            spread(x + 1, y,     er, eg, eb, 7 / 16);
            spread(x - 1, y + 1, er, eg, eb, 3 / 16);
            spread(x,     y + 1, er, eg, eb, 5 / 16);
            spread(x + 1, y + 1, er, eg, eb, 1 / 16);
        }
    }
    return data;
}

/*
 * 1-bit BMP, the format most e-paper drivers (and PIL's mode '1') load
 * directly. isWhite(r, g, b) decides each pixel; palette index 0 is black,
 * 1 is white. Rows are stored bottom-up and padded to 4 bytes.
 */
function bmp1(data, w, h, isWhite) {
    var rowBytes = Math.ceil(w / 32) * 4;
    var size = 62 + rowBytes * h;
    var buf = new Uint8Array(size);
    var dv = new DataView(buf.buffer);
    buf[0] = 0x42; buf[1] = 0x4D;               // "BM"
    dv.setUint32(2, size, true);
    dv.setUint32(10, 62, true);                  // pixel data offset
    dv.setUint32(14, 40, true);                  // BITMAPINFOHEADER
    dv.setInt32(18, w, true);
    dv.setInt32(22, h, true);
    dv.setUint16(26, 1, true);                   // planes
    dv.setUint16(28, 1, true);                   // bits per pixel
    dv.setUint32(34, rowBytes * h, true);
    dv.setUint32(38, 2835, true); dv.setUint32(42, 2835, true);   // 72 dpi
    dv.setUint32(46, 2, true);                   // colours used
    // palette: 0 = black (already zero), 1 = white
    buf[58] = 255; buf[59] = 255; buf[60] = 255;
    for (var y = 0; y < h; y++) {
        var row = 62 + (h - 1 - y) * rowBytes;
        for (var x = 0; x < w; x++) {
            var o = (y * w + x) * 4;
            if (isWhite(data[o], data[o + 1], data[o + 2])) buf[row + (x >> 3)] |= (0x80 >> (x & 7));
        }
    }
    return buf;
}

var DAY_LONG  = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
var MONTH_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

function formatDate(fmt, d, locale) {
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    var dayLong = DAY_LONG[d.getDay()], dayShort = dayLong.slice(0, 3), mon = MONTH_SHORT[d.getMonth()];
    if (locale && typeof Intl !== 'undefined') {
        try {
            dayLong  = d.toLocaleDateString(locale, { weekday: 'long' });
            dayShort = d.toLocaleDateString(locale, { weekday: 'short' });
            mon      = d.toLocaleDateString(locale, { month: 'short' });
        } catch (e) { /* unknown locale: keep English */ }
    }
    return String(fmt).replace(/YYYY|dddd|ddd|MMM|MM|DD|HH|mm|ss/g, function (t) {
        switch (t) {
            case 'YYYY': return String(d.getFullYear());
            case 'dddd': return dayLong;
            case 'ddd':  return dayShort;
            case 'MMM':  return mon;
            case 'MM':   return pad(d.getMonth() + 1);
            case 'DD':   return pad(d.getDate());
            case 'HH':   return pad(d.getHours());
            case 'mm':   return pad(d.getMinutes());
            case 'ss':   return pad(d.getSeconds());
        }
        return t;
    });
}

var EP = { PALETTES: PALETTES, nearestIndex: nearestIndex, quantize: quantize,
           ditherFS: ditherFS, bmp1: bmp1, formatDate: formatDate };
if (typeof module !== 'undefined' && module.exports) module.exports = EP;
root.GumcpEpaper = EP;
if (typeof document === 'undefined' || !document.getElementById('ep-canvas')) return;

/* ── Editor ────────────────────────────────────────────────────────────────── */

var T = root.EP_T || {};
var $ = root.jQuery;
var GRID = 4;
// GumcpSans etc. are the Pi's own font files (epaper-font.php), so text in
// the editor measures and wraps exactly as when the Pi renders the layout.
var FONTS = { sans: 'GumcpSans, DejaVu Sans, Helvetica, Arial, sans-serif',
              serif: 'GumcpSerif, DejaVu Serif, Georgia, Times New Roman, serif',
              mono: 'GumcpMono, DejaVu Sans Mono, Menlo, Consolas, monospace' };
var STATS = ['temp', 'cpu', 'mem', 'disk', 'load', 'uptime'];

var layouts = [], layout = null, selected = null, dirty = false, scale = 1;
var dataCache = { stats: null, widgets: {} }, dashWidgets = [];
var canvas = document.getElementById('ep-canvas');
var ctx = canvas.getContext('2d');
var imgCache = {};

function post(data) {
    data.csrf_token = root.CSRF_TOKEN;
    return $.ajax({ type: 'POST', url: 'ajax.php', dataType: 'json', data: data });
}
function status(msg, isError) {
    $('#ep-status').text(msg || '').toggleClass('text-danger', !!isError).toggleClass('text-muted', !isError);
}
function snap(v) { return $('#ep-snap').is(':checked') ? Math.round(v / GRID) * GRID : Math.round(v); }
function uid() { return Math.random().toString(36).slice(2, 10); }
function pal() { return PALETTES[layout.palette] || PALETTES.bw; }
function setDirty() { dirty = true; }

function newLayout() {
    return { id: '', name: T.new_layout || 'New layout', width: 296, height: 128,
             palette: 'bw', rotate: 0, elements: [] };
}

/* ── Element defaults ── */

function makeElement(type, x, y) {
    var w = layout.width, h = layout.height;
    var e = { id: uid(), type: type, x: x, y: y, color: 'black' };
    switch (type) {
        case 'text':  e.w = Math.min(160, w - x); e.h = 30; e.text = T.text || 'Hello'; e.size = 22; e.font = 'sans'; e.bold = false; e.align = 'left'; break;
        case 'clock': e.w = Math.min(140, w - x); e.h = 40; e.format = 'HH:mm'; e.size = 32; e.font = 'sans'; e.bold = true; e.align = 'left'; break;
        case 'value': e.w = Math.min(130, w - x); e.h = 56; e.source = 'stat:temp'; e.label = T.cpu_temp || 'CPU temperature'; e.size = 30; e.font = 'sans'; e.bold = true; e.align = 'left'; break;
        case 'rect':  e.w = Math.min(120, w - x); e.h = Math.min(60, h - y); e.stroke = 2; e.fill = false; e.radius = 0; break;
        case 'line':  e.w = Math.min(160, w - x); e.h = 8; e.stroke = 2; e.dir = 'h'; break;
        case 'image': e.w = Math.min(96, w - x); e.h = Math.min(96, h - y); e.fit = 'contain'; e.dither = true; e.src = ''; break;
    }
    e.w = Math.max(e.w, 8); e.h = Math.max(e.h, 8);
    return e;
}

/* ── Data for value widgets ── */

function valueText(e) {
    var src = String(e.source || '');
    if (src.indexOf('stat:') === 0) {
        var s = dataCache.stats;
        if (!s) return '…';
        switch (src.slice(5)) {
            case 'temp':   return (s.temp != null ? s.temp : '—') + '°C';
            case 'cpu':    return (s.cpuusage != null ? s.cpuusage : '—') + '%';
            case 'mem':    return (s.memory_percentage != null ? s.memory_percentage : '—') + '%';
            case 'disk':   return (s.disk_percentage != null ? s.disk_percentage : '—') + '%';
            case 'load':   return String(s.load0 != null ? s.load0 : '—');
            case 'uptime': return String(s.uptime || '—');
        }
        return '—';
    }
    if (src.indexOf('widget:') === 0) {
        var d = dataCache.widgets[src.slice(7)];
        if (!d) return '…';
        if (d.kind === 'json') {
            if (d.value != null) return d.value + (d.unit ? ' ' + d.unit : '');
            if (d.items && d.items.length) return String(d.items[0][1]);
            return '—';
        }
        return String(d.text || '').split('\n')[0];
    }
    return '—';
}

function fetchData(force) {
    var jobs = [];
    var needStats = false, wanted = {};
    layout.elements.forEach(function (e) {
        if (e.type !== 'value') return;
        var src = String(e.source || '');
        if (src.indexOf('stat:') === 0) needStats = true;
        if (src.indexOf('widget:') === 0) wanted[src.slice(7)] = true;
    });
    if (needStats && (force || !dataCache.stats)) {
        jobs.push(post({ action: 'server_info', gumcp_background: 1 }).done(function (d) {
            if (d && d.type !== 'error') dataCache.stats = d;
        }));
    }
    Object.keys(wanted).forEach(function (id) {
        if (!force && dataCache.widgets[id]) return;
        jobs.push(post({ action: 'widget_data', id: id, force: force ? 1 : 0, gumcp_background: 1 }).done(function (r) {
            dataCache.widgets[id] = (r && r.type === 'success') ? r.data : { kind: 'text', text: '—' };
        }));
    });
    return $.when.apply($, jobs).always(render);
}

/* ── Rendering ── */

function colorOf(name) {
    var p = pal();
    for (var i = 0; i < p.length; i++) if (p[i][3] === name) return 'rgb(' + p[i][0] + ',' + p[i][1] + ',' + p[i][2] + ')';
    return 'rgb(0,0,0)';    // colour not on this panel: fall back to black
}

function font(e, size) {
    return (e.bold ? 'bold ' : '') + Math.max(6, Math.round(size)) + 'px ' + (FONTS[e.font] || FONTS.sans);
}

function wrapLines(c, text, maxW) {
    var out = [];
    String(text).split('\n').forEach(function (para) {
        var words = para.split(/(\s+)/), line = '';
        words.forEach(function (w) {
            var test = line + w;
            if (c.measureText(test).width > maxW && line.trim() !== '') { out.push(line.trimRight ? line.trimRight() : line); line = w.replace(/^\s+/, ''); }
            else line = test;
        });
        out.push(line);
    });
    return out;
}

function drawText(c, e, text, size, y0) {
    c.font = font(e, size);
    c.fillStyle = colorOf(e.color);
    // Alphabetic baseline at 0.8 em below the box top: the server renderer
    // (GD) places text by its baseline, so both use the same rule.
    c.textBaseline = 'alphabetic';
    c.textAlign = e.align === 'center' ? 'center' : (e.align === 'right' ? 'right' : 'left');
    var x = e.align === 'center' ? e.x + e.w / 2 : (e.align === 'right' ? e.x + e.w : e.x);
    var lh = size * 1.18, y = y0;
    wrapLines(c, text, e.w).forEach(function (ln) { c.fillText(ln, x, Math.round(y + size * 0.80)); y += lh; });
}

function drawElement(c, e) {
    c.save();
    c.beginPath(); c.rect(e.x, e.y, e.w, e.h); c.clip();
    switch (e.type) {
        case 'text':
            drawText(c, e, e.text || '', e.size || 20, e.y);
            break;
        case 'clock':
            drawText(c, e, formatDate(e.format || 'HH:mm', new Date(), document.documentElement.lang || undefined), e.size || 30, e.y);
            break;
        case 'value': {
            var y = e.y;
            if (e.label) {
                var ls = Math.max(8, Math.round((e.size || 30) * 0.42));
                drawText(c, { x: e.x, w: e.w, align: e.align, color: e.color, font: e.font, bold: false }, e.label, ls, y);
                y += ls * 1.25;
            }
            drawText(c, e, valueText(e), e.size || 30, y);
            break;
        }
        case 'rect': {
            var t = Math.max(1, e.stroke || 1), r = Math.max(0, Math.min(e.radius || 0, e.w / 2, e.h / 2));
            var inset = e.fill ? 0 : t / 2;
            var x = e.x + inset, yy = e.y + inset, w = e.w - inset * 2, h = e.h - inset * 2;
            c.beginPath();
            c.moveTo(x + r, yy);
            c.arcTo(x + w, yy, x + w, yy + h, r);
            c.arcTo(x + w, yy + h, x, yy + h, r);
            c.arcTo(x, yy + h, x, yy, r);
            c.arcTo(x, yy, x + w, yy, r);
            c.closePath();
            if (e.fill) { c.fillStyle = colorOf(e.color); c.fill(); }
            else { c.strokeStyle = colorOf(e.color); c.lineWidth = t; c.stroke(); }
            break;
        }
        case 'line': {
            var lt = Math.max(1, e.stroke || 1);
            c.fillStyle = colorOf(e.color);
            if (e.dir === 'v') c.fillRect(Math.round(e.x + e.w / 2 - lt / 2), e.y, lt, e.h);
            else c.fillRect(e.x, Math.round(e.y + e.h / 2 - lt / 2), e.w, lt);
            break;
        }
        case 'image': {
            var img = e.src ? imgCache[e.src] : null;
            if (!img) {
                if (e.src && !imgCache[e.src + '#loading']) {
                    imgCache[e.src + '#loading'] = true;
                    var im = new Image();
                    im.onload = function () { imgCache[e.src] = im; render(); };
                    im.src = e.src;
                }
                c.strokeStyle = 'rgb(0,0,0)'; c.lineWidth = 1;
                c.strokeRect(e.x + 0.5, e.y + 0.5, e.w - 1, e.h - 1);
                c.beginPath(); c.moveTo(e.x, e.y); c.lineTo(e.x + e.w, e.y + e.h); c.stroke();
                break;
            }
            // Draw into its own canvas so a dithered photo cannot smear into
            // the crisp text around it.
            var tmp = document.createElement('canvas');
            tmp.width = Math.max(1, Math.round(e.w)); tmp.height = Math.max(1, Math.round(e.h));
            var tc = tmp.getContext('2d');
            tc.fillStyle = '#fff'; tc.fillRect(0, 0, tmp.width, tmp.height);
            var sr = img.width / img.height, br = tmp.width / tmp.height, dw, dh;
            if ((e.fit === 'cover') === (sr > br)) { dh = tmp.height; dw = dh * sr; } else { dw = tmp.width; dh = dw / sr; }
            tc.drawImage(img, (tmp.width - dw) / 2, (tmp.height - dh) / 2, dw, dh);
            if (e.dither) {
                var id = tc.getImageData(0, 0, tmp.width, tmp.height);
                ditherFS(id.data, tmp.width, tmp.height, pal());
                tc.putImageData(id, 0, 0);
            }
            c.imageSmoothingEnabled = false;
            c.drawImage(tmp, Math.round(e.x), Math.round(e.y));
            break;
        }
    }
    c.restore();
}

function renderTo(c, w, h) {
    c.setTransform(1, 0, 0, 1, 0, 0);
    c.fillStyle = '#fff';
    c.fillRect(0, 0, w, h);
    layout.elements.forEach(function (e) { drawElement(c, e); });
    var id = c.getImageData(0, 0, w, h);
    quantize(id.data, pal());
    c.putImageData(id, 0, 0);
}

var rafPending = false;
function render() {
    if (rafPending) return;
    rafPending = true;
    root.requestAnimationFrame(function () {
        rafPending = false;
        renderTo(ctx, layout.width, layout.height);
    });
}

/* ── Stage geometry and overlay boxes ── */

function applySize() {
    canvas.width = layout.width;
    canvas.height = layout.height;
    var z = $('#ep-zoom').val();
    if (z === 'fit') {
        var avail = Math.max(200, $('#ep-stage-wrap').width() - 4);
        scale = Math.min(4, avail / layout.width);
        if (scale > 1) scale = Math.floor(scale * 4) / 4;
    } else {
        scale = parseFloat(z) || 1;
    }
    $(canvas).css({ width: layout.width * scale + 'px', height: layout.height * scale + 'px' });
    drawBoxes();
    render();
}

function drawBoxes() {
    var $ov = $('#ep-overlay').empty();
    layout.elements.forEach(function (e) {
        var $b = $('<div class="ep-box"><div class="ep-handle"></div></div>')
            .attr('data-id', e.id)
            .toggleClass('ep-selected', !!(selected && selected.id === e.id))
            .toggleClass('ep-partial', !!e.partial)
            .css({ left: e.x * scale, top: e.y * scale, width: e.w * scale, height: e.h * scale });
        $ov.append($b);
    });
}

function select(e) {
    selected = e;
    drawBoxes();
    showProps();
}

/* ── Properties panel ── */

function fillColorOptions() {
    var $c = $('#ep-p-color').empty();
    pal().forEach(function (p) {
        $('<option></option>').attr('value', p[3]).text(T[p[3]] || p[3]).appendTo($c);
    });
}

function fillSourceOptions() {
    var $s = $('#ep-p-source').empty();
    var $g1 = $('<optgroup></optgroup>').attr('label', T.stats || 'System').appendTo($s);
    var names = { temp: T.cpu_temp, cpu: T.cpu, mem: T.mem, disk: T.disk, load: T.load, uptime: T.uptime };
    STATS.forEach(function (k) { $('<option></option>').attr('value', 'stat:' + k).text(names[k] || k).appendTo($g1); });
    if (dashWidgets.length) {
        var $g2 = $('<optgroup></optgroup>').attr('label', T.widgets || 'Dashboard widgets').appendTo($s);
        dashWidgets.forEach(function (w) { $('<option></option>').attr('value', 'widget:' + w.id).text(w.title).appendTo($g2); });
    }
}

function showProps() {
    var e = selected;
    $('#ep-props-empty').toggle(!e);
    $('.ep-props-group').each(function () {
        var types = String($(this).data('types')).split(' ');
        $(this).toggle(!!e && types.indexOf(e.type) !== -1);
    });
    if (!e) return;
    $('#ep-props [data-prop]').each(function () {
        var k = $(this).data('prop'), v = e[k];
        if (this.type === 'checkbox') this.checked = !!v;
        else $(this).val(v == null ? '' : v);
    });
}

function onPropChange() {
    if (!selected) return;
    var k = $(this).data('prop'), v;
    if (this.type === 'checkbox') v = this.checked;
    else if (this.type === 'number') { v = parseInt(this.value, 10); if (isNaN(v)) return; }
    else v = this.value;
    if (k === 'w' || k === 'h') v = Math.max(2, v);
    selected[k] = v;
    setDirty();
    if (k === 'source') fetchData(false);
    drawBoxes();
    render();
}

/* ── Adding, moving, resizing ── */

function addElement(type, x, y) {
    if (type === 'image') { pendingImagePos = { x: x, y: y }; $('#ep-image-file').val('').click(); return; }
    var e = makeElement(type, snap(x), snap(y));
    layout.elements.push(e);
    setDirty();
    select(e);
    if (type === 'value') fetchData(false);
    render();
}

var pendingImagePos = null;
function onImageFile() {
    var f = this.files && this.files[0];
    if (!f) return;
    if (f.size > 5 * 1024 * 1024) { status(T.too_big || 'Image too large', true); return; }
    var reader = new FileReader();
    reader.onload = function () {
        var img = new Image();
        img.onload = function () {
            // Scale down on the way in: the layout is stored as JSON, and a
            // panel never needs more pixels than it has.
            var max = Math.max(layout.width, layout.height);
            var k = Math.min(1, max / Math.max(img.width, img.height));
            var cw = Math.max(1, Math.round(img.width * k)), ch = Math.max(1, Math.round(img.height * k));
            var cv = document.createElement('canvas'); cv.width = cw; cv.height = ch;
            cv.getContext('2d').drawImage(img, 0, 0, cw, ch);
            var pos = pendingImagePos || { x: 8, y: 8 };
            var e = makeElement('image', snap(pos.x), snap(pos.y));
            e.src = cv.toDataURL('image/png');
            var fitK = Math.min(1, (layout.width - e.x) / cw, (layout.height - e.y) / ch);
            e.w = Math.max(8, Math.round(cw * fitK)); e.h = Math.max(8, Math.round(ch * fitK));
            layout.elements.push(e);
            setDirty();
            select(e);
            render();
            status(T.size_note || '');
        };
        img.src = reader.result;
    };
    reader.readAsDataURL(f);
}

var drag = null;
function onBoxDown(ev) {
    var $b = $(ev.target).closest('.ep-box');
    if (!$b.length) { if (ev.target === document.getElementById('ep-overlay')) select(null); return; }
    var id = String($b.data('id'));
    var e = null;
    layout.elements.forEach(function (x) { if (x.id === id) e = x; });
    if (!e) return;
    ev.preventDefault();
    select(e);
    drag = { e: e, mode: $(ev.target).hasClass('ep-handle') ? 'resize' : 'move',
             sx: ev.clientX, sy: ev.clientY, ox: e.x, oy: e.y, ow: e.w, oh: e.h };
}
function onMove(ev) {
    if (!drag) return;
    var dx = (ev.clientX - drag.sx) / scale, dy = (ev.clientY - drag.sy) / scale, e = drag.e;
    if (drag.mode === 'move') {
        e.x = Math.max(-e.w + 4, Math.min(layout.width - 4, snap(drag.ox + dx)));
        e.y = Math.max(-e.h + 4, Math.min(layout.height - 4, snap(drag.oy + dy)));
    } else {
        e.w = Math.max(4, snap(drag.ow + dx));
        e.h = Math.max(4, snap(drag.oh + dy));
    }
    setDirty();
    $('#ep-overlay .ep-box[data-id="' + e.id + '"]').css({ left: e.x * scale, top: e.y * scale, width: e.w * scale, height: e.h * scale });
    render();
}
function onUp() {
    if (!drag) return;
    drag = null;
    showProps();
}

function onKey(ev) {
    if (!selected) return;
    var tag = (ev.target.tagName || '').toLowerCase();
    if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
    var step = ev.shiftKey ? 10 : 1, k = ev.key;
    if (k === 'Delete' || k === 'Backspace') { removeSelected(); ev.preventDefault(); return; }
    var moves = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] };
    if (!moves[k]) return;
    selected.x += moves[k][0]; selected.y += moves[k][1];
    ev.preventDefault();
    setDirty(); drawBoxes(); showProps(); render();
}

function removeSelected() {
    if (!selected) return;
    layout.elements = layout.elements.filter(function (x) { return x !== selected; });
    setDirty(); select(null); render();
}

/* ── Layout settings ── */

function loadLayoutIntoForm() {
    $('#ep-name').val(layout.name);
    $('#ep-width').val(layout.width);
    $('#ep-height').val(layout.height);
    $('#ep-palette').val(layout.palette);
    $('#ep-rotate').val(String(layout.rotate || 0));
    var key = layout.width + 'x' + layout.height;
    $('#ep-preset').val($('#ep-preset option[value="' + key + '"]').length ? key : 'custom');
    $('#ep-delete-btn').toggle(!!layout.id);
    $('#ep-push').val(layout.push || '');
    $('#ep-driver').val(layout.driver || '');
    showDriverInfo();
    $('#ep-server-preview').hide();
    fillColorOptions();
    buildDownloadMenu();
    showOutputs(layout.outputs, null);
    select(null);
    applySize();
    fetchData(false);
}

function onSettingsChange() {
    var id = this.id;
    if (id === 'ep-preset') {
        var v = $(this).val();
        if (v !== 'custom') {
            var p = v.split('x');
            $('#ep-width').val(p[0]); $('#ep-height').val(p[1]);
        }
    }
    if (id === 'ep-width' || id === 'ep-height') $('#ep-preset').val('custom');
    layout.name = $.trim($('#ep-name').val());
    layout.width = Math.max(32, Math.min(2000, parseInt($('#ep-width').val(), 10) || 296));
    layout.height = Math.max(32, Math.min(2000, parseInt($('#ep-height').val(), 10) || 128));
    layout.palette = $('#ep-palette').val();
    layout.rotate = parseInt($('#ep-rotate').val(), 10) || 0;
    setDirty();
    if (id === 'ep-palette') { fillColorOptions(); buildDownloadMenu(); showProps(); }
    if (id !== 'ep-name' && id !== 'ep-rotate') applySize();
}

function refreshLayoutSelect(selectId) {
    var $s = $('#ep-layout-select').empty();
    layouts.forEach(function (l) { $('<option></option>').attr('value', l.id).text(l.name).appendTo($s); });
    if (!layout.id) $('<option value=""></option>').text(layout.name + ' *').appendTo($s);
    $s.val(selectId || layout.id || '');
}

/* ── Rendering on the Pi and scheduling ── */

var renderScript = '', pushScripts = [], drivers = {};

function fillDriverOptions() {
    var $d = $('#ep-driver').empty();
    $('<option value=""></option>').text(T.driver_none || 'Not listed').appendTo($d);
    Object.keys(drivers).forEach(function (k) {
        var d = drivers[k];
        $('<option></option>').attr('value', k).text(d[0] + ' — ' + d[1] + ' × ' + d[2] + '  (' + k + ')').appendTo($d);
    });
}

function showDriverInfo() {
    var d = drivers[layout.driver || ''];
    var t = !d ? '' : (d[4] === 'frame' ? T.supports_frame : (d[4] === 'region' ? T.supports_region : T.supports_none));
    $('#ep-driver-info').text(t || '');
}

function onDriverChange() {
    layout.driver = $('#ep-driver').val();
    var d = drivers[layout.driver];
    if (d) {
        // Match the panel: size (keeping the orientation already chosen) and colours.
        var portrait = layout.height > layout.width;
        layout.width = portrait ? d[2] : d[1];
        layout.height = portrait ? d[1] : d[2];
        layout.palette = d[3];
        $('#ep-width').val(layout.width); $('#ep-height').val(layout.height);
        $('#ep-palette').val(layout.palette);
        var key = layout.width + 'x' + layout.height;
        $('#ep-preset').val($('#ep-preset option[value="' + key + '"]').length ? key : 'custom');
        fillColorOptions(); buildDownloadMenu(); applySize();
    }
    setDirty();
    showDriverInfo();
}



function fillPushOptions() {
    var $p = $('#ep-push').empty();
    $('<option value=""></option>').text(T.none || '— none —').appendTo($p);
    pushScripts.forEach(function (n) { $('<option></option>').attr('value', n).text(n).appendTo($p); });
}

function renderOnPi() {
    var d = $.Deferred();
    saveLayout().done(function (r) {
        if (!r || r.type !== 'success') { d.reject(); return; }
        post({ action: 'epaper_render', id: layout.id }).done(function (r2) {
            if (!r2 || r2.type !== 'success') { status((r2 && r2.message) || 'Failed', true); d.reject(); return; }
            layout.outputs = r2.outputs;
            layouts.forEach(function (l) { if (l.id === layout.id) l.outputs = r2.outputs; });
            showOutputs(r2.outputs, r2.dir);
            $('#ep-server-preview').show().find('img').attr('src', r2.preview);
            status(T.rendered || 'Rendered on the Pi.');
            d.resolve();
        }).fail(function () { status('Request failed', true); d.reject(); });
    }).fail(function () { d.reject(); });
    return d.promise();
}

function scheduleOnPi() {
    if ($('#ep-refresh-kind').val() === 'partial' && !layout.elements.some(function (e) { return e.partial; })) {
        status(T.no_partial || 'Mark a widget for partial refresh first.', true);
        return;
    }
    var $b = $('#ep-schedule-btn').prop('disabled', true);
    // Render once first: that creates the output files with permissions the
    // cron job (running as the SSH user) can overwrite.
    renderOnPi().done(function () {
        var partial = $('#ep-refresh-kind').val() === 'partial';
        var cmd = "php '" + renderScript + "' " + layout.id + (partial ? ' --partial' : '') + ' >/dev/null 2>&1';
        post({ action: 'cron_add', schedule: $('#ep-schedule').val(), command: cmd }).done(function (r) {
            if (!r || r.type !== 'success') { status((r && r.message) || 'Failed', true); return; }
            status(T.scheduled || 'Scheduled.');
        }).fail(function () { status('Request failed', true); })
          .always(function () { $b.prop('disabled', false); });
    }).fail(function () { $b.prop('disabled', false); });
}

function confirmDiscard() {
    return !dirty || root.confirm(T.unsaved || 'Discard unsaved changes to this layout?');
}

/* ── Output ── */

function rotatedCanvas() {
    var src = document.createElement('canvas');
    src.width = layout.width; src.height = layout.height;
    renderTo(src.getContext('2d'), layout.width, layout.height);
    var r = layout.rotate || 0;
    if (!r) return src;
    var out = document.createElement('canvas');
    var swap = r === 90 || r === 270;
    out.width = swap ? src.height : src.width;
    out.height = swap ? src.width : src.height;
    var oc = out.getContext('2d');
    oc.imageSmoothingEnabled = false;
    oc.translate(out.width / 2, out.height / 2);
    oc.rotate(r * Math.PI / 180);
    oc.drawImage(src, -src.width / 2, -src.height / 2);
    return out;
}

/* All files for the current palette, as { suffix: Uint8Array } */
function buildOutputs() {
    var cv = rotatedCanvas();
    var w = cv.width, h = cv.height;
    var data = cv.getContext('2d').getImageData(0, 0, w, h).data;
    var b64 = cv.toDataURL('image/png').split(',')[1];
    var bin = atob(b64), png = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) png[i] = bin.charCodeAt(i);
    var out = { '.png': png };
    var p = layout.palette;
    if (p === 'bw') {
        out['.bmp'] = bmp1(data, w, h, function (r, g, b) { return r > 127 || g > 127 || b > 127; });
    } else if (p === 'bwr' || p === 'bwy') {
        // Two layers, as 3-colour drivers take them: black pixels in one, the
        // colour pixels (drawn black) in the other.
        out['-black.bmp'] = bmp1(data, w, h, function (r, g, b) { return !(r < 128 && g < 128 && b < 128); });
        out['-color.bmp'] = bmp1(data, w, h, function (r, g, b) { return !(r > 127 && (p === 'bwr' ? g < 128 : g > 127) && b < 128); });
    }
    return out;
}

function toB64(u8) {
    var s = '', chunk = 0x8000;
    for (var i = 0; i < u8.length; i += chunk) s += String.fromCharCode.apply(null, u8.subarray(i, i + chunk));
    return btoa(s);
}

function buildDownloadMenu() {
    var $m = $('#ep-download-menu').empty();
    var items = [['.png', T.dl_png || 'PNG']];
    if (layout.palette === 'bw') items.push(['.bmp', T.dl_bmp || '1-bit BMP']);
    if (layout.palette === 'bwr' || layout.palette === 'bwy') {
        items.push(['-black.bmp', T.dl_black || 'BMP — black layer']);
        items.push(['-color.bmp', T.dl_color || 'BMP — colour layer']);
    }
    items.forEach(function (it) {
        $('<li><a href="#"></a></li>').appendTo($m).find('a').text(it[1]).on('click', function (ev) {
            ev.preventDefault();
            var files = buildOutputs();
            var blob = new Blob([files[it[0]]], { type: it[0].slice(-3) === 'png' ? 'image/png' : 'image/bmp' });
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = (layout.name || 'epaper').replace(/[^A-Za-z0-9._-]+/g, '-') + it[0];
            document.body.appendChild(a); a.click(); a.remove();
            setTimeout(function () { URL.revokeObjectURL(a.href); }, 2000);
        });
    });
}

function showOutputs(outputs, dir) {
    var $o = $('#ep-outputs');
    if (!outputs || !Object.keys(outputs).length) { $o.hide(); return; }
    var esc = function (s) { return $('<div>').text(s).html(); };
    var d = dir || epDir;
    var html = '<strong>' + esc(T.stored || 'Image saved on the Pi:') + '</strong><br>';
    Object.keys(outputs).forEach(function (n) {
        var t = new Date(outputs[n][1] * 1000);
        html += '<code>' + esc(d + '/' + n) + '</code> <span class="text-muted">(' + Math.round(outputs[n][0] / 1024 * 10) / 10 + ' KB, '
              + esc(t.toLocaleString()) + ')</span><br>';
    });
    $o.html(html).show();
}

var epDir = '';

function saveLayout() {
    var data = { action: 'epaper_save', id: layout.id, name: layout.name || T.untitled || 'Untitled',
                 width: layout.width, height: layout.height, palette: layout.palette,
                 rotate: layout.rotate || 0, elements: JSON.stringify(layout.elements),
                 lang: (document.documentElement.lang || 'en').slice(0, 2), push: layout.push || '',
                 driver: layout.driver || '' };
    var $b = $('#ep-save-btn').prop('disabled', true);
    return post(data).done(function (r) {
        if (!r || r.type !== 'success') { status((r && r.message) || 'Failed', true); return; }
        var saved = r.layout, found = false;
        saved.outputs = layout.outputs;
        layouts = layouts.map(function (l) { if (l.id === saved.id) { found = true; return saved; } return l; });
        if (!found) layouts.push(saved);
        layout.id = saved.id;
        dirty = false;
        refreshLayoutSelect(saved.id);
        $('#ep-delete-btn').show();
        status(T.saved || 'Layout saved.');
    }).fail(function () { status('Request failed', true); })
      .always(function () { $b.prop('disabled', false); });
}

function storeImage() {
    var $b = $('#ep-store-btn').prop('disabled', true);
    fetchData(true).always(function () {
        saveLayout().done(function (r) {
            if (!r || r.type !== 'success') { $b.prop('disabled', false); return; }
            var files = buildOutputs(), data = { action: 'epaper_store', id: layout.id };
            Object.keys(files).forEach(function (suffix) {
                data['file' + suffix.replace(/[.-]/g, '_')] = toB64(files[suffix]);
            });
            post(data).done(function (r2) {
                if (!r2 || r2.type !== 'success') { status((r2 && r2.message) || 'Failed', true); return; }
                layout.outputs = r2.outputs;
                layouts.forEach(function (l) { if (l.id === layout.id) l.outputs = r2.outputs; });
                showOutputs(r2.outputs, r2.dir);
                status(r2.message);
            }).fail(function () { status('Request failed', true); })
              .always(function () { $b.prop('disabled', false); });
        }).fail(function () { $b.prop('disabled', false); });
    });
}

/* ── Wiring ── */

$(function () {
    layout = newLayout();

    $('#ep-overlay').on('pointerdown', onBoxDown);
    $(document).on('pointermove', onMove).on('pointerup pointercancel', onUp).on('keydown', onKey);
    $(root).on('resize', function () { if ($('#ep-zoom').val() === 'fit') applySize(); });
    $(root).on('beforeunload', function (ev) { if (dirty) { ev.preventDefault(); return ''; } });

    // Palette → display. Pointer events rather than HTML5 drag-and-drop, which
    // does not work on phones and tablets. A press without movement is a click
    // and adds the widget at a default position.
    $('.ep-tool').on('pointerdown', function (ev) {
        ev.preventDefault();
        var type = $(this).data('type'), sx = ev.clientX, sy = ev.clientY, $ghost = null;
        var label = $(this).text();
        function move(e) {
            if (!$ghost && Math.abs(e.clientX - sx) + Math.abs(e.clientY - sy) < 6) return;
            if (!$ghost) {
                $ghost = $('<div class="label label-primary"></div>').text(label)
                    .css({ position: 'fixed', zIndex: 2000, pointerEvents: 'none', padding: '6px 10px' }).appendTo('body');
            }
            $ghost.css({ left: e.clientX + 8, top: e.clientY + 8 });
            var r = canvas.getBoundingClientRect();
            var over = e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
            $('#ep-stage-wrap').toggleClass('ep-drop', over);
        }
        function up(e) {
            $(document).off('pointermove', move).off('pointerup pointercancel', up);
            $('#ep-stage-wrap').removeClass('ep-drop');
            if (!$ghost) {
                var n = layout.elements.length;
                addElement(type, 8 + (n % 6) * 8, 8 + (n % 6) * 8);
                return;
            }
            $ghost.remove();
            var r = canvas.getBoundingClientRect();
            if (e.type === 'pointerup' && e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom) {
                addElement(type, (e.clientX - r.left) / scale, (e.clientY - r.top) / scale);
            }
        }
        $(document).on('pointermove', move).on('pointerup pointercancel', up);
    }).attr('draggable', 'false');
    $('#ep-image-file').on('change', onImageFile);

    $('#ep-props').on('input change', '[data-prop]', onPropChange);
    $('#ep-remove-btn').on('click', removeSelected);
    $('#ep-dup-btn').on('click', function () {
        if (!selected) return;
        var c = JSON.parse(JSON.stringify(selected));
        c.id = uid(); c.x += 8; c.y += 8;
        layout.elements.push(c); setDirty(); select(c); render();
    });
    $('#ep-front-btn').on('click', function () {
        if (!selected) return;
        layout.elements = layout.elements.filter(function (x) { return x !== selected; }).concat([selected]);
        setDirty(); drawBoxes(); render();
    });

    $('#ep-name, #ep-width, #ep-height, #ep-preset, #ep-palette, #ep-rotate').on('change input', onSettingsChange);
    $('#ep-zoom').on('change', applySize);
    $('#ep-refresh-btn').on('click', function () {
        var $b = $(this).prop('disabled', true);
        fetchData(true).always(function () { $b.prop('disabled', false); });
    });
    $('#ep-save-btn').on('click', saveLayout);
    $('#ep-push').on('change', function () { layout.push = $(this).val(); setDirty(); });
    $('#ep-driver').on('change', onDriverChange);
    $('#ep-render-btn').on('click', function () {
        var $b = $(this).prop('disabled', true);
        renderOnPi().always(function () { $b.prop('disabled', false); });
    });
    $('#ep-schedule-btn').on('click', scheduleOnPi);
    $('#ep-store-btn').on('click', storeImage);

    $('#ep-new-btn').on('click', function () {
        if (!confirmDiscard()) return;
        layout = newLayout(); dirty = false;
        refreshLayoutSelect(''); loadLayoutIntoForm();
    });
    $('#ep-delete-btn').on('click', function () {
        if (!layout.id || !root.confirm(T.confirm_del || 'Delete this layout?')) return;
        post({ action: 'epaper_delete', id: layout.id }).done(function (r) {
            if (!r || r.type !== 'success') { status((r && r.message) || 'Failed', true); return; }
            layouts = layouts.filter(function (l) { return l.id !== layout.id; });
            layout = layouts.length ? JSON.parse(JSON.stringify(layouts[0])) : newLayout();
            dirty = false;
            refreshLayoutSelect(layout.id); loadLayoutIntoForm();
        });
    });
    $('#ep-layout-select').on('change', function () {
        var id = $(this).val();
        if (!confirmDiscard()) { $(this).val(layout.id || ''); return; }
        layouts.forEach(function (l) { if (l.id === id) layout = JSON.parse(JSON.stringify(l)); });
        dirty = false;
        loadLayoutIntoForm();
    });

    if (document.fonts && document.fonts.load) {
        var loads = [];
        ['GumcpSans', 'GumcpSerif', 'GumcpMono'].forEach(function (f) {
            loads.push(document.fonts.load('16px ' + f), document.fonts.load('bold 16px ' + f));
        });
        Promise.all(loads.map(function (p) { return p.catch(function () {}); })).then(function () { if (layout) render(); });
    }

    // Clocks tick on screen; once a minute is enough for HH:mm.
    setInterval(function () {
        if (layout.elements.some(function (e) { return e.type === 'clock'; })) render();
    }, 30000);

    $.when(
        post({ action: 'epaper_list' }).done(function (r) {
            if (r && r.type === 'success') {
                layouts = r.layouts || []; epDir = r.dir || '';
                renderScript = r.render_script || ''; pushScripts = r.scripts || []; drivers = r.drivers || {};
                var missing = r.render_missing || [];
                if (missing.length) {
                    $('#ep-render-missing').show().text((T.missing || 'Rendering on the Pi needs:') + ' ' + missing.join(', '));
                    $('#ep-render-controls').hide();
                }
            }
        }),
        post({ action: 'widget_list', gumcp_background: 1 }).done(function (r) {
            if (r && r.type === 'success') dashWidgets = r.widgets || [];
        })
    ).always(function () {
        fillSourceOptions();
        fillPushOptions();
        fillDriverOptions();
        if (layouts.length) layout = JSON.parse(JSON.stringify(layouts[0]));
        refreshLayoutSelect(layout.id);
        loadLayoutIntoForm();
    });
});

})(typeof window !== 'undefined' ? window : this);
