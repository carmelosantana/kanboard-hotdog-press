<?php
namespace Kanboard\Plugin\HotDogPress\Controller;

use Kanboard\Plugin\HotDogPress\Model\ZineAuth;
use Kanboard\Plugin\HotDogPress\Model\ZineModel;

/** Loads the zine or project a request names, after ZineAuth's check for the controller's action. */
trait ZineAccess
{
    /** The zine named by :zine_id, if the user may run $action on it. */
    private function zineFor(string $action): array
    {
        $zine = (new ZineModel($this->container))->getById($this->request->getIntegerParam('zine_id'));
        $this->authorize($zine === null ? 0 : (int) $zine['project_id'], $action);
        return $zine;
    }

    /** The project named by :project_id, if the user may run $action in it. */
    private function projectFor(string $action): array
    {
        $project = $this->projectModel->getById($this->request->getIntegerParam('project_id'));
        $this->authorize(empty($project) ? 0 : (int) $project['id'], $action);
        return $project;
    }

    private function can(string $controller, string $action, int $projectId): bool
    {
        return (new ZineAuth($this->container))->can($controller, $action, $projectId);
    }

    private function authorize(int $projectId, string $action): void
    {
        (new ZineAuth($this->container))->authorize(substr(strrchr(static::class, '\\'), 1), $action, $projectId);
    }
}
