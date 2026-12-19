<?php
require_once 'tests/units/Base.php';

use Kanboard\Plugin\HotDogPress\Model\DogValidator;
use Kanboard\Plugin\HotDogPress\Model\FontWidths;
use Kanboard\Plugin\HotDogPress\Model\PageLayouts;
use KanboardTests\units\Base;

// PageLayouts.php against the numbers the editor's JavaScript gives (Test/fixtures/layouts.json, kept current by
// Test/js/layout-fixture.test.mjs), and FontWidths.php against widths measured in Chromium.
class PageLayoutsTest extends Base
{
    private const DELTA = 1e-12;

    private static function fixture(string $name): array
    {
        return json_decode(file_get_contents(__DIR__."/fixtures/$name.json"), true, flags: JSON_THROW_ON_ERROR);
    }

    // Kills: a constant, slot name, slot order, look or layout changed on one side only.
    public function testTheTablesMatchTheEditor(): void
    {
        $js = self::fixture('layouts');
        $this->assertSame($js['bullet'], PageLayouts::BULLET);
        $this->assertSame($js['max_text_chars'], DogValidator::MAX_TEXT_CHARS);
        $this->assertSame($js['looks'], PageLayouts::LOOKS);
        $this->assertSame($js['metrics'], PageLayouts::METRICS);
        $this->assertSame($js['slots'], array_map(array_keys(...), PageLayouts::SLOTS));
        foreach ($js['panels'] as $paper => ['w' => $w, 'h' => $h]) {
            $this->assertEqualsWithDelta([$w, $h], PageLayouts::panel($paper), self::DELTA, $paper);
        }
    }

    // Kills: a page in the wrong cell, the 180 degree turn left out, the margin on a fold edge or SAFE_MM on a sheet edge.
    public function testSafeAreasMatchTheEditor(): void
    {
        $js = self::fixture('layouts')['areas'];
        $this->assertCount(64, $js);
        foreach ($js as $case) {
            $this->assertEqualsWithDelta(
                $case['area'], PageLayouts::safeArea($case['paper'], $case['margin'], $case['page']), self::DELTA, json_encode($case),
            );
        }
    }

    // Kills: a box fraction, font, size or align changed on one side only; a list without bullets; a wrong budget.
    public function testPlacedSlotsMatchTheEditor(): void
    {
        $js = self::fixture('layouts')['boxes'];
        $this->assertCount(60, $js);
        foreach ($js as $case) {
            $at = [$case['layout'], $case['slot'], $case['paper'], $case['margin'], $case['page']];
            $fill = ['image' => 'a1', 'list' => ['one', 'two'], 'text' => 'one'][$case['kind']];
            $item = PageLayouts::place(...$at, fill: $fill, by: 'ai');
            $this->assertStringStartsWith($case['slot'].'_', $item['id']);
            unset($item['id']);
            $this->assertEqualsWithDelta($case['item'], json_decode(json_encode($item), true), self::DELTA, json_encode($at));
            $this->assertSame($case['chars'], PageLayouts::chars(...$at), json_encode($at));
        }
    }

    // Kills: an off-by-one in the line count, a wrong first-line height, an unknown font not read as body.
    public function testLinesThatFitMatchTheEditor(): void
    {
        foreach (self::fixture('layouts')['lines'] as $case) {
            $this->assertSame($case['fit'], PageLayouts::linesThatFit($case['box'], $case['size'], $case['role']), json_encode($case));
        }
    }

    // Kills: blank lines dropped, JavaScript's white space read differently, a long word not split, bytes counted as characters.
    public function testWrappingMatchesTheEditor(): void
    {
        foreach (self::fixture('layouts')['wraps'] as $case) {
            $this->assertSame(
                $case['lines'], PageLayouts::countLines($case['text'], $case['chars'], static fn (): int => 1), json_encode($case),
            );
        }
    }

    // Kills: a wrong table offset or glyph index. Kerning mostly narrows a line, so PHP may read a little wider.
    public function testFontWidthsMatchTheBrowser(): void
    {
        foreach (self::fixture('font-widths') as $role => ['widths' => $widths]) {
            foreach ($widths as $text => $em) {
                $php = array_sum(array_map(FontWidths::of($role)->advance(...), mb_str_split((string) $text, 1, 'UTF-8')));
                $this->assertGreaterThanOrEqual($em * 0.995, $php, "$role: $text");
                $this->assertLessThanOrEqual($em * 1.06, $php, "$role: $text");
            }
        }
    }

    // Kills: a glyph the font lacks counted as nothing (the browser draws it from another font), a combining accent as wide.
    public function testGlyphsTheFontLacks(): void
    {
        $body = FontWidths::of('body');
        $this->assertGreaterThan(1.2, $body->advance('🌭'));
        $this->assertGreaterThanOrEqual(1.0, $body->advance('熱'));
        $this->assertSame(0.0, $body->advance("\u{200D}"));
        $this->assertSame(FontWidths::of('body'), FontWidths::of('nope'), 'an unknown font is body, as in the renderer');
    }

    // Kills: the fit judged by the average character, which passes capitals the page then cuts.
    public function testCapitalsTakeMoreRoomThanTheAverageCharacter(): void
    {
        $item = PageLayouts::place('headline-body', 'body', 'letter', 6, 2, fill: str_repeat('WARM BREAD ', 46), by: 'ai');
        $this->assertLessThan(PageLayouts::chars('headline-body', 'body', 'letter', 6, 2), mb_strlen($item['runs'][0]['text']));
        $cut = PageLayouts::textCut($item, $item['runs'][0]['text'], 'letter');
        $this->assertGreaterThan($cut['fits'], $cut['lines']);
        $this->assertNull(PageLayouts::textCut($item, 'Warm bread', 'letter'));
    }
}
