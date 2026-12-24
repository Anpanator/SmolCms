<?php

declare(strict_types=1);

namespace SmolCms\Controller;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Request\EmptyRequest;
use SmolCms\Data\Request\GlobalSettingsUpdateRequest;
use SmolCms\Data\Response\JsonResponse;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Attribute\Authenticated;
use SmolCms\Service\Core\Authentication\RequestIdentityService;
use SmolCms\Service\DB\GlobalSettingsService;

readonly class GlobalSettingsController
{
    public function __construct(
        private GlobalSettingsService $globalSettingsService,
        private RequestIdentityService $requestIdentityService,
    ) {
    }

    #[Authenticated(AccessLevel::MOD)]
    public function getAction(EmptyRequest $request): Response
    {
        return new JsonResponse([
            'settings' => $this->globalSettingsService->getSettings(),
        ]);
    }

    #[Authenticated(AccessLevel::MOD)]
    public function postAction(GlobalSettingsUpdateRequest $request): Response
    {
        $actor = $this->requestIdentityService->requireUserData();
        $this->globalSettingsService->updateSettings($request->toSettingValues(), $actor->id);
        return new JsonResponse([
            'settings' => $this->globalSettingsService->getSettings(),
        ]);
    }
}
