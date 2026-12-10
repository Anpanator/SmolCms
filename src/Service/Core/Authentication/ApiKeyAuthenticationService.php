<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Authentication;

use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Request\Request;
use SmolCms\Service\DB\ApiKeyService;

readonly class ApiKeyAuthenticationService
{
    public function __construct(private ApiKeyService $apiKeyService)
    {
    }

    public function resolve(Request $request): ?SessionUserData
    {
        $authorization = $request->getHeader(HttpHeader::AUTHORIZATION->value);
        if ($authorization === null
            || preg_match('/^Bearer\s+([a-f0-9]{64})$/iD', trim($authorization), $matches) !== 1) {
            return null;
        }

        return $this->apiKeyService->findUserDataByApiKey($matches[1]);
    }
}
