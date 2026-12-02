<?php

declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\UserState;
use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;
use SmolCms\Service\Validation\Attribute\ValidateIntegerString;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class UserManagementUpdateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidateNotNull]
        #[ValidateIntegerString(min: 1, max: PHP_INT_MAX)]
        public ?string $id,
        #[ValidateNotNull]
        #[ValidateStringSize(minLength: 1, maxLength: 69, trim: true)]
        public ?string $displayName,
        #[ValidateNotNull]
        #[ValidateEnumValue(AccessLevel::class)]
        public ?int $accessLevel,
        #[ValidateStringSize(minLength: 1, maxLength: 255, trim: true)]
        public ?string $loginName = null,
        #[ValidateEnumValue(UserState::class)]
        public ?string $state = null,
    )
    {
        parent::__construct($rawRequest);
    }
}
