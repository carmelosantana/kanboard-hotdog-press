<?php
namespace Kanboard\Plugin\HotDogPress\Model;

/**
 * Character widths read from the bundled font files, so the server can tell whether a line fits the way the browser
 * will draw it. Only what that needs: the TrueType cmap (format 4) and hmtx tables. Kerning is left out, and it mostly
 * narrows a line.
 */
final class FontWidths
{
    /** For a character the font lacks: the browser draws it from another font, and an emoji is about this wide. */
    private const MISSING_EM = 1.3;

    /** @var array<string, self> */
    private static array $fonts = [];

    /** @var array<int, float> code point → width in em */
    private array $em = [];

    private function __construct(string $file)
    {
        $font = (string) file_get_contents($file);
        $u16 = static fn (int $at): int => unpack('n', $font, $at)[1];
        $tables = [];
        for ($i = 0, $n = $u16(4); $i < $n; $i++) {
            $tables[substr($font, 12 + 16 * $i, 4)] = unpack('N', $font, 12 + 16 * $i + 8)[1];
        }
        $unitsPerEm = $u16($tables['head'] + 18);
        $metrics = $u16($tables['hhea'] + 34);
        $width = static fn (int $glyph): float => $u16($tables['hmtx'] + 4 * min($glyph, $metrics - 1)) / $unitsPerEm;

        for ($i = 0, $n = $u16($tables['cmap'] + 2); $i < $n; $i++) {
            $map = $tables['cmap'] + unpack('N', $font, $tables['cmap'] + 4 + 8 * $i + 4)[1];
            if ($u16($map) !== 4) {
                continue;
            }
            $size = $u16($map + 6); // twice the number of segments
            for ($s = 0; $s < $size; $s += 2) {
                $end = $u16($map + 14 + $s);
                $start = $u16($map + 16 + $size + $s);
                $delta = $u16($map + 16 + 2 * $size + $s);
                $rangeAt = $map + 16 + 3 * $size + $s;
                $range = $u16($rangeAt);
                for ($c = $start; $c <= $end && $c < 0xFFFF; $c++) {
                    $glyph = $range === 0 ? $c : $u16($rangeAt + $range + 2 * ($c - $start));
                    $glyph = $range !== 0 && $glyph === 0 ? 0 : ($glyph + $delta) % 65536;
                    if ($glyph !== 0) {
                        $this->em[$c] = $width($glyph);
                    }
                }
            }
            break;
        }
    }

    /** The font of a role (display, body or mono); an unknown role is body, as in the renderer. */
    public static function of(string $role): self
    {
        $role = isset(PageLayouts::METRICS[$role]) ? $role : 'body';
        return self::$fonts[$role] ??= new self(__DIR__.'/../Assets/fonts/'.PageLayouts::METRICS[$role]['file']);
    }

    /** The width of one character in em. */
    public function advance(string $char): float
    {
        // A combining mark or a joiner the font lacks adds no width of its own.
        return $this->em[mb_ord($char, 'UTF-8')] ?? (preg_match('/^[\p{Mn}\p{Cf}]/u', $char) ? 0.0 : self::MISSING_EM);
    }
}
