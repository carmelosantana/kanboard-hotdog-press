<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/ZineHarness.php';

use Kanboard\Plugin\HotDogPress\Model\PrintCheck;
use Kanboard\Plugin\HotDogPress\Model\ZineModel;
use KanboardTests\units\Base;

// What check_print says about a zine.
class PrintCheckTest extends Base
{
    use ZineHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpZines();
        $this->loginAs('member');
    }

    protected function tearDown(): void
    {
        $this->tearDownZines();
        parent::tearDown();
    }

    /** check_print for a zine with $items on page 2 and a line of text on every other page. */
    private function check(array $items, array $assets = [], array $set = []): array
    {
        $dog = json_decode(ZineModel::blankDocument('Garden'));
        foreach ($dog->pages as $i => $page) {
            $page->items = $i === 1 ? $items : [self::text("t$i", 'Hello')];
        }
        $dog->assets = (object) $assets;
        foreach ($set as $key => $value) {
            $dog->$key = $value;
        }
        $id = $this->zines()->create($this->project, 'Garden', json_encode($dog), 0);
        return (new PrintCheck($this->container))->run($this->zines()->getById($id));
    }

    private static function text(string $id, string $text, array $over = []): array
    {
        return $over + ['id' => $id, 'type' => 'text', 'by' => 'hand', 'x' => 0.1, 'y' => 0.1, 'w' => 0.8, 'h' => 0.1,
            'font' => 'body', 'size' => 0.035, 'runs' => [['text' => $text]]];
    }

    private static function image(string $asset, array $over = []): array
    {
        return $over + ['id' => 'i1', 'type' => 'image', 'by' => 'hand', 'x' => 0.1, 'y' => 0.1, 'w' => 0.8, 'h' => 0.5, 'asset' => $asset];
    }

    private function file(string $name, ?int $project = null): int
    {
        return (int) $this->container['projectFileModel']->uploadContent($project ?? $this->project, $name, str_ends_with($name, '.png') ? self::png() : '%PDF-1.4 x', false);
    }

    // Kills: an issue reported on a zine that has none, or a ready zine called not ready.
    public function testAReadyZine(): void
    {
        $out = $this->check([self::text('t1', 'Fits'), self::image('a1'), self::image('a2', ['id' => 'i2'])],
            ['a1' => ['kind' => 'image', 'file_id' => $this->file('x.png')], 'a2' => ['kind' => 'image', 'data' => 'data:image/png;base64,x']], ['paper' => 'a4']);
        $this->assertTrue($out['ready']);
        $this->assertSame([], $out['issues']);
        $this->assertSame([], $out['saved_pdfs']);
        $this->assertStringContainsString('Actual size (100%), on A4, one side', $out['print']);
    }

    // Kills: cut text passed, the box read in the wrong unit, a list judged as one paragraph.
    public function testCutText(): void
    {
        // 0.1 of a page holds two lines of this size, 0.8 of its width about 34 characters.
        $out = $this->check([self::text('t1', str_repeat('Warm bread today ', 8)), self::text('t2', '', ['slot' => 'list', 'runs' => [['text' => '• a'], ['text' => '• b'], ['text' => '• c']]])]);
        $this->assertFalse($out['ready']);
        $this->assertSame(['text_cut', 'text_cut'], array_column($out['issues'], 'issue'));
        $this->assertSame(['issue' => 'text_cut', 'page' => 2, 'item_id' => 't2', 'slot' => 'list', 'lines' => 3, 'lines_that_fit' => 2], $out['issues'][1]);
    }

    // Kills: an empty photo box or a deleted or foreign file printed as a grey cross without a word.
    public function testMissingAndDeletedPhotos(): void
    {
        $out = $this->check([self::image('placeholder')], ['placeholder' => ['kind' => 'placeholder', 'name' => 'photo']]);
        $this->assertFalse($out['ready']);
        $this->assertSame(['missing_photo', 'empty_page'], array_column($out['issues'], 'issue'));
        foreach ([9999, $this->file('x.png', $this->otherProject)] as $gone) {
            $out = $this->check([self::image('a1')], ['a1' => ['kind' => 'image', 'file_id' => $gone, 'name' => 'x.png']]);
            $this->assertFalse($out['ready']);
            $this->assertSame([['issue' => 'photo_gone', 'page' => 2, 'item_id' => 'i1', 'file_id' => $gone]], $out['issues']);
        }
    }

    // Kills: an empty template box counted as content, a drawing counted as nothing, an empty page blocking print.
    public function testEmptyPages(): void
    {
        $out = $this->check([self::text('t1', ' ')]);
        $this->assertTrue($out['ready']);
        $this->assertSame([['issue' => 'empty_page', 'page' => 2]], $out['issues']);
        $this->assertSame([], $this->check([['id' => 'n1', 'type' => 'ink', 'by' => 'hand', 'points' => [[0, 0]]]])['issues']);
    }

    // Kills: text in the printer's border after a margin change passed in silence; a shape that bleeds on purpose reported.
    public function testOutsideTheSafeArea(): void
    {
        $edge = self::text('t1', 'Edge', ['x' => 0.06]); // page 2's left is the sheet's edge: 4.2 mm
        $shape = ['id' => 's1', 'type' => 'shape', 'by' => 'hand', 'x' => -0.1, 'y' => 0, 'w' => 1.2, 'h' => 1];
        $this->assertSame([], $this->check([$edge, $shape], [], ['margin_mm' => 4])['issues']);
        $out = $this->check([$edge, $shape], [], ['margin_mm' => 6]);
        $this->assertTrue($out['ready']);
        $this->assertSame([['issue' => 'outside_safe_area', 'page' => 2, 'item_id' => 't1']], $out['issues']);
    }

    // Kills: an endless answer for a zine with thousands of cut boxes.
    public function testIssuesAreBounded(): void
    {
        $out = $this->check(array_map(static fn (int $i): array => self::text("t$i", "a\nb\nc\nd"), range(10, 160)));
        $this->assertCount(100, $out['issues']);
        $this->assertTrue($out['truncated']);
        $this->assertFalse($out['ready']);
    }

    // Kills: another zine's PDF listed (1 against 12), a photo listed as a PDF, an old PDF called current, a storage path returned.
    public function testSavedPdfs(): void
    {
        $id = $this->makeZine();
        $db = $this->container['db'];
        $db->table(ZineModel::TABLE)->eq('id', $id)->update(['updated_at' => 1700000000]);
        $add = function (string $name, int $date, ?int $project = null) use ($db): int {
            $file = $this->file($name, $project);
            $db->table('project_has_files')->eq('id', $file)->update(['date' => $date]);
            return $file;
        };
        $old = $add("hotdogpress-$id-first-letter.pdf", 1699999999);
        $add("hotdogpress-$id-abcdefgh.png", 1700000001);
        $add("hotdogpress-{$id}2-other.pdf", 1700000001);
        $add("hotdogpress-$id-elsewhere.pdf", 1700000001, $this->otherProject);
        $new = $add("hotdogpress-$id-first-a4.pdf", 1700000000);
        $out = (new PrintCheck($this->container))->run($this->zines()->getById($id));
        $this->assertSame([$new, $old], array_column($out['saved_pdfs'], 'file_id'));
        $this->assertSame([true, false], array_column($out['saved_pdfs'], 'up_to_date'));
        $this->assertSame(['file_id', 'name', 'saved_at', 'up_to_date'], array_keys($out['saved_pdfs'][0]));
        for ($i = 0; $i < 10; $i++) {
            $add("hotdogpress-$id-again-$i.pdf", 1700000002);
        }
        $this->assertCount(10, (new PrintCheck($this->container))->run($this->zines()->getById($id))['saved_pdfs']);
    }
}
