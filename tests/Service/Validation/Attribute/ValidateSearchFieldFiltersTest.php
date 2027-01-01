<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Data\Request\Project\Attribute\ValidateSearchFieldFilters;
use SmolCms\Exception\BadRequestException;
use SmolCms\Service\Core\ServiceResolver;
use SmolCms\Service\Project\ProjectTaskFieldFilterService;
use SmolCms\Service\Validation\ValidationContext;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class ValidateSearchFieldFiltersTest extends SimpleTestCase
{
    #[Mock(ServiceResolver::class)]
    private ServiceResolver|\PHPUnit\Framework\MockObject\MockObject $serviceResolver;

    #[Mock(ProjectTaskFieldFilterService::class)]
    private ProjectTaskFieldFilterService|\PHPUnit\Framework\MockObject\MockObject $filterService;

    private ValidateSearchFieldFilters $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attribute = new ValidateSearchFieldFilters();
    }

    public function testNullEmptyAndMalformedMapsDoNotResolveTheService(): void
    {
        $this->serviceResolver
            ->expects(self::never())
            ->method('getService');
        $this->filterService
            ->expects(self::never())
            ->method('normalize');

        self::assertTrue($this->validate(null, self::searchRequest(null)));
        self::assertTrue($this->validate([], self::searchRequest(null)));
        self::assertFalse($this->validate('not-a-map', self::searchRequest('5')));
        self::assertFalse($this->validate([0 => 'value'], self::searchRequest('5')));
        self::assertFalse($this->validate(['abc' => 'value'], self::searchRequest('5')));
        self::assertFalse($this->validate([7 => ['nested']], self::searchRequest('5')));
    }

    public function testNonEmptyFiltersRequireAValidProjectIdWithoutResolvingTheService(): void
    {
        $this->serviceResolver
            ->expects(self::never())
            ->method('getService');
        $this->filterService
            ->expects(self::never())
            ->method('normalize');

        self::assertFalse($this->validate([7 => 'needle'], self::searchRequest(null)));
        self::assertFalse($this->validate([7 => 'needle'], self::searchRequest('')));
        self::assertFalse($this->validate([7 => 'needle'], self::searchRequest('abc')));
        self::assertFalse($this->validate([7 => 'needle'], self::searchRequest('0')));
        self::assertFalse($this->validate(
            [7 => 'needle'],
            new class {
            },
        ));
    }

    public function testValidFiltersResolveTheFilterServiceWithNormalizedProjectId(): void
    {
        $filters = [7 => 'needle'];
        $this->serviceResolver
            ->expects(self::once())
            ->method('getService')
            ->with(ProjectTaskFieldFilterService::class)
            ->willReturn($this->filterService);
        $this->filterService
            ->expects(self::once())
            ->method('normalize')
            ->with(5, $filters)
            ->willReturn([['fieldId' => 7, 'fieldType' => 'text', 'value' => 'needle']]);

        self::assertTrue($this->validate($filters, self::searchRequest('0005')));
    }

    public function testRejectedFiltersFailValidation(): void
    {
        $filters = [7 => 'needle'];
        $this->serviceResolver
            ->expects(self::once())
            ->method('getService')
            ->with(ProjectTaskFieldFilterService::class)
            ->willReturn($this->filterService);
        $this->filterService
            ->expects(self::once())
            ->method('normalize')
            ->with(5, $filters)
            ->willThrowException(new BadRequestException('A field filter does not belong to this project.'));

        self::assertFalse($this->validate($filters, self::searchRequest('5')));
    }

    public function testErrorMessage(): void
    {
        $this->serviceResolver
            ->expects(self::never())
            ->method('getService');
        $this->filterService
            ->expects(self::never())
            ->method('normalize');

        self::assertSame(
            'Field filters require a projectId and a valid map of field IDs to values.',
            $this->attribute->getErrorMessage(),
        );
    }

    private function validate(mixed $value, object $object): bool
    {
        return $this->attribute->validate(
            $value,
            new ValidationContext($object, $this->serviceResolver),
        );
    }

    private static function searchRequest(mixed $projectId): object
    {
        return new class($projectId) {
            public function __construct(public mixed $projectId)
            {
            }
        };
    }
}
