<?php
require_once 'tests/units/Base.php';
require_once __DIR__.'/ZineHarness.php';

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\HotDogPress\Model\DogValidator;
use Kanboard\Plugin\HotDogPress\Model\PageLayouts;
use Kanboard\Plugin\HotDogPress\Model\ZineModel;
use Kanboard\Plugin\HotDogPress\Plugin;
use KanboardTests\units\Base;

// The MCP handlers, called as McpServer calls them: by name, with the declared arguments, as the signed-in user.
class McpZinesTest extends Base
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

    private function mcp(string $handler, array $args = []): array
    {
        return (new Plugin($this->container))->getMcpHandlers()[$handler]($args);
    }

    private function assertDenied(string $handler, array $args, string $label = ''): void
    {
        try {
            $this->mcp($handler, $args);
        } catch (AccessDeniedException $e) {
            $this->assertSame('', $e->getMessage(), $label);
            return;
        }
        $this->fail("$handler was not denied: $label");
    }

    private function assertRefused(string $message, string $handler, array $args): void
    {
        try {
            $this->mcp($handler, $args);
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            return;
        }
        $this->fail("$handler did not refuse: $message");
    }

    private function document(int $id): stdClass
    {
        return json_decode($this->zines()->getById($id)['document']);
    }

    /** A zine whose page 2 holds $items, with $assets. */
    private function zineWith(array $items, array $assets = [], string $layout = 'freeform', array $set = []): int
    {
        $dog = json_decode(ZineModel::blankDocument('Garden news'));
        $dog->pages[1]->items = $items;
        $dog->pages[1]->layout = $layout;
        $dog->assets = (object) $assets;
        foreach ($set as $key => $value) {
            $dog->$key = $value;
        }
        $json = json_encode($dog);
        $this->zines()->document($json);
        return $this->zines()->create($this->project, 'Garden news', $json, $this->users['member']);
    }

    private static function text(string $id, string $text, array $over = []): array
    {
        return $over + ['id' => $id, 'type' => 'text', 'by' => 'hand', 'x' => 0.1, 'y' => 0.1, 'w' => 0.8, 'h' => 0.2,
            'font' => 'body', 'size' => 0.035, 'runs' => [['text' => $text]]];
    }

    private function photo(?int $project = null, ?string $bytes = null, string $name = 'garden.png'): int
    {
        return (int) $this->container['projectFileModel']->uploadContent($project ?? $this->project, $name, $bytes ?? self::png(), false);
    }

    private function items(int $id, int $page): array
    {
        return $this->document($id)->pages[$page - 1]->items;
    }

    private function bySlot(int $id, int $page): array
    {
        return array_column($this->items($id, $page), null, 'slot');
    }

    // ---------------------------------------------------------------- access

    /** Every handler, with arguments that work, and the lowest project role that may call it. */
    private function handlers(int $zine): array
    {
        $at = ['zine_id' => $zine, 'revision' => 1];
        return [
            'listZines' => ['viewer', ['project_id' => $this->project]],
            'readZine' => ['viewer', ['zine_id' => $zine]],
            'checkPrint' => ['viewer', ['zine_id' => $zine]],
            'createZine' => ['member', ['project_id' => $this->project, 'zine_title' => 'New']],
            'updateZine' => ['member', $at + ['look' => 'night']],
            'writePage' => ['member', $at + ['page' => 1, 'layout' => 'cover', 'title' => 'Hi']],
            'editText' => ['member', $at + ['item_id' => 't1', 'text' => 'Hi']],
            'movePage' => ['member', $at + ['page' => 1, 'to_page' => 2]],
        ];
    }

    // Kills: a handler with no check, a write checked as a read, a check that lets an outsider or a signed-out caller in.
    public function testEveryHandlerAsEveryRole(): void
    {
        $this->assertSame(array_keys($this->handlers(1)), array_keys((new Plugin($this->container))->getMcpHandlers()));
        $rank = ['nobody' => -1, 'outsider' => 0, 'viewer' => 1, 'member' => 2, 'manager' => 3];
        foreach (array_keys($rank) as $user) {
            $zine = $this->zineWith([self::text('t1', 'Hello')]);
            $before = $this->zines()->getById($zine);
            foreach ($this->handlers($zine) as $handler => [$lowest, $args]) {
                if ($user === 'nobody') {
                    $_SESSION = [];
                    $this->container['memoryCache']->flush();
                } else {
                    $this->loginAs($user);
                }
                if ($rank[$user] < $rank[$lowest]) {
                    $count = $this->container['db']->table(ZineModel::TABLE)->count();
                    $this->assertDenied($handler, $args, $user);
                    $this->assertSame($before, $this->zines()->getById($zine), "$user $handler changed the zine");
                    $this->assertSame($count, $this->container['db']->table(ZineModel::TABLE)->count());
                } else {
                    $args = isset($args['revision']) ? ['revision' => $this->zines()->revision($zine)] + $args : $args;
                    $this->assertNotEmpty($this->mcp($handler, $args), "$user $handler");
                }
            }
        }
    }

    // Kills: a missing id told apart from another project's, a check against the wrong project.
    public function testAnotherProjectsZineIsRefusedLikeAMissingOne(): void
    {
        $foreign = $this->makeZine($this->otherProject);
        foreach ([$foreign, 9999] as $id) {
            foreach ($this->handlers($id) as $handler => [, $args]) {
                if (isset($args['zine_id'])) {
                    $this->assertDenied($handler, $args, "zine $id");
                }
            }
        }
        $this->assertDenied('listZines', ['project_id' => $this->otherProject]);
        $this->assertDenied('listZines', ['project_id' => 9999]);
        $this->assertDenied('createZine', ['project_id' => $this->otherProject, 'zine_title' => 'X']);
        $this->assertDenied('createZine', ['project_id' => 9999, 'zine_title' => 'X']);
        $this->assertSame(1, $this->zines()->revision($foreign));
    }

    // ---------------------------------------------------------------- list

    // Kills: zines of other projects, of inactive projects or of everyone listed when the user has no project.
    public function testListShowsOnlyYourActiveProjects(): void
    {
        $mine = $this->makeZine();
        $theirs = $this->makeZine($this->otherProject);
        $out = $this->mcp('listZines');
        $this->assertSame([$mine], array_column($out['zines'], 'id'));
        $this->assertSame(['id', 'project_id', 'title', 'revision', 'updated_at', 'editor_url'], array_keys($out['zines'][0]));
        $this->assertStringContainsString((string) $mine, $out['zines'][0]['editor_url']);
        $this->loginAs('outsider');
        $this->assertSame([$theirs], array_column($this->mcp('listZines')['zines'], 'id'));
        $this->container['projectModel']->disable($this->otherProject);
        $this->assertSame([], $this->mcp('listZines')['zines']);
        $this->users['loner'] = (int) $this->container['userModel']->create(['username' => 'loner']);
        $this->loginAs('loner');
        $this->assertSame([], $this->mcp('listZines')['zines']);
        $_SESSION = [];
        $this->assertDenied('listZines', []);
    }

    // Kills: an unbounded list, a next_offset on the last page, an order that changes between pages.
    public function testListPages(): void
    {
        $ids = [];
        for ($i = 0; $i < 52; $i++) {
            $ids[] = $this->makeZine();
        }
        $ids = array_reverse($ids); // all updated in about the same second: the id decides
        $this->container['db']->table(ZineModel::TABLE)->update(['updated_at' => 1700000000]);
        foreach ([[], ['project_id' => $this->project]] as $where) {
            $first = $this->mcp('listZines', $where);
            $this->assertSame(array_slice($ids, 0, 20), array_column($first['zines'], 'id'));
            $this->assertSame(20, $first['next_offset']);
            $big = $this->mcp('listZines', $where + ['limit' => 51]);
            $this->assertCount(50, $big['zines']);
            $last = $this->mcp('listZines', $where + ['limit' => 50, 'offset' => $big['next_offset']]);
            $this->assertSame(array_slice($ids, 50), array_column($last['zines'], 'id'));
            $this->assertArrayNotHasKey('next_offset', $last);
            $this->assertCount(1, $this->mcp('listZines', $where + ['limit' => 1])['zines']);
        }
        $exact = $this->mcp('listZines', ['limit' => 2, 'offset' => 50]);
        $this->assertArrayNotHasKey('next_offset', $exact, 'a full last page is still the last');
    }

    // ---------------------------------------------------------------- read

    // Kills: coordinates or storage paths leaking, list lines joined, a locked or hand-made item not marked, slots without sizes.
    public function testReadGivesTextPhotosAndSlots(): void
    {
        $file = $this->photo();
        $id = $this->zineWith([
            self::text('t1', 'Bread day', ['slot' => 'title', 'by' => 'ai']),
            self::text('l1', '', ['slot' => 'list', 'runs' => [['text' => '• one'], ['text' => '• two']], 'locked' => true]),
            ['id' => 'p1', 'type' => 'image', 'by' => 'hand', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1, 'asset' => 'a1'],
            ['id' => 'i1', 'type' => 'ink', 'by' => 'hand', 'points' => [[0, 0]]],
            ['id' => 's1', 'type' => 'sticker', 'by' => 'hand', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1, 'asset' => 'a2'],
        ], ['a1' => ['kind' => 'image', 'file_id' => $file, 'name' => 'garden.png'], 'a2' => ['kind' => 'sticker', 'data' => 'data:secret']], 'list');
        $out = $this->mcp('readZine', ['zine_id' => $id]);
        $this->assertSame(['Garden news', 1, 'letter', 6, 'kraft', true], [$out['title'], $out['revision'], $out['paper'], $out['margin_mm'], $out['look'], $out['can_edit']]);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8], array_column($out['pages'], 'page'));
        $page = $out['pages'][1];
        $this->assertSame('list', $page['layout']);
        $this->assertSame(['title', 'list'], array_column($page['slots'], 'slot'));
        $this->assertSame((int) (0.75 * PageLayouts::chars('list', 'title', 'letter', 6, 2)), $page['slots'][0]['about_chars']);
        $this->assertSame(['id' => 't1', 'type' => 'text', 'slot' => 'title', 'by' => 'ai', 'text' => 'Bread day'], $page['items'][0]);
        $this->assertSame("• one\n• two", $page['items'][1]['text']);
        $this->assertTrue($page['items'][1]['locked']);
        $this->assertSame(['file_id' => $file, 'name' => 'garden.png'], $page['items'][2]['photo']);
        $this->assertSame(['id' => 'i1', 'type' => 'ink', 'by' => 'hand'], $page['items'][3]);
        $this->assertStringNotContainsString('data:secret', json_encode($out));
        $this->assertStringNotContainsString('"x"', json_encode($out));
        $this->assertArrayNotHasKey('truncated', $out);
        $one = $this->mcp('readZine', ['zine_id' => $id, 'page' => 2]);
        $this->assertSame([$page], $one['pages']);
        $this->loginAs('viewer');
        $this->assertFalse($this->mcp('readZine', ['zine_id' => $id])['can_edit']);
    }

    // Kills: an unbounded page or text, a page number outside 1 to 8 read as another page.
    public function testReadIsBounded(): void
    {
        $many = $this->zineWith(array_map(static fn (int $i): array => self::text("t$i", 'x'), range(1, 101)));
        $out = $this->mcp('readZine', ['zine_id' => $many, 'page' => 2]);
        $this->assertCount(100, $out['pages'][0]['items']);
        $this->assertTrue($out['truncated']);
        $long = $this->zineWith(array_map(static fn (int $i): array => self::text("t$i", str_repeat('ñ', 2000)), range(1, 40)));
        $out = $this->mcp('readZine', ['zine_id' => $long]);
        $this->assertLessThan(70000, strlen(json_encode($out, JSON_UNESCAPED_UNICODE)));
        $this->assertTrue($out['truncated']);
        foreach ([0, 9] as $page) {
            $this->assertRefused('from 1 to 8', 'readZine', ['zine_id' => $many, 'page' => $page]);
        }
    }

    // ---------------------------------------------------------------- create and update

    // Kills: settings ignored, a document the editor refuses, a title only in the column.
    public function testCreate(): void
    {
        $out = $this->mcp('createZine', ['project_id' => $this->project, 'zine_title' => '  Bread   news ', 'paper' => 'a4', 'margin_mm' => 4.5, 'look' => 'night']);
        $this->assertSame(1, $out['revision']);
        $this->assertStringContainsString((string) $out['zine_id'], $out['editor_url']);
        $row = $this->zines()->getById($out['zine_id']);
        $this->assertSame('Bread news', $row['title']);
        $this->assertSame($this->users['member'], (int) $row['created_by']);
        $this->zines()->document($row['document']);
        $dog = json_decode($row['document']);
        $this->assertSame(['Bread news', 'a4', 4.5, 'night'], [$dog->title, $dog->paper, $dog->margin_mm, $dog->look]);
        $this->assertEquals(new stdClass(), $dog->assets);
        $plain = $this->document($this->mcp('createZine', ['project_id' => $this->project, 'zine_title' => 'X'])['zine_id']);
        $this->assertSame(['letter', 6, 'kraft'], [$plain->paper, $plain->margin_mm, $plain->look]);
        $this->assertRefused('margin_mm', 'createZine', ['project_id' => $this->project, 'zine_title' => 'X', 'margin_mm' => 11]);
        $this->assertRefused('look', 'createZine', ['project_id' => $this->project, 'zine_title' => 'X', 'look' => 'neon']);
    }

    // Kills: a change that resets another setting, a rename only in the column, an empty update that bumps the revision.
    public function testUpdate(): void
    {
        $id = $this->zineWith([self::text('t1', 'Hello')]);
        $out = $this->mcp('updateZine', ['zine_id' => $id, 'revision' => 1, 'zine_title' => 'Second', 'margin_mm' => 0]);
        $this->assertSame(2, $out['revision']);
        $dog = $this->document($id);
        $this->assertSame(['Second', 'letter', 0, 'kraft', 'Hello'], [$dog->title, $dog->paper, $dog->margin_mm, $dog->look, $dog->pages[1]->items[0]->runs[0]->text]);
        $this->assertSame('Second', $this->zines()->getById($id)['title']);
        $this->assertRefused('zine_title, paper, margin_mm or look', 'updateZine', ['zine_id' => $id, 'revision' => 2]);
        $this->assertRefused('paper', 'updateZine', ['zine_id' => $id, 'revision' => 2, 'paper' => 'a5']);
        $this->assertSame(2, $this->zines()->revision($id));
    }

    // Kills: a write that ignores the revision, or one that tells the agent nothing it can act on.
    public function testAStaleRevisionChangesNothing(): void
    {
        $id = $this->zineWith([self::text('t1', 'Hello')]);
        foreach ($this->handlers($id) as $handler => [, $args]) {
            if (isset($args['revision'])) {
                $this->zines()->save($id, $this->zines()->revision($id), $this->zines()->getById($id)['document'], 0);
                $now = $this->zines()->revision($id);
                $before = $this->zines()->getById($id);
                $this->assertRefused("The zine is now at revision $now. Read it again.", $handler, $args);
                $this->assertRefused("The zine is now at revision $now. Read it again.", $handler, ['revision' => $now + 1] + $args);
                $this->assertSame($before, $this->zines()->getById($id), $handler);
            }
        }
    }

    // Kills: a save between the read and the write being overwritten.
    public function testReplaceIsConditionalOnTheRevision(): void
    {
        $id = $this->makeZine();
        $json = $this->dogJson();
        $this->assertSame(2, $this->zines()->replace($id, 1, $json, 0));
        try {
            $this->zines()->replace($id, 1, $json, 0);
            $this->fail('the second write from revision 1 won');
        } catch (\Kanboard\Plugin\HotDogPress\Model\ZineRejected $e) {
            $this->assertSame(['conflict', ['revision' => 2]], [$e->code, $e->extra]);
        }
    }

    // ---------------------------------------------------------------- write_page

    // Kills: a slot placed wrongly, not marked as the agent's, or a page the editor would refuse.
    public function testWriteEveryLayout(): void
    {
        $photo = $this->photo();
        $id = $this->zineWith([]);
        $revision = 1;
        $page = 0;
        foreach (array_filter(PageLayouts::SLOTS) as $layout => $slots) {
            $page++;
            $args = [];
            foreach ($slots as $name => [$kind]) {
                $args[$name] = ['image' => $photo, 'list' => ['one', '• two', " three\nfour ", ' '], 'text' => "About $name"][$kind];
            }
            $out = $this->mcp('writePage', ['zine_id' => $id, 'revision' => $revision, 'page' => $page, 'layout' => $layout] + $args);
            $this->assertSame(++$revision, $out['revision']);
            $this->assertSame([], $out['kept']);
            $this->assertSame([], $out['warnings'], $layout);
            $this->assertSame($layout, $out['page']['layout']);
            $this->assertSame(array_keys($slots), array_column($this->items($id, $page), 'slot'));
            $this->assertSame(['ai'], array_values(array_unique(array_column($this->items($id, $page), 'by'))));
            foreach ($this->items($id, $page) as $item) {
                $expected = json_decode(json_encode(PageLayouts::place($layout, $item->slot, 'letter', 6, $page, $item->asset ?? ($item->slot === 'list' ? ['one', 'two', 'three four'] : "About {$item->slot}"), 'ai')));
                $expected->id = $item->id;
                $this->assertEquals($expected, $item);
            }
        }
        $this->assertSame(8, $page);
        $row = $this->zines()->getById($id);
        $this->assertTrue(DogValidator::validate(DogValidator::decode($row['document']), 'strict')['ok']);
        $assets = (array) $this->document($id)->assets;
        $this->assertCount(1, $assets, 'one photo used five times is one asset');
        $this->assertEquals((object) ['kind' => 'image', 'file_id' => $photo, 'w' => 40, 'h' => 30, 'name' => 'garden.png'], reset($assets));
    }

    // Kills: reading a project file of any size into memory because someone named it as a photo.
    public function testAPhotoOverTheUploadLimitIsNotLoaded(): void
    {
        $big = $this->photo(bytes: str_pad(self::png(), \Kanboard\Plugin\HotDogPress\Model\ZineImages::MAX_BYTES + 1, "\0"));
        $images = new \Kanboard\Plugin\HotDogPress\Model\ZineImages($this->container);
        $this->assertNotNull($images->read($this->project, $this->photo(bytes: str_pad(self::png(), \Kanboard\Plugin\HotDogPress\Model\ZineImages::MAX_BYTES, "\0"))));
        $storage = $this->createMock(\Kanboard\Core\ObjectStorage\ObjectStorageInterface::class);
        $storage->expects($this->never())->method('get');
        $this->container['objectStorage'] = $storage;
        $this->assertNull($images->read($this->project, $big));
    }

    // Kills: earlier agent text left under the new text, a slot the agent omitted filled with old words, dead photos kept.
    public function testWriteReplacesAgentAndImportedItems(): void
    {
        $photo = $this->photo();
        $id = $this->zineWith([self::text('i1', 'Imported', ['by' => 'import']), self::text('a1', 'Old', ['by' => 'ai', 'slot' => 'title'])]);
        $this->mcp('writePage', ['zine_id' => $id, 'revision' => 1, 'page' => 2, 'layout' => 'cover', 'title' => 'One', 'subtitle' => 'Two', 'photo' => $photo]);
        $this->mcp('writePage', ['zine_id' => $id, 'revision' => 2, 'page' => 2, 'layout' => 'cover', 'title' => 'New']);
        $slots = $this->bySlot($id, 2);
        $this->assertCount(3, $this->items($id, 2));
        $this->assertSame(['ai', 'New'], [$slots['title']->by, $slots['title']->runs[0]->text]);
        $zero = $this->zineWith([]);
        $this->mcp('writePage', ['zine_id' => $zero, 'revision' => 1, 'page' => 2, 'layout' => 'cover', 'title' => '0']);
        $this->assertSame('0', $this->bySlot($zero, 2)['title']->runs[0]->text, '"0" is text, not an empty slot');
        $this->assertSame(['import', ''], [$slots['subtitle']->by, $slots['subtitle']->runs[0]->text], "the editor's empty template box");
        $this->assertSame(['import', 'placeholder'], [$slots['photo']->by, $slots['photo']->asset]);
        $this->assertEquals((object) ['placeholder' => (object) ['kind' => 'placeholder', 'name' => 'photo']], $this->document($id)->assets);
        $this->mcp('writePage', ['zine_id' => $id, 'revision' => 3, 'page' => 2, 'layout' => 'headline-body', 'body' => 'Text']);
        $this->assertStringContainsString('"assets":{}', $this->zines()->getById($id)['document']);
        $this->zines()->document($this->zines()->getById($id)['document']);
    }

    // Kills: a person's words, drawing or locked box removed, moved on the same layout, or hidden from the agent.
    public function testWriteKeepsHandMadeAndLockedItems(): void
    {
        $title = self::text('h1', 'By hand', ['slot' => 'title', 'color' => 'ketchup']);
        $free = self::text('h2', 'A note');
        $shape = ['id' => 'h3', 'type' => 'shape', 'by' => 'hand', 'slot' => 'body', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1];
        $locked = self::text('k1', 'Locked', ['by' => 'ai', 'slot' => 'body', 'locked' => true]);
        $id = $this->zineWith([$free, $title, self::text('a1', 'Gone', ['by' => 'ai']), $shape, $locked], [], 'headline-body');
        $out = $this->mcp('writePage', ['zine_id' => $id, 'revision' => 1, 'page' => 2, 'layout' => 'headline-body', 'title' => 'Agent', 'body' => 'Agent']);
        $items = array_column($this->items($id, 2), null, 'id');
        $this->assertSame(['h1', 'k1', 'h2', 'h3'], array_keys($items));
        foreach ([$title, $free, $shape, $locked] as $was) {
            $this->assertEquals(json_decode(json_encode($was)), $items[$was['id']], $was['id'].' is untouched');
        }
        $this->assertSame([
            ['item_id' => 'h1', 'type' => 'text', 'slot' => 'title', 'by' => 'hand', 'your_content_unused' => true],
            ['item_id' => 'k1', 'type' => 'text', 'slot' => 'body', 'by' => 'ai', 'locked' => true, 'your_content_unused' => true],
            ['item_id' => 'h2', 'type' => 'text', 'by' => 'hand'],
            ['item_id' => 'h3', 'type' => 'shape', 'slot' => 'body', 'by' => 'hand'],
        ], $out['kept']);
    }

    // Kills: hand-made slot content dropped when the new layout has no such slot, or put over the agent's text.
    public function testWriteToAnotherLayoutMovesHandMadeSlots(): void
    {
        $id = $this->zineWith([
            self::text('h1', 'Title by hand', ['slot' => 'title']),
            self::text('h2', 'Body by hand', ['slot' => 'body']),
        ], [], 'headline-body');
        // quote has neither slot: one moves into the slot the agent left out, the other stays where it was, free.
        $out = $this->mcp('writePage', ['zine_id' => $id, 'revision' => 1, 'page' => 2, 'layout' => 'quote', 'quote' => 'Agent']);
        $items = array_column($this->items($id, 2), null, 'id');
        $this->assertCount(3, $items);
        $this->assertSame(['attribution', 'Title by hand', 'hand', 'mono'], [$items['h1']->slot, $items['h1']->runs[0]->text, $items['h1']->by, $items['h1']->font]);
        $this->assertFalse(isset($items['h2']->slot));
        $this->assertSame([0.1, 'Body by hand'], [$items['h2']->x, $items['h2']->runs[0]->text]);
        $this->assertSame(['h1', 'h2'], array_column($out['kept'], 'item_id'));
        // list: a hand-made title keeps its slot at the new size, and text becomes bullets.
        $id = $this->zineWith([self::text('h1', 'T', ['slot' => 'title']), self::text('h2', "one\ntwo", ['slot' => 'body'])], [], 'headline-body');
        $this->mcp('writePage', ['zine_id' => $id, 'revision' => 1, 'page' => 2, 'layout' => 'list', 'title' => 'Agent']);
        $slots = $this->bySlot($id, 2);
        $this->assertSame(['h1', 'T', 0.065], [$slots['title']->id, $slots['title']->runs[0]->text, $slots['title']->size]);
        $this->assertSame(['• one', '• two'], array_column($slots['list']->runs, 'text'));
    }

    // Kills: a slot name from another layout ignored in silence, an unknown page or layout, more bullets than declared.
    public function testWriteRefusesWhatTheLayoutCannotHold(): void
    {
        $id = $this->zineWith([]);
        $at = ['zine_id' => $id, 'revision' => 1, 'page' => 2, 'layout' => 'cover'];
        $this->assertRefused('The cover layout has no body slot. Its slots are title, subtitle, photo.', 'writePage', $at + ['body' => 'X']);
        $this->assertRefused('layout', 'writePage', ['layout' => 'freeform'] + $at);
        $this->assertRefused('layout', 'writePage', ['layout' => 'poster'] + $at);
        $this->assertRefused('from 1 to 8', 'writePage', ['page' => 0] + $at);
        $this->assertRefused('from 1 to 8', 'writePage', ['page' => 9] + $at);
        $this->assertRefused('at most 2000 characters', 'writePage', $at + ['title' => str_repeat('é', 2001)]);
        $this->assertRefused('at most 20', 'writePage', ['layout' => 'list'] + $at + ['list' => array_fill(0, 21, 'x')]);
        $this->assertSame(1, $this->zines()->revision($id));
        $this->mcp('writePage', $at + ['title' => str_repeat('é', 2000)]);
        $this->mcp('writePage', ['revision' => 2, 'layout' => 'list'] + $at + ['list' => array_fill(0, 20, 'x')]);
    }

    // Kills: another project's file used, or told apart from a missing one; a text file stored as a photo.
    public function testAPhotoMustBeAnImageOfTheProject(): void
    {
        $id = $this->zineWith([]);
        $messages = [];
        foreach ([$this->photo($this->otherProject), 9999, $this->photo(bytes: 'plain text', name: 'notes.txt'), $this->photo(bytes: self::gif())] as $file) {
            try {
                $this->mcp('writePage', ['zine_id' => $id, 'revision' => 1, 'page' => 1, 'layout' => 'cover', 'photo' => $file]);
                $this->fail("file $file was accepted");
            } catch (InvalidArgumentException $e) {
                $messages[] = str_replace((string) $file, 'N', $e->getMessage());
            }
        }
        $this->assertSame(["photo: file N is not a JPEG, PNG or WebP image in this project's files."], array_values(array_unique($messages)));
        $this->assertSame(1, $this->zines()->revision($id));
    }

    // Kills: cut text not reported at once.
    public function testWriteWarnsAboutCutText(): void
    {
        $id = $this->zineWith([]);
        $out = $this->mcp('writePage', ['zine_id' => $id, 'revision' => 1, 'page' => 1, 'layout' => 'cover', 'title' => str_repeat('Bread and butter ', 12), 'subtitle' => 'Short']);
        $this->assertSame(['text_cut', 'missing_photo'], array_column($out['warnings'], 'issue'));
        $this->assertSame(['page' => 1, 'slot' => 'title'], array_intersect_key($out['warnings'][0], ['page' => 0, 'slot' => 0]));
        $this->assertGreaterThan($out['warnings'][0]['lines_that_fit'], $out['warnings'][0]['lines']);
    }

    // ---------------------------------------------------------------- edit_text and move_page

    // Kills: authorship changed, another item touched, a locked or non-text item edited, bullets lost or doubled.
    public function testEditText(): void
    {
        $id = $this->zineWith([
            self::text('h1', 'By hand', ['color' => 'ketchup']),
            self::text('k1', 'Locked', ['locked' => true]),
            self::text('l1', '', ['slot' => 'list', 'by' => 'ai', 'runs' => [['text' => '• one'], ['text' => '• two']]]),
            self::text('l2', '', ['slot' => 'list', 'runs' => [['text' => 'plain line']]]),
            ['id' => 's1', 'type' => 'shape', 'by' => 'hand', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1],
        ]);
        $at = ['zine_id' => $id];
        $out = $this->mcp('editText', $at + ['revision' => 1, 'item_id' => 'h1', 'text' => "New\r\nwords"]);
        $this->assertSame(2, $out['revision']);
        $this->assertSame([], $out['warnings']);
        $this->mcp('editText', $at + ['revision' => 2, 'item_id' => 'l1', 'text' => "three\n\n• four\n"]);
        $this->mcp('editText', $at + ['revision' => 3, 'item_id' => 'l2', 'text' => "a\nb"]);
        $items = array_column($this->items($id, 2), null, 'id');
        $this->assertEquals(json_decode(json_encode(self::text('h1', "New\nwords", ['color' => 'ketchup']))), $items['h1']);
        $this->assertSame(['• three', '• four'], array_column($items['l1']->runs, 'text'));
        $this->assertSame(['a', 'b'], array_column($items['l2']->runs, 'text'), 'a list without bullets stays without');
        $this->assertSame('ai', $items['l1']->by);
        $this->assertSame('Locked', $items['k1']->runs[0]->text);
        foreach (['k1' => 'locked', 's1' => 'not a text item', 'nope' => 'No item'] as $item => $message) {
            $this->assertRefused($message, 'editText', $at + ['revision' => 4, 'item_id' => $item, 'text' => 'X']);
        }
        $this->assertRefused('at most 2000 characters', 'editText', $at + ['revision' => 4, 'item_id' => 'h1', 'text' => str_repeat('x', 2001)]);
        $cut = $this->mcp('editText', $at + ['revision' => 4, 'item_id' => 'h1', 'text' => str_repeat('Long words here ', 40)]);
        $this->assertSame(['h1'], array_column($cut['warnings'], 'item_id'));
    }

    // Kills: pages swapped instead of shifted, items left behind, an index off by one.
    public function testMovePage(): void
    {
        $id = $this->zineWith([self::text('t1', 'Second')], [], 'quote');
        $out = $this->mcp('movePage', ['zine_id' => $id, 'revision' => 1, 'page' => 2, 'to_page' => 8]);
        $this->assertSame(2, $out['revision']);
        $this->assertSame(['p1', 'p3', 'p4', 'p5', 'p6', 'p7', 'p8', 'p2'], array_column($this->document($id)->pages, 'id'));
        $this->assertSame(['page' => 8, 'layout' => 'quote'], $out['pages'][7]);
        $this->mcp('movePage', ['zine_id' => $id, 'revision' => 2, 'page' => 8, 'to_page' => 1]);
        $this->assertSame('Second', $this->items($id, 1)[0]->runs[0]->text);
        $this->assertRefused('already page 3', 'movePage', ['zine_id' => $id, 'revision' => 3, 'page' => 3, 'to_page' => 3]);
        $this->assertRefused('from 1 to 8', 'movePage', ['zine_id' => $id, 'revision' => 3, 'page' => 3, 'to_page' => 9]);
    }

    // Kills: a page that moved out of its safe area and nobody said so. Page 3 has a 3 mm fold at its left, page 2 the printer's border.
    public function testMovingAPageWarnsAboutThePrintersBorder(): void
    {
        $id = $this->zineWith([]);
        $this->mcp('writePage', ['zine_id' => $id, 'revision' => 1, 'page' => 3, 'layout' => 'headline-body', 'title' => 'Hi', 'body' => 'Words']);
        $out = $this->mcp('movePage', ['zine_id' => $id, 'revision' => 2, 'page' => 3, 'to_page' => 2]);
        $this->assertSame([['outside_safe_area', 2], ['outside_safe_area', 2]], array_map(static fn (array $w): array => [$w['issue'], $w['page']], $out['warnings']));
    }

    // ---------------------------------------------------------------- reads write nothing

    // Kills: a read that stores anything, which a read-only token must never cause.
    public function testReadsWriteNothing(): void
    {
        $id = $this->makeZine();
        $this->photo();
        $snapshot = fn (): array => array_map(fn (string $t): array => $this->container['db']->table($t)->findAll(), [ZineModel::TABLE, 'project_has_files', 'projects', 'users', 'settings']);
        $before = $snapshot();
        $this->mcp('listZines');
        $this->mcp('readZine', ['zine_id' => $id]);
        $this->mcp('checkPrint', ['zine_id' => $id]);
        $this->assertSame($before, $snapshot());
    }
}
