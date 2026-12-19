<?php
namespace Kanboard\Plugin\HotDogPress\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;

/**
 * The one permission check for zines, for the web pages and the MCP tools, driven by the project access map in
 * Plugin.php. A project the user cannot even view is "not found", exactly like a missing id (no existence leak); one
 * they can view but whose role is too low for the action is "forbidden".
 */
class ZineAuth extends Base
{
    public function can(string $controller, string $action, int $projectId): bool
    {
        return $this->helper->user->hasProjectAccess($controller, $action, $projectId);
    }

    /** @throws PageNotFoundException|AccessForbiddenException */
    public function authorize(string $controller, string $action, int $projectId): void
    {
        if ($projectId === 0 || ! $this->can('ZineController', 'index', $projectId)) {
            throw new PageNotFoundException();
        }
        if (! $this->can($controller, $action, $projectId)) {
            throw new AccessForbiddenException();
        }
    }
}
