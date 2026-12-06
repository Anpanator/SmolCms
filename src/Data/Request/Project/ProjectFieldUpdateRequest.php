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
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class ProjectFieldUpdateRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateStringSize(minLength: 1, maxLength: ProjectService::FIELD_NAME_MAX_LENGTH, trim: true)]
        public ?string $name,
        #[ValidateEnumValue(ProjectFieldType::class)]
        public ?string $fieldType,
        #[ValidateProjectFieldOptions(requiredForSelect: false)]
        public ?array $options,
        #[ValidateBooleanFlag]
        public bool|int|string|null $required,
    )
    {
        parent::__construct($rawRequest);
    }
}
