<?php
namespace Kanboard\Plugin\HotDogPress\Model;

/**
 * The PHP mirror of the editor's page geometry: the page cells and safe areas (Assets/js/core/impose.js), the layouts'
 * slots (layouts.js) and the line rule (textfit.js). Test/fixtures/layouts.json holds the JavaScript numbers and both
 * test suites check against it, so a change on one side fails.
 *
 * Whether text fits is decided here with the bundled fonts' real character widths (FontWidths), not with the average
 * the Mustard panel uses: capitals are much wider than the average, and would be cut without a warning.
 */
final class PageLayouts
{
    public const BULLET = '•';
    public const LOOKS = ['kraft', 'copy-shop', 'night'];
    private const SAFE_MM = 3;
    private const LINE_HEIGHT = 1.2;
    /**
     * A browser may round each character to whole pixels, which makes a line up to 3% wider in print and 6% on a phone's
     * page view (525 px high; measured in headless Chromium on Linux). Text must fit with that much to spare.
     */
    private const WIDTH_SLACK = 1.06;
    /** Landscape sheets in mm. */
    private const PAPERS = ['a4' => [297, 210], 'letter' => [279.4, 215.9]];
    /** Page 1..8 → [column, row]; the top row (0) prints upside down. */
    private const CELLS = [1 => [3, 1], [3, 0], [2, 0], [1, 0], [0, 0], [0, 1], [1, 1], [2, 1]];
    /** Per font role, in em (textfit.js FONT_METRICS), and its file under Assets/fonts. */
    public const METRICS = [
        'display' => ['ascent' => 1.235, 'descent' => 0.313, 'glyph' => 0.402, 'file' => 'anton/Anton-Regular.ttf'],
        'body' => ['ascent' => 0.875, 'descent' => 0.204, 'glyph' => 0.439, 'file' => 'atkinson-hyperlegible/AtkinsonHyperlegible-Regular.ttf'],
        'mono' => ['ascent' => 0.907, 'descent' => 0.235, 'glyph' => 0.6, 'file' => 'courier-prime/CourierPrime-Regular.ttf'],
    ];
    /** Layout → slot → [kind, [x, y, w, h] as fractions of the safe area, font, size in page heights, align]. */
    public const SLOTS = [
        'cover' => [
            'title' => ['text', [0, 0, 1, 0.28], 'display', 0.09, 'left'],
            'subtitle' => ['text', [0, 0.3, 1, 0.1], 'body', 0.04, 'left'],
            'photo' => ['image', [0, 0.42, 1, 0.58]],
        ],
        'back-cover' => [
            'body' => ['text', [0, 0, 1, 0.7], 'body', 0.035, 'left'],
            'note' => ['text', [0, 0.76, 1, 0.24], 'mono', 0.028, 'left'],
        ],
        'headline-body' => [
            'title' => ['text', [0, 0, 1, 0.24], 'display', 0.075, 'left'],
            'body' => ['text', [0, 0.27, 1, 0.73], 'body', 0.035, 'left'],
        ],
        'photo-full' => [
            'photo' => ['image', [0, 0, 1, 0.86]],
            'caption' => ['text', [0, 0.88, 1, 0.12], 'body', 0.03, 'left'],
        ],
        'photo-caption' => [
            'title' => ['text', [0, 0, 1, 0.19], 'display', 0.06, 'left'],
            'photo' => ['image', [0, 0.21, 1, 0.47]],
            'body' => ['text', [0, 0.7, 1, 0.3], 'body', 0.032, 'left'],
        ],
        'list' => [
            'title' => ['text', [0, 0, 1, 0.2], 'display', 0.065, 'left'],
            'list' => ['list', [0, 0.23, 1, 0.77], 'body', 0.038, 'left'],
        ],
        'quote' => [
            'quote' => ['text', [0, 0.15, 1, 0.55], 'display', 0.06, 'center'],
            'attribution' => ['text', [0, 0.76, 1, 0.24], 'mono', 0.03, 'right'],
        ],
        'two-up' => [
            'title' => ['text', [0, 0, 1, 0.17], 'display', 0.055, 'left'],
            'photo' => ['image', [0, 0.19, 0.48, 0.38]],
            'photo2' => ['image', [0.52, 0.19, 0.48, 0.38]],
            'body' => ['text', [0, 0.6, 1, 0.4], 'body', 0.03, 'left'],
        ],
        'freeform' => [],
    ];
    /** What \s and trim() mean in JavaScript. */
    private const SPACE = '[\t\n\x{0b}\f\r \x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}]';

    /** A page's [width, height] in mm. */
    public static function panel(string $paper): array
    {
        return [self::PAPERS[$paper][0] / 4, self::PAPERS[$paper][1] / 2];
    }

    /**
     * The area to keep content in, in page units (0..1) as the page is read: the margin on the sheet's own edges,
     * SAFE_MM on a fold or the cut.
     *
     * @return array{x: float, y: float, w: float, h: float}
     */
    public static function safeArea(string $paper, int|float $margin, int $page): array
    {
        [$col, $row] = self::CELLS[$page];
        [$w, $h] = self::panel($paper);
        $left = $col === 0 ? $margin : self::SAFE_MM;
        $right = $col === 3 ? $margin : self::SAFE_MM;
        $top = $row === 0 ? $margin : self::SAFE_MM;
        $bottom = $row === 1 ? $margin : self::SAFE_MM;
        if ($row === 0) {
            [$left, $right, $top, $bottom] = [$right, $left, $bottom, $top];
        }
        return ['x' => $left / $w, 'y' => $top / $h, 'w' => 1 - ($left + $right) / $w, 'h' => 1 - ($top + $bottom) / $h];
    }

