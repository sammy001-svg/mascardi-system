<?php
/**
 * The system's look: the glass interface and the picture behind it.
 *
 * Set by an administrator in Settings › Appearance and read by header.php on
 * every page. With glass on, the cards, menus, pop-ups and both bars are
 * frosted panes over a background: one of the built-in scenes, or a photograph
 * uploaded for the company (a showroom, the forecourt, a car). The panes'
 * opacity and blur, and how far the background is dimmed, are adjustable so a
 * busy photograph can still carry readable text. assets/css/glass.css does the
 * drawing.
 */

if (!function_exists('uiAppearance')) {

/** The built-in scenes: key => label. 'photo' is the uploaded picture. */
function uiScenes(): array
{
    return [
        'aurora'    => 'Aurora',
        'showroom'  => 'Showroom',
        'midnight'  => 'Midnight',
        'champagne' => 'Champagne',
        'plain'     => 'Plain',
    ];
}

/** The uploaded background picture: url and path, or empty strings. */
function uiBackgroundPhoto(): array
{
    $name = basename((string)getSetting('ui_bg_image', ''));
    if ($name === '' || !preg_match('/^ui_background\.(jpe?g|png|webp)$/', $name)) return ['url' => '', 'file' => ''];
    $file = BASE_PATH . '/assets/images/' . $name;
    if (!is_file($file)) return ['url' => '', 'file' => ''];
    return ['url' => BASE_URL . '/assets/images/' . $name . '?v=' . (int)@filemtime($file), 'file' => $file];
}

/**
 * Everything the header needs: whether glass is on, the scene, and the three
 * dials, clamped to ranges that keep text readable.
 */
function uiAppearance(): array
{
    $photo = uiBackgroundPhoto();
    $scene = (string)getSetting('ui_bg_preset', 'aurora');
    if ($scene === 'photo' && $photo['url'] === '') $scene = 'aurora';
    if ($scene !== 'photo' && !array_key_exists($scene, uiScenes())) $scene = 'aurora';

    $clamp = static fn(string $k, int $def, int $lo, int $hi): int => max($lo, min($hi, (int)getSetting($k, (string)$def)));
    return [
        'glass' => getSetting('ui_glass', '1') === '1',
        'scene' => $scene,
        'photo' => $photo['url'],
        'dim'   => $clamp('ui_bg_dim', 30, 0, 85),        // % the background is veiled
        'alpha' => $clamp('ui_glass_alpha', 70, 35, 96),  // % opacity of a pane
        'blur'  => $clamp('ui_glass_blur', 20, 0, 40),    // px of frost
    ];
}

/** The inline CSS variables for <body>. */
function uiAppearanceStyle(array $a): string
{
    $vars = [
        '--glass-dim:'   . number_format($a['dim'] / 100, 2, '.', ''),
        '--glass-alpha:' . number_format($a['alpha'] / 100, 2, '.', ''),
        '--glass-blur:'  . (int)$a['blur'] . 'px',
    ];
    if ($a['scene'] === 'photo' && $a['photo'] !== '') {
        $vars[] = "--glass-photo:url('" . str_replace(["'", '"', '\\', "\n", "\r"], '', $a['photo']) . "')";
    }
    return implode(';', $vars);
}

} // function_exists('uiAppearance')
