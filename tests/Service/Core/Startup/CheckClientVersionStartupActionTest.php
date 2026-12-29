<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Core\Startup;

use PHPUnit\Framework\Attributes\DataProvider;
use SmolCms\Exception\ClientVersionMismatchException;
use SmolCms\Service\Core\DeployedCommitHash;
use SmolCms\Service\Core\Startup\CheckClientVersionStartupAction;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestContextService;

class CheckClientVersionStartupActionTest extends SimpleTestCase
{
    private const string DEPLOYED_HASH = 'abc1234';

    public function testRunActionAcceptsMatchingTrimmedHeader(): void
    {
        $action = $this->createAction(
            new DeployedCommitHash(self::DEPLOYED_HASH),
            [CheckClientVersionStartupAction::SERVER_VARIABLE => '  abc1234  '],
        );

        $action->runAction();

        self::assertTrue(true);
    }

    public function testRunActionRejectsMismatchedPresentHeader(): void
    {
        $action = $this->createAction(
            new DeployedCommitHash(self::DEPLOYED_HASH),
            [CheckClientVersionStartupAction::SERVER_VARIABLE => 'deadbee'],
        );

        try {
            $action->runAction();
            self::fail('A differing client commit hash must be rejected.');
        } catch (ClientVersionMismatchException $exception) {
            self::assertSame(426, $exception->getStatus()->value);
            self::assertStringNotContainsString(self::DEPLOYED_HASH, $exception->getMessage());
            self::assertStringNotContainsString('deadbee', $exception->getMessage());
        }
    }

    public function testRunActionSkipsMissingAndEmptyHeaders(): void
    {
        $deployedHash = new DeployedCommitHash(self::DEPLOYED_HASH);

        $this->createAction($deployedHash, [])->runAction();
        $this->createAction(
            $deployedHash,
            [CheckClientVersionStartupAction::SERVER_VARIABLE => ''],
        )->runAction();
        $this->createAction(
            $deployedHash,
            [CheckClientVersionStartupAction::SERVER_VARIABLE => '   '],
        )->runAction();

        self::assertTrue(true);
    }

    public function testRunActionSkipsWhenConfiguredHashIsUnset(): void
    {
        $action = $this->createAction(
            new DeployedCommitHash(static fn(): bool => false),
            [CheckClientVersionStartupAction::SERVER_VARIABLE => 'not-a-valid-hash'],
        );

        $action->runAction();

        self::assertTrue(true);
    }

    public function testRunActionSkipsEnforcementInCliMode(): void
    {
        $action = $this->createAction(
            new DeployedCommitHash('not-a-valid-deployed-hash'),
            [CheckClientVersionStartupAction::SERVER_VARIABLE => 'malformed'],
            cliMode: true,
        );

        $action->runAction();

        self::assertTrue(true);
    }

    public function testRunActionReadsServerArrayWhenNoSeamIsProvided(): void
    {
        $originalServer = $_SERVER;
        $_SERVER[CheckClientVersionStartupAction::SERVER_VARIABLE] = self::DEPLOYED_HASH;
        try {
            $action = new CheckClientVersionStartupAction(
                new DeployedCommitHash(self::DEPLOYED_HASH),
                $this->createContextService(cliMode: false),
            );
            $action->runAction();
        } finally {
            $_SERVER = $originalServer;
        }

        self::assertTrue(true);
    }

    public static function invalidHeaderProvider(): array
    {
        return [
            'non-string array' => [['abc1234']],
            'non-string integer' => [1234567],
            'too short' => ['abc123'],
            'too long' => [str_repeat('a', 41)],
            'non-hex' => ['abc12g7'],
            'uppercase' => ['ABC1234'],
            'internal control' => ["abc\n1234"],
            'leading control' => ["\x01abc1234"],
            'trailing control' => ["abc1234\x00"],
            'sentinel raw value' => ['attacker-secret-value'],
        ];
    }

    #[DataProvider('invalidHeaderProvider')]
    public function testRunActionRejectsMalformedHeaderWithoutLeakingRawValue(mixed $presented): void
    {
        $action = $this->createAction(
            new DeployedCommitHash(self::DEPLOYED_HASH),
            [CheckClientVersionStartupAction::SERVER_VARIABLE => $presented],
        );

        try {
            $action->runAction();
            self::fail('A malformed presented client hash must be rejected.');
        } catch (ClientVersionMismatchException $exception) {
            self::assertSame(426, $exception->getStatus()->value);
            if (is_string($presented)) {
                self::assertStringNotContainsString($presented, $exception->getMessage());
            }
            self::assertStringNotContainsString('attacker-secret-value', $exception->getMessage());
        }
    }

    /** @param array<string, mixed> $serverVariables */
    private function createAction(
        DeployedCommitHash $deployedCommitHash,
        array $serverVariables,
        bool $cliMode = false,
    ): CheckClientVersionStartupAction {
        return new CheckClientVersionStartupAction(
            $deployedCommitHash,
            $this->createContextService($cliMode),
            $serverVariables,
        );
    }

    private function createContextService(bool $cliMode): TestContextService
    {
        $contextService = new TestContextService();
        $contextService->setIsCliMode($cliMode);
        return $contextService;
    }
}
