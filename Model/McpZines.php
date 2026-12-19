<?php
namespace Kanboard\Plugin\HotDogPress\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;

/**
 * The handlers behind mcp-tools.json. McpServer has signed the caller in and passes only declared arguments. Every call
 * checks the same access map as the web pages, every write goes through ZineModel::replace() or create(), and deleting
 * a zine stays in the browser.
 */
class McpZines extends Base
{
    private const MAX_LIMIT = 50;
    private const SETTINGS = ['zine_title' => 0, 'paper' => 0, 'margin_mm' => 0, 'look' => 0];

    public function listZines(array $args): array
    {
        return $this->answer(function () use ($args): array {
            $zines = $this->zines();
            if (isset($args['project_id'])) {
                $this->project($args['project_id'], 'index');
                $query = $zines->queryForProject($args['project_id']);
            } else {
                $query = $zines->queryForUser($this->user());
            }
            $limit = min(self::MAX_LIMIT, max(1, $args['limit'] ?? 20));
            $offset = max(0, $args['offset'] ?? 0);
            $rows = $query->desc(ZineModel::TABLE.'.updated_at')->desc(ZineModel::TABLE.'.id')
                ->offset($offset)->limit($limit + 1)->findAll();
            return ['zines' => array_map(fn (array $zine): array => [
                'id' => (int) $zine['id'],
                'project_id' => (int) $zine['project_id'],
                'title' => $zine['title'],
                'revision' => (int) $zine['revision'],
                'updated_at' => date(DATE_ATOM, (int) $zine['updated_at']),
                'editor_url' => $this->editorUrl((int) $zine['id']),
            ], array_slice($rows, 0, $limit))] + (count($rows) > $limit ? ['next_offset' => $offset + $limit] : []);
        });
    }

    public function readZine(array $args): array
    {
        return $this->answer(function () use ($args): array {
            $zine = $this->zine($args['zine_id'], 'load');
            return [
                'zine_id' => (int) $zine['id'],
                'project_id' => (int) $zine['project_id'],
                'title' => $zine['title'],
                'revision' => (int) $zine['revision'],
                'can_edit' => (new ZineAuth($this->container))->can('ZineApiController', 'save', (int) $zine['project_id']),
                'editor_url' => $this->editorUrl((int) $zine['id']),
            ] + ZinePages::fromJson($zine['document'])->describe($args['page'] ?? null);
        });
    }

    public function checkPrint(array $args): array
    {
        return $this->answer(function () use ($args): array {
            $zine = $this->zine($args['zine_id'], 'load');
            return ['zine_id' => (int) $zine['id'], 'revision' => (int) $zine['revision']]
                + (new PrintCheck($this->container))->run($zine)
                + ['editor_url' => $this->editorUrl((int) $zine['id'])];
        });
    }

    public function createZine(array $args): array
    {
        return $this->answer(function () use ($args): array {
            $this->project($args['project_id'], 'create');
            $pages = ZinePages::fromJson(ZineModel::blankDocument($args['zine_title']));
            $pages->update(array_intersect_key($args, self::SETTINGS));
            $json = $pages->json();
            $zines = $this->zines();
            $zines->document($json);
            $id = $zines->create($args['project_id'], $args['zine_title'], $json, $this->user());
            return ['zine_id' => $id, 'revision' => 1, 'editor_url' => $this->editorUrl($id)];
        });
    }

    public function updateZine(array $args): array
    {
        return $this->edit($args, static function (ZinePages $pages) use ($args): array {
            $changes = array_intersect_key($args, self::SETTINGS);
            if ($changes === []) {
                throw new \InvalidArgumentException('Send zine_title, paper, margin_mm or look.');
            }
            $pages->update($changes);
            return [];
        });
    }

    public function writePage(array $args): array
    {
        return $this->edit($args, function (ZinePages $pages, int $projectId) use ($args): array {
            $fills = array_diff_key($args, ['zine_id' => 0, 'revision' => 0, 'page' => 0, 'layout' => 0]);
            foreach (array_intersect_key($fills, ['photo' => 0, 'photo2' => 0]) as $slot => $fileId) {
                $image = (new ZineImages($this->container))->read($projectId, $fileId)
                    ?? throw new \InvalidArgumentException("$slot: file $fileId is not a JPEG, PNG or WebP image in this project's files.");
                $fills[$slot] = ['file_id' => $fileId, 'w' => $image['w'], 'h' => $image['h'], 'name' => $image['name']];
            }
            $kept = $pages->write($args['page'], $args['layout'], $fills);
            return ['page' => $pages->describe($args['page'])['pages'][0], 'kept' => $kept, 'warnings' => self::warnings($pages, $args['page'])];
        });
    }

