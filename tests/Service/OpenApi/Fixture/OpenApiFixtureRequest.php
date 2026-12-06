<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\OpenApi\Fixture;

use SmolCms\Data\Constant\ProjectStateKind;
use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateRange;
use SmolCms\Service\Validation\Attribute\ValidateRegex;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;

readonly class OpenApiFixtureRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        #[ValidateStringSize(minLength: 1, maxLength: 50)]
        public ?string $search,
        #[ValidateNotNull]
        #[ValidateStringSize(minLength: 1, maxLength: 120)]
        #[OpenApiProperty(description: 'Task title')]
        public string $title,
        #[ValidateNotNull]
        #[ValidateRange(min: 1, max: 10)]
        public int $priority,
        #[ValidateRange(min: 0.5, max: 9.5)]
        public ?float $weight,
        #[ValidateEnumValue(ProjectStateKind::class)]
        public ?string $kind,
        #[ValidateRegex('/^[a-z][a-z0-9-]*$/')]
        public ?string $slug,
        public ?array $labels,
        public ?bool $archived,
        public ?array $files = null,
    ) {
        parent::__construct($rawRequest);
    }
}
