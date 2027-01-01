<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use PDO;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\RequestInput;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\SessionEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\DB\WebAuthnCredentialEntityService;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\LoginWithAccessLevel;
use SmolCms\TestUtils\TestServices\ControllableClock;
use SmolCms\TestUtils\UserFixtureTrait;
use SmolCms\TestUtils\WebAuthnCredentialFixtureTrait;
use SmolCms\TestUtils\WebAuthnTestUtils;

class UserManagementControllerTest extends FunctionalTestCase
{
    use LoginWithAccessLevel;
    use UserFixtureTrait;
    use WebAuthnCredentialFixtureTrait;

    private const string PASSWORD = 'secure-password-123';
    private const string CLIENT_ADDRESS = '203.0.113.90';
    private const int PORT = 8443;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private AuditLogQueryService $auditLogService;

    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private WebAuthnCredentialEntityService $credentialEntityService;

    #[Autowire]
    private SessionEntityService $sessionEntityService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private Clock $clock;

    #[Autowire]
    private RequestInput $requestInput;

    private ControllableClock $controllableClock;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::registerTestServices(
            new Service(
                identifier: Clock::class,
                class: ControllableClock::class,
            ),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertInstanceOf(ControllableClock::class, $this->clock);
        $this->controllableClock = $this->clock;
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:00'));
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
        $_SESSION = [];
        parent::tearDown();
    }

    public function testUserSearchRequiresModFiltersAndPaginatesThirtyPerPage(): void
    {
        self::assertSame(HttpStatus::UNAUTHORIZED, $this->simulateUsersRequest()->getStatus());
        $this->loginUser('users-novice-' . bin2hex(random_bytes(4)), 'Users Novice');
        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateUsersRequest()->getStatus());

        $token = bin2hex(random_bytes(5));
        $target = $this->createUserFixture(
            'users-search-login-' . $token,
            'Users Search Display ' . $token,
            AccessLevel::FELLOW,
            registerDate: new DateTime('2026-10-19 12:00:00'),
        );
        $this->loginUserWithAccessLevel(
            'users-mod-' . bin2hex(random_bytes(4)),
            'Users Mod',
            AccessLevel::MOD,
        );

