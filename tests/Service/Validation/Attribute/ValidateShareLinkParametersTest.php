<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use PHPUnit\Framework\MockObject\MockObject;
use SmolCms\Data\Constant\ShareLinkLimits;
use SmolCms\Data\Constant\ShareLinkPage;
use SmolCms\Service\Core\ServiceResolver;
use SmolCms\Service\ShareLink\ShareLinkPageRegistry;
use SmolCms\Service\Validation\Attribute\ValidateShareLinkParameters;
use SmolCms\Service\Validation\ValidationContext;
use SmolCms\TestUtils\Attributes\Mock;
use SmolCms\TestUtils\SimpleTestCase;

class ValidateShareLinkParametersTest extends SimpleTestCase
{
    #[Mock(ServiceResolver::class)]
    private ServiceResolver|MockObject $serviceResolver;

    #[Mock(ShareLinkPageRegistry::class)]
    private ShareLinkPageRegistry|MockObject $pageRegistry;

    private ValidateShareLinkParameters $attribute;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attribute = new ValidateShareLinkParameters();
    }

    public function testAcceptsNullValue(): void
    {
        $this->serviceResolver
            ->expects(self::never())
            ->method('getService');
        $this->pageRegistry
            ->expects(self::never())
            ->method('normalizeParameters');
        self::assertTrue($this->validate(null, self::request('expense_calculator')));
    }

    public function testAcceptsParametersNormalizedByTheSelectedPagePolicy(): void
    {
        $parameters = ['calculation' => '0005'];
        $this->serviceResolver
            ->expects(self::once())
            ->method('getService')
            ->with(ShareLinkPageRegistry::class)
            ->willReturn($this->pageRegistry);
        $this->pageRegistry
            ->expects(self::once())
            ->method('normalizeParameters')
            ->with(ShareLinkPage::EXPENSE_CALCULATOR, $parameters)
            ->willReturn(['calculation' => '5']);

        self::assertTrue($this->validate($parameters, self::request('expense_calculator')));
    }

    public function testRejectsMalformedMapsWithoutResolvingTheRegistry(): void
    {
        $this->serviceResolver
            ->expects(self::never())
            ->method('getService');
        $this->pageRegistry
            ->expects(self::never())
            ->method('normalizeParameters');

        $tooMany = [];
        for ($index = 0; $index <= ShareLinkLimits::MAX_PARAMETERS; $index++) {
            $tooMany['key' . $index] = 'value';
        }
        $invalidValues = [
            'scalar' => '5',
            'integer' => 5,
            'empty map' => [],
            'list' => ['5'],
            'numeric key' => [0 => '5'],
            'integer value' => ['calculation' => 5],
            'boolean value' => ['calculation' => true],
            'null value' => ['calculation' => null],
            'empty key' => ['' => '5'],
            'empty value' => ['calculation' => ''],
            'invalid UTF-8 key' => ["\xFF" => '5'],
            'invalid UTF-8 value' => ['calculation' => "\xFF"],
            'overlong key' => [
                str_repeat('k', ShareLinkLimits::MAX_PARAMETER_KEY_LENGTH + 1) => '5',
            ],
            'overlong value' => [
                'calculation' => str_repeat('v', ShareLinkLimits::MAX_PARAMETER_VALUE_LENGTH + 1),
            ],
            'too many entries' => $tooMany,
        ];

        foreach ($invalidValues as $label => $value) {
            self::assertFalse(
                $this->validate($value, self::request('expense_calculator')),
                $label,
            );
        }
    }

    public function testRejectsInvalidOrMissingPageWithoutResolvingTheRegistry(): void
    {
        $this->serviceResolver
            ->expects(self::never())
            ->method('getService');
        $this->pageRegistry
            ->expects(self::never())
            ->method('normalizeParameters');

        $parameters = ['calculation' => '5'];
        foreach ([
            'null page' => self::request(null),
            'unknown page' => self::request('unknown'),
            'non-string page' => self::request(5),
            'array page' => self::request([]),
            'missing page property' => new class {
            },
        ] as $label => $object) {
            self::assertFalse($this->validate($parameters, $object), $label);
        }
    }

    public function testRejectsParametersThePagePolicyDoesNotNormalize(): void
    {
        $parameters = ['calculation' => 'not-a-number', 'extra' => '1'];
        $this->serviceResolver
            ->expects(self::once())
            ->method('getService')
            ->with(ShareLinkPageRegistry::class)
            ->willReturn($this->pageRegistry);
        $this->pageRegistry
            ->expects(self::once())
            ->method('normalizeParameters')
            ->with(ShareLinkPage::EXPENSE_CALCULATOR, $parameters)
            ->willReturn(null);

        self::assertFalse($this->validate($parameters, self::request('expense_calculator')));
    }

    public function testAcceptsEnumPageValue(): void
    {
        $parameters = ['calculation' => '5'];
        $this->serviceResolver
            ->expects(self::once())
            ->method('getService')
            ->with(ShareLinkPageRegistry::class)
            ->willReturn($this->pageRegistry);
        $this->pageRegistry
            ->expects(self::once())
            ->method('normalizeParameters')
            ->with(ShareLinkPage::EXPENSE_CALCULATOR, $parameters)
            ->willReturn($parameters);

        self::assertTrue($this->validate(
            $parameters,
            self::request(ShareLinkPage::EXPENSE_CALCULATOR),
        ));
    }

    public function testErrorMessage(): void
    {
        $this->serviceResolver
            ->expects(self::never())
            ->method('getService');
        $this->pageRegistry
            ->expects(self::never())
            ->method('normalizeParameters');
        self::assertSame(
            'Share link parameters must be a valid string map accepted by the selected page.',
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

    private static function request(mixed $page): object
    {
        return new class($page) {
            public function __construct(public mixed $page)
            {
            }
        };
    }
}
