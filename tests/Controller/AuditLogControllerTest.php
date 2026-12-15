<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\UserService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\LoginWithAccessLevel;
use SmolCms\TestUtils\UserFixtureTrait;

class AuditLogControllerTest extends FunctionalTestCase
{
    use LoginWithAccessLevel;
    use UserFixtureTrait;

    #[Autowire]
    private AuditLogService $auditLogService;

    #[Autowire]
    private UserService $userService;

    public function testAuditLogRequiresModAndFiltersByUserIdLoginNameAndDisplayName(): void
    {
        self::assertSame(HttpStatus::UNAUTHORIZED, $this->simulateAuditRequest()->getStatus());
        $this->loginUser('audit-viewer-' . bin2hex(random_bytes(4)), 'Audit Viewer');
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateAuditRequest()->getStatus());

        $token = bin2hex(random_bytes(5));
        $target = $this->createUserFixture('audit-login-' . $token, 'Audit Display ' . $token, AccessLevel::FELLOW);
        $targetId = $target->getId();
        $this->auditLogService->record($targetId, AuditActionType::TAG_ADDED, 'image_id=42;tag=filter-' . $token);
        $this->loginUserWithAccessLevel(
            'audit-mod-' . $token,
            'Audit Mod',
            AccessLevel::MOD,
        );

        foreach ([(string)$targetId, 'audit-login-' . $token, 'Audit Display ' . $token] as $query) {
            $response = $this->simulateAuditRequest(['q' => $query]);
            self::assertSame(HttpStatus::OK, $response->getStatus());
            $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
            $targetEntries = $body['entries']
                |> array_filter(?, static fn(array $entry): bool => $entry['user']['id'] === $targetId)
                |> array_values(...);
            self::assertCount(1, $targetEntries);
            self::assertSame([
                'id' => $targetId,
                'loginName' => 'audit-login-' . $token,
                'displayName' => 'Audit Display ' . $token,
            ], $targetEntries[0]['user']);
            self::assertSame(AuditActionType::TAG_ADDED->value, $targetEntries[0]['actionType']);
            self::assertSame('image_id=42;tag=filter-' . $token, $targetEntries[0]['context']);
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $targetEntries[0]['time']);
        }
    }

    public function testAuditLogShowsAnonymousEntriesAlongsideAuthenticatedOnes(): void
    {
        $token = bin2hex(random_bytes(5));
        $user = $this->createUserFixture('audit-mixed-' . $token, 'Audit Mixed ' . $token, AccessLevel::FELLOW);
        $this->auditLogService->record($user->getId(), AuditActionType::LOGIN_SUCCEEDED, 'login_name=' . $user->getLoginName());
        $this->auditLogService->record(null, AuditActionType::LOGIN_FAILED, 'login_name=unknown-' . $token);
        $this->auditLogService->record(null, AuditActionType::RATE_LIMITED, 'endpoint=login;client=192.0.2.44');
        $this->loginUserWithAccessLevel(
            'audit-anonymous-mod-' . $token,
            'Audit Anonymous Mod',
            AccessLevel::MOD,
        );

        $response = $this->simulateAuditRequest();
        $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);

        self::assertSame(HttpStatus::OK, $response->getStatus());
        $anonymousEntries = $body['entries']
            |> array_filter(?, static fn(array $entry): bool => $entry['anonymous'] === true)
            |> array_values(...);
        self::assertCount(2, $anonymousEntries);
        self::assertSame(
            [AuditActionType::RATE_LIMITED->value, AuditActionType::LOGIN_FAILED->value],
            array_column($anonymousEntries, 'actionType'),
        );
        foreach ($anonymousEntries as $entry) {
            self::assertNull($entry['user']);
        }
        $authenticatedEntries = $body['entries']
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['anonymous'] === false
                    && is_array($entry['user'])
                    && $entry['user']['id'] === $user->getId(),
            )
            |> array_values(...);
        self::assertCount(1, $authenticatedEntries);
        self::assertSame(AuditActionType::LOGIN_SUCCEEDED->value, $authenticatedEntries[0]['actionType']);
    }

    public function testAuditLogPaginatesNewestIdFirstAndRejectsInvalidParameters(): void
    {
        $token = bin2hex(random_bytes(5));
        $target = $this->createUserFixture('audit-page-' . $token, 'Audit Page ' . $token, AccessLevel::NOVICE);
        for ($index = 0; $index < 31; $index++) {
            $this->auditLogService->record(
                $target->getId(),
                $index % 2 === 0 ? AuditActionType::TAG_ADDED : AuditActionType::TAG_REMOVED,
                'row-' . $index,
            );
        }
        $this->loginUserWithAccessLevel(
            'audit-page-mod-' . bin2hex(random_bytes(5)),
            'Audit Page Mod',
            AccessLevel::MOD,
        );

        $firstResponse = $this->simulateAuditRequest(['page' => '1', 'q' => $token]);
        $firstPage = json_decode((string)$firstResponse->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(HttpStatus::OK, $firstResponse->getStatus());
        self::assertSame(31, $firstPage['total']);
        self::assertSame(30, $firstPage['perPage']);
        self::assertCount(30, $firstPage['entries']);
        self::assertSame('row-30', $firstPage['entries'][0]['context']);
        self::assertSame('row-1', $firstPage['entries'][29]['context']);

        $secondResponse = $this->simulateAuditRequest(['page' => '2', 'q' => $token]);
        $secondPage = json_decode((string)$secondResponse->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(2, $secondPage['page']);
        self::assertSame(31, $secondPage['total']);
        self::assertCount(1, $secondPage['entries']);
        self::assertSame('row-0', $secondPage['entries'][0]['context']);
        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateAuditRequest(['page' => '0'])->getStatus());
        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateAuditRequest(['q' => ['not-a-string']])->getStatus());
    }

    private function simulateAuditRequest(?array $params = null): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/audit-log'),
            method: HttpMethod::GET,
            getParams: $params,
        ));
    }
}
