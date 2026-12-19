<?php
namespace Kanboard\Plugin\HotDogPress\Model;

/**
 * Page edits on a stored zine, for the MCP tools: what Assets/js/app/edit.js does for the editor. The document is kept
 * decoded with objects, so {} stays {}; whoever saves it validates it (ZineModel::replace). Pages are 1 to 8. An edit
 * that makes no sense is an InvalidArgumentException, whose message McpServer gives the agent.
 */
final class ZinePages
{
    /** The most items, kept entries or issues one answer lists. */
    public const MAX_LISTED = 100;
    private const MAX_TEXT_BYTES = 65536;
    private const MAX_LIST_ITEMS = 20;
    /** Real prose fills about three quarters of a slot's character budget; the rest goes to line ends. */
    private const PROSE_SHARE = 0.75;
    /** edit.js PLACEHOLDER_ASSET: what an empty photo slot points at. */
    private const PLACEHOLDER_ASSET = 'placeholder';

    public function __construct(public readonly \stdClass $dog)
    {
    }

    public static function fromJson(string $json): self
    {
        return new self(json_decode($json, flags: JSON_THROW_ON_ERROR));
    }

    public function json(): string
    {
        return json_encode($this->dog, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * The zine as text and slots, all pages or one: no coordinates, ink points or inline image data.
     *
     * @return array{paper: string, margin_mm: int|float, look: ?string, pages: list<array>, truncated?: true}
     */
    public function describe(?int $only = null): array
    {
        $truncated = false;
        $room = self::MAX_TEXT_BYTES;
        $pages = [];
        foreach ($only === null ? range(1, 8) : [$this->number($only)] as $n) {
            $page = $this->dog->pages[$n - 1];
            $slots = [];
            foreach (PageLayouts::SLOTS[$page->layout] as $slot => [$kind]) {
                $chars = (int) (self::PROSE_SHARE * PageLayouts::chars($page->layout, $slot, $this->dog->paper, $this->dog->margin_mm, $n));
                $slots[] = ['slot' => $slot, 'holds' => $kind === 'image' ? 'photo' : $kind] + ($chars ? ['about_chars' => $chars] : []);
            }
            $items = [];
            foreach (array_slice($page->items, 0, self::MAX_LISTED) as $item) {
                $text = $item->type === 'text' ? self::text($item) : '';
                if (strlen($text) > $room) {
                    $text = mb_strcut($text, 0, $room, 'UTF-8');
                    $truncated = true;
                }
                $room -= strlen($text);
                $items[] = $this->item($item, $text);
            }
            $truncated = $truncated || count($page->items) > self::MAX_LISTED;
            $pages[] = ['page' => $n, 'layout' => $page->layout, 'background' => self::clip($page->bg ?? null) ?? 'paper', 'slots' => $slots, 'items' => $items];
        }
        return ['paper' => $this->dog->paper, 'margin_mm' => $this->dog->margin_mm, 'look' => self::clip($this->dog->look ?? null), 'pages' => $pages]
            + ($truncated ? ['truncated' => true] : []);
    }

    /**
     * Changes the zine's settings; a paper or margin change does not move items, as in the editor.
     *
     * @param array{zine_title?: string, paper?: string, margin_mm?: int|float, look?: string} $changes
     */
    public function update(array $changes): void
    {
        if (isset($changes['look']) && ! in_array($changes['look'], PageLayouts::LOOKS, true)) {
            throw new \InvalidArgumentException('look must be one of '.implode(', ', PageLayouts::LOOKS).'.');
        }
        foreach (['zine_title' => 'title', 'paper' => 'paper', 'margin_mm' => 'margin_mm', 'look' => 'look'] as $name => $field) {
            if (isset($changes[$name])) {
                $this->dog->$field = $name === 'zine_title' ? ZineModel::title($changes[$name]) : $changes[$name];
            }
        }
    }

    /**
     * Gives a page a layout and fills its slots as the agent's (`by: ai`), by the editor's rule for changing a layout
     * (edit.js applyLayout): earlier agent and imported items go, hand-made and locked ones stay. A slot such an item
     * holds keeps it. Hand-made content whose slot the layout lacks moves to a free slot of its kind, or stays where it
     * was as a free item. A slot nobody fills becomes the editor's empty template box.
     *
     * @param array<string, string|list<string>|array{file_id: int, w: int, h: int, name: string}> $fills by slot name
     * @return list<array> the items that stayed, saying where the sent content was not used
     */
    public function write(int $number, string $layout, array $fills): array
    {
        $page = $this->dog->pages[$this->number($number) - 1];
        $defs = PageLayouts::SLOTS[$layout] ?? [];
        if ($defs === []) {
            throw new \InvalidArgumentException('layout must be one of '.implode(', ', array_keys(array_filter(PageLayouts::SLOTS))).'.');
        }
        foreach (array_diff_key($fills, $defs) as $slot => $_) {
            throw new \InvalidArgumentException("The $layout layout has no $slot slot. Its slots are ".implode(', ', array_keys($defs)).'.');
        }
        $fills = array_filter(array_map(self::fill(...), $fills), static fn (mixed $fill): bool => ! in_array($fill, ['', [], null], true));

        [$held, $homeless, $free] = [[], [], []];
        foreach ($page->items as $item) {
            $locked = ($item->locked ?? false) === true;
            if (! $locked && $item->by !== 'hand') {
                continue;
            }
            $slot = in_array($item->type, ['text', 'image'], true) && is_string($item->slot ?? null) ? $item->slot : null;
            if (isset($defs[$slot ?? '']) && ! isset($held[$slot]) && self::holds($defs[$slot], $item)) {
                $held[$slot] = $locked || $page->layout === $layout ? $item : $this->moved($item, $number, $layout, $slot);
            } elseif ($slot !== null && ! $locked) {
                $homeless[] = $item;
            } else {
                $free[] = $item;
            }
        }
        $blocked = array_intersect_key($fills, $held);
        foreach ($defs as $slot => $def) {
            if (isset($held[$slot]) || isset($fills[$slot])) {
                continue;
            }
            foreach ($homeless as $i => $item) {
                if (self::holds($def, $item)) {
                    $held[$slot] = $this->moved($item, $number, $layout, $slot);
                    unset($homeless[$i]);
                    break;
                }
            }
        }
        foreach ($homeless as $item) {
            unset($item->slot);
            $free[] = $item;
        }

        $items = [];
        foreach ($defs as $slot => [$kind]) {
            $fill = $fills[$slot] ?? ($kind === 'list' ? [] : '');
            $items[] = $held[$slot] ?? $this->place(
                $number, $layout, $slot, $kind === 'image' ? $this->asset($fill ?: null) : $fill, isset($fills[$slot]) ? 'ai' : 'import',
            );
        }
        $page->layout = $layout;
        $page->items = [...$items, ...$free];
        $this->dropUnusedAssets();

        $kept = [];
        foreach (array_slice([...array_filter($items, static fn (\stdClass $item): bool => in_array($item, $held, true)), ...$free], 0, self::MAX_LISTED) as $item) {
            $about = $this->item($item, '');
            unset($about['text'], $about['photo']);
            $about = ['item_id' => $about['id']] + $about;
            unset($about['id']);
            $kept[] = $about + (isset($about['slot'], $blocked[$about['slot']]) && $held[$about['slot']] === $item ? ['your_content_unused' => true] : []);
        }
        return $kept;
    }

    /** Replaces one text item's words (runs.js splitRuns); `by` stays, so a person's item stays protected. */
    public function editText(string $id, string $text): void
    {
        foreach ($this->dog->pages as $page) {
            foreach ($page->items as $item) {
                if ($item->id !== $id) {
                    continue;
                }
                if ($item->type !== 'text') {
                    throw new \InvalidArgumentException("Item $id is not a text item.");
                }
                if (($item->locked ?? false) === true) {
                    throw new \InvalidArgumentException("Item $id is locked. A person can unlock it in the editor.");
                }
                $text = self::newlines($text);
                $lines = array_values(array_filter(explode("\n", $text), static fn (string $line): bool => trim($line) !== ''));
                $bulleted = static fn (string $line): bool => str_starts_with($line, PageLayouts::BULLET);
                if (self::isList($item) && array_all(self::runs($item), $bulleted)) {
                    $lines = array_map(static fn (string $line): string => $bulleted($line) ? $line : PageLayouts::BULLET.' '.$line, $lines);
                }
                $list = $lines !== [] && (($item->slot ?? null) === 'list' || array_all($lines, $bulleted));
                $item->runs = array_map(static fn (string $line): \stdClass => (object) ['text' => $line], $list ? $lines : [$text]);
                return;
            }
        }
        throw new \InvalidArgumentException("No item $id in this zine. Read the zine for its item ids.");
    }

    /** Moves a page with its items; the pages between shift by one (edit.js movePage). */
    public function move(int $from, int $to): void
    {
        if ($this->number($from) === $this->number($to)) {
            throw new \InvalidArgumentException("It is already page $to.");
        }
        array_splice($this->dog->pages, $to - 1, 0, array_splice($this->dog->pages, $from - 1, 1));
    }

    /** A text item's words, list lines one a line (runs.js joinRuns). */
    public static function text(\stdClass $item): string
    {
        $text = '';
        foreach (self::runs($item) as $i => $run) {
            $text .= ($i > 0 && self::isList($item) && ! str_ends_with($text, "\n") ? "\n" : '').$run;
        }
        return $text;
    }

    /** The page number, refused unless it is 1 to 8. */
    public function number(int $page): int
    {
        return $page >= 1 && $page <= 8 ? $page : throw new \InvalidArgumentException('A page is a number from 1 to 8.');
    }

    private static function isList(\stdClass $item): bool
    {
        $runs = self::runs($item);
        return ($item->slot ?? null) === 'list'
            || ($runs !== [] && array_all($runs, static fn (string $run): bool => str_starts_with($run, PageLayouts::BULLET)));
    }

    /** @return list<string> */
    private static function runs(\stdClass $item): array
    {
        return array_column($item->runs ?? [], 'text');
    }

    /** What an agent may know about an item. */
    private function item(\stdClass $item, string $text): array
    {
        $out = ['id' => self::clip($item->id), 'type' => $item->type]
            + (is_string($item->slot ?? null) ? ['slot' => self::clip($item->slot)] : [])
            + ['by' => $item->by]
            + (($item->locked ?? false) === true ? ['locked' => true] : []);
        if ($item->type === 'text') {
            $out['text'] = $text;
        } elseif ($item->type === 'image') {
            $asset = $this->dog->assets->{$item->asset};
            $out['photo'] = ($asset->kind ?? null) === 'placeholder'
                ? null
                : array_filter(['file_id' => $asset->file_id ?? null, 'name' => self::clip($asset->name ?? null)], static fn (mixed $v): bool => $v !== null);
        }
        return $out;
    }

    private static function clip(mixed $value): ?string
    {
        return is_string($value) ? mb_substr($value, 0, 100, 'UTF-8') : null;
    }

    private static function newlines(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /** An agent's slot content, tidied; empty content counts as not sent. */
    private static function fill(string|array $fill): string|array
    {
        if (is_string($fill)) {
            return trim($fill) === '' ? '' : self::newlines($fill);
        }
        if (! array_is_list($fill)) {
            return $fill; // a photo
        }
        if (count($fill) > self::MAX_LIST_ITEMS) {
            throw new \InvalidArgumentException('A list takes at most '.self::MAX_LIST_ITEMS.' entries.');
        }
        $lines = array_map(static fn (string $line): string => trim((string) preg_replace('/\s+/u', ' ', $line)), $fill);
        $lines = array_map(static fn (string $line): string => ltrim(str_starts_with($line, PageLayouts::BULLET) ? substr($line, strlen(PageLayouts::BULLET)) : $line), $lines);
        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    private static function holds(array $def, \stdClass $item): bool
    {
        return ($def[0] === 'image') === ($item->type === 'image');
    }

    /** A hand-made item's content in a slot of the new layout, under its own id (edit.js contentOf and place). */
    private function moved(\stdClass $item, int $page, string $layout, string $slot): \stdClass
    {
        if ($item->type === 'image') {
            $fill = $item->asset;
        } else {
            $lines = explode("\n", self::text($item));
            if (self::isList($item)) {
                $lines = array_map(static fn (string $l): string => str_starts_with($l, PageLayouts::BULLET) ? trim(substr($l, strlen(PageLayouts::BULLET))) : $l, $lines);
            }
            if (end($lines) === '') {
                array_pop($lines);
            }
            $fill = PageLayouts::SLOTS[$layout][$slot][0] === 'list' ? $lines : implode("\n", $lines);
        }
        $moved = $this->place($page, $layout, $slot, $fill, $item->by);
        $moved->id = $item->id;
        return $moved;
    }

    private function place(int $page, string $layout, string $slot, string|array $fill, string $by): \stdClass
    {
        $item = PageLayouts::place($layout, $slot, $this->dog->paper, $this->dog->margin_mm, $page, fill: $fill, by: $by);
        if (isset($item['runs'])) {
            $item['runs'] = array_map(static fn (array $run): \stdClass => (object) $run, $item['runs']);
        }
        return (object) $item;
    }

    /** The id of the asset for a photo, reusing one that shows the same file; without a photo, the placeholder's. */
    private function asset(?array $photo): string
    {
        $assets = $this->dog->assets;
        if ($photo === null) {
            $assets->{self::PLACEHOLDER_ASSET} ??= (object) ['kind' => 'placeholder', 'name' => 'photo'];
            return self::PLACEHOLDER_ASSET;
        }
        foreach (get_object_vars($assets) as $id => $asset) {
            if (($asset->kind ?? null) === 'image' && ($asset->file_id ?? null) === $photo['file_id']) {
                return (string) $id;
            }
        }
        $id = 'photo_'.ZineModel::randomId(8);
        $assets->$id = (object) (['kind' => 'image'] + $photo);
        return $id;
    }

    private function dropUnusedAssets(): void
    {
        $used = [];
        foreach ($this->dog->pages as $page) {
            foreach ($page->items as $item) {
                $used[(string) ($item->asset ?? '')] = true;
            }
        }
        foreach (array_keys(get_object_vars($this->dog->assets)) as $id) {
            if (! isset($used[$id])) {
                unset($this->dog->assets->$id);
            }
        }
    }
}
