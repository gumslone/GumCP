<?php
declare(strict_types=1);

$active_page = 'epaper';

require_once('./include/init.php');

$page_title = 'E-Paper';
require_once('./include/header.php');

function ep_t(string $key, string $default): string {
    return htmlspecialchars(t($key, $default), ENT_QUOTES, 'UTF-8');
}
?>
<style>
    @font-face { font-family: 'GumcpSans';  src: url('./epaper-font.php?f=sans') format('truetype'); font-weight: normal; }
    @font-face { font-family: 'GumcpSans';  src: url('./epaper-font.php?f=sans-bold') format('truetype'); font-weight: bold; }
    @font-face { font-family: 'GumcpSerif'; src: url('./epaper-font.php?f=serif') format('truetype'); font-weight: normal; }
    @font-face { font-family: 'GumcpSerif'; src: url('./epaper-font.php?f=serif-bold') format('truetype'); font-weight: bold; }
    @font-face { font-family: 'GumcpMono';  src: url('./epaper-font.php?f=mono') format('truetype'); font-weight: normal; }
    @font-face { font-family: 'GumcpMono';  src: url('./epaper-font.php?f=mono-bold') format('truetype'); font-weight: bold; }
    #ep-stage-wrap { background: #e9e9e9; padding: 16px; border-radius: 4px; overflow: auto; text-align: center; }
    #ep-stage { position: relative; display: inline-block; box-shadow: 0 1px 6px rgba(0,0,0,.25); touch-action: none; }
    #ep-canvas { display: block; image-rendering: pixelated; image-rendering: crisp-edges; background: #fff; }
    .ep-box { position: absolute; box-sizing: border-box; border: 1px dashed transparent; cursor: move; }
    .ep-box:hover { border-color: rgba(51,122,183,.6); }
    .ep-box.ep-selected { border: 1px solid #337ab7; background: rgba(51,122,183,.06); }
    .ep-box.ep-partial { border: 1px dashed #e67e22; }
    .ep-box.ep-partial::after { content: "\f0e7"; font-family: FontAwesome; position: absolute; top: -9px; left: -9px;
                                width: 16px; height: 16px; line-height: 16px; font-size: 10px; text-align: center;
                                color: #fff; background: #e67e22; border-radius: 50%; }
    .ep-handle { position: absolute; right: -6px; bottom: -6px; width: 12px; height: 12px; background: #337ab7;
                 border: 2px solid #fff; border-radius: 2px; cursor: nwse-resize; display: none; }
    .ep-selected .ep-handle { display: block; }
    .ep-tool { display: block; width: 100%; text-align: left; margin-bottom: 6px; cursor: grab; }
    .ep-props-group { display: none; }
    #ep-stage-wrap.ep-drop { outline: 2px dashed #337ab7; }
    .ep-tool { touch-action: none; user-select: none; }
    html.gumcp-dark #ep-stage-wrap { background: #16181b; }
</style>

<script>
    var CSRF_TOKEN = <?php echo json_encode($_SESSION['csrf_token']); ?>;
</script>

<div class="page-header">
    <h1><i class="fa fa-picture-o"></i> <?php echo ep_t('epaper.title', 'E-Paper Designer'); ?></h1>
</div>

<p class="text-muted">
    <?php echo ep_t('epaper.intro',
        'Drag widgets onto the display, then render an image in the exact colours of your e-paper panel. '
        . 'Rendered images are saved on the Pi, ready for a script to push to the display.'); ?>
</p>

<div class="row">
    <!-- Layout + display settings, widget palette -->
    <div class="col-md-3">
        <div class="panel panel-default">
            <div class="panel-heading"><i class="fa fa-folder-open-o"></i> <?php echo ep_t('epaper.layout', 'Layout'); ?></div>
            <div class="panel-body">
                <div class="form-group">
                    <select class="form-control input-sm" id="ep-layout-select" aria-label="<?php echo ep_t('epaper.layout', 'Layout'); ?>"></select>
                </div>
                <div class="form-group">
                    <label for="ep-name" class="small"><?php echo ep_t('epaper.name', 'Name'); ?></label>
                    <input type="text" class="form-control input-sm" id="ep-name" maxlength="60">
                </div>
                <div class="form-group">
                    <label for="ep-driver" class="small"><?php echo ep_t('epaper.driver', 'Panel (Waveshare driver)'); ?></label>
                    <select class="form-control input-sm" id="ep-driver"></select>
                    <small class="help-block" id="ep-driver-info" style="margin-bottom:0"></small>
                </div>
                <div class="form-group">
                    <label for="ep-preset" class="small"><?php echo ep_t('epaper.display', 'Display'); ?></label>
                    <select class="form-control input-sm" id="ep-preset">
                        <option value="200x200">1.54" — 200 × 200</option>
                        <option value="250x122">2.13" — 250 × 122</option>
                        <option value="296x152">2.66" — 296 × 152</option>
                        <option value="296x128" selected>2.9" — 296 × 128</option>
                        <option value="400x300">4.2" — 400 × 300</option>
                        <option value="600x448">5.65" — 600 × 448</option>
                        <option value="648x480">5.83" — 648 × 480</option>
                        <option value="800x480">7.5" / 7.3" — 800 × 480</option>
                        <option value="880x528">7.5" HD — 880 × 528</option>
                        <option value="custom"><?php echo ep_t('epaper.custom', 'Custom size'); ?></option>
                    </select>
                </div>
                <div class="row">
                    <div class="col-xs-6 form-group">
                        <label for="ep-width" class="small"><?php echo ep_t('epaper.width', 'Width'); ?></label>
                        <input type="number" class="form-control input-sm" id="ep-width" min="32" max="2000">
                    </div>
                    <div class="col-xs-6 form-group">
                        <label for="ep-height" class="small"><?php echo ep_t('epaper.height', 'Height'); ?></label>
                        <input type="number" class="form-control input-sm" id="ep-height" min="32" max="2000">
                    </div>
                </div>
                <div class="form-group">
                    <label for="ep-palette" class="small"><?php echo ep_t('epaper.colours', 'Colours'); ?></label>
                    <select class="form-control input-sm" id="ep-palette">
                        <option value="bw"><?php echo ep_t('epaper.pal_bw', 'Black / white'); ?></option>
                        <option value="bwr"><?php echo ep_t('epaper.pal_bwr', 'Black / white / red'); ?></option>
                        <option value="bwy"><?php echo ep_t('epaper.pal_bwy', 'Black / white / yellow'); ?></option>
                        <option value="7c"><?php echo ep_t('epaper.pal_7c', '7 colours (ACeP)'); ?></option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="ep-rotate" class="small"><?php echo ep_t('epaper.rotate', 'Rotate saved image'); ?></label>
                    <select class="form-control input-sm" id="ep-rotate">
                        <option value="0">0°</option>
                        <option value="90">90°</option>
                        <option value="180">180°</option>
                        <option value="270">270°</option>
                    </select>
                    <small class="help-block" style="margin-bottom:0"><?php echo ep_t('epaper.rotate_hint', 'Many panels expect portrait data even when mounted in landscape.'); ?></small>
                </div>
                <button type="button" class="btn btn-default btn-sm" id="ep-new-btn"><i class="fa fa-file-o"></i> <?php echo ep_t('epaper.new', 'New'); ?></button>
                <button type="button" class="btn btn-danger btn-sm" id="ep-delete-btn"><i class="fa fa-trash"></i> <?php echo ep_t('epaper.delete', 'Delete'); ?></button>
            </div>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading"><i class="fa fa-th-large"></i> <?php echo ep_t('epaper.widgets', 'Widgets'); ?></div>
            <div class="panel-body">
                <p class="small text-muted" style="margin-top:0"><?php echo ep_t('epaper.drag_hint', 'Drag onto the display, or click to add.'); ?></p>
                <button type="button" class="btn btn-default btn-sm ep-tool" data-type="text"><i class="fa fa-font"></i> <?php echo ep_t('epaper.w_text', 'Text'); ?></button>
                <button type="button" class="btn btn-default btn-sm ep-tool" data-type="clock"><i class="fa fa-clock-o"></i> <?php echo ep_t('epaper.w_clock', 'Clock / date'); ?></button>
                <button type="button" class="btn btn-default btn-sm ep-tool" data-type="value"><i class="fa fa-tachometer"></i> <?php echo ep_t('epaper.w_value', 'Data value'); ?></button>
                <button type="button" class="btn btn-default btn-sm ep-tool" data-type="rect"><i class="fa fa-square-o"></i> <?php echo ep_t('epaper.w_rect', 'Box'); ?></button>
                <button type="button" class="btn btn-default btn-sm ep-tool" data-type="line"><i class="fa fa-minus"></i> <?php echo ep_t('epaper.w_line', 'Line'); ?></button>
                <button type="button" class="btn btn-default btn-sm ep-tool" data-type="image"><i class="fa fa-image"></i> <?php echo ep_t('epaper.w_image', 'Image'); ?></button>
                <input type="file" id="ep-image-file" accept="image/*" style="display:none">
            </div>
        </div>
    </div>

    <!-- Stage -->
    <div class="col-md-6">
        <div class="form-inline" style="margin-bottom:10px">
            <label class="small" for="ep-zoom"><?php echo ep_t('epaper.zoom', 'Zoom'); ?></label>
            <select class="form-control input-sm" id="ep-zoom">
                <option value="fit" selected><?php echo ep_t('epaper.fit', 'Fit'); ?></option>
                <option value="1">100 %</option>
                <option value="2">200 %</option>
                <option value="3">300 %</option>
            </select>
            <label class="small" style="margin-left:10px; font-weight:normal">
                <input type="checkbox" id="ep-snap" checked> <?php echo ep_t('epaper.snap', 'Snap to grid'); ?>
            </label>
            <button type="button" class="btn btn-default btn-sm pull-right" id="ep-refresh-btn"
                    title="<?php echo ep_t('epaper.refresh_hint', 'Fetch fresh data for data widgets'); ?>">
                <i class="fa fa-refresh"></i> <?php echo ep_t('epaper.refresh', 'Refresh data'); ?>
            </button>
        </div>
        <div id="ep-stage-wrap">
            <div id="ep-stage">
                <canvas id="ep-canvas" width="296" height="128"></canvas>
                <div id="ep-overlay" style="position:absolute; left:0; top:0; right:0; bottom:0"></div>
            </div>
        </div>
        <p class="small text-muted" style="margin-top:6px">
            <?php echo ep_t('epaper.preview_hint', 'The display shows exactly what will be saved: every pixel already in the panel\'s colours. Arrow keys nudge the selected widget, Delete removes it.'); ?>
        </p>

        <div style="margin-top:10px">
            <button type="button" class="btn btn-primary" id="ep-save-btn"><i class="fa fa-save"></i> <?php echo ep_t('epaper.save', 'Save layout'); ?></button>
            <button type="button" class="btn btn-success" id="ep-store-btn"><i class="fa fa-upload"></i> <?php echo ep_t('epaper.store', 'Save image on the Pi'); ?></button>
            <div class="btn-group">
                <button type="button" class="btn btn-default dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                    <i class="fa fa-download"></i> <?php echo ep_t('epaper.download', 'Download'); ?> <span class="caret"></span>
                </button>
                <ul class="dropdown-menu" id="ep-download-menu"></ul>
            </div>
            <span id="ep-status" class="text-muted" style="margin-left:8px"></span>
        </div>
        <div id="ep-outputs" class="small" style="margin-top:10px; display:none"></div>

        <div class="panel panel-default" style="margin-top:14px">
            <div class="panel-heading"><i class="fa fa-clock-o"></i> <?php echo ep_t('epaper.onpi', 'Refresh on the Pi'); ?></div>
            <div class="panel-body">
                <p class="small text-muted" style="margin-top:0"><?php echo ep_t('epaper.onpi_hint',
                    'The Pi can re-render this layout on a schedule with fresh data, and run a script to push it to the panel — no browser needed.'); ?></p>
                <div class="alert alert-warning small" id="ep-render-missing" style="display:none; margin-bottom:10px"></div>
                <div id="ep-render-controls">
                    <div class="form-group">
                        <label class="small" for="ep-push"><?php echo ep_t('epaper.push', 'Then run push script'); ?></label>
                        <select class="form-control input-sm" id="ep-push"></select>
                        <small class="help-block" style="margin-bottom:0"><?php echo ep_t('epaper.push_hint', 'Gets the layout id as its argument. Start from the epaper-push.py example in the Script Editor.'); ?></small>
                    </div>
                    <div class="form-inline">
                        <button type="button" class="btn btn-default btn-sm" id="ep-render-btn"><i class="fa fa-cogs"></i> <?php echo ep_t('epaper.render_now', 'Render on the Pi now'); ?></button>
                        <select class="form-control input-sm" id="ep-refresh-kind" aria-label="<?php echo ep_t('epaper.refresh_kind', 'Refresh'); ?>">
                            <option value="full"><?php echo ep_t('epaper.kind_full', 'Full refresh'); ?></option>
                            <option value="partial"><?php echo ep_t('epaper.kind_partial', 'Partial widgets only'); ?></option>
                        </select>
                        <select class="form-control input-sm" id="ep-schedule" aria-label="<?php echo ep_t('epaper.schedule', 'Schedule'); ?>">
                            <option value="* * * * *"><?php echo ep_t('epaper.every1', 'Every minute'); ?></option>
                            <option value="*/2 * * * *"><?php echo ep_t('epaper.every2', 'Every 2 minutes'); ?></option>
                            <option value="*/5 * * * *"><?php echo ep_t('epaper.every5', 'Every 5 minutes'); ?></option>
                            <option value="*/15 * * * *" selected><?php echo ep_t('epaper.every15', 'Every 15 minutes'); ?></option>
                            <option value="0 * * * *"><?php echo ep_t('epaper.hourly', 'Every hour'); ?></option>
                            <option value="0 6 * * *"><?php echo ep_t('epaper.daily6', 'Every day at 06:00'); ?></option>
                        </select>
                        <button type="button" class="btn btn-primary btn-sm" id="ep-schedule-btn"><i class="fa fa-calendar-plus-o"></i> <?php echo ep_t('epaper.schedule', 'Schedule'); ?></button>
                    </div>
                    <p class="small text-muted" style="margin:8px 0 0"><?php echo ep_t('epaper.schedule_hint', 'Scheduled jobs appear under System → Cron, where you can remove them.'); ?></p>
                    <p class="small text-muted" style="margin:4px 0 0"><i class="fa fa-bolt"></i> <?php echo ep_t('epaper.partial_hint',
                        'Typical setup: partial widgets every minute, plus a full refresh every hour to clear ghosting. A partial run that changes nothing pushes nothing.'); ?></p>
                    <div id="ep-server-preview" style="display:none; margin-top:10px">
                        <p class="small" style="margin-bottom:4px"><strong><?php echo ep_t('epaper.server_render', 'Rendered on the Pi:'); ?></strong></p>
                        <img alt="" style="max-width:100%; border:1px solid #ccc; image-rendering:pixelated">
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Properties of the selected widget -->
    <div class="col-md-3">
        <div class="panel panel-default">
            <div class="panel-heading"><i class="fa fa-sliders"></i> <?php echo ep_t('epaper.props', 'Properties'); ?></div>
            <div class="panel-body" id="ep-props">
                <p class="text-muted small" id="ep-props-empty"><?php echo ep_t('epaper.props_empty', 'Select a widget on the display to edit it.'); ?></p>

                <div class="ep-props-group" data-types="text">
                    <div class="form-group">
                        <label class="small" for="ep-p-text"><?php echo ep_t('epaper.p_text', 'Text'); ?></label>
                        <textarea class="form-control input-sm" id="ep-p-text" data-prop="text" rows="2"></textarea>
                    </div>
                </div>
                <div class="ep-props-group" data-types="clock">
                    <div class="form-group">
                        <label class="small" for="ep-p-format"><?php echo ep_t('epaper.p_format', 'Format'); ?></label>
                        <input type="text" class="form-control input-sm" id="ep-p-format" data-prop="format" list="ep-formats">
                        <datalist id="ep-formats">
                            <option value="HH:mm"><option value="HH:mm:ss"><option value="DD.MM.YYYY">
                            <option value="ddd, DD MMM"><option value="dddd"><option value="YYYY-MM-DD HH:mm">
                        </datalist>
                        <small class="help-block" style="margin-bottom:0">YYYY MM DD HH mm ss ddd dddd MMM</small>
                    </div>
                </div>
                <div class="ep-props-group" data-types="value">
                    <div class="form-group">
                        <label class="small" for="ep-p-source"><?php echo ep_t('epaper.p_source', 'Data'); ?></label>
                        <select class="form-control input-sm" id="ep-p-source" data-prop="source"></select>
                        <small class="help-block" style="margin-bottom:0"><?php echo ep_t('epaper.p_source_hint', 'System values, or any dashboard widget — add widgets on the dashboard to show script, URL or file data here.'); ?></small>
                    </div>
                    <div class="form-group">
                        <label class="small" for="ep-p-label"><?php echo ep_t('epaper.p_label', 'Label'); ?></label>
                        <input type="text" class="form-control input-sm" id="ep-p-label" data-prop="label" maxlength="60">
                    </div>
                </div>
                <div class="ep-props-group" data-types="text clock value">
                    <div class="row">
                        <div class="col-xs-6 form-group">
                            <label class="small" for="ep-p-size"><?php echo ep_t('epaper.p_size', 'Size'); ?></label>
                            <input type="number" class="form-control input-sm" id="ep-p-size" data-prop="size" min="6" max="400">
                        </div>
                        <div class="col-xs-6 form-group">
                            <label class="small" for="ep-p-font"><?php echo ep_t('epaper.p_font', 'Font'); ?></label>
                            <select class="form-control input-sm" id="ep-p-font" data-prop="font">
                                <option value="sans">Sans</option>
                                <option value="serif">Serif</option>
                                <option value="mono">Mono</option>
                            </select>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-xs-6 form-group">
                            <label class="small" for="ep-p-align"><?php echo ep_t('epaper.p_align', 'Align'); ?></label>
                            <select class="form-control input-sm" id="ep-p-align" data-prop="align">
                                <option value="left">←</option>
                                <option value="center">↔</option>
                                <option value="right">→</option>
                            </select>
                        </div>
                        <div class="col-xs-6 form-group" style="padding-top:22px">
                            <label class="small" style="font-weight:normal">
                                <input type="checkbox" data-prop="bold"> <?php echo ep_t('epaper.p_bold', 'Bold'); ?>
                            </label>
                        </div>
                    </div>
                </div>
                <div class="ep-props-group" data-types="rect line">
                    <div class="form-group">
                        <label class="small" for="ep-p-stroke"><?php echo ep_t('epaper.p_stroke', 'Line width'); ?></label>
                        <input type="number" class="form-control input-sm" id="ep-p-stroke" data-prop="stroke" min="1" max="50">
                    </div>
                </div>
                <div class="ep-props-group" data-types="rect">
                    <div class="row">
                        <div class="col-xs-6 form-group">
                            <label class="small" for="ep-p-radius"><?php echo ep_t('epaper.p_radius', 'Corner radius'); ?></label>
                            <input type="number" class="form-control input-sm" id="ep-p-radius" data-prop="radius" min="0" max="200">
                        </div>
                        <div class="col-xs-6 form-group" style="padding-top:22px">
                            <label class="small" style="font-weight:normal">
                                <input type="checkbox" data-prop="fill"> <?php echo ep_t('epaper.p_fill', 'Filled'); ?>
                            </label>
                        </div>
                    </div>
                </div>
                <div class="ep-props-group" data-types="line">
                    <div class="form-group">
                        <label class="small" for="ep-p-dir"><?php echo ep_t('epaper.p_dir', 'Direction'); ?></label>
                        <select class="form-control input-sm" id="ep-p-dir" data-prop="dir">
                            <option value="h"><?php echo ep_t('epaper.p_dir_h', 'Horizontal'); ?></option>
                            <option value="v"><?php echo ep_t('epaper.p_dir_v', 'Vertical'); ?></option>
                        </select>
                    </div>
                </div>
                <div class="ep-props-group" data-types="image">
                    <div class="form-group">
                        <label class="small" for="ep-p-fit"><?php echo ep_t('epaper.p_fit', 'Fit'); ?></label>
                        <select class="form-control input-sm" id="ep-p-fit" data-prop="fit">
                            <option value="contain"><?php echo ep_t('epaper.p_contain', 'Whole image'); ?></option>
                            <option value="cover"><?php echo ep_t('epaper.p_cover', 'Fill the box'); ?></option>
                        </select>
                    </div>
                    <label class="small" style="font-weight:normal">
                        <input type="checkbox" data-prop="dither"> <?php echo ep_t('epaper.p_dither', 'Dither (better for photos)'); ?>
                    </label>
                </div>
                <div class="ep-props-group" data-types="text clock value rect line">
                    <div class="form-group">
                        <label class="small" for="ep-p-color"><?php echo ep_t('epaper.p_color', 'Colour'); ?></label>
                        <select class="form-control input-sm" id="ep-p-color" data-prop="color"></select>
                    </div>
                </div>
                <div class="ep-props-group" data-types="text clock value rect line image">
                    <div class="row small text-muted">
                        <div class="col-xs-6 form-group"><label for="ep-p-x">X</label><input type="number" class="form-control input-sm" id="ep-p-x" data-prop="x"></div>
                        <div class="col-xs-6 form-group"><label for="ep-p-y">Y</label><input type="number" class="form-control input-sm" id="ep-p-y" data-prop="y"></div>
                    </div>
                    <div class="row small text-muted">
                        <div class="col-xs-6 form-group"><label for="ep-p-w"><?php echo ep_t('epaper.width', 'Width'); ?></label><input type="number" class="form-control input-sm" id="ep-p-w" data-prop="w" min="2"></div>
                        <div class="col-xs-6 form-group"><label for="ep-p-h"><?php echo ep_t('epaper.height', 'Height'); ?></label><input type="number" class="form-control input-sm" id="ep-p-h" data-prop="h" min="2"></div>
                    </div>
                    <div class="checkbox" style="margin:10px 0 0">
                        <label class="small">
                            <input type="checkbox" data-prop="partial"> <i class="fa fa-bolt"></i> <?php echo ep_t('epaper.p_partial', 'Partial refresh'); ?>
                        </label>
                        <small class="help-block" style="margin:2px 0 0"><?php echo ep_t('epaper.p_partial_hint', 'Updated on its own by a partial refresh — e.g. a clock every minute — while the rest of the display waits for the next full refresh.'); ?></small>
                    </div>
                    <div style="margin-top:12px">
                        <button type="button" class="btn btn-default btn-xs" id="ep-dup-btn"><i class="fa fa-clone"></i> <?php echo ep_t('epaper.duplicate', 'Duplicate'); ?></button>
                        <button type="button" class="btn btn-default btn-xs" id="ep-front-btn"><i class="fa fa-level-up"></i> <?php echo ep_t('epaper.front', 'To front'); ?></button>
                        <button type="button" class="btn btn-danger btn-xs" id="ep-remove-btn"><i class="fa fa-trash"></i> <?php echo ep_t('epaper.remove', 'Remove'); ?></button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    window.EP_T = <?php echo json_encode([
        'untitled'     => t('epaper.untitled', 'Untitled layout'),
        'new_layout'   => t('epaper.new_layout', 'New layout'),
        'saved'        => t('epaper.saved', 'Layout saved.'),
        'stored'       => t('epaper.stored', 'Image saved on the Pi:'),
        'confirm_del'  => t('epaper.confirm_delete', 'Delete this layout and its saved images?'),
        'unsaved'      => t('epaper.unsaved', 'Discard unsaved changes to this layout?'),
        'text'         => t('epaper.default_text', 'Hello'),
        'stats'        => t('epaper.stats', 'System'),
        'widgets'      => t('epaper.dash_widgets', 'Dashboard widgets'),
        'cpu_temp'     => t('epaper.s_temp', 'CPU temperature'),
        'cpu'          => t('epaper.s_cpu', 'CPU usage'),
        'mem'          => t('epaper.s_mem', 'Memory usage'),
        'disk'         => t('epaper.s_disk', 'Disk usage'),
        'load'         => t('epaper.s_load', 'Load'),
        'uptime'       => t('epaper.s_uptime', 'Uptime'),
        'black'        => t('epaper.c_black', 'Black'),
        'white'        => t('epaper.c_white', 'White'),
        'red'          => t('epaper.c_red', 'Red'),
        'yellow'       => t('epaper.c_yellow', 'Yellow'),
        'green'        => t('epaper.c_green', 'Green'),
        'blue'         => t('epaper.c_blue', 'Blue'),
        'orange'       => t('epaper.c_orange', 'Orange'),
        'dl_png'       => t('epaper.dl_png', 'PNG (display colours)'),
        'dl_bmp'       => t('epaper.dl_bmp', '1-bit BMP'),
        'dl_black'     => t('epaper.dl_black', 'BMP — black layer'),
        'dl_color'     => t('epaper.dl_color', 'BMP — colour layer'),
        'too_big'      => t('epaper.too_big', 'Image too large — pick one under 5 MB.'),
        'size_note'    => t('epaper.size_note', 'Images are scaled down when added, to keep the layout small.'),
        'none'         => t('epaper.no_push', '— none —'),
        'missing'      => t('epaper.render_missing', 'Rendering on the Pi needs:'),
        'scheduled'    => t('epaper.scheduled', 'Scheduled. The job is listed under System → Cron.'),
        'rendered'     => t('epaper.rendered', 'Rendered on the Pi with fresh data.'),
        'driver_none'  => t('epaper.driver_none', 'Not listed / own push script'),
        'supports_frame'  => t('epaper.sup_frame', 'Partial refresh: yes.'),
        'supports_region' => t('epaper.sup_region', 'Partial refresh: yes (window).'),
        'supports_none'   => t('epaper.sup_none', 'Colour panel: full refresh only.'),
        'no_partial'   => t('epaper.no_partial', 'Mark at least one widget for partial refresh first (Properties → Partial refresh).'),
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>;
</script>
<script src="./static/js/epaper.js?v=<?php echo gumcp_asset_version(); ?>"></script>

<?php require_once('./include/footer.php'); ?>