    /**
     * A new item in a slot, as layouts.js place() makes it.
     *
     * @param string|list<string> $fill an asset id, a text, or a list's lines without their bullets
     */
    public static function place(string $layout, string $slot, string $paper, int|float $margin, int $page, string|array $fill, string $by): array
    {
        $def = self::SLOTS[$layout][$slot];
        $base = ['id' => $slot.'_'.ZineModel::randomId(8), 'slot' => $slot, 'by' => $by] + self::box($def[1], $paper, $margin, $page);
        if ($def[0] === 'image') {
            return $base + ['type' => 'image', 'asset' => $fill, 'fit' => 'cover', 'focus' => [0.5, 0.5]];
        }
        $runs = $def[0] === 'list'
            ? array_map(static fn (string $line): array => ['text' => self::BULLET.' '.$line], $fill)
            : [['text' => $fill]];
        return $base + ['type' => 'text', 'font' => $def[2], 'size' => $def[3], 'align' => $def[4], 'color' => 'toner', 'runs' => $runs];
    }

    /** About how many characters a text slot holds (layouts.js budget); 0 for a photo. */
    public static function chars(string $layout, string $slot, string $paper, int|float $margin, int $page): int
    {
        $def = self::SLOTS[$layout][$slot];
        if ($def[0] === 'image') {
            return 0;
        }
        [$w, $h] = self::panel($paper);
        $box = self::box($def[1], $paper, $margin, $page);
        $size = $def[3] * $h;
        return (int) floor($box['w'] * $w / (self::METRICS[$def[2]]['glyph'] * $size)) * self::linesThatFit($box['h'] * $h, $size, $def[2]);
    }

    /** How many lines of a font role at $size fit a box $box tall, both in one unit. */
    public static function linesThatFit(int|float $box, int|float $size, string $role): int
    {
        ['ascent' => $ascent, 'descent' => $descent] = self::METRICS[$role] ?? self::METRICS['body'];
        $first = ($ascent + $descent) * $size;
        if ($size <= 0 || $box < $first - 1e-9) {
            return 0;
        }
        return (int) floor(($box - $first) / (self::LINE_HEIGHT * $size) + 1e-9) + 1;
    }

    /**
     * The lines of $text in a box $max wide: textfit.js wrapText, with each character's width from $advance (same unit).
     *
     * @param callable(string): (int|float) $advance
     */
    public static function countLines(string $text, int|float $max, callable $advance): int
    {
        if ($text === '') {
            return 0;
        }
        $lines = 0;
        $space = $advance(' ');
        foreach (explode("\n", $text) as $paragraph) {
            $line = null; // the width of the line being filled, null while it is empty
            $words = preg_split('/'.self::SPACE.'+/u', $paragraph, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($words as $word) {
                $chars = array_map($advance, mb_str_split($word, 1, 'UTF-8'));
                $width = array_sum($chars);
                $joined = $line === null ? $width : $line + $space + $width;
                if ($joined <= $max) {
                    $line = $joined;
                    continue;
                }
                $lines += $line === null ? 0 : 1;
                // A word wider than the box is split, at least one character to a line.
                for ($i = 0, $n = count($chars); $i < $n && $width > $max; $lines++) {
                    $part = $chars[$i++];
                    while ($i < $n && $part + $chars[$i] <= $max) {
                        $part += $chars[$i++];
                    }
                    $width -= $part;
                }
                $line = $i < $n ? $width : null;
            }
            $lines += $line !== null || $words === [] ? 1 : 0;
        }
        return $lines;
    }

    /**
     * Whether $text runs past the bottom of $item's box on the page.
     *
     * @return array{lines: int, fits: int}|null the lines it needs and the lines that print; null when all of it prints
     */
    public static function textCut(array $item, string $text, string $paper): ?array
    {
        $number = static fn (string $key): int|float => is_int($item[$key] ?? null) || is_float($item[$key] ?? null) ? $item[$key] : 0;
        [$w, $h] = self::panel($paper);
        $role = is_string($item['font'] ?? null) ? $item['font'] : 'body';
        $size = $number('size') * $h;
        $fits = self::linesThatFit($number('h') * $h, $size, $role);
        $lines = $size > 0 ? self::countLines($text, $number('w') * $w / ($size * self::WIDTH_SLACK), FontWidths::of($role)->advance(...)) : 1;
        return $lines > $fits ? ['lines' => $lines, 'fits' => $fits] : null;
    }

    /** @return array{x: float, y: float, w: float, h: float} */
    private static function box(array $fractions, string $paper, int|float $margin, int $page): array
    {
        $area = self::safeArea($paper, $margin, $page);
        [$x, $y, $w, $h] = $fractions;
        return ['x' => $area['x'] + $x * $area['w'], 'y' => $area['y'] + $y * $area['h'], 'w' => $w * $area['w'], 'h' => $h * $area['h']];
    }
}
