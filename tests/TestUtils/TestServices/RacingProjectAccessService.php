<?php
declare(strict_types=1);

namespace SmolCms\TestUtils\TestServices;

use SmolCms\Service\DB\ProjectEntityService;
use SmolCms\Service\DB\ProjectMemberEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\ProjectAccessService;

readonly class RacingProjectAccessService extends ProjectAccessService
{
    public function __construct(
        ProjectEntityService $projectEntityService,
        ProjectMemberEntityService $projectMemberEntityService,
        UserService $userService,
        private ProjectAccessRaceHook $hook,
    ) {
        parent::__construct(
            $projectEntityService,
            $projectMemberEntityService,
            $userService,
        );
    }

    public function listVisibleProjects(int $userId): array
    {
        $result = parent::listVisibleProjects($userId);
        $this->hook->runAfterListVisibleProjects();
        return $result;
    }
}
