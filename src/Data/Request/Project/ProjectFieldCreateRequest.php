<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Request\Project\Attribute\ValidateBooleanFlag;
use SmolCms\Data\Request\Project\Attribute\ValidateProjectFieldOptions;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class ProjectFieldCreateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateStringSize(minLength: 1, maxLength: ProjectService::FIELD_NAME_MAX_LENGTH, trim: true)]
        public ?string $name,
        #[ValidateNotNull]
        #[ValidateEnumValue(ProjectFieldType::class)]
        public ?string $fieldType,
        #[ValidateProjectFieldOptions]
        public ?array $options,
        #[ValidateBooleanFlag]
        public bool|int|string|null $required,
    )
    {
        parent::__construct($rawRequest);
    }
}
