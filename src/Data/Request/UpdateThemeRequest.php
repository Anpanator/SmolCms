<?php
declare(strict_types=1);

namespace SmolCms\Data\Request;

use SmolCms\Data\Constant\UserTheme;
use SmolCms\Service\Validation\Attribute\ValidateEnumValue;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;

readonly class UpdateThemeRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[ValidateNotNull]
        #[ValidateEnumValue(UserTheme::class)]
        public ?string $theme,
    ) {
        parent::__construct($rawRequest);
    }
}
