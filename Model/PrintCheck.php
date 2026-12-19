<?php
namespace Kanboard\Plugin\HotDogPress\Model;

use Kanboard\Core\Base;
use Kanboard\Model\ProjectFileModel;

/** What would go wrong if a zine were printed now, and the PDFs already saved for it. Reads only. */
class PrintCheck extends Base
{
    private const MAX_PDFS = 10;
    /** Issues that print wrong. An empty page or text near the edge may be meant. */
    private const BLOCKING = ['text_cut', 'missing_photo', 'photo_gone'];

    public function run(array $zine): array
    {
        $dog = ZinePages::fromJson($zine['document'])->dog;
        $issues = self::issues($dog, files: $this->projectFiles($dog, (int) $zine['project_id']));
        $pdfs = array_map(static fn (array $file): array => [
            'file_id' => (int) $file['id'],
            'name' => $file['name'],
            'saved_at' => date(DATE_ATOM, (int) $file['date']),
            'up_to_date' => (int) $file['date'] >= (int) $zine['updated_at'],
        ], (new ZinePdf($this->container))->forZine($zine, self::MAX_PDFS));
        return [
            'ready' => array_intersect(array_column($issues, 'issue'), self::BLOCKING) === [],
            'issues' => array_slice($issues, 0, ZinePages::MAX_LISTED),
            'saved_pdfs' => $pdfs,
            'print' => 'A person opens editor_url, chooses Export PDF, then prints at Actual size (100%), on '
                .($dog->paper === 'a4' ? 'A4' : 'Letter').', one side.',
        ] + (count($issues) > ZinePages::MAX_LISTED ? ['truncated' => true] : []);
    }

    /**
     * The issues of every page, or of one.
     *
     * @param array<int, true>|null $files the project files the photos may use; null to skip that check
     * @return list<array>
     */
    public static function issues(\stdClass $dog, ?int $only = null, ?array $files = null): array
    {
        $issues = [];
        foreach ($dog->pages as $i => $page) {
            $number = $i + 1;
            if ($only !== null && $only !== $number) {
                continue;
            }
            $empty = true;
            $area = PageLayouts::safeArea($dog->paper, $dog->margin_mm, $number);
            foreach ($page->items as $item) {
                $about = ['page' => $number, 'item_id' => mb_substr($item->id, 0, 100, 'UTF-8')]
                    + (is_string($item->slot ?? null) ? ['slot' => mb_substr($item->slot, 0, 100, 'UTF-8')] : []);
                if ($item->type === 'text') {
                    $text = ZinePages::text($item);
                    if (trim($text) === '') {
                        continue;
                    }
                    $cut = PageLayouts::textCut((array) $item, $text, $dog->paper);
                    if ($cut !== null) {
                        $issues[] = ['issue' => 'text_cut'] + $about + ['lines' => $cut['lines'], 'lines_that_fit' => $cut['fits']];
                    }
                } elseif ($item->type === 'image') {
                    $asset = $dog->assets->{$item->asset};
                    if (! isset($asset->file_id) && ! isset($asset->data)) {
                        $issues[] = ['issue' => 'missing_photo'] + $about;
                        continue;
                    }
                    if ($files !== null && isset($asset->file_id) && ! isset($files[(int) $asset->file_id])) {
                        $issues[] = ['issue' => 'photo_gone'] + $about + ['file_id' => $asset->file_id];
                    }
                }
                $empty = false;
                // Drawings and free photos may run off the page on purpose; words and slots should not.
                if (($item->type === 'text' || isset($about['slot'])) && ! self::inside($item, $area)) {
                    $issues[] = ['issue' => 'outside_safe_area'] + $about;
                }
            }
            if ($empty) {
                $issues[] = ['issue' => 'empty_page', 'page' => $number];
            }
        }
        return $issues;
    }

    private static function inside(\stdClass $item, array $area): bool
    {
        $slack = 1e-6;
        return $item->x >= $area['x'] - $slack && $item->x + $item->w <= $area['x'] + $area['w'] + $slack
            && $item->y >= $area['y'] - $slack && $item->y + $item->h <= $area['y'] + $area['h'] + $slack;
    }

    /** @return array<int, true> which of the zine's photo files still exist in its project */
    private function projectFiles(\stdClass $dog, int $projectId): array
    {
        $ids = array_map(intval(...), array_column(get_object_vars($dog->assets), 'file_id'));
        if ($ids === []) {
            return [];
        }
        $found = $this->db->table(ProjectFileModel::TABLE)->eq('project_id', $projectId)
            ->in('id', array_values(array_unique($ids)))->findAllByColumn('id');
        return array_fill_keys(array_map(intval(...), $found), true);
    }
}