        foreach ([(string)$target->getId(), 'users-search-login-' . $token, 'Users Search Display ' . $token] as $query) {
            $response = $this->simulateUsersRequest(['q' => $query]);
            self::assertSame(HttpStatus::OK, $response->getStatus());
            $body = json_decode((string)$response->getContent(), true, JSON_THROW_ON_ERROR);
            $matchingUsers = $body['users']
                |> array_filter(?, static fn(array $user): bool => $user['id'] === $target->getId())
                |> array_values(...);
            self::assertCount(1, $matchingUsers);
            self::assertSame([
                'id' => $target->getId(),
                'loginName' => 'users-search-login-' . $token,
                'displayName' => 'Users Search Display ' . $token,
                'accessLevel' => AccessLevel::FELLOW->value,
                'registerDate' => '2026-10-19 12:00:00',
            ], $matchingUsers[0]);
        }

        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateUsersRequest(['page' => '0'])->getStatus());
        self::assertSame(HttpStatus::BAD_REQUEST, $this->simulateUsersRequest(['q' => ['invalid']])->getStatus());

        $pageToken = bin2hex(random_bytes(5));
        for ($index = 0; $index < 31; $index++) {
            $this->createUserFixture(
                'users-page-' . $pageToken . '-' . sprintf('%02d', $index),
                'Users Page ' . $pageToken . ' ' . $index,
                AccessLevel::NOVICE,
            );
        }
        $firstResponse = $this->simulateUsersRequest(['q' => $pageToken]);
        $firstPage = json_decode((string)$firstResponse->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(31, $firstPage['total']);
        self::assertSame(30, $firstPage['perPage']);
        self::assertCount(30, $firstPage['users']);
        self::assertSame(1, $firstPage['page']);

        $secondResponse = $this->simulateUsersRequest(['page' => '2', 'q' => $pageToken]);
        $secondPage = json_decode((string)$secondResponse->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertSame(2, $secondPage['page']);
        self::assertSame(31, $secondPage['total']);
        self::assertCount(1, $secondPage['users']);
    }

    public function testUserUpdateEnforcesAccessGuardAndOnlyChangesDisplayNameAndLevel(): void
    {
        self::assertSame(
            HttpStatus::UNAUTHORIZED,
            $this->simulateUserUpdate(1, ['displayName' => 'Changed', 'accessLevel' => AccessLevel::NOVICE->value])->getStatus(),
        );
        $this->loginUser('users-update-novice-' . bin2hex(random_bytes(4)), 'Users Update Novice');
        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateUserUpdate(1, ['displayName' => 'Changed', 'accessLevel' => AccessLevel::NOVICE->value])->getStatus(),
        );

        $admin = $this->createUserFixture('users-admin-' . bin2hex(random_bytes(4)), 'Protected Admin', AccessLevel::ADMIN);
        $sameLevelMod = $this->createUserFixture('users-target-mod-' . bin2hex(random_bytes(4)), 'Target Mod', AccessLevel::MOD);
        $fellow = $this->createUserFixture('users-target-fellow-' . bin2hex(random_bytes(4)), 'Target Fellow', AccessLevel::FELLOW);
        $novice = $this->createUserFixture('users-target-novice-' . bin2hex(random_bytes(4)), 'Target Novice', AccessLevel::NOVICE);
        $actorLoginName = 'users-update-mod-' . bin2hex(random_bytes(4));
        $this->loginUserWithAccessLevel(
            $actorLoginName,
            'Users Update Mod',
            AccessLevel::MOD,
        );

        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateUserUpdate($admin->getId(), [
                'displayName' => 'Should Not Change Admin',
                'accessLevel' => AccessLevel::NOVICE->value,
            ])->getStatus(),
        );
        self::assertSame('Protected Admin', $this->userService->findOneById($admin->getId())->getDisplayName());

        self::assertSame(
            HttpStatus::FORBIDDEN,
            $this->simulateUserUpdate($sameLevelMod->getId(), [
                'displayName' => 'Should Not Change Same-Level User',
                'accessLevel' => AccessLevel::FELLOW->value,
            ])->getStatus(),
        );
        self::assertSame('Target Mod', $this->userService->findOneById($sameLevelMod->getId())->getDisplayName());
        self::assertSame(AccessLevel::MOD, $this->userService->findOneById($sameLevelMod->getId())->getAccessLevel());

        $fellowResponse = $this->simulateUserUpdate($fellow->getId(), [
            'displayName' => 'Updated Fellow Display',
            'accessLevel' => AccessLevel::NOVICE->value,
        ]);
        self::assertSame(HttpStatus::OK, $fellowResponse->getStatus());
        self::assertSame(
            ['user' => [
                'id' => $fellow->getId(),
                'loginName' => $fellow->getLoginName(),
                'displayName' => 'Updated Fellow Display',
                'accessLevel' => AccessLevel::NOVICE->value,
            ]],
            json_decode((string)$fellowResponse->getContent(), true, JSON_THROW_ON_ERROR),
        );
        self::assertSame(AccessLevel::NOVICE, $this->userService->findOneById($fellow->getId())->getAccessLevel());

        $noviceResponse = $this->simulateUserUpdate($novice->getId(), [
            'displayName' => 'Updated Novice Display',
            'accessLevel' => AccessLevel::FELLOW->value,
        ]);
        self::assertSame(HttpStatus::OK, $noviceResponse->getStatus());
        self::assertSame(AccessLevel::FELLOW, $this->userService->findOneById($novice->getId())->getAccessLevel());

        foreach ([AccessLevel::MOD, AccessLevel::ADMIN] as $forbiddenLevel) {
            self::assertSame(
                HttpStatus::FORBIDDEN,
                $this->simulateUserUpdate($novice->getId(), [
                    'displayName' => 'Escalation Attempt',
                    'accessLevel' => $forbiddenLevel->value,
                ])->getStatus(),
            );
            $unchangedNovice = $this->userService->findOneById($novice->getId());
            self::assertSame('Updated Novice Display', $unchangedNovice->getDisplayName());
            self::assertSame(AccessLevel::FELLOW, $unchangedNovice->getAccessLevel());
        }

        $actor = $this->userService->findOneByLoginName($actorLoginName);
        self::assertNotNull($actor);
        foreach ([AccessLevel::FELLOW, AccessLevel::ADMIN] as $requestedActorLevel) {
            self::assertSame(
                HttpStatus::FORBIDDEN,
                $this->simulateUserUpdate($actor->getId(), [
                    'displayName' => 'Self Update Attempt',
                    'accessLevel' => $requestedActorLevel->value,
                ])->getStatus(),
            );
            $unchangedActor = $this->userService->findOneById($actor->getId());
            self::assertSame('Users Update Mod', $unchangedActor->getDisplayName());
            self::assertSame(AccessLevel::MOD, $unchangedActor->getAccessLevel());
        }

        self::assertSame(
            HttpStatus::NOT_FOUND,
            $this->simulateUserUpdate(999999, [
                'displayName' => 'Missing',
                'accessLevel' => AccessLevel::NOVICE->value,
            ])->getStatus(),
        );
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateUserUpdate('bad', [
                'displayName' => 'Missing',
                'accessLevel' => AccessLevel::NOVICE->value,
            ])->getStatus(),
        );
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateUserUpdate($novice->getId(), [
                'displayName' => '',
                'accessLevel' => AccessLevel::NOVICE->value,
            ])->getStatus(),
        );
        self::assertSame(
            HttpStatus::BAD_REQUEST,
            $this->simulateUserUpdate($novice->getId(), [
                'displayName' => 'Invalid Level',
                'accessLevel' => 123,
            ])->getStatus(),
        );
    }

    public function testUserUpdateCanChangeStateAndAuditsTheChange(): void
    {
        $token = bin2hex(random_bytes(5));
        $target = $this->createUserFixture('users-state-target-' . $token, 'State Target', AccessLevel::NOVICE);
        $this->loginUserWithAccessLevel(
            'users-state-mod-' . $token,
            'Users State Mod',
            AccessLevel::MOD,
        );
        $actorId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($actorId);

        $response = $this->simulateUserUpdate($target->getId(), [
            'displayName' => 'State Target',
            'accessLevel' => AccessLevel::NOVICE->value,
            'state' => 'banned',
        ]);

        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame('banned', $this->userService->findOneById($target->getId())->getState());

        $stateAuditEntries = $this->stateAuditEntries($actorId);
        self::assertCount(1, $stateAuditEntries);
        self::assertStringContainsString('target_user_id=' . $target->getId(), $stateAuditEntries[0]['context']);
        self::assertStringContainsString('state=active->banned', $stateAuditEntries[0]['context']);

        $unchanged = $this->simulateUserUpdate($target->getId(), [
            'displayName' => 'State Target',
            'accessLevel' => AccessLevel::NOVICE->value,
            'state' => 'banned',
        ]);
        self::assertSame(HttpStatus::OK, $unchanged->getStatus());
        self::assertCount(1, $this->stateAuditEntries($actorId));

        foreach (['invalid', 'active ', ''] as $invalidState) {
            self::assertSame(
                HttpStatus::BAD_REQUEST,
                $this->simulateUserUpdate($target->getId(), [
                    'displayName' => 'State Target',
                    'accessLevel' => AccessLevel::NOVICE->value,
                    'state' => $invalidState,
                ])->getStatus(),
            );
        }
        self::assertSame('banned', $this->userService->findOneById($target->getId())->getState());

        foreach ([150, 999, AccessLevel::ADMIN->value + 1] as $invalidAccessLevel) {
            self::assertSame(
                HttpStatus::BAD_REQUEST,
                $this->simulateUserUpdate($target->getId(), [
                    'displayName' => 'State Target',
                    'accessLevel' => $invalidAccessLevel,
                ])->getStatus(),
            );
        }
        self::assertSame(AccessLevel::NOVICE, $this->userService->findOneById($target->getId())->getAccessLevel());
    }

    public function testBannedUserSessionIsRejectedAsUnauthenticatedAndDestroyed(): void
    {
        $loginName = 'users-banned-session-' . bin2hex(random_bytes(5));
        $this->loginUser($loginName, 'Banned Session User');
        $user = $this->userService->findOneByLoginName($loginName);
        self::assertNotNull($user);
        $user->setState('banned');
        $this->userService->update($user);

        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/profile'),
            method: HttpMethod::GET,
        ));

        self::assertSame(HttpStatus::UNAUTHORIZED, $response->getStatus());
        self::assertNull($this->sessionService->getUserData());
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testUserUpdateRequiresIdDisplayNameAndAccessLevel(): void
    {
        $this->loginUserWithAccessLevel(
            'users-required-fields-mod-' . bin2hex(random_bytes(4)),
            'Users Required Fields Mod',
            AccessLevel::MOD,
        );
        $target = $this->createUserFixture(
            'users-required-fields-target-' . bin2hex(random_bytes(4)),
            'Required Fields Target',
            AccessLevel::NOVICE,
        );
        $validFields = [
            'displayName' => 'Updated Required Fields Target',
            'accessLevel' => AccessLevel::NOVICE->value,
        ];

        $withoutQuery = $this->simulateUserUpdate(null, $validFields);
        self::assertSame(HttpStatus::BAD_REQUEST, $withoutQuery->getStatus());

        $withoutIdOrBody = $this->simulateUserUpdate(null, []);
        self::assertSame(HttpStatus::BAD_REQUEST, $withoutIdOrBody->getStatus());

        $withoutDisplayName = $this->simulateUserUpdate($target->getId(), [
            'accessLevel' => AccessLevel::NOVICE->value,
        ]);
        self::assertSame(HttpStatus::BAD_REQUEST, $withoutDisplayName->getStatus());

        $withoutAccessLevel = $this->simulateUserUpdate($target->getId(), [
            'displayName' => 'Missing Access Level',
        ]);
        self::assertSame(HttpStatus::BAD_REQUEST, $withoutAccessLevel->getStatus());
    }

    public function testProtectedRequestsUseDatabaseRoleAndRefreshSessionRoleAfterDemotion(): void
    {
        $loginName = 'users-stale-session-' . bin2hex(random_bytes(4));
        $this->loginUserWithAccessLevel($loginName, 'Stale Session Mod', AccessLevel::MOD);
        $user = $this->userService->findOneByLoginName($loginName);
        self::assertNotNull($user);

        $user->setAccessLevel(AccessLevel::FELLOW);
        $this->userService->update($user);

        self::assertSame(HttpStatus::FORBIDDEN, $this->simulateUsersRequest()->getStatus());

        $sessionUser = $this->sessionService->getUserData();
        self::assertNotNull($sessionUser);
        self::assertSame(AccessLevel::FELLOW, $sessionUser->accessLevel);
        self::assertSame('Stale Session Mod', $sessionUser->displayName);
    }

    public function testUserUpdateCanChangeLoginNameAndChecksUniquenessAndValidation(): void
    {
        $token = bin2hex(random_bytes(5));
        $target = $this->createUserFixture('users-login-target-' . $token, 'Login Target', AccessLevel::NOVICE);
        $other = $this->createUserFixture('users-login-other-' . $token, 'Login Other', AccessLevel::NOVICE);
        $this->loginUserWithAccessLevel(
            'users-login-mod-' . $token,
            'Users Login Mod',
            AccessLevel::MOD,
        );
        $actorId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($actorId);

        $updatedLoginName = 'users-login-updated-' . $token;
        $this->sessionService->setWebAuthnReauthConfirmation($actorId);
        $updatedResponse = $this->simulateUserUpdate($target->getId(), [
            'loginName' => $updatedLoginName,
            'displayName' => 'Updated Login Target',
            'accessLevel' => AccessLevel::NOVICE->value,
        ]);
        self::assertSame(HttpStatus::OK, $updatedResponse->getStatus());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        self::assertSame([
            'user' => [
                'id' => $target->getId(),
                'loginName' => $updatedLoginName,
                'displayName' => 'Updated Login Target',
                'accessLevel' => AccessLevel::NOVICE->value,
            ],
        ], json_decode((string)$updatedResponse->getContent(), true, JSON_THROW_ON_ERROR));
        self::assertSame($updatedLoginName, $this->userService->findOneById($target->getId())->getLoginName());

        $unchangedResponse = $this->simulateUserUpdate($target->getId(), [
            'displayName' => 'Login Name Unchanged',
            'accessLevel' => AccessLevel::NOVICE->value,
        ]);
        self::assertSame(HttpStatus::OK, $unchangedResponse->getStatus());
        self::assertSame(
            $updatedLoginName,
            $this->userService->findOneById($target->getId())->getLoginName(),
            'an absent loginName should leave the current login name unchanged',
        );

        $nullResponse = $this->simulateUserUpdate($target->getId(), [
            'loginName' => null,
            'displayName' => 'Login Name Still Unchanged',
            'accessLevel' => AccessLevel::NOVICE->value,
        ]);
        self::assertSame(HttpStatus::OK, $nullResponse->getStatus());
        self::assertSame($updatedLoginName, $this->userService->findOneById($target->getId())->getLoginName());

        $duplicateResponse = $this->simulateUserUpdate($target->getId(), [
            'loginName' => $other->getLoginName(),
            'displayName' => 'Should Not Be Saved',
            'accessLevel' => AccessLevel::NOVICE->value,
        ]);
        self::assertSame(HttpStatus::CONFLICT, $duplicateResponse->getStatus());
        $afterDuplicate = $this->userService->findOneById($target->getId());
        self::assertSame($updatedLoginName, $afterDuplicate->getLoginName());
        self::assertSame('Login Name Still Unchanged', $afterDuplicate->getDisplayName());

        foreach (['', str_repeat('a', 256)] as $invalidLoginName) {
            self::assertSame(
                HttpStatus::BAD_REQUEST,
                $this->simulateUserUpdate($target->getId(), [
                    'loginName' => $invalidLoginName,
                    'displayName' => 'Valid Display',
                    'accessLevel' => AccessLevel::NOVICE->value,
                ])->getStatus(),
            );
        }
    }

    public function testUserUpdateLoginNameChangeRequiresFreshReauthenticationConfirmation(): void
    {
        $token = bin2hex(random_bytes(5));
        $other = $this->createUserFixture('users-gate-other-' . $token, 'Gate Other', AccessLevel::NOVICE);
        $target = $this->createUserFixture('users-gate-target-' . $token, 'Gate Target', AccessLevel::NOVICE);
        $this->loginUserWithAccessLevel(
            'users-gate-mod-' . $token,
            'Users Gate Mod',
            AccessLevel::MOD,
        );
        $actorId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($actorId);

        foreach ([
            [
                'displayName' => 'Display Only Updated',
                'accessLevel' => AccessLevel::NOVICE->value,
            ],
            [
                'displayName' => 'Display Only Updated',
                'accessLevel' => AccessLevel::FELLOW->value,
            ],
            [
                'displayName' => 'Display Only Updated',
                'accessLevel' => AccessLevel::FELLOW->value,
                'state' => 'banned',
            ],
            [
                'loginName' => '  ' . $target->getLoginName() . '  ',
                'displayName' => 'Unchanged Login Trimmed',
                'accessLevel' => AccessLevel::FELLOW->value,
            ],
        ] as $index => $body) {
            $response = $this->simulateUserUpdate($target->getId(), $body);
            self::assertSame(HttpStatus::OK, $response->getStatus(), "case $index");
            self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        }
        $afterNonLoginUpdates = $this->userService->findOneById($target->getId());
        self::assertSame($target->getLoginName(), $afterNonLoginUpdates->getLoginName());
        self::assertSame('Unchanged Login Trimmed', $afterNonLoginUpdates->getDisplayName());
        self::assertSame(AccessLevel::FELLOW, $afterNonLoginUpdates->getAccessLevel());
        self::assertSame('banned', $afterNonLoginUpdates->getState());

        $newLoginName = 'users-gate-new-' . $token;
        $body = [
            'loginName' => $newLoginName,
            'displayName' => 'Should Not Save Missing Confirmation',
            'accessLevel' => AccessLevel::FELLOW->value,
        ];
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->simulateUserUpdate($target->getId(), $body),
        );
        self::assertSame($target->getLoginName(), $this->userService->findOneById($target->getId())->getLoginName());
        self::assertSame('Unchanged Login Trimmed', $this->userService->findOneById($target->getId())->getDisplayName());

        $this->sessionService->setWebAuthnReauthConfirmation($actorId);
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:05:00'));
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->simulateUserUpdate($target->getId(), [
                ...$body,
                'displayName' => 'Should Not Save Expired Confirmation',
            ]),
        );
        self::assertSame($target->getLoginName(), $this->userService->findOneById($target->getId())->getLoginName());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));

        $this->sessionService->setWebAuthnReauthConfirmation($target->getId());
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->simulateUserUpdate($target->getId(), [
                ...$body,
                'displayName' => 'Should Not Save Wrong User',
            ]),
        );

        $this->sessionService->setWebAuthnReauthConfirmation($actorId);
        $duplicate = $this->simulateUserUpdate($target->getId(), [
            ...$body,
            'loginName' => $other->getLoginName(),
            'displayName' => 'Should Not Save Duplicate',
        ]);
        self::assertSame(HttpStatus::CONFLICT, $duplicate->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        self::assertSame($target->getLoginName(), $this->userService->findOneById($target->getId())->getLoginName());

        $policyDenied = $this->simulateUserUpdate($actorId, [
            'loginName' => 'users-gate-self-' . $token,
            'displayName' => 'Users Gate Mod',
            'accessLevel' => AccessLevel::MOD->value,
        ]);
        self::assertSame(HttpStatus::FORBIDDEN, $policyDenied->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));

        $success = $this->simulateUserUpdate($target->getId(), [
            ...$body,
            'displayName' => 'Changed Login Display',
        ]);
        self::assertSame(HttpStatus::OK, $success->getStatus());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        $updated = $this->userService->findOneById($target->getId());
        self::assertSame($newLoginName, $updated->getLoginName());
        self::assertSame('Changed Login Display', $updated->getDisplayName());
        $loginNameAudits = $this->auditEntries($actorId, AuditActionType::USER_LOGIN_NAME_CHANGED);
        self::assertCount(1, $loginNameAudits);
        self::assertSame(
            sprintf(
                'target_user_id=%d;login_name=%s->%s',
                $target->getId(),
                $target->getLoginName(),
                $newLoginName,
            ),
            $loginNameAudits[0]['context'],
        );

        $afterSuccess = $this->simulateUserUpdate($target->getId(), [
            ...$body,
            'loginName' => 'users-gate-third-' . $token,
            'displayName' => 'Should Not Save After Consume',
        ]);
        $this->assertEmptyError(HttpStatus::PRECONDITION_REQUIRED, $afterSuccess);
        self::assertSame($newLoginName, $this->userService->findOneById($target->getId())->getLoginName());
    }

    public function testUserUpdateLoginNameAcceptsPasswordOnlyReauthForActorWithoutKeys(): void
    {
        $token = bin2hex(random_bytes(5));
        $target = $this->createUserFixture(
            'users-login-password-target-' . $token,
            'Login Password Target',
            AccessLevel::NOVICE,
        );
        $actor = $this->createUserFixture(
            'users-login-password-mod-' . $token,
            'Login Password Mod',
            AccessLevel::MOD,
            password: $this->hashTestPassword(self::PASSWORD),
        );
        $actorId = IdTestUtils::requireId($actor->getId());
        $this->signIn($actor);
        self::assertFalse($this->credentialEntityService->hasByUserId($actorId));

        $options = $this->jsonBody($this->postApi('/api/reauth/options', []));
        self::assertSame(['secondFactorRequired' => false], $options);
        $reauth = $this->postApi('/api/reauth', ['password' => self::PASSWORD]);
        self::assertSame(HttpStatus::NO_CONTENT, $reauth->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));

        $newLoginName = 'users-login-password-new-' . $token;
        $response = $this->simulateUserUpdate($target->getId(), [
            'loginName' => $newLoginName,
            'displayName' => 'Login Password Updated',
            'accessLevel' => AccessLevel::NOVICE->value,
        ]);
        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame($newLoginName, $this->userService->findOneById($target->getId())->getLoginName());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        self::assertCount(1, $this->auditEntries($actorId, AuditActionType::USER_LOGIN_NAME_CHANGED));

        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->simulateUserUpdate($target->getId(), [
                'loginName' => 'users-login-password-reused-' . $token,
                'displayName' => 'Must Not Update',
                'accessLevel' => AccessLevel::NOVICE->value,
            ]),
        );
        self::assertSame($newLoginName, $this->userService->findOneById($target->getId())->getLoginName());
        self::assertCount(1, $this->auditEntries($actorId, AuditActionType::USER_LOGIN_NAME_CHANGED));
    }

    public function testUserUpdateLoginNameRequiresPasswordAndAssertionForKeyedActor(): void
    {
        $token = bin2hex(random_bytes(5));
        $rawCredentialId = 'users-login-keyed-actor-' . $token;
        $actor = $this->createUserFixture(
            'users-login-keyed-mod-' . $token,
            'Login Keyed Mod',
            AccessLevel::MOD,
            password: $this->hashTestPassword(self::PASSWORD),
        );
        $actorId = IdTestUtils::requireId($actor->getId());
        $this->createWebAuthnCredentialFixture(
            userId: $actorId,
            credentialId: Base64Url::encode($rawCredentialId),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            name: 'Login Actor Key',
            transports: 'usb',
        );
        $target = $this->createUserFixture(
            'users-login-keyed-target-' . $token,
            'Login Keyed Target',
            AccessLevel::NOVICE,
        );
        $this->signIn($actor);
        $originalLoginName = $target->getLoginName();
        $body = [
            'loginName' => 'users-login-keyed-new-' . $token,
            'displayName' => 'Must Not Update Without Assertion',
            'accessLevel' => AccessLevel::NOVICE->value,
        ];

        $passwordOnly = $this->postApi('/api/reauth', ['password' => self::PASSWORD]);
        $this->assertEmptyError(HttpStatus::FORBIDDEN, $passwordOnly);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->simulateUserUpdate($target->getId(), $body),
        );
        self::assertSame($originalLoginName, $this->userService->findOneById($target->getId())->getLoginName());
        self::assertSame([], $this->auditEntries($actorId, AuditActionType::USER_LOGIN_NAME_CHANGED));

        $options = $this->jsonBody($this->postApi('/api/reauth/options', []));
        self::assertTrue($options['secondFactorRequired']);
        $assertion = $this->assertionPayload($options['publicKey']['challenge'], $rawCredentialId);
        $reauth = $this->postApi('/api/reauth', [
            'password' => self::PASSWORD,
            'credential' => $assertion,
        ]);
        self::assertSame(HttpStatus::NO_CONTENT, $reauth->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));

        $response = $this->simulateUserUpdate($target->getId(), $body);
        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame($body['loginName'], $this->userService->findOneById($target->getId())->getLoginName());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        self::assertCount(1, $this->auditEntries($actorId, AuditActionType::USER_LOGIN_NAME_CHANGED));
    }

    public function testAdminWebAuthnResetRequiresSessionModAndValidId(): void
    {
        $token = bin2hex(random_bytes(4));
        $target = $this->createUserFixture(
            'users-reset-target-' . $token,
            'Reset Target',
            AccessLevel::NOVICE,
        );
        $targetId = IdTestUtils::requireId($target->getId());
        $credential = $this->createWebAuthnCredentialFixture(
            userId: $targetId,
            credentialId: Base64Url::encode('reset-auth-target-' . $token),
            name: 'Target Key',
        );
        $credentialHash = hash('sha256', $credential->getCredentialId());

        $this->assertEmptyError(HttpStatus::UNAUTHORIZED, $this->simulateReset($targetId));
        $this->loginUser('users-reset-novice-' . $token, 'Reset Novice');
        $this->assertEmptyError(HttpStatus::FORBIDDEN, $this->simulateReset($targetId));
        self::assertNotNull($this->credentialEntityService->findOneByCredentialIdHash($credentialHash));

        $this->loginUserWithAccessLevel(
            'users-reset-mod-' . $token,
            'Reset Mod',
            AccessLevel::MOD,
        );
        foreach ([null, '', '0', '-1', 'abc', ['1'], str_repeat('9', 100)] as $invalidId) {
            $this->assertEmptyError(
                HttpStatus::BAD_REQUEST,
                $this->simulateReset($invalidId),
                var_export($invalidId, true),
            );
        }
        self::assertNotNull($this->credentialEntityService->findOneByCredentialIdHash($credentialHash));
    }

    public function testAdminWebAuthnResetIsSessionOnlyAndSameOriginProtected(): void
    {
        $token = bin2hex(random_bytes(4));
        $actor = $this->createUserFixture(
            'users-reset-route-mod-' . $token,
            'Reset Route Mod',
            AccessLevel::MOD,
        );
        $actorId = IdTestUtils::requireId($actor->getId());
        $target = $this->createUserFixture(
            'users-reset-route-target-' . $token,
            'Reset Route Target',
            AccessLevel::NOVICE,
        );
        $targetId = IdTestUtils::requireId($target->getId());
        $credential = $this->createWebAuthnCredentialFixture(
            userId: $targetId,
            credentialId: Base64Url::encode('reset-route-target-' . $token),
            name: 'Route Target Key',
        );
        $credentialHash = hash('sha256', $credential->getCredentialId());
        $apiKey = $this->apiKeyService->generateForUser($actorId);

        $this->assertEmptyError(
            HttpStatus::UNAUTHORIZED,
            $this->simulateReset(
                $targetId,
                [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey],
            ),
        );
        self::assertNotNull($this->credentialEntityService->findOneByCredentialIdHash($credentialHash));

        $this->signIn($actor);
        $this->assertEmptyError(
            HttpStatus::FORBIDDEN,
            $this->simulateReset($targetId, withBrowserSignals: false),
        );
        $this->assertEmptyError(
            HttpStatus::FORBIDDEN,
            $this->simulateReset(
                $targetId,
                [
                    HttpHeader::ORIGIN->value => 'https://evil.example',
                    HttpHeader::SEC_FETCH_SITE->value => 'cross-site',
                ],
                withBrowserSignals: false,
            ),
        );
        self::assertNotNull($this->credentialEntityService->findOneByCredentialIdHash($credentialHash));
        self::assertSame([], $this->auditEntries($actorId, AuditActionType::WEBAUTHN_CREDENTIAL_RESET));
    }

    public function testAdminWebAuthnResetEnforcesPolicyAndRequiresFreshConfirmation(): void
    {
        $token = bin2hex(random_bytes(4));
        $admin = $this->createUserFixture(
            'users-reset-higher-admin-' . $token,
            'Reset Higher Admin',
            AccessLevel::ADMIN,
        );
        $sameLevelMod = $this->createUserFixture(
            'users-reset-same-mod-' . $token,
            'Reset Same Mod',
            AccessLevel::MOD,
        );
        $lower = $this->createUserFixture(
            'users-reset-lower-' . $token,
            'Reset Lower',
            AccessLevel::FELLOW,
        );
        $adminCredential = $this->createWebAuthnCredentialFixture(
            userId: IdTestUtils::requireId($admin->getId()),
            credentialId: Base64Url::encode('reset-higher-admin-' . $token),
            name: 'Higher Admin Key',
        );
        $sameLevelCredential = $this->createWebAuthnCredentialFixture(
            userId: IdTestUtils::requireId($sameLevelMod->getId()),
            credentialId: Base64Url::encode('reset-same-mod-' . $token),
            name: 'Same Level Key',
        );
        $lowerCredential = $this->createWebAuthnCredentialFixture(
            userId: IdTestUtils::requireId($lower->getId()),
            credentialId: Base64Url::encode('reset-lower-' . $token),
            name: 'Lower Key',
        );
        $this->loginUserWithAccessLevel(
            'users-reset-policy-mod-' . $token,
            'Reset Policy Mod',
            AccessLevel::MOD,
        );
        $actorId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($actorId);
        $lowerId = IdTestUtils::requireId($lower->getId());

        foreach ([
            'self' => $actorId,
            'same-level' => IdTestUtils::requireId($sameLevelMod->getId()),
            'higher-level' => IdTestUtils::requireId($admin->getId()),
        ] as $label => $targetId) {
            $this->assertEmptyError(HttpStatus::FORBIDDEN, $this->simulateReset($targetId), $label);
        }
        self::assertNotNull($this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $adminCredential->getCredentialId()),
        ));
        self::assertNotNull($this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $sameLevelCredential->getCredentialId()),
        ));
        $this->assertEmptyError(HttpStatus::NOT_FOUND, $this->simulateReset(999999));

        $this->assertEmptyError(HttpStatus::PRECONDITION_REQUIRED, $this->simulateReset($lowerId));
        self::assertNotNull($this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $lowerCredential->getCredentialId()),
        ));
        self::assertSame([], $this->auditEntries($actorId, AuditActionType::WEBAUTHN_CREDENTIAL_RESET));

        $this->sessionService->setWebAuthnReauthConfirmation($lowerId);
        $this->assertEmptyError(HttpStatus::PRECONDITION_REQUIRED, $this->simulateReset($lowerId));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));

        $this->sessionService->setWebAuthnReauthConfirmation($actorId);
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:05:00'));
        $this->assertEmptyError(HttpStatus::PRECONDITION_REQUIRED, $this->simulateReset($lowerId));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));

        $this->sessionService->setWebAuthnReauthConfirmation($actorId);
        $this->assertEmptyError(
            HttpStatus::FORBIDDEN,
            $this->simulateReset(IdTestUtils::requireId($sameLevelMod->getId())),
        );
        $this->assertEmptyError(HttpStatus::NOT_FOUND, $this->simulateReset(999999));
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));

        $success = $this->simulateReset($lowerId);
        self::assertSame(HttpStatus::NO_CONTENT, $success->getStatus());
        self::assertNull($success->getContent());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        self::assertSame(0, $this->credentialEntityService->countByUserId($lowerId));
    }

    public function testAdminWebAuthnResetIsIdempotentTransactionalAndAuditsAdmin(): void
    {
        $token = bin2hex(random_bytes(4));
        $target = $this->createUserFixture(
            'users-reset-multi-target-' . $token,
            'Reset Multi Target',
            AccessLevel::NOVICE,
        );
        $other = $this->createUserFixture(
            'users-reset-multi-other-' . $token,
            'Reset Multi Other',
            AccessLevel::NOVICE,
        );
        $targetId = IdTestUtils::requireId($target->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $this->createWebAuthnCredentialFixture(
            userId: $targetId,
            credentialId: Base64Url::encode('reset-multi-first-' . $token),
            name: 'First Key',
        );
        $this->createWebAuthnCredentialFixture(
            userId: $targetId,
            credentialId: Base64Url::encode('reset-multi-second-' . $token),
            name: 'Second Key',
        );
        $foreign = $this->createWebAuthnCredentialFixture(
            userId: $otherId,
            credentialId: Base64Url::encode('reset-multi-foreign-' . $token),
            name: 'Foreign Key',
        );
        $this->loginUserWithAccessLevel(
            'users-reset-audit-mod-' . $token,
            'Reset Audit Mod',
            AccessLevel::MOD,
        );
        $actorId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($actorId);

        $this->sessionService->setWebAuthnReauthConfirmation($actorId);
        $first = $this->simulateReset($targetId);
        self::assertSame(HttpStatus::NO_CONTENT, $first->getStatus());
        self::assertNull($first->getContent());
        self::assertSame(0, $this->credentialEntityService->countByUserId($targetId));
        self::assertSame(1, $this->credentialEntityService->countByUserId($otherId));
        self::assertNotNull($this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $foreign->getCredentialId()),
        ));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        $entries = $this->auditEntries($actorId, AuditActionType::WEBAUTHN_CREDENTIAL_RESET);
        self::assertCount(1, $entries);
        self::assertSame('target_user_id=' . $targetId . ';removed=2', $entries[0]['context']);

        $this->sessionService->setWebAuthnReauthConfirmation($actorId);
        $second = $this->simulateReset($targetId);
        self::assertSame(HttpStatus::NO_CONTENT, $second->getStatus());
        self::assertNull($second->getContent());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        $entries = $this->auditEntries($actorId, AuditActionType::WEBAUTHN_CREDENTIAL_RESET);
        self::assertCount(2, $entries);
        self::assertSame('target_user_id=' . $targetId . ';removed=0', $entries[0]['context']);

        $this->createWebAuthnCredentialFixture(
            userId: $targetId,
            credentialId: Base64Url::encode('reset-multi-rollback-' . $token),
            name: 'Rollback Key',
        );
        $this->sessionService->setWebAuthnReauthConfirmation($actorId);
        $this->pdo->exec(
            "CREATE TRIGGER fail_reset_audit BEFORE INSERT ON audit_log "
            . "BEGIN SELECT RAISE(ABORT, 'audit failure'); END",
        );
        $this->assertEmptyError(HttpStatus::INTERNAL_SERVER_ERROR, $this->simulateReset($targetId));
        self::assertSame(1, $this->credentialEntityService->countByUserId($targetId));
        self::assertTrue(
            $this->sessionService->hasValidWebAuthnReauthConfirmation($actorId),
            'a failed reset must not consume the re-authentication confirmation',
        );

        $this->pdo->exec('DROP TRIGGER fail_reset_audit');
        $retry = $this->simulateReset($targetId);
        self::assertSame(HttpStatus::NO_CONTENT, $retry->getStatus());
        self::assertSame(0, $this->credentialEntityService->countByUserId($targetId));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        $entries = $this->auditEntries($actorId, AuditActionType::WEBAUTHN_CREDENTIAL_RESET);
        self::assertCount(3, $entries);
        self::assertSame('target_user_id=' . $targetId . ';removed=1', $entries[0]['context']);
    }

    public function testAdminWebAuthnResetAcceptsPasswordOnlyReauth(): void
    {
        $token = bin2hex(random_bytes(4));
        $target = $this->createUserFixture(
            'users-reset-password-target-' . $token,
            'Reset Password Target',
            AccessLevel::NOVICE,
        );
        $targetId = IdTestUtils::requireId($target->getId());
        $this->createWebAuthnCredentialFixture(
            userId: $targetId,
            credentialId: Base64Url::encode('reset-password-target-' . $token),
            name: 'Password Target Key',
        );
        $this->loginUserWithAccessLevel(
            'users-reset-password-mod-' . $token,
            'Reset Password Mod',
            AccessLevel::MOD,
        );
        $actorId = $this->sessionService->getUserData()?->id;
        self::assertNotNull($actorId);
        self::assertFalse($this->credentialEntityService->hasByUserId($actorId));

        $options = $this->jsonBody($this->postApi('/api/reauth/options', []));
        self::assertSame(['secondFactorRequired' => false], $options);
        $reauth = $this->postApi('/api/reauth', ['password' => self::PASSWORD]);
        self::assertSame(HttpStatus::NO_CONTENT, $reauth->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));

        $reset = $this->simulateReset($targetId);
        self::assertSame(HttpStatus::NO_CONTENT, $reset->getStatus());
        self::assertSame(0, $this->credentialEntityService->countByUserId($targetId));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        $entries = $this->auditEntries($actorId, AuditActionType::WEBAUTHN_CREDENTIAL_RESET);
        self::assertCount(1, $entries);
        self::assertSame('target_user_id=' . $targetId . ';removed=1', $entries[0]['context']);

        $this->assertEmptyError(HttpStatus::PRECONDITION_REQUIRED, $this->simulateReset($targetId));
        self::assertSame(0, $this->credentialEntityService->countByUserId($targetId));
        self::assertCount(1, $this->auditEntries($actorId, AuditActionType::WEBAUTHN_CREDENTIAL_RESET));
    }

    public function testAdminWebAuthnResetAcceptsPasswordAndAssertionReauth(): void
    {
        $token = bin2hex(random_bytes(4));
        $rawCredentialId = 'users-reset-admin-key-' . $token;
        $actor = $this->createUserFixture(
            'users-reset-keyed-mod-' . $token,
            'Reset Keyed Mod',
            AccessLevel::MOD,
            password: $this->hashTestPassword(self::PASSWORD),
        );
        $actorId = IdTestUtils::requireId($actor->getId());
        $this->createWebAuthnCredentialFixture(
            userId: $actorId,
            credentialId: Base64Url::encode($rawCredentialId),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            name: 'Admin Key',
            transports: 'usb',
        );
        $target = $this->createUserFixture(
            'users-reset-assertion-target-' . $token,
            'Reset Assertion Target',
            AccessLevel::NOVICE,
        );
        $targetId = IdTestUtils::requireId($target->getId());
        $this->createWebAuthnCredentialFixture(
            userId: $targetId,
            credentialId: Base64Url::encode('reset-assertion-target-' . $token),
            name: 'Assertion Target Key',
        );
        $this->signIn($actor);

        $passwordOnly = $this->postApi('/api/reauth', ['password' => self::PASSWORD]);
        self::assertSame(HttpStatus::FORBIDDEN, $passwordOnly->getStatus());
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        $this->assertEmptyError(HttpStatus::PRECONDITION_REQUIRED, $this->simulateReset($targetId));

        $optionsResponse = $this->postApi('/api/reauth/options', []);
        self::assertSame(HttpStatus::OK, $optionsResponse->getStatus());
        $options = $this->jsonBody($optionsResponse);
        self::assertTrue($options['secondFactorRequired']);
        $challenge = $options['publicKey']['challenge'];
        self::assertIsString($challenge);
        $assertion = $this->assertionPayload($challenge, $rawCredentialId);

        $reauth = $this->postApi('/api/reauth', [
            'password' => self::PASSWORD,
            'credential' => $assertion,
        ]);
        self::assertSame(HttpStatus::NO_CONTENT, $reauth->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));

        $reset = $this->simulateReset($targetId);
        self::assertSame(HttpStatus::NO_CONTENT, $reset->getStatus());
        self::assertSame(0, $this->credentialEntityService->countByUserId($targetId));
        self::assertSame(1, $this->credentialEntityService->countByUserId($actorId));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($actorId));
        $entries = $this->auditEntries($actorId, AuditActionType::WEBAUTHN_CREDENTIAL_RESET);
        self::assertCount(1, $entries);
        self::assertSame('target_user_id=' . $targetId . ';removed=1', $entries[0]['context']);
    }

    public function testAdminWebAuthnResetLeavesTargetSessionsAndPendingStateUnaffected(): void
    {
        $token = bin2hex(random_bytes(4));
        $target = $this->createUserFixture(
            'users-reset-session-target-' . $token,
            'Reset Session Target',
            AccessLevel::FELLOW,
        );
        $targetId = IdTestUtils::requireId($target->getId());
        $this->createWebAuthnCredentialFixture(
            userId: $targetId,
            credentialId: Base64Url::encode('reset-session-target-' . $token),
            name: 'Session Target Key',
        );

        $this->signIn($target);
        $targetSessionId = session_id();
        self::assertNotSame('', $targetSessionId);
        $generationBefore = $this->sessionEntityService->getLogoutGeneration($targetId);
        $this->closeSession();

        $this->sessionService->beginWebAuthnLogin($targetId, $target->getLoginName(), self::CLIENT_ADDRESS);
        $pendingSessionId = session_id();
        self::assertNotSame('', $pendingSessionId);
        self::assertNotSame($targetSessionId, $pendingSessionId);
        $this->closeSession();

        $actor = $this->createUserFixture(
            'users-reset-session-mod-' . $token,
            'Reset Session Mod',
            AccessLevel::MOD,
        );
        $actorId = IdTestUtils::requireId($actor->getId());
        $this->signIn($actor);
        $this->sessionService->setWebAuthnReauthConfirmation($actorId);
        $this->assertEmptyError(HttpStatus::NO_CONTENT, $this->simulateReset($targetId));
        self::assertSame(0, $this->credentialEntityService->countByUserId($targetId));

        self::assertNotNull($this->sessionEntityService->findOneBySessionId($targetSessionId));
        self::assertNotNull($this->sessionEntityService->findOneBySessionId($pendingSessionId));
        self::assertSame($generationBefore, $this->sessionEntityService->getLogoutGeneration($targetId));

        $this->closeSession();
        session_id($pendingSessionId);
        $this->requestInput->setCookie(SessionService::SESSION_NAME, $pendingSessionId);
        $this->sessionService->resumeSession();
        $pending = $this->sessionService->getPendingWebAuthnLogin();
        self::assertNotNull($pending);
        self::assertSame($targetId, $pending->userId);

        $this->closeSession();
        session_id($targetSessionId);
        $this->requestInput->setCookie(SessionService::SESSION_NAME, $targetSessionId);
        $this->sessionService->resumeSession();
        $sessionResponse = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ));
        self::assertSame(HttpStatus::OK, $sessionResponse->getStatus());
        self::assertSame($targetId, $this->jsonBody($sessionResponse)['user']['id']);
    }

    /** @return list<array{actionType: int, context: string}> */
    private function stateAuditEntries(int $actorId): array
    {
        return $this->auditLogService->getRecentEntriesForUser($actorId, 30)
            |> array_filter(?, static fn(array $entry): bool => $entry['actionType'] === AuditActionType::USER_STATE_CHANGED->value)
            |> array_values(...);
    }

    private function simulateUsersRequest(?array $params = null): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/users'),
            method: HttpMethod::GET,
            getParams: $params,
        ));
    }

    private function simulateUserUpdate(int|string|null $id, array $postParams): Response
    {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/users/update'),
            method: HttpMethod::POST,
            getParams: $id === null ? null : ['id' => (string)$id],
            postParams: $postParams,
        ));
    }

    /**
     * @param int|string|array<mixed>|null $id
     * @param array<string, string> $headers
     */
    private function simulateReset(
        int|string|array|null $id,
        array $headers = [],
        bool $withBrowserSignals = true,
    ): Response {
        return $this->postApi(
            '/api/users/webauthn/reset',
            null,
            $headers,
            $withBrowserSignals,
            $id === null ? null : ['id' => is_int($id) ? (string)$id : $id],
        );
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $getParams
     */
    private function postApi(
        string $path,
        ?array $body = null,
        array $headers = [],
        bool $withBrowserSignals = true,
        ?array $getParams = null,
    ): Response {
        return $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', port: self::PORT, path: $path),
            method: HttpMethod::POST,
            headers: $headers,
            postParams: $body,
            getParams: $getParams,
            contentType: $body !== null ? 'application/json' : null,
            bodyPresent: $body !== null,
            clientAddress: self::CLIENT_ADDRESS,
        ), $withBrowserSignals);
    }

    private function signIn(UserEntity $user): void
    {
        $this->resetSession();
        $this->sessionService->startSessionForLogin();
        $this->sessionService->setAuthenticatedUserData(new SessionUserData(
            IdTestUtils::requireId($user->getId()),
            $user->getDisplayName(),
            $user->getAccessLevel(),
        ));
    }

    private function resetSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
        $this->requestInput->setCookies([]);
        $_SESSION = [];
    }

    private function closeSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_id('');
        $this->requestInput->setCookies([]);
        $_SESSION = [];
    }

    /** @return array<string, mixed> */
    private function jsonBody(Response $response): array
    {
        $content = $response->getContent();
        self::assertNotNull($content);
        $body = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        return $body;
    }

    private function assertEmptyError(
        HttpStatus $status,
        Response $response,
        string $message = '',
    ): void {
        self::assertSame($status, $response->getStatus(), $message);
        self::assertNull($response->getContent(), $message);
    }

    /** @return array<string, mixed> */
    private function assertionPayload(
        string $challenge,
        string $rawCredentialId,
        string $algorithm = 'ES256',
        int $signCount = 1,
    ): array {
        $authData = WebAuthnTestUtils::assertionAuthenticatorData($signCount, 0x01);
        $clientDataJson = WebAuthnTestUtils::clientDataJson('webauthn.get', $challenge);
        $response = WebAuthnTestUtils::assertionResponse(
            $challenge,
            $algorithm,
            $authData,
            $clientDataJson,
            $rawCredentialId,
        );
        return [
            'id' => $response->credentialId,
            'rawId' => $response->credentialId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $response->clientDataJson,
                'authenticatorData' => $response->authenticatorData,
                'signature' => $response->signature,
            ],
        ];
    }

    /**
     * @return list<array{id: int, actionType: int, context: string, time: string}>
     */
    private function auditEntries(int $userId, AuditActionType $actionType): array
    {
        return $this->auditLogService->getRecentEntriesForUser($userId, 100)
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === $actionType->value,
            )
            |> array_values(...);
    }
}
