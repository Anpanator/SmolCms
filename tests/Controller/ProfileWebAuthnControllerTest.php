<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use PDO;
use SmolCms\Data\Business\Service;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Persistence\WebAuthnCredentialEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\DB\WebAuthnCredentialEntityService;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\RegistrationResponse;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\TestServices\ControllableClock;
use SmolCms\TestUtils\UserFixtureTrait;
use SmolCms\TestUtils\WebAuthnCredentialFixtureTrait;
use SmolCms\TestUtils\WebAuthnTestUtils;

class ProfileWebAuthnControllerTest extends FunctionalTestCase
{
    use UserFixtureTrait;
    use WebAuthnCredentialFixtureTrait;

    private const string PASSWORD = 'secure-password-123';
    private const int PORT = 8443;
    private const string CLIENT_ADDRESS = '203.0.113.70';

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private WebAuthnCredentialEntityService $credentialEntityService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private Clock $clock;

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
        $this->pdo->exec('PRAGMA foreign_keys = ON');
    }

    protected function tearDown(): void
    {
        $this->resetSession();
        parent::tearDown();
    }

    public function testProfileWebAuthnRoutesAreSessionOnlySameOriginAndCsrfProtected(): void
    {
        $user = $this->createUser('auth');
        $userId = IdTestUtils::requireId($user->getId());
        $apiKey = $this->apiKeyService->generateForUser($userId);
        $apiHeaders = [HttpHeader::AUTHORIZATION->value => 'Bearer ' . $apiKey];
        $validPayload = $this->registrationPayload(Base64Url::encode('csrf-challenge'), 'csrf-key');
        $routes = [
            [HttpMethod::GET, '/api/profile/webauthn', null],
            [HttpMethod::POST, '/api/profile/webauthn/options', []],
            [
                HttpMethod::POST,
                '/api/profile/webauthn',
                ['name' => 'CSRF Key', 'credential' => $validPayload],
            ],
            [HttpMethod::DELETE, '/api/profile/webauthn/credential-id', null],
        ];

        foreach ($routes as [$method, $path, $body]) {
            $this->resetSession();
            $this->assertEmptyError(
                HttpStatus::UNAUTHORIZED,
                $this->dispatch($method, $path, $body),
            );

            $apiKeyOnly = $this->dispatch($method, $path, $body, $apiHeaders);
            $this->assertEmptyError(HttpStatus::UNAUTHORIZED, $apiKeyOnly);
        }

        $this->signIn($user);
        $csrfToken = $this->sessionService->getCsrfToken();
        self::assertIsString($csrfToken);
        foreach ($routes as [$method, $path, $body]) {
            if ($method === HttpMethod::GET) {
                continue;
            }
            $withoutToken = $this->dispatch($method, $path, $body, withBrowserSignals: false);
            $this->assertEmptyError(HttpStatus::FORBIDDEN, $withoutToken);

            $crossOrigin = $this->dispatch(
                $method,
                $path,
                $body,
                [
                    HttpHeader::ORIGIN->value => 'https://evil.example',
                    HttpHeader::SEC_FETCH_SITE->value => 'cross-site',
                ],
                withBrowserSignals: false,
            );
            $this->assertEmptyError(HttpStatus::FORBIDDEN, $crossOrigin);
        }

        $optionsWithToken = $this->dispatch(
            HttpMethod::POST,
            '/api/profile/webauthn/options',
            [],
            [HttpHeader::X_CSRF_TOKEN->value => $csrfToken],
            withBrowserSignals: false,
        );
        self::assertSame(HttpStatus::OK, $optionsWithToken->getStatus());

        $registerWithToken = $this->dispatch(
            HttpMethod::POST,
            '/api/profile/webauthn',
            ['name' => 'CSRF Key', 'credential' => $validPayload],
            [HttpHeader::X_CSRF_TOKEN->value => $csrfToken],
            withBrowserSignals: false,
        );
        $this->assertEmptyError(HttpStatus::PRECONDITION_REQUIRED, $registerWithToken);

        $deleteWithToken = $this->dispatch(
            HttpMethod::DELETE,
            '/api/profile/webauthn/credential-id',
            null,
            [HttpHeader::X_CSRF_TOKEN->value => $csrfToken],
            withBrowserSignals: false,
        );
        $this->assertEmptyError(HttpStatus::PRECONDITION_REQUIRED, $deleteWithToken);
    }

    public function testListReturnsOwnedSafeCredentialsInConsistentOrder(): void
    {
        $owner = $this->createUser('list-owner');
        $other = $this->createUser('list-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $older = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: Base64Url::encode('list-older'),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            name: 'Older Key',
            transports: 'nfc',
            createdAt: new DateTime('2026-12-30 09:00:00'),
            lastUsedAt: new DateTime('2026-12-30 09:30:00'),
        );
        $newer = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: Base64Url::encode('list-newer'),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url('RS256'),
            algorithm: WebAuthnCredentialEntity::ALGORITHM_RS256,
            name: 'Newer Key',
            transports: null,
            createdAt: new DateTime('2026-12-30 12:00:00'),
        );
        $tieNewer = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: Base64Url::encode('list-tie-newer'),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            name: 'Tie Newer Key',
            transports: 'usb,internal',
            createdAt: new DateTime('2026-12-30 12:00:00'),
        );
        $foreign = $this->createWebAuthnCredentialFixture(
            userId: $otherId,
            credentialId: Base64Url::encode('list-foreign'),
            name: 'Foreign Key',
        );

        $this->signIn($owner);
        $response = $this->dispatch(HttpMethod::GET, '/api/profile/webauthn');
        self::assertSame(HttpStatus::OK, $response->getStatus());
        $body = $this->jsonBody($response);
        self::assertSame(['credentials'], array_keys($body));
        self::assertSame(
            [$tieNewer->getCredentialId(), $newer->getCredentialId(), $older->getCredentialId()],
            array_column($body['credentials'], 'id'),
        );
        foreach ($body['credentials'] as $credential) {
            self::assertSame(
                ['id', 'name', 'createdAt', 'lastUsedAt', 'transports'],
                array_keys($credential),
            );
        }
        self::assertSame([
            'id' => $tieNewer->getCredentialId(),
            'name' => 'Tie Newer Key',
            'createdAt' => '2026-12-30 12:00:00',
            'lastUsedAt' => null,
            'transports' => ['usb', 'internal'],
        ], $body['credentials'][0]);
        self::assertSame([
            'id' => $older->getCredentialId(),
            'name' => 'Older Key',
            'createdAt' => '2026-12-30 09:00:00',
            'lastUsedAt' => '2026-12-30 09:30:00',
            'transports' => ['nfc'],
        ], $body['credentials'][2]);

        $content = (string)$response->getContent();
        self::assertStringNotContainsString($older->getPublicKey(), $content);
        self::assertStringNotContainsString('publicKey', $content);
        self::assertStringNotContainsString('signCount', $content);
        self::assertStringNotContainsString('userId', $content);
        self::assertStringNotContainsString('algorithm', $content);
        self::assertStringNotContainsString($foreign->getCredentialId(), $content);

        $this->signIn($other);
        $otherResponse = $this->dispatch(HttpMethod::GET, '/api/profile/webauthn');
        self::assertSame(HttpStatus::OK, $otherResponse->getStatus());
        self::assertSame(
            ['credentials' => [['id' => $foreign->getCredentialId(), 'name' => 'Foreign Key', 'createdAt' => '2026-12-30 10:00:00', 'lastUsedAt' => null, 'transports' => null]]],
            $this->jsonBody($otherResponse),
        );

        $emptyUser = $this->createUser('list-empty');
        $this->signIn($emptyUser);
        $emptyResponse = $this->dispatch(HttpMethod::GET, '/api/profile/webauthn');
        self::assertSame(HttpStatus::OK, $emptyResponse->getStatus());
        self::assertSame(['credentials' => []], $this->jsonBody($emptyResponse));
    }

    public function testRegistrationOptionsIncludeChallengeAndExistingCredentialExclusions(): void
    {
        $user = $this->createUser('options');
        $other = $this->createUser('options-other');
        $userId = IdTestUtils::requireId($user->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $existing = $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode('options-existing'),
            name: 'Existing Key',
            transports: 'usb,internal',
            createdAt: new DateTime('2026-12-30 09:00:00'),
        );
        $foreign = $this->createWebAuthnCredentialFixture(
            userId: $otherId,
            credentialId: Base64Url::encode('options-foreign'),
        );
        $this->signIn($user);

        $response = $this->dispatch(HttpMethod::POST, '/api/profile/webauthn/options', []);
        self::assertSame(HttpStatus::OK, $response->getStatus());
        $options = $this->jsonBody($response);
        self::assertSame(
            [
                'challenge',
                'rp',
                'user',
                'pubKeyCredParams',
                'timeout',
                'attestation',
                'authenticatorSelection',
                'excludeCredentials',
            ],
            array_keys($options),
        );
        self::assertSame(
            WebAuthnLimits::CHALLENGE_BYTES,
            strlen(Base64Url::decode($options['challenge'])),
        );
        self::assertSame(['name' => 'SmolCms', 'id' => 'localhost'], $options['rp']);
        self::assertSame($user->getLoginName(), $options['user']['name']);
        self::assertSame($user->getDisplayName(), $options['user']['displayName']);
        self::assertSame(WebAuthnLimits::CHALLENGE_BYTES, strlen(Base64Url::decode($options['user']['id'])));
        self::assertSame(
            [
                ['type' => 'public-key', 'alg' => WebAuthnCredentialEntity::ALGORITHM_ES256],
                ['type' => 'public-key', 'alg' => WebAuthnCredentialEntity::ALGORITHM_RS256],
            ],
            $options['pubKeyCredParams'],
        );
        self::assertSame(WebAuthnLimits::CEREMONY_TIMEOUT_MS, $options['timeout']);
        self::assertSame('none', $options['attestation']);
        self::assertSame([
            'residentKey' => 'discouraged',
            'requireResidentKey' => false,
            'userVerification' => 'preferred',
        ], $options['authenticatorSelection']);
        self::assertSame(
            [[
                'id' => $existing->getCredentialId(),
                'type' => 'public-key',
                'transports' => ['usb', 'internal'],
            ]],
            $options['excludeCredentials'],
        );
        self::assertNotContains($foreign->getCredentialId(), array_column($options['excludeCredentials'], 'id'));
        self::assertSame($options['challenge'], $this->sessionService->consumeWebAuthnRegistrationChallenge($userId));
    }

    public function testRegistrationRequiresReauthBeforeConsumingChallengeAndConsumesConfirmationOnSuccess(): void
    {
        $user = $this->createUser('register');
        $userId = IdTestUtils::requireId($user->getId());
        $loginName = $user->getLoginName();
        $this->signIn($user);
        $options = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/profile/webauthn/options', []));
        $rawCredentialId = 'profile-register-key';
        $payload = $this->registrationPayload(
            $options['challenge'],
            $rawCredentialId,
            'ES256',
            ['usb', 'internal'],
            3,
        );
        $body = ['name' => '  Home Key  ', 'credential' => $payload];

        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/webauthn', $body),
        );
        self::assertSame(0, $this->credentialEntityService->countByUserId($userId));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED));

        $reauthOptions = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/reauth/options', []));
        self::assertSame(['secondFactorRequired' => false], $reauthOptions);
        $reauth = $this->dispatch(
            HttpMethod::POST,
            '/api/reauth',
            ['password' => self::PASSWORD],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $reauth->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));

        $success = $this->dispatch(HttpMethod::POST, '/api/profile/webauthn', $body);
        self::assertSame(HttpStatus::CREATED, $success->getStatus());
        $responseBody = $this->jsonBody($success);
        self::assertSame(['credential'], array_keys($responseBody));
        $credential = $responseBody['credential'];
        self::assertSame(
            ['id', 'name', 'createdAt', 'lastUsedAt', 'transports'],
            array_keys($credential),
        );
        self::assertSame(Base64Url::encode($rawCredentialId), $credential['id']);
        self::assertSame('Home Key', $credential['name']);
        self::assertSame('2026-12-30 10:00:00', $credential['createdAt']);
        self::assertNull($credential['lastUsedAt']);
        self::assertSame(['usb', 'internal'], $credential['transports']);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));

        $stored = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $credential['id']),
        );
        self::assertNotNull($stored);
        self::assertSame($userId, $stored->getUserId());
        self::assertSame(WebAuthnTestUtils::expectedSpkiBase64Url('ES256'), $stored->getPublicKey());
        self::assertSame(WebAuthnCredentialEntity::ALGORITHM_ES256, $stored->getAlgorithm());
        self::assertSame(3, $stored->getSignCount());
        self::assertSame('Home Key', $stored->getName());
        self::assertSame('usb,internal', $stored->getTransports());
        self::assertNull($stored->getLastUsedAt());
        self::assertSame('2026-12-30 10:00:00', $stored->getCreatedAt()->format(DateTimeFormat::SQL));
        $entries = $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED);
        self::assertCount(1, $entries);
        self::assertSame(
            'credential_id=' . $credential['id'] . ';name=Home Key',
            $entries[0]['context'],
        );

        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/webauthn', $body),
        );
        $this->sessionService->setWebAuthnReauthConfirmation($userId);
        $this->assertEmptyError(
            HttpStatus::BAD_REQUEST,
            $this->dispatch(HttpMethod::POST, '/api/profile/webauthn', $body),
        );
        self::assertTrue(
            $this->sessionService->hasValidWebAuthnReauthConfirmation($userId),
            'failed registration must not consume the re-authentication confirmation',
        );
        self::assertNotNull($loginName);
    }

    public function testRegistrationValidationAndNameLimitsRejectWithoutConsumingChallenge(): void
    {
        $user = $this->createUser('validation');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $options = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/profile/webauthn/options', []));
        $challenge = $options['challenge'];
        $validCredential = $this->registrationPayload($challenge, 'validation-key');
        $invalidBodies = [
            ['credential' => $validCredential],
            ['name' => null, 'credential' => $validCredential],
            ['name' => '', 'credential' => $validCredential],
            ['name' => '   ', 'credential' => $validCredential],
            ['name' => str_repeat('K', WebAuthnLimits::MAX_CREDENTIAL_NAME_LENGTH + 1), 'credential' => $validCredential],
            ['name' => "\xFF", 'credential' => $validCredential],
            ['name' => 123, 'credential' => $validCredential],
            ['name' => 'Missing Credential'],
            ['name' => 'Null Credential', 'credential' => null],
            ['name' => 'Empty Credential', 'credential' => []],
            ['name' => 'String Credential', 'credential' => 'not-an-object'],
            ['name' => 'Bad ID', 'credential' => [...$validCredential, 'rawId' => Base64Url::encode('other-key')]],
            ['name' => 'Bad Base64', 'credential' => [
                ...$validCredential,
                'response' => [...$validCredential['response'], 'attestationObject' => 'not+base64url/'],
            ]],
            ['name' => 'Bad Transports', 'credential' => [
                ...$validCredential,
                'response' => [...$validCredential['response'], 'transports' => ['unknown']],
            ]],
            ['name' => 'Oversized', 'credential' => [
                ...$validCredential,
                'response' => [
                    ...$validCredential['response'],
                    'attestationObject' => Base64Url::encode(
                        str_repeat('a', WebAuthnLimits::MAX_ATTESTATION_OBJECT_BYTES + 1),
                    ),
                ],
            ]],
        ];

        foreach ($invalidBodies as $index => $body) {
            $this->assertEmptyError(
                HttpStatus::BAD_REQUEST,
                $this->dispatch(HttpMethod::POST, '/api/profile/webauthn', $body),
                "case $index",
            );
        }
        self::assertSame(0, $this->credentialEntityService->countByUserId($userId));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED));

        $maxName = str_repeat('K', WebAuthnLimits::MAX_CREDENTIAL_NAME_LENGTH);
        $this->sessionService->setWebAuthnReauthConfirmation($userId);
        $success = $this->dispatch(
            HttpMethod::POST,
            '/api/profile/webauthn',
            ['name' => '  ' . $maxName . '  ', 'credential' => $validCredential],
        );
        self::assertSame(HttpStatus::CREATED, $success->getStatus());
        self::assertSame($maxName, $this->jsonBody($success)['credential']['name']);
        self::assertSame(1, $this->credentialEntityService->countByUserId($userId));
    }

    public function testRegistrationRejectsInvalidCeremonyWith400AndDoesNotConsumeConfirmation(): void
    {
        $user = $this->createUser('invalid-ceremony');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);

        $cases = [
            'wrong-challenge' => function (string $challenge): RegistrationResponse {
                return WebAuthnTestUtils::registrationResponse(
                    Base64Url::encode('different-challenge'),
                    'ES256',
                    'wrong-challenge-key',
                );
            },
            'wrong-origin' => fn(string $challenge): RegistrationResponse =>
                WebAuthnTestUtils::registrationResponse(
                    $challenge,
                    'ES256',
                    'wrong-origin-key',
                    null,
                    0,
                    clientDataJson: WebAuthnTestUtils::clientDataJson(
                        'webauthn.create',
                        $challenge,
                        ['origin' => 'https://evil.example'],
                    ),
                ),
            'wrong-type' => fn(string $challenge): RegistrationResponse =>
                WebAuthnTestUtils::registrationResponse(
                    $challenge,
                    'ES256',
                    'wrong-type-key',
                    null,
                    0,
                    clientDataJson: WebAuthnTestUtils::clientDataJson('webauthn.get', $challenge),
                ),
            'wrong-rp' => function (string $challenge): RegistrationResponse {
                $authData = WebAuthnTestUtils::registrationAuthenticatorData(
                    'wrong-rp-key',
                    WebAuthnTestUtils::coseKeyBytes('ES256'),
                    rpId: 'evil.example',
                );
                return WebAuthnTestUtils::registrationResponse(
                    $challenge,
                    'ES256',
                    'wrong-rp-key',
                    null,
                    0,
                    authData: $authData,
                );
            },
            'missing-up' => function (string $challenge): RegistrationResponse {
                $authData = WebAuthnTestUtils::registrationAuthenticatorData(
                    'missing-up-key',
                    WebAuthnTestUtils::coseKeyBytes('ES256'),
                );
                $authData[32] = chr(0x40);
                return WebAuthnTestUtils::registrationResponse(
                    $challenge,
                    'ES256',
                    'missing-up-key',
                    null,
                    0,
                    authData: $authData,
                );
            },
            'missing-attested-data' => function (string $challenge): RegistrationResponse {
                $authData = hash('sha256', WebAuthnTestUtils::RP_ID, true) . chr(0x01) . pack('N', 0);
                return WebAuthnTestUtils::registrationResponse(
                    $challenge,
                    'ES256',
                    'missing-at-key',
                    null,
                    0,
                    authData: $authData,
                );
            },
            'unsupported-algorithm' => function (string $challenge): RegistrationResponse {
                $details = WebAuthnTestUtils::publicKeyDetails('ES256');
                $coseKey = WebAuthnTestUtils::encodeCborMap([
                    [WebAuthnTestUtils::encodeCborInt(1), WebAuthnTestUtils::encodeCborInt(2)],
                    [WebAuthnTestUtils::encodeCborInt(3), WebAuthnTestUtils::encodeCborInt(-8)],
                    [WebAuthnTestUtils::encodeCborInt(-1), WebAuthnTestUtils::encodeCborInt(1)],
                    [WebAuthnTestUtils::encodeCborInt(-2), WebAuthnTestUtils::encodeCborBytes($details['ec']['x'])],
                    [WebAuthnTestUtils::encodeCborInt(-3), WebAuthnTestUtils::encodeCborBytes($details['ec']['y'])],
                ]);
                $authData = WebAuthnTestUtils::registrationAuthenticatorData('bad-alg-key', $coseKey);
                return WebAuthnTestUtils::registrationResponse(
                    $challenge,
                    'ES256',
                    'bad-alg-key',
                    null,
                    0,
                    authData: $authData,
                );
            },
            'malformed-attestation' => fn(string $challenge): RegistrationResponse =>
                WebAuthnTestUtils::registrationResponse(
                    $challenge,
                    'ES256',
                    'malformed-attestation-key',
                    null,
                    0,
                    attestationObject: Base64Url::encode('not-cbor'),
                ),
        ];

        foreach ($cases as $label => $buildResponse) {
            $options = $this->jsonBody($this->dispatch(
                HttpMethod::POST,
                '/api/profile/webauthn/options',
                [],
            ));
            $this->sessionService->setWebAuthnReauthConfirmation($userId);
            $credential = $this->credentialPayload($buildResponse($options['challenge']));
            $response = $this->dispatch(
                HttpMethod::POST,
                '/api/profile/webauthn',
                ['name' => 'Invalid ' . $label, 'credential' => $credential],
            );
            $this->assertEmptyError(HttpStatus::BAD_REQUEST, $response, $label);
            self::assertSame(0, $this->credentialEntityService->countByUserId($userId), $label);
            self::assertSame(
                [],
                $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED),
                $label,
            );
            self::assertNull(
                $this->sessionService->consumeWebAuthnRegistrationChallenge($userId),
                "$label must consume the registration challenge",
            );
            self::assertTrue(
                $this->sessionService->hasValidWebAuthnReauthConfirmation($userId),
                "$label must not consume the re-authentication confirmation",
            );
        }
    }

    public function testRegistrationDuplicateCredentialReturnsConflictWithoutConsumingConfirmation(): void
    {
        $firstUser = $this->createUser('duplicate-first');
        $secondUser = $this->createUser('duplicate-second');
        $firstName = $firstUser->getLoginName();
        $this->signIn($firstUser);
        $firstUserId = IdTestUtils::requireId($firstUser->getId());
        $firstOptions = $this->jsonBody($this->dispatch(
            HttpMethod::POST,
            '/api/profile/webauthn/options',
            [],
        ));
        $this->sessionService->setWebAuthnReauthConfirmation($firstUserId);
        $first = $this->dispatch(
            HttpMethod::POST,
            '/api/profile/webauthn',
            [
                'name' => 'First Key',
                'credential' => $this->registrationPayload(
                    $firstOptions['challenge'],
                    'global-duplicate-key',
                ),
            ],
        );
        self::assertSame(HttpStatus::CREATED, $first->getStatus());
        self::assertNotNull($firstName);

        $this->signIn($secondUser);
        $secondUserId = IdTestUtils::requireId($secondUser->getId());
        $secondOptions = $this->jsonBody($this->dispatch(
            HttpMethod::POST,
            '/api/profile/webauthn/options',
            [],
        ));
        $this->sessionService->setWebAuthnReauthConfirmation($secondUserId);
        $duplicate = $this->dispatch(
            HttpMethod::POST,
            '/api/profile/webauthn',
            [
                'name' => 'Second Key',
                'credential' => $this->registrationPayload(
                    $secondOptions['challenge'],
                    'global-duplicate-key',
                ),
            ],
        );
        $this->assertEmptyError(HttpStatus::CONFLICT, $duplicate);
        self::assertSame(0, $this->credentialEntityService->countByUserId($secondUserId));
        self::assertSame(
            [],
            $this->auditEntries($secondUserId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED),
        );
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge($secondUserId));
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($secondUserId));
    }

    public function testRegistrationChallengeIsReplacedAndExpiresAfterFiveMinutes(): void
    {
        $user = $this->createUser('challenge');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);

        $first = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/profile/webauthn/options', []));
        $second = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/profile/webauthn/options', []));
        self::assertNotSame($first['challenge'], $second['challenge']);
        $this->sessionService->setWebAuthnReauthConfirmation($userId);
        $staleAttempt = $this->dispatch(
            HttpMethod::POST,
            '/api/profile/webauthn',
            [
                'name' => 'Stale Key',
                'credential' => $this->registrationPayload($first['challenge'], 'stale-key'),
            ],
        );
        $this->assertEmptyError(HttpStatus::BAD_REQUEST, $staleAttempt);
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge($userId));

        $third = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/profile/webauthn/options', []));
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:05:00'));
        $this->sessionService->setWebAuthnReauthConfirmation($userId);
        $expiredAttempt = $this->dispatch(
            HttpMethod::POST,
            '/api/profile/webauthn',
            [
                'name' => 'Expired Key',
                'credential' => $this->registrationPayload($third['challenge'], 'expired-key'),
            ],
        );
        $this->assertEmptyError(HttpStatus::BAD_REQUEST, $expiredAttempt);
        self::assertSame(0, $this->credentialEntityService->countByUserId($userId));
        self::assertNull($this->sessionService->consumeWebAuthnRegistrationChallenge($userId));
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
    }

    public function testDeleteIsOwnerScopedRequiresReauthAuditsAndConsumesConfirmation(): void
    {
        $owner = $this->createUser('delete-owner');
        $other = $this->createUser('delete-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $first = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: Base64Url::encode('delete-first'),
            name: 'First Key',
            transports: 'usb',
        );
        $second = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: Base64Url::encode('delete-second'),
            name: 'Second Key',
        );
        $foreign = $this->createWebAuthnCredentialFixture(
            userId: $otherId,
            credentialId: Base64Url::encode('delete-foreign'),
            name: 'Foreign Key',
        );
        $this->signIn($owner);

        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->deleteCredential($first->getCredentialId()),
        );
        self::assertNotNull(
            $this->credentialEntityService->findOneByCredentialIdHash(hash('sha256', $first->getCredentialId())),
        );

        $this->sessionService->setWebAuthnReauthConfirmation($otherId);
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->deleteCredential($first->getCredentialId()),
        );
        self::assertNotNull(
            $this->credentialEntityService->findOneByCredentialIdHash(hash('sha256', $first->getCredentialId())),
        );
        self::assertSame([], $this->auditEntries($ownerId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED));

        $this->sessionService->setWebAuthnReauthConfirmation($ownerId);
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:05:00'));
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->deleteCredential($first->getCredentialId()),
        );
        self::assertNotNull(
            $this->credentialEntityService->findOneByCredentialIdHash(hash('sha256', $first->getCredentialId())),
        );
        self::assertSame([], $this->auditEntries($ownerId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED));
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:00'));

        $this->sessionService->setWebAuthnReauthConfirmation($ownerId);
        foreach ([
            $foreign->getCredentialId(),
            'unknown-credential',
            'bad+id',
            'A',
            str_repeat('a', 2000),
        ] as $credentialId) {
            $this->assertEmptyError(
                HttpStatus::NOT_FOUND,
                $this->deleteCredential($credentialId),
                $credentialId,
            );
        }
        self::assertNotNull(
            $this->credentialEntityService->findOneByCredentialIdHash(hash('sha256', $foreign->getCredentialId())),
        );
        self::assertSame([], $this->auditEntries($ownerId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED));
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($ownerId));

        $deleted = $this->deleteCredential($first->getCredentialId());
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertNull($deleted->getContent());
        self::assertNull(
            $this->credentialEntityService->findOneByCredentialIdHash(hash('sha256', $first->getCredentialId())),
        );
        $entries = $this->auditEntries($ownerId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED);
        self::assertCount(1, $entries);
        self::assertSame(
            'credential_id=' . $first->getCredentialId() . ';name=First Key',
            $entries[0]['context'],
        );
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($ownerId));

        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->deleteCredential($first->getCredentialId()),
        );
        $this->sessionService->setWebAuthnReauthConfirmation($ownerId);
        $this->assertEmptyError(
            HttpStatus::NOT_FOUND,
            $this->deleteCredential($first->getCredentialId()),
        );
        self::assertCount(1, $this->auditEntries($ownerId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED));
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($ownerId));

        $this->controllableClock->setNow(new DateTime('2026-12-30 10:05:00'));
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->deleteCredential($second->getCredentialId()),
        );
        self::assertNotNull(
            $this->credentialEntityService->findOneByCredentialIdHash(hash('sha256', $second->getCredentialId())),
        );

        $this->sessionService->setWebAuthnReauthConfirmation($ownerId);
        $deletedSecond = $this->deleteCredential($second->getCredentialId());
        self::assertSame(HttpStatus::NO_CONTENT, $deletedSecond->getStatus());
        self::assertNull($deletedSecond->getContent());
        self::assertSame(0, $this->credentialEntityService->countByUserId($ownerId));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($ownerId));
        self::assertCount(2, $this->auditEntries($ownerId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED));
    }

    public function testKeyedRegistrationRequiresPasswordAndAssertionAndRejectsInvalidConfirmations(): void
    {
        $rawCredentialId = 'profile-keyed-enrolled';
        $user = $this->createUser('keyed-register');
        $userId = IdTestUtils::requireId($user->getId());
        $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode($rawCredentialId),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            name: 'Enrolled Key',
            transports: 'usb',
        );
        $other = $this->createUser('keyed-register-other');
        $otherId = IdTestUtils::requireId($other->getId());
        $this->signIn($user);

        $registrationOptions = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/profile/webauthn/options', []));
        $newRawCredentialId = 'profile-keyed-registration';
        $body = [
            'name' => 'New Key',
            'credential' => $this->registrationPayload(
                $registrationOptions['challenge'],
                $newRawCredentialId,
            ),
        ];

        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/webauthn', $body),
        );
        self::assertSame(1, $this->credentialEntityService->countByUserId($userId));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED));

        $passwordOnly = $this->dispatch(
            HttpMethod::POST,
            '/api/reauth',
            ['password' => self::PASSWORD],
        );
        $this->assertEmptyError(HttpStatus::FORBIDDEN, $passwordOnly);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/webauthn', $body),
        );
        self::assertSame(1, $this->credentialEntityService->countByUserId($userId));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED));

        $this->sessionService->setWebAuthnReauthConfirmation($otherId);
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/webauthn', $body),
        );
        self::assertSame(1, $this->credentialEntityService->countByUserId($userId));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED));

        $this->sessionService->setWebAuthnReauthConfirmation($userId);
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:05:00'));
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/webauthn', $body),
        );
        self::assertSame(1, $this->credentialEntityService->countByUserId($userId));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED));
        $this->controllableClock->setNow(new DateTime('2026-12-30 10:00:00'));

        $reauthOptions = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/reauth/options', []));
        self::assertTrue($reauthOptions['secondFactorRequired']);
        $assertion = $this->assertionPayload(
            $reauthOptions['publicKey']['challenge'],
            $rawCredentialId,
            'ES256',
            signCount: 1,
        );
        $reauth = $this->dispatch(
            HttpMethod::POST,
            '/api/reauth',
            ['password' => self::PASSWORD, 'credential' => $assertion],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $reauth->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));

        $success = $this->dispatch(HttpMethod::POST, '/api/profile/webauthn', $body);
        self::assertSame(HttpStatus::CREATED, $success->getStatus());
        self::assertSame(2, $this->credentialEntityService->countByUserId($userId));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($userId));
        self::assertCount(1, $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED));

        $secondOptions = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/profile/webauthn/options', []));
        $secondBody = [
            'name' => 'Must Not Register',
            'credential' => $this->registrationPayload(
                $secondOptions['challenge'],
                'profile-keyed-reused-confirmation',
            ),
        ];
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->dispatch(HttpMethod::POST, '/api/profile/webauthn', $secondBody),
        );
        self::assertSame(2, $this->credentialEntityService->countByUserId($userId));
        self::assertCount(1, $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED));
    }

    public function testDeletionUsesActorEnrollmentForPasswordOnlyAndPasswordPlusAssertion(): void
    {
        $rawCredentialId = 'profile-delete-enrolled';
        $owner = $this->createUser('delete-keyed-owner');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $credential = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: Base64Url::encode($rawCredentialId),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            name: 'Enrolled Key',
            transports: 'usb',
        );
        $foreign = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: Base64Url::encode('profile-delete-foreign'),
            name: 'Foreign Key',
        );
        $passwordOnlyActor = $this->createUser('delete-password-only-actor');
        $passwordOnlyActorId = IdTestUtils::requireId($passwordOnlyActor->getId());
        $this->signIn($owner);

        $passwordOnly = $this->dispatch(
            HttpMethod::POST,
            '/api/reauth',
            ['password' => self::PASSWORD],
        );
        $this->assertEmptyError(HttpStatus::FORBIDDEN, $passwordOnly);
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($ownerId));
        $this->assertEmptyError(
            HttpStatus::PRECONDITION_REQUIRED,
            $this->deleteCredential($credential->getCredentialId()),
        );
        self::assertNotNull($this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $credential->getCredentialId()),
        ));
        self::assertSame([], $this->auditEntries($ownerId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED));

        $reauthOptions = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/reauth/options', []));
        self::assertTrue($reauthOptions['secondFactorRequired']);
        $assertion = $this->assertionPayload(
            $reauthOptions['publicKey']['challenge'],
            $rawCredentialId,
            'ES256',
            signCount: 1,
        );
        $reauth = $this->dispatch(
            HttpMethod::POST,
            '/api/reauth',
            ['password' => self::PASSWORD, 'credential' => $assertion],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $reauth->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($ownerId));

        $deleted = $this->deleteCredential($credential->getCredentialId());
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertNull($deleted->getContent());
        self::assertNull($this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $credential->getCredentialId()),
        ));
        self::assertFalse($this->sessionService->hasValidWebAuthnReauthConfirmation($ownerId));
        self::assertCount(1, $this->auditEntries($ownerId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED));

        $this->signIn($passwordOnlyActor);
        $passwordOnlyOptions = $this->jsonBody($this->dispatch(HttpMethod::POST, '/api/reauth/options', []));
        self::assertSame(['secondFactorRequired' => false], $passwordOnlyOptions);
        $passwordOnlyReauth = $this->dispatch(
            HttpMethod::POST,
            '/api/reauth',
            ['password' => self::PASSWORD],
        );
        self::assertSame(HttpStatus::NO_CONTENT, $passwordOnlyReauth->getStatus());
        self::assertTrue($this->sessionService->hasValidWebAuthnReauthConfirmation($passwordOnlyActorId));

        $notFound = $this->deleteCredential($foreign->getCredentialId());
        $this->assertEmptyError(HttpStatus::NOT_FOUND, $notFound);
        self::assertNotNull($this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $foreign->getCredentialId()),
        ));
        self::assertTrue(
            $this->sessionService->hasValidWebAuthnReauthConfirmation($passwordOnlyActorId),
            'an unsuccessful owner-scoped deletion must not consume the confirmation',
        );
        self::assertSame([], $this->auditEntries($passwordOnlyActorId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED));
    }

    public function testRemovingLastKeyKeepsSessionAndDisablesFutureTwoFactorLogins(): void
    {
        $user = $this->createUser('last-key');
        $userId = IdTestUtils::requireId($user->getId());
        $credential = $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode('last-key-credential'),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url('ES256'),
            name: 'Only Key',
            transports: 'usb',
            createdAt: new DateTime('2026-12-30 09:00:00'),
        );
        $this->signIn($user);
        $sessionUser = $this->sessionService->getUserData();
        self::assertNotNull($sessionUser);
        $this->sessionService->setWebAuthnReauthConfirmation($userId);

        $deleted = $this->deleteCredential($credential->getCredentialId());
        self::assertSame(HttpStatus::NO_CONTENT, $deleted->getStatus());
        self::assertSame(0, $this->credentialEntityService->countByUserId($userId));
        self::assertSame($sessionUser, $this->sessionService->getUserData());

        $list = $this->dispatch(HttpMethod::GET, '/api/profile/webauthn');
        self::assertSame(HttpStatus::OK, $list->getStatus());
        self::assertSame(['credentials' => []], $this->jsonBody($list));

        $this->resetSession();
        $login = $this->dispatch(
            HttpMethod::POST,
            '/login',
            ['loginName' => $user->getLoginName(), 'password' => self::PASSWORD],
        );
        self::assertSame(HttpStatus::OK, $login->getStatus());
        $loginBody = $this->jsonBody($login);
        self::assertSame(['user', 'theme'], array_keys($loginBody));
        self::assertSame($userId, $loginBody['user']['id']);
    }

    public function testDeletingUserCascadesCredentialsAndEndsProfileAccess(): void
    {
        $user = $this->createUser('cascade');
        $userId = IdTestUtils::requireId($user->getId());
        $credential = $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode('cascade-key'),
            name: 'Cascade Key',
        );
        $this->signIn($user);

        $before = $this->dispatch(HttpMethod::GET, '/api/profile/webauthn');
        self::assertSame(HttpStatus::OK, $before->getStatus());
        self::assertCount(1, $this->jsonBody($before)['credentials']);

        self::assertTrue($this->userService->deleteById($userId));
        self::assertSame(0, $this->credentialEntityService->countByUserId($userId));
        self::assertNull(
            $this->credentialEntityService->findOneByCredentialIdHash(hash('sha256', $credential->getCredentialId())),
        );

        $after = $this->dispatch(HttpMethod::GET, '/api/profile/webauthn');
        $this->assertEmptyError(HttpStatus::UNAUTHORIZED, $after);
        self::assertNull($this->sessionService->getUserData());
    }

    private function createUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'profile-webauthn-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'Profile WebAuthn ' . $suffix,
            password: $this->hashTestPassword(self::PASSWORD),
        );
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
        $_COOKIE = [];
        $_SESSION = [];
    }

    /**
     * @param array<string, mixed>|null $postParams
     * @param array<string, string> $headers
     */
    private function dispatch(
        HttpMethod $method,
        string $path,
        ?array $postParams = null,
        array $headers = [],
        bool $withBrowserSignals = true,
    ): Response {
        return $this->simulateRequest(new Request(
            url: new Url(
                protocol: 'https',
                host: 'localhost',
                port: self::PORT,
                path: $path,
            ),
            method: $method,
            headers: $headers,
            postParams: $postParams,
            contentType: $postParams !== null ? 'application/json' : null,
            bodyPresent: $postParams !== null,
            clientAddress: self::CLIENT_ADDRESS,
        ), $withBrowserSignals);
    }

    private function deleteCredential(string $credentialId): Response
    {
        return $this->dispatch(
            HttpMethod::DELETE,
            '/api/profile/webauthn/' . $credentialId,
        );
    }

    /** @return array<string, mixed> */
    private function assertionPayload(
        string $challenge,
        string $rawCredentialId,
        string $algorithm,
        int $signCount,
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
     * @param list<string>|null $transports
     * @return array<string, mixed>
     */
    private function registrationPayload(
        string $challenge,
        string $rawCredentialId,
        string $algorithm = 'ES256',
        ?array $transports = ['usb'],
        int $signCount = 0,
    ): array {
        return $this->credentialPayload(WebAuthnTestUtils::registrationResponse(
            $challenge,
            $algorithm,
            $rawCredentialId,
            $transports,
            $signCount,
        ));
    }

    /** @return array<string, mixed> */
    private function credentialPayload(RegistrationResponse $response): array
    {
        $payload = [
            'id' => $response->credentialId,
            'rawId' => $response->credentialId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => $response->clientDataJson,
                'attestationObject' => $response->attestationObject,
            ],
        ];
        if ($response->transports !== null) {
            $payload['response']['transports'] = $response->transports;
        }
        return $payload;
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

    private function assertEmptyError(HttpStatus $status, Response $response, string $message = ''): void
    {
        self::assertSame($status, $response->getStatus(), $message);
        self::assertNull($response->getContent(), $message);
    }

    /**
     * @return list<array{id: int, actionType: int, context: string, time: string}>
     */
    private function auditEntries(int $userId, AuditActionType $actionType): array
    {
        return $this->auditLogQueryService->getRecentEntriesForUser($userId, 100)
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === $actionType->value,
            )
            |> array_values(...);
    }
}
