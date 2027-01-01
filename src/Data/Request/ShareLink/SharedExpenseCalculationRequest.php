<?php

declare(strict_types=1);

namespace SmolCms\Data\Request\ShareLink;

use SensitiveParameter;
use SmolCms\Data\Request\Attribute\FromQuery;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;

/**
 * Public shared calculation query contract:
 * GET /api/shared/expense-calculator/calculation?calculation=<id>&share=<token>.
 * Raw values stay untyped so malformed, missing, or oversized input reaches
 * share-link access resolution and returns the same empty 404 as an invalid or
 * expired token.
 */
readonly class SharedExpenseCalculationRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[FromQuery]
        public mixed $calculation = null,
        #[SensitiveParameter]
        #[FromQuery]
        public mixed $share = null,
    ) {
        parent::__construct($rawRequest);
    }
}
