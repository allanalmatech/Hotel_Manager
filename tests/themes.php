<?php
declare(strict_types=1);

// Checks that every theme exists in the stylesheet and keeps text readable on glass. Needs no database.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/Core.php';
require __DIR__ . '/../app/Themes.php';

/** @return int[] red, green and blue from 0 to 255 */
function rgb(string $hex): array { return array_map('hexdec', str_split(substr($hex, 1), 2)); }
/** Browsers blend a see-through colour over its backdrop in sRGB. */
function over(array $top, float $alpha, array $below): array
{
    return array_map(static fn($a, $b) => $a * $alpha + $b * (1 - $alpha), $top, $below);
}
function contrast(array $a, array $b): float
{
    $light = array_map(static function (array $colour): float {
        [$r, $g, $b] = array_map(static fn($c) => ($c /= 255) <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, $colour);
        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }, [$a, $b]);
    return (max($light) + 0.05) / (min($light) + 0.05);
}

$css = file_get_contents(__DIR__ . '/../public/themes.css');
preg_match_all('/^\[data-theme="([a-z]+)"\]\{color-scheme:(light|dark);(.+)\}$/m', $css, $blocks, PREG_SET_ORDER);
preg_match('/--surface:color-mix\(in srgb,var\(--solid\) (\d+)%/', $css, $glass);
preg_match('/\.bar\{background:color-mix\(in srgb,var\(--brand-deep\) (\d+)%/', $css, $barGlass);
$problems = [];
if (array_column($blocks, 1) !== array_keys(Hms\Themes::ALL) || !$glass || !$barGlass) {
    $problems[] = 'The themes in themes.css and Themes.php differ, or the glass strength is missing.';
    $blocks = [];
}
foreach ($blocks as [, $name, , $body]) {
    preg_match_all('/--([a-z0-9-]+):(#[0-9a-f]{6})/', $body, $pairs);
    $c = array_map('rgb', array_combine($pairs[1], $pairs[2]));
    // Blur only averages what is behind a panel, so the plain backdrop colours are the worst cases.
    $backdrops = [$c['ground'], $c['glow-1'], $c['glow-2'], $c['glow-3']];
    $panels = array_map(static fn($below) => over($c['solid'], $glass[1] / 100, $below), $backdrops);
    $everywhere = [$c['solid'], ...$backdrops, ...$panels];
    $checks = [];
    foreach (['ink', 'muted', 'brand', 'bad'] as $text) {
        $checks[] = [$text, $everywhere, 4.5];
    }
    $checks[] = ['good', [$c['solid'], ...$panels, $c['good-soft']], 4.5];
    $checks[] = ['bad', [$c['bad-soft']], 4.5];
    $checks[] = ['wait', [$c['accent-soft']], 4.5];
    $checks[] = ['brand', [$c['brand-soft'], $c['good-soft'], $c['accent-soft']], 4.5];
    $checks[] = ['ink', [$c['brand-soft'], $c['good-soft'], $c['accent-soft'], $c['line']], 4.5];
    $checks[] = ['muted', [$c['brand-soft']], 4.5];
    $checks[] = ['on-brand', [$c['brand'], $c['good']], 4.5];
    $checks[] = ['on-accent', [$c['accent']], 4.5];
    // Outlines of fields and buttons, and the help and focus colour.
    $checks[] = ['field', [$c['solid'], ...$panels], 3];
    $checks[] = ['info', $everywhere, 3];
    foreach ($checks as [$text, $surfaces, $least]) {
        $worst = min(array_map(static fn($surface) => contrast($c[$text], $surface), $surfaces));
        if ($worst < $least) {
            $problems[] = sprintf('%s: %s is %.2f:1, needs %s:1', $name, $text, $worst, $least);
        }
    }
    $bar = min(array_map(static fn($below) => contrast([255, 255, 255], over($c['brand-deep'], $barGlass[1] / 100, $below)), $backdrops));
    if ($bar < 7) {
        $problems[] = sprintf('%s: white on the top bar is %.2f:1, needs 7:1', $name, $bar);
    }
}
if ($problems) {
    fwrite(STDERR, implode("\n", $problems) . "\n");
    exit(1);
}
echo 'Themes passed: ' . count($blocks) . " themes keep text readable on glass, solid panels and the backdrop.\n";