    public function editText(array $args): array
    {
        return $this->edit($args, static function (ZinePages $pages) use ($args): array {
            $pages->editText($args['item_id'], $args['text']);
            return ['warnings' => array_values(array_filter(
                PrintCheck::issues($pages->dog), static fn (array $issue): bool => ($issue['item_id'] ?? null) === $args['item_id'],
            ))];
        });
    }

    public function movePage(array $args): array
    {
        return $this->edit($args, static function (ZinePages $pages) use ($args): array {
            $pages->move($args['page'], $args['to_page']);
            $order = array_map(static fn (int $i, \stdClass $page): array => ['page' => $i + 1, 'layout' => $page->layout], array_keys($pages->dog->pages), $pages->dog->pages);
            // A page keeps its boxes when it moves, and the printer's border is on another side there.
            return ['pages' => $order, 'warnings' => self::warnings($pages, null, ['outside_safe_area'])];
        });
    }

    /** The issues an edit leaves, without empty pages: a zine is empty until it is written. */
    private static function warnings(ZinePages $pages, ?int $page, array $only = ['text_cut', 'missing_photo', 'outside_safe_area']): array
    {
        $issues = array_filter(PrintCheck::issues($pages->dog, $page), static fn (array $issue): bool => in_array($issue['issue'], $only, true));
        return array_slice(array_values($issues), 0, ZinePages::MAX_LISTED);
    }

    /**
     * One checked edit: access, the revision the agent read, the change, then the same save as the editor's.
     *
     * @param \Closure(ZinePages, int): array $change gets the zine and its project id; returns what to add to the answer
     */
    private function edit(array $args, \Closure $change): array
    {
        return $this->answer(function () use ($args, $change): array {
            $zine = $this->zine($args['zine_id'], 'save');
            $revision = (int) $zine['revision'];
            if ($args['revision'] !== $revision) {
                throw self::stale($revision);
            }
            $pages = ZinePages::fromJson($zine['document']);
            $result = $change($pages, (int) $zine['project_id']);
            $saved = $this->zines()->replace((int) $zine['id'], $revision, $pages->json(), $this->user());
            return ['zine_id' => (int) $zine['id'], 'revision' => $saved] + $result;
        });
    }

    /** Runs a handler, turning a refusal into the two exceptions whose meaning McpServer passes on. */
    private function answer(\Closure $handler): array
    {
        try {
            if ($this->user() < 1) {
                throw new AccessDeniedException();
            }
            return $handler();
        } catch (PageNotFoundException|AccessForbiddenException) {
            throw new AccessDeniedException();
        } catch (ZineRejected $e) {
            if ($e->code === 'conflict') {
                throw self::stale($e->extra['revision']);
            }
            $message = $e->getMessage();
            foreach (array_slice($e->extra['errors'] ?? [], 0, 10) as ['path' => $path, 'message' => $error]) {
                $message .= " $path $error.";
            }
            throw new \InvalidArgumentException($message);
        }
    }

    private static function stale(int $revision): \InvalidArgumentException
    {
        return new \InvalidArgumentException("The zine is now at revision $revision. Read it again.");
    }

    private function zine(int $id, string $action): array
    {
        $zine = $this->zines()->getById($id);
        (new ZineAuth($this->container))->authorize('ZineApiController', $action, (int) ($zine['project_id'] ?? 0));
        return $zine;
    }

    private function project(int $id, string $action): void
    {
        $project = $this->projectModel->getById($id);
        (new ZineAuth($this->container))->authorize('ZineController', $action, empty($project) ? 0 : $id);
    }

    private function user(): int
    {
        return (int) $this->userSession->getId();
    }

    private function zines(): ZineModel
    {
        return new ZineModel($this->container);
    }

    private function editorUrl(int $id): string
    {
        return $this->helper->url->to('ZineController', 'editor', ['plugin' => 'HotDogPress', 'zine_id' => $id], '', true);
    }
}
