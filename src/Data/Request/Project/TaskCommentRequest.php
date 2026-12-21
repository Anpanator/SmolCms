<?php
declare(strict_types=1);

namespace SmolCms\Data\Request\Project;

use SmolCms\Data\Constant\TaskCommentDecisionLimits;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Request\ValidatedRequest;
use SmolCms\Service\OpenApi\Attribute\OpenApiProperty;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\Service\Validation\Attribute\ValidateNotNull;
use SmolCms\Service\Validation\Attribute\ValidateStringSize;
use SmolCms\Service\Validation\Attribute\ValidateTaskDecision;

readonly class TaskCommentRequest extends ValidatedRequest
{
    public function __construct(
        Request $rawRequest,
        #[OpenApiProperty(description: 'Comment text. Supports Discord-style Markdown.')]
        #[ValidateNotNull]
        #[ValidateStringSize(minLength: 1, maxLength: TaskCommentService::MAX_BODY_LENGTH, trim: true)]
        public ?string $body,
        #[OpenApiProperty(
            description: 'Optional creation-only decision. Decision data cannot be added or changed later.',
            schema: [
                'type' => 'object',
                'nullable' => true,
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'enum' => ['simple', 'options'],
                    ],
                    'options' => [
                        'type' => 'array',
                        'maxItems' => TaskCommentDecisionLimits::MAX_OPTIONS,
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'label' => [
                                    'type' => 'string',
                                    'minLength' => 1,
                                    'maxLength' => TaskCommentDecisionLimits::MAX_LABEL_LENGTH,
                                ],
                                'text' => [
                                    'type' => 'string',
                                    'minLength' => 1,
                                    'maxLength' => TaskCommentDecisionLimits::MAX_TEXT_LENGTH,
                                ],
                            ],
                            'required' => ['label', 'text'],
                        ],
                    ],
                ],
                'required' => ['type'],
            ],
        )]
        #[ValidateTaskDecision]
        public ?array $decision = null,
    )
    {
        parent::__construct($rawRequest);
    }
}
