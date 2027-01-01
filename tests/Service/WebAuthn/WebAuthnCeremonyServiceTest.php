<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\WebAuthn;

use DateTime;
use PDO;
use RuntimeException;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\DateTimeFormat;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\DTO\SessionUserData;
use SmolCms\Data\Persistence\UserEntity;
use SmolCms\Data\Persistence\WebAuthnCredentialEntity;
use SmolCms\Data\Request\Request;
use SmolCms\Exception\PersistenceException;
use SmolCms\Service\Core\AllowedHosts;
use SmolCms\Service\Core\Clock;
use SmolCms\Service\Core\Session\SessionService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\DB\WebAuthnCredentialEntityService;
use SmolCms\Service\WebAuthn\AssertionResponse;
use SmolCms\Service\WebAuthn\Base64Url;
use SmolCms\Service\WebAuthn\Exception\WebAuthnCeremonyException;
use SmolCms\Service\WebAuthn\Exception\WebAuthnDuplicateCredentialException;
use SmolCms\Service\WebAuthn\Exception\WebAuthnValidationException;
use SmolCms\Service\WebAuthn\RegistrationResponse;
use SmolCms\Service\WebAuthn\WebAuthnCeremonyService;
use SmolCms\Service\WebAuthn\WebAuthnLimits;
use SmolCms\Service\WebAuthn\WebAuthnRelyingParty;
use SmolCms\TestUtils\AssertThrowsTrait;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\UserFixtureTrait;
use SmolCms\TestUtils\WebAuthnCredentialFixtureTrait;
use SmolCms\TestUtils\WebAuthnTestUtils;

class WebAuthnCeremonyServiceTest extends FunctionalTestCase
{
    use AssertThrowsTrait;
    use UserFixtureTrait;
    use WebAuthnCredentialFixtureTrait;

    #[Autowire]
    private WebAuthnCeremonyService $ceremonyService;

    #[Autowire]
    private SessionService $sessionService;

    #[Autowire]
    private WebAuthnCredentialEntityService $credentialEntityService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private AuditLogService $auditLogService;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private PDO $pdo;

    public static function tearDownAfterClass(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
        $_COOKIE = [];
        $_SESSION = [];
        session_set_save_handler(new \SessionHandler());
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec('PRAGMA foreign_keys = ON');
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_id('');
        $_COOKIE = [];
        $_SESSION = [];
        parent::tearDown();
    }

    public function testRelyingPartyDerivationValidatesHostSchemeAndPorts(): void
    {
        $https = new Url(protocol: 'https', host: 'localhost', port: 8443, path: '/');
        $http = new Url(protocol: 'http', host: 'localhost', port: 8080, path: '/');
        $defaultHttps = new Url(protocol: 'https', host: 'LOCALHOST', path: '/');
        $explicitDefaultPort = new Url(protocol: 'https', host: 'localhost', port: 443, path: '/');
        $public = new Url(protocol: 'https', host: 'smolcms.example', port: 9443, path: '/');

        $defaultService = $this->serviceWithAllowedHosts(new AllowedHosts(['localhost']));
        self::assertRelyingParty('localhost', 'https://localhost:8443', $defaultService->deriveRelyingParty($https));
        self::assertRelyingParty('localhost', 'http://localhost:8080', $defaultService->deriveRelyingParty($http));
        self::assertRelyingParty('localhost', 'https://localhost', $defaultService->deriveRelyingParty($defaultHttps));
        self::assertRelyingParty(
            'localhost',
            'https://localhost',
            $defaultService->deriveRelyingParty($explicitDefaultPort),
        );

        $publicService = $this->serviceWithAllowedHosts(new AllowedHosts(['smolcms.example']));
        self::assertRelyingParty(
            'smolcms.example',
            'https://smolcms.example:9443',
            $publicService->deriveRelyingParty($public),
        );
        $this->assertThrows(
            WebAuthnValidationException::class,
            fn() => $publicService->deriveRelyingParty(
                new Url(protocol: 'http', host: 'smolcms.example', path: '/'),
            ),
        );
        $this->assertThrows(
            WebAuthnValidationException::class,
            fn() => $defaultService->deriveRelyingParty(
                new Url(protocol: 'https', host: 'evil.example', path: '/'),
            ),
        );
        $this->assertThrows(
            WebAuthnValidationException::class,
            fn() => $defaultService->deriveRelyingParty(
                new Url(protocol: 'ftp', host: 'localhost', path: '/'),
            ),
        );
        $this->assertThrows(
            WebAuthnValidationException::class,
            fn() => $defaultService->deriveRelyingParty(
                new Url(protocol: 'https', host: 'localhost', port: 0, path: '/'),
            ),
        );

        $portService = $this->serviceWithAllowedHosts(new AllowedHosts(['localhost:8443']));
        self::assertRelyingParty(
            'localhost',
            'https://localhost:8443',
            $portService->deriveRelyingParty($https),
        );
        $this->assertThrows(
            WebAuthnValidationException::class,
            fn() => $portService->deriveRelyingParty(new Url(protocol: 'https', host: 'localhost', path: '/')),
        );
    }

    public function testRegistrationOptionsShapeAndExcludedCredentials(): void
    {
        $user = $this->createUser('options-owner');
        $other = $this->createUser('options-other');
        $userId = IdTestUtils::requireId($user->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $this->signIn($user);
        $existingTransports = $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode('existing-key-1'),
            transports: 'usb,internal',
            name: 'YubiKey',
            createdAt: new DateTime('2026-12-30 09:00:00'),
        );
        $existingNoTransports = $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode('existing-key-2'),
            transports: null,
            name: 'Passkey',
            createdAt: new DateTime('2026-12-30 12:00:00'),
        );
        $this->createWebAuthnCredentialFixture(
            userId: $otherId,
            credentialId: Base64Url::encode('foreign-key'),
        );

        $url = $this->loginUrl();
        $options = $this->ceremonyService->createRegistrationOptions($url, $user);

        self::assertIsString($options['challenge']);
        self::assertSame(
            WebAuthnLimits::CHALLENGE_BYTES,
            strlen(Base64Url::decode($options['challenge'])),
        );
        self::assertSame(['name' => 'SmolCms', 'id' => 'localhost'], $options['rp']);
        self::assertSame($user->getLoginName(), $options['user']['name']);
        self::assertSame($user->getDisplayName(), $options['user']['displayName']);
        self::assertSame(
            WebAuthnLimits::CHALLENGE_BYTES,
            strlen(Base64Url::decode($options['user']['id'])),
        );
        self::assertNotSame(
            (string)$userId,
            Base64Url::decode($options['user']['id']),
        );
        self::assertSame(
            [
                ['type' => 'public-key', 'alg' => -7],
                ['type' => 'public-key', 'alg' => -257],
            ],
            $options['pubKeyCredParams'],
        );
        self::assertSame(60000, $options['timeout']);
        self::assertSame('none', $options['attestation']);
        self::assertSame(
            [
                'residentKey' => 'discouraged',
                'requireResidentKey' => false,
                'userVerification' => 'preferred',
            ],
            $options['authenticatorSelection'],
        );
        $excluded = [];
        foreach ($options['excludeCredentials'] as $descriptor) {
            $excluded[$descriptor['id']] = $descriptor;
        }
        self::assertSame(
            [
                $existingNoTransports->getCredentialId(),
                $existingTransports->getCredentialId(),
            ],
            array_keys($excluded),
        );
        self::assertSame(
            [
                'id' => $existingTransports->getCredentialId(),
                'type' => 'public-key',
                'transports' => ['usb', 'internal'],
            ],
            $excluded[$existingTransports->getCredentialId()],
        );
        self::assertSame(
            [
                'id' => $existingNoTransports->getCredentialId(),
                'type' => 'public-key',
            ],
            $excluded[$existingNoTransports->getCredentialId()],
        );
        self::assertArrayNotHasKey('foreign-key', $excluded);
        self::assertSame(
            $options['user']['id'],
            $this->ceremonyService->createRegistrationOptions($url, $user)['user']['id'],
        );
    }

    public function testRegistrationCompletesPersistsAuditAndReturnsSafeMetadata(): void
    {
        $user = $this->createUser('register-es256');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $url = $this->loginUrl();
        $options = $this->ceremonyService->createRegistrationOptions($url, $user);
        $response = WebAuthnTestUtils::registrationResponse(
            $options['challenge'],
            'ES256',
            WebAuthnTestUtils::CREDENTIAL_ID,
            ['usb', 'internal'],
            3,
        );

        $credential = $this->ceremonyService->completeRegistration(
            $url,
            $userId,
            '  Home Key  ',
            $response,
        );

        self::assertSame(
            ['id', 'name', 'createdAt', 'lastUsedAt', 'transports'],
            array_keys($credential),
        );
        self::assertSame(Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID), $credential['id']);
        self::assertSame('Home Key', $credential['name']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $credential['createdAt']);
        self::assertNull($credential['lastUsedAt']);
        self::assertSame(['usb', 'internal'], $credential['transports']);

        $stored = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $credential['id']),
        );
        self::assertNotNull($stored);
        self::assertSame($userId, $stored->getUserId());
        self::assertSame(Base64Url::encode(WebAuthnTestUtils::CREDENTIAL_ID), $stored->getCredentialId());
        self::assertSame(WebAuthnTestUtils::expectedSpkiBase64Url('ES256'), $stored->getPublicKey());
        self::assertSame(WebAuthnCredentialEntity::ALGORITHM_ES256, $stored->getAlgorithm());
        self::assertSame(3, $stored->getSignCount());
        self::assertSame('Home Key', $stored->getName());
        self::assertSame('usb,internal', $stored->getTransports());
        self::assertNull($stored->getLastUsedAt());

        $entries = $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED);
        self::assertCount(1, $entries);
        self::assertSame(
            'credential_id=' . $credential['id'] . ';name=Home Key',
            $entries[0]['context'],
        );
        self::assertTrue($this->ceremonyService->hasCredentials($userId));
    }

    public function testRegistrationSupportsRs256AndRejectsInvalidCeremonyWhileConsumingChallenge(): void
    {
        $user = $this->createUser('register-rs256');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $url = $this->loginUrl();

        $invalidOptions = $this->ceremonyService->createRegistrationOptions($url, $user);
        $invalidResponse = WebAuthnTestUtils::registrationResponse(
            $invalidOptions['challenge'],
            'ES256',
            'invalid-credential',
            null,
            0,
            clientDataJson: WebAuthnTestUtils::clientDataJson(
                'webauthn.create',
                $invalidOptions['challenge'],
                ['origin' => 'https://evil.example'],
            ),
        );
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->completeRegistration($url, $userId, 'Bad Key', $invalidResponse),
        );
        self::assertSame(0, $this->credentialEntityService->countByUserId($userId));
        self::assertSame([], $this->auditEntries($userId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED));
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->completeRegistration(
                $url,
                $userId,
                'Reused Challenge',
                WebAuthnTestUtils::registrationResponse(
                    $invalidOptions['challenge'],
                    'ES256',
                    'credential-reused-challenge',
                ),
            ),
        );

        $options = $this->ceremonyService->createRegistrationOptions($url, $user);
        $rsaResponse = WebAuthnTestUtils::registrationResponse(
            $options['challenge'],
            'RS256',
            'rsa-credential',
            null,
            0,
        );
        $credential = $this->ceremonyService->completeRegistration(
            $url,
            $userId,
            'RSA Key',
            $rsaResponse,
        );

        self::assertSame(Base64Url::encode('rsa-credential'), $credential['id']);
        $stored = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $credential['id']),
        );
        self::assertNotNull($stored);
        self::assertSame(WebAuthnCredentialEntity::ALGORITHM_RS256, $stored->getAlgorithm());
        self::assertSame(WebAuthnTestUtils::expectedSpkiBase64Url('RS256'), $stored->getPublicKey());
        self::assertSame(1, $this->credentialEntityService->countByUserId($userId));
    }

    public function testRegistrationValidatesNameWithoutConsumingChallengeAndBindsSessionUser(): void
    {
        $owner = $this->createUser('register-bind-owner');
        $other = $this->createUser('register-bind-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $this->signIn($owner);
        $url = $this->loginUrl();
        $options = $this->ceremonyService->createRegistrationOptions($url, $owner);
        $response = WebAuthnTestUtils::registrationResponse(
            $options['challenge'],
            'ES256',
            'bound-credential',
        );

        $this->assertThrows(
            WebAuthnValidationException::class,
            fn() => $this->ceremonyService->completeRegistration($url, $ownerId, '   ', $response),
        );
        $this->assertThrows(
            WebAuthnValidationException::class,
            fn() => $this->ceremonyService->completeRegistration(
                $url,
                $ownerId,
                str_repeat('a', WebAuthnLimits::MAX_CREDENTIAL_NAME_LENGTH + 1),
                $response,
            ),
        );
        $credential = $this->ceremonyService->completeRegistration(
            $url,
            $ownerId,
            'Bound Key',
            $response,
        );
        self::assertSame(1, $this->credentialEntityService->countByUserId($ownerId));

        $this->signIn($other);
        $otherOptions = $this->ceremonyService->createRegistrationOptions($url, $other);
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->completeRegistration(
                $url,
                $ownerId,
                'Wrong Owner',
                WebAuthnTestUtils::registrationResponse(
                    $otherOptions['challenge'],
                    'ES256',
                    'wrong-owner-credential',
                ),
            ),
        );
        self::assertSame(1, $this->credentialEntityService->countByUserId($ownerId));
        self::assertSame(0, $this->credentialEntityService->countByUserId($otherId));
        self::assertNotSame('', $credential['id']);
    }

    public function testRegistrationRejectsGloballyDuplicateCredentialId(): void
    {
        $firstUser = $this->createUser('duplicate-first');
        $secondUser = $this->createUser('duplicate-second');
        $firstId = IdTestUtils::requireId($firstUser->getId());
        $secondId = IdTestUtils::requireId($secondUser->getId());
        $url = $this->loginUrl();

        $this->signIn($firstUser);
        $firstOptions = $this->ceremonyService->createRegistrationOptions($url, $firstUser);
        $this->ceremonyService->completeRegistration(
            $url,
            $firstId,
            'First Key',
            WebAuthnTestUtils::registrationResponse(
                $firstOptions['challenge'],
                'ES256',
                'global-duplicate-credential',
            ),
        );

        $this->signIn($secondUser);
        $secondOptions = $this->ceremonyService->createRegistrationOptions($url, $secondUser);
        $this->assertThrows(
            WebAuthnDuplicateCredentialException::class,
            fn() => $this->ceremonyService->completeRegistration(
                $url,
                $secondId,
                'Second Key',
                WebAuthnTestUtils::registrationResponse(
                    $secondOptions['challenge'],
                    'ES256',
                    'global-duplicate-credential',
                ),
            ),
        );
        self::assertSame(1, $this->credentialEntityService->countByUserId($firstId));
        self::assertSame(0, $this->credentialEntityService->countByUserId($secondId));
        self::assertSame([], $this->auditEntries($secondId, AuditActionType::WEBAUTHN_CREDENTIAL_REGISTERED));
    }

    public function testVerificationFailureDoesNotLeakClientMaterial(): void
    {
        $user = $this->createUser('redaction');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $url = $this->loginUrl();
        $options = $this->ceremonyService->createRegistrationOptions($url, $user);
        $secret = 'SERVICE_TRACE_SECRET_CLIENT_DATA_1234567890';
        $clientDataJson = WebAuthnTestUtils::clientDataJson(
            'webauthn.create',
            $options['challenge'],
            ['extra' => $secret],
        );
        $response = new RegistrationResponse(
            Base64Url::encode('redaction-credential'),
            Base64Url::encode($clientDataJson),
            Base64Url::encode('not-cbor'),
        );

        try {
            $this->ceremonyService->completeRegistration($url, $userId, 'Secret Key', $response);
            self::fail('Expected invalid attestation object to be rejected.');
        } catch (WebAuthnCeremonyException $exception) {
            self::assertStringNotContainsString($secret, $exception->getMessage());
            self::assertStringNotContainsString($secret, $exception->getTraceAsString());
            $previous = $exception->getPrevious();
            self::assertNotNull($previous);
            self::assertStringNotContainsString($secret, $previous->getMessage());
            self::assertStringNotContainsString($secret, $previous->getTraceAsString());
        }
    }

    public function testRegistrationAuditFailureRollsBackCredentialInsert(): void
    {
        $user = $this->createUser('register-rollback');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $url = $this->loginUrl();
        $options = $this->ceremonyService->createRegistrationOptions($url, $user);
        $this->pdo->exec(
            "CREATE TRIGGER fail_webauthn_audit BEFORE INSERT ON audit_log "
            . "BEGIN SELECT RAISE(ABORT, 'audit failure'); END",
        );

        $this->assertThrows(
            PersistenceException::class,
            fn() => $this->ceremonyService->completeRegistration(
                $url,
                $userId,
                'Rollback Key',
                WebAuthnTestUtils::registrationResponse(
                    $options['challenge'],
                    'ES256',
                    'rollback-credential',
                ),
            ),
        );
        self::assertSame(0, $this->credentialEntityService->countByUserId($userId));
        self::assertNull(
            $this->credentialEntityService->findOneByCredentialIdHash(
                hash('sha256', Base64Url::encode('rollback-credential')),
            ),
        );
    }

    public function testLoginOptionsPendingStateAndRefresh(): void
    {
        $user = $this->createUser('login-options');
        $userId = IdTestUtils::requireId($user->getId());
        $credential = $this->createRealCredential(
            $user,
            'login-option-credential',
            'ES256',
            0,
            'USB key',
            'usb,internal',
        );
        $this->signIn($user);
        $this->sessionService->setQuickTagsEnabled(true);
        $url = $this->loginUrl();

        $options = $this->ceremonyService->beginLogin($url, $user, '203.0.113.10');

        self::assertSame(
            ['challenge', 'rpId', 'timeout', 'allowCredentials', 'userVerification'],
            array_keys($options),
        );
        self::assertSame(
            WebAuthnLimits::CHALLENGE_BYTES,
            strlen(Base64Url::decode($options['challenge'])),
        );
        self::assertSame('localhost', $options['rpId']);
        self::assertSame(60000, $options['timeout']);
        self::assertSame('preferred', $options['userVerification']);
        self::assertSame(
            [[
                'id' => $credential->getCredentialId(),
                'type' => 'public-key',
                'transports' => ['usb', 'internal'],
            ]],
            $options['allowCredentials'],
        );
        self::assertNull($this->sessionService->getUserData());
        self::assertFalse($this->sessionService->getQuickTagsEnabled());
        $pending = $this->sessionService->getPendingWebAuthnLogin();
        self::assertNotNull($pending);
        self::assertSame($userId, $pending->userId);
        self::assertSame($user->getLoginName(), $pending->loginName);
        self::assertSame('203.0.113.10', $pending->clientAddress);

        $sessionResponse = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/session'),
            method: HttpMethod::GET,
        ));
        self::assertSame(HttpStatus::OK, $sessionResponse->getStatus());
        $body = json_decode((string)$sessionResponse->getContent(), true, JSON_THROW_ON_ERROR);
        self::assertNull($body['user']);
        self::assertFalse($body['quickTagsEnabled']);
        self::assertIsString($body['csrfToken']);
        self::assertSame('light', $body['theme']);
        self::assertNotNull($this->sessionService->getPendingWebAuthnLogin());

        $refreshed = $this->ceremonyService->refreshLoginOptions($url);
        self::assertNotNull($refreshed);
        self::assertNotSame($options['challenge'], $refreshed['challenge']);
        self::assertSame($options['allowCredentials'], $refreshed['allowCredentials']);
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->verifyLoginAssertion(
                $url,
                $userId,
                $this->assertionResponse($options['challenge'], 'login-option-credential', 'ES256', 1),
            ),
        );
        self::assertNotNull(
            $this->sessionService->getPendingWebAuthnLogin(),
            'a failed login assertion must leave pending state for a fresh challenge',
        );
    }

    public function testLoginAssertionVerifiesUpdatesCounterAndConsumesChallenge(): void
    {
        $user = $this->createUser('login-assertion');
        $userId = IdTestUtils::requireId($user->getId());
        $credential = $this->createRealCredential(
            $user,
            'assertion-credential',
            'ES256',
            4,
            'Login Key',
            'internal',
        );
        $url = $this->loginUrl();
        $options = $this->ceremonyService->beginLogin($url, $user, null);
        $response = $this->assertionResponse(
            $options['challenge'],
            'assertion-credential',
            'ES256',
            5,
            0x03,
        );

        $verification = $this->ceremonyService->verifyLoginAssertion($url, $userId, $response);

        self::assertSame(5, $verification->newSignCount);
        self::assertTrue($verification->userVerified);
        self::assertSame(5, $verification->credential->getSignCount());
        self::assertSame(IdTestUtils::requireId($credential->getId()), $verification->credential->getId());
        $stored = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $credential->getCredentialId()),
        );
        self::assertNotNull($stored);
        self::assertSame(5, $stored->getSignCount());
        self::assertNotNull($stored->getLastUsedAt());
        self::assertSame(
            $verification->lastUsedAt->format(DateTimeFormat::SQL),
            $stored->getLastUsedAt()->format(DateTimeFormat::SQL),
        );
        self::assertNotNull($this->sessionService->getPendingWebAuthnLogin());
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->verifyLoginAssertion($url, $userId, $response),
        );
    }

    public function testLoginAssertionAcceptsBothZeroCountersAndSupportsRs256(): void
    {
        $user = $this->createUser('login-rs256');
        $userId = IdTestUtils::requireId($user->getId());
        $credential = $this->createRealCredential(
            $user,
            'rsa-login-credential',
            'RS256',
            0,
            'RSA Key',
            null,
        );
        $url = $this->loginUrl();
        $options = $this->ceremonyService->beginLogin($url, $user, null);
        $response = $this->assertionResponse(
            $options['challenge'],
            'rsa-login-credential',
            'RS256',
            0,
        );

        $verification = $this->ceremonyService->verifyLoginAssertion($url, $userId, $response);

        self::assertSame(0, $verification->newSignCount);
        self::assertFalse($verification->userVerified);
        $stored = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $credential->getCredentialId()),
        );
        self::assertNotNull($stored);
        self::assertSame(0, $stored->getSignCount());
        self::assertNotNull($stored->getLastUsedAt());
    }

    public function testZeroCounterLoginAssertionCannotBeReplayed(): void
    {
        $user = $this->createUser('zero-login-replay');
        $userId = IdTestUtils::requireId($user->getId());
        $this->createRealCredential($user, 'zero-login-replay-key', 'ES256', 0, 'Zero Key', null);
        $url = $this->loginUrl();
        $options = $this->ceremonyService->beginLogin($url, $user, null);
        $response = $this->assertionResponse(
            $options['challenge'],
            'zero-login-replay-key',
            'ES256',
            0,
        );

        $verification = $this->ceremonyService->verifyLoginAssertion(
            $url,
            $userId,
            $response,
            $options['challenge'],
        );
        self::assertSame(0, $verification->newSignCount);
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->verifyLoginAssertion(
                $url,
                $userId,
                $response,
                $options['challenge'],
            ),
        );

        $stored = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', Base64Url::encode('zero-login-replay-key')),
        );
        self::assertNotNull($stored);
        self::assertSame(0, $stored->getSignCount());
        self::assertNotNull($stored->getLastUsedAt());
        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM webauthn_assertion_claim')->fetchColumn());
    }

    public function testZeroCounterReauthAssertionCannotBeReplayed(): void
    {
        $user = $this->createUser('zero-reauth-replay');
        $userId = IdTestUtils::requireId($user->getId());
        $this->createRealCredential($user, 'zero-reauth-replay-key', 'ES256', 0, 'Zero Key', null);
        $this->signIn($user);
        $url = $this->loginUrl();
        $options = $this->ceremonyService->createReauthOptions($url, $user);
        self::assertNotNull($options);
        $response = $this->assertionResponse(
            $options['challenge'],
            'zero-reauth-replay-key',
            'ES256',
            0,
        );

        $verification = $this->ceremonyService->verifyReauthAssertion(
            $url,
            $userId,
            $response,
            $options['challenge'],
        );
        self::assertSame(0, $verification->newSignCount);
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->verifyReauthAssertion(
                $url,
                $userId,
                $response,
                $options['challenge'],
            ),
        );

        $stored = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', Base64Url::encode('zero-reauth-replay-key')),
        );
        self::assertNotNull($stored);
        self::assertSame(0, $stored->getSignCount());
        self::assertSame(1, (int)$this->pdo->query('SELECT COUNT(*) FROM webauthn_assertion_claim')->fetchColumn());
    }

    public function testFreshZeroCounterAssertionsRemainValidAcrossChallenges(): void
    {
        $user = $this->createUser('zero-fresh-challenges');
        $userId = IdTestUtils::requireId($user->getId());
        $this->createRealCredential($user, 'zero-fresh-key', 'ES256', 0, 'Zero Key', null);
        $url = $this->loginUrl();

        foreach ([1, 2] as $attempt) {
            $options = $this->ceremonyService->beginLogin($url, $user, null);
            $response = $this->assertionResponse($options['challenge'], 'zero-fresh-key', 'ES256', 0);
            $verification = $this->ceremonyService->verifyLoginAssertion($url, $userId, $response);
            self::assertSame(0, $verification->newSignCount);
        }

        self::assertSame(2, (int)$this->pdo->query('SELECT COUNT(*) FROM webauthn_assertion_claim')->fetchColumn());
    }

    public function testLoginAssertionRejectsCounterReplayOwnerMismatchAndUnknownCredential(): void
    {
        $owner = $this->createUser('assertion-owner');
        $other = $this->createUser('assertion-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $ownerCredential = $this->createRealCredential(
            $owner,
            'owner-credential',
            'ES256',
            5,
            'Owner Key',
            null,
        );
        $this->createRealCredential($other, 'other-credential', 'ES256', 1, 'Other Key', null);
        $url = $this->loginUrl();

        $options = $this->ceremonyService->beginLogin($url, $owner, null);
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->verifyLoginAssertion(
                $url,
                $ownerId,
                $this->assertionResponse($options['challenge'], 'owner-credential', 'ES256', 5),
            ),
        );
        $storedOwner = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $ownerCredential->getCredentialId()),
        );
        self::assertNotNull($storedOwner);
        self::assertSame(5, $storedOwner->getSignCount());
        self::assertNull($storedOwner->getLastUsedAt());

        $options = $this->ceremonyService->beginLogin($url, $owner, null);
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->verifyLoginAssertion(
                $url,
                $ownerId,
                $this->assertionResponse($options['challenge'], 'other-credential', 'ES256', 2),
            ),
        );
        $storedOther = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', Base64Url::encode('other-credential')),
        );
        self::assertNotNull($storedOther);
        self::assertSame(1, $storedOther->getSignCount());
        self::assertNull($storedOther->getLastUsedAt());

        $options = $this->ceremonyService->beginLogin($url, $owner, null);
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->verifyLoginAssertion(
                $url,
                $ownerId,
                $this->assertionResponse($options['challenge'], 'unknown-credential', 'ES256', 1),
            ),
        );
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->verifyLoginAssertion(
                $url,
                $ownerId,
                $this->assertionResponse($options['challenge'], 'owner-credential', 'ES256', 6),
            ),
        );
        self::assertSame(1, $this->credentialEntityService->countByUserId($otherId));
    }

    public function testLoginAssertionUpdateJoinsCallerTransactionAlongsideLoginSuccess(): void
    {
        $user = $this->createUser('login-transaction');
        $userId = IdTestUtils::requireId($user->getId());
        $credential = $this->createRealCredential(
            $user,
            'transaction-credential',
            'ES256',
            0,
            'Transaction Key',
            null,
        );
        $url = $this->loginUrl();
        $options = $this->ceremonyService->beginLogin($url, $user, '203.0.113.11');
        $response = $this->assertionResponse(
            $options['challenge'],
            'transaction-credential',
            'ES256',
            1,
        );

        $claimedChallenge = $this->sessionService->consumeWebAuthnLoginChallenge($userId);
        self::assertSame($options['challenge'], $claimedChallenge);
        $verification = $this->userService->runInTransaction(function () use (
            $url,
            $userId,
            $response,
            $claimedChallenge,
        ) {
            $verification = $this->ceremonyService->verifyLoginAssertion($url, $userId, $response, $claimedChallenge);
            $user = $this->userService->recordSuccessfulLogin($userId, '203.0.113.11');
            self::assertNotNull($user);
            return $verification;
        });

        self::assertSame(1, $verification->newSignCount);
        $stored = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $credential->getCredentialId()),
        );
        self::assertNotNull($stored);
        self::assertSame(1, $stored->getSignCount());
        $lastUsedAt = $stored->getLastUsedAt()?->format(DateTimeFormat::SQL);
        $loggedInUser = $this->userService->findOneById($userId);
        self::assertNotNull($loggedInUser);
        self::assertNotNull($loggedInUser->getLastLoginDate());
        $lastLogin = $loggedInUser->getLastLoginDate()->format(DateTimeFormat::SQL);
        self::assertCount(1, $this->auditEntries($userId, AuditActionType::LOGIN_SUCCEEDED));

        $options = $this->ceremonyService->beginLogin($url, $user, '203.0.113.11');
        $rolledBackResponse = $this->assertionResponse(
            $options['challenge'],
            'transaction-credential',
            'ES256',
            2,
        );
        $rolledBackChallenge = $this->sessionService->consumeWebAuthnLoginChallenge($userId);
        self::assertSame($options['challenge'], $rolledBackChallenge);
        $verifiedBeforeRollback = false;
        $rollbackException = null;
        try {
            $this->userService->runInTransaction(function () use (
                $url,
                $userId,
                $rolledBackResponse,
                $rolledBackChallenge,
                &$verifiedBeforeRollback,
            ): void {
                $this->ceremonyService->verifyLoginAssertion($url, $userId, $rolledBackResponse, $rolledBackChallenge);
                $verifiedBeforeRollback = true;
                throw new RuntimeException('rollback login');
            });
        } catch (RuntimeException $exception) {
            $rollbackException = $exception;
        }
        self::assertNotNull($rollbackException);
        self::assertSame('rollback login', $rollbackException->getMessage());

        $storedAfterRollback = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $credential->getCredentialId()),
        );
        self::assertNotNull($storedAfterRollback);
        self::assertSame(1, $storedAfterRollback->getSignCount());
        self::assertSame($lastUsedAt, $storedAfterRollback->getLastUsedAt()?->format(DateTimeFormat::SQL));
        self::assertSame(
            $lastLogin,
            $this->userService->findOneById($userId)?->getLastLoginDate()?->format(DateTimeFormat::SQL),
        );
        self::assertCount(1, $this->auditEntries($userId, AuditActionType::LOGIN_SUCCEEDED));
    }

    public function testReauthOptionsRequireCredentialsAndAssertionUpdatesCounter(): void
    {
        $user = $this->createUser('reauth-flow');
        $userId = IdTestUtils::requireId($user->getId());
        $this->signIn($user);
        $url = $this->loginUrl();

        self::assertNull($this->ceremonyService->createReauthOptions($url, $user));
        self::assertNull($this->sessionService->consumeWebAuthnReauthChallenge($userId));

        $credential = $this->createRealCredential(
            $user,
            'reauth-credential',
            'ES256',
            0,
            'Reauth Key',
            'usb',
        );
        $options = $this->ceremonyService->createReauthOptions($url, $user);
        self::assertNotNull($options);
        self::assertSame('localhost', $options['rpId']);
        self::assertSame(60000, $options['timeout']);
        self::assertSame('preferred', $options['userVerification']);
        self::assertSame(
            [[
                'id' => $credential->getCredentialId(),
                'type' => 'public-key',
                'transports' => ['usb'],
            ]],
            $options['allowCredentials'],
        );
        $response = $this->assertionResponse(
            $options['challenge'],
            'reauth-credential',
            'ES256',
            1,
        );

        $verification = $this->ceremonyService->verifyReauthAssertion($url, $userId, $response);
        self::assertSame(1, $verification->newSignCount);
        $stored = $this->credentialEntityService->findOneByCredentialIdHash(
            hash('sha256', $credential->getCredentialId()),
        );
        self::assertNotNull($stored);
        self::assertSame(1, $stored->getSignCount());
        self::assertNotNull($stored->getLastUsedAt());
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->verifyReauthAssertion($url, $userId, $response),
        );
    }

    public function testListCredentialsSerializesSafeMetadataInConsistentOrder(): void
    {
        $user = $this->createUser('list-credentials');
        $other = $this->createUser('list-other');
        $userId = IdTestUtils::requireId($user->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $older = $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode('list-older'),
            name: 'Older',
            transports: 'nfc',
            createdAt: new DateTime('2026-12-30 09:00:00'),
            lastUsedAt: new DateTime('2026-12-30 09:30:00'),
        );
        $newer = $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode('list-newer'),
            name: 'Newer',
            transports: null,
            createdAt: new DateTime('2026-12-30 12:00:00'),
        );
        $tieNewer = $this->createWebAuthnCredentialFixture(
            userId: $userId,
            credentialId: Base64Url::encode('list-tie-newer'),
            name: 'Tie Newer',
            transports: 'usb,internal',
            createdAt: new DateTime('2026-12-30 12:00:00'),
        );
        $this->createWebAuthnCredentialFixture(
            userId: $otherId,
            credentialId: Base64Url::encode('list-foreign'),
        );

        $listed = $this->ceremonyService->listCredentials($userId);

        self::assertSame(
            [$tieNewer->getCredentialId(), $newer->getCredentialId(), $older->getCredentialId()],
            array_column($listed, 'id'),
        );
        foreach ($listed as $item) {
            self::assertSame(
                ['id', 'name', 'createdAt', 'lastUsedAt', 'transports'],
                array_keys($item),
            );
        }
        self::assertSame([
            'id' => $tieNewer->getCredentialId(),
            'name' => 'Tie Newer',
            'createdAt' => '2026-12-30 12:00:00',
            'lastUsedAt' => null,
            'transports' => ['usb', 'internal'],
        ], $listed[0]);
        self::assertSame([
            'id' => $older->getCredentialId(),
            'name' => 'Older',
            'createdAt' => '2026-12-30 09:00:00',
            'lastUsedAt' => '2026-12-30 09:30:00',
            'transports' => ['nfc'],
        ], $listed[2]);
        self::assertSame([], $this->ceremonyService->listCredentials(999_999));
    }

    public function testRemoveCredentialIsOwnerScopedAuditedAndTransactional(): void
    {
        $owner = $this->createUser('remove-owner');
        $other = $this->createUser('remove-other');
        $ownerId = IdTestUtils::requireId($owner->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $first = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: Base64Url::encode('remove-first'),
            name: 'First Key',
        );
        $second = $this->createWebAuthnCredentialFixture(
            userId: $ownerId,
            credentialId: Base64Url::encode('remove-second'),
            name: 'Second Key',
        );
        $foreign = $this->createWebAuthnCredentialFixture(
            userId: $otherId,
            credentialId: Base64Url::encode('remove-foreign'),
            name: 'Foreign Key',
        );

        self::assertFalse($this->ceremonyService->removeCredential($ownerId, $foreign->getCredentialId()));
        self::assertFalse($this->ceremonyService->removeCredential($ownerId, 'missing-credential'));
        self::assertFalse($this->ceremonyService->removeCredential(0, $first->getCredentialId()));
        self::assertFalse($this->ceremonyService->removeCredential(
            $ownerId,
            str_repeat('a', 2000),
        ));
        self::assertNotNull(
            $this->credentialEntityService->findOneByCredentialIdHash(
                hash('sha256', $foreign->getCredentialId()),
            ),
        );
        self::assertSame([], $this->auditEntries($ownerId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED));

        self::assertTrue($this->ceremonyService->removeCredential($ownerId, $first->getCredentialId()));
        self::assertNull(
            $this->credentialEntityService->findOneByCredentialIdHash(
                hash('sha256', $first->getCredentialId()),
            ),
        );
        $entries = $this->auditEntries($ownerId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED);
        self::assertCount(1, $entries);
        self::assertSame(
            'credential_id=' . $first->getCredentialId() . ';name=First Key',
            $entries[0]['context'],
        );
        self::assertFalse($this->ceremonyService->removeCredential($ownerId, $first->getCredentialId()));
        self::assertCount(1, $this->auditEntries($ownerId, AuditActionType::WEBAUTHN_CREDENTIAL_REMOVED));

        $this->pdo->exec(
            "CREATE TRIGGER fail_remove_audit BEFORE INSERT ON audit_log "
            . "BEGIN SELECT RAISE(ABORT, 'audit failure'); END",
        );
        $this->assertThrows(
            PersistenceException::class,
            fn() => $this->ceremonyService->removeCredential($ownerId, $second->getCredentialId()),
        );
        self::assertNotNull(
            $this->credentialEntityService->findOneByCredentialIdHash(
                hash('sha256', $second->getCredentialId()),
            ),
        );
    }

    public function testResetCredentialsRemovesAllTargetKeysAndAuditsActorTransactionally(): void
    {
        $actor = $this->createUser('reset-actor');
        $target = $this->createUser('reset-target');
        $other = $this->createUser('reset-other');
        $actorId = IdTestUtils::requireId($actor->getId());
        $targetId = IdTestUtils::requireId($target->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $this->createWebAuthnCredentialFixture($targetId, credentialId: Base64Url::encode('reset-one'));
        $this->createWebAuthnCredentialFixture($targetId, credentialId: Base64Url::encode('reset-two'));
        $otherCredential = $this->createWebAuthnCredentialFixture(
            $otherId,
            credentialId: Base64Url::encode('reset-other-key'),
        );

        self::assertSame(2, $this->ceremonyService->resetCredentialsForUser($actorId, $targetId));
        self::assertSame(0, $this->credentialEntityService->countByUserId($targetId));
        self::assertSame(1, $this->credentialEntityService->countByUserId($otherId));
        self::assertNotNull(
            $this->credentialEntityService->findOneByCredentialIdHash(
                hash('sha256', $otherCredential->getCredentialId()),
            ),
        );
        $entries = $this->auditEntries($actorId, AuditActionType::WEBAUTHN_CREDENTIAL_RESET);
        self::assertCount(1, $entries);
        self::assertSame('target_user_id=' . $targetId . ';removed=2', $entries[0]['context']);

        self::assertSame(0, $this->ceremonyService->resetCredentialsForUser($actorId, $targetId));
        $entries = $this->auditEntries($actorId, AuditActionType::WEBAUTHN_CREDENTIAL_RESET);
        self::assertCount(2, $entries);
        self::assertSame('target_user_id=' . $targetId . ';removed=0', $entries[0]['context']);

        $this->createWebAuthnCredentialFixture($targetId, credentialId: Base64Url::encode('reset-rollback'));
        $this->pdo->exec(
            "CREATE TRIGGER fail_reset_audit BEFORE INSERT ON audit_log "
            . "BEGIN SELECT RAISE(ABORT, 'audit failure'); END",
        );
        $this->assertThrows(
            PersistenceException::class,
            fn() => $this->ceremonyService->resetCredentialsForUser($actorId, $targetId),
        );
        self::assertSame(1, $this->credentialEntityService->countByUserId($targetId));
        $this->assertThrows(
            WebAuthnValidationException::class,
            fn() => $this->ceremonyService->resetCredentialsForUser(0, $targetId),
        );
    }

    public function testDeletingUserCascadesCredentials(): void
    {
        $user = $this->createUser('cascade-owner');
        $other = $this->createUser('cascade-other');
        $userId = IdTestUtils::requireId($user->getId());
        $otherId = IdTestUtils::requireId($other->getId());
        $this->createWebAuthnCredentialFixture($userId, credentialId: Base64Url::encode('cascade-one'));
        $this->createWebAuthnCredentialFixture($userId, credentialId: Base64Url::encode('cascade-two'));
        $otherCredential = $this->createWebAuthnCredentialFixture(
            $otherId,
            credentialId: Base64Url::encode('cascade-other-key'),
        );

        self::assertTrue($this->userService->deleteById($userId));

        self::assertSame([], $this->ceremonyService->listCredentials($userId));
        self::assertSame(0, $this->credentialEntityService->countByUserId($userId));
        self::assertFalse($this->ceremonyService->hasCredentials($userId));
        self::assertNotNull(
            $this->credentialEntityService->findOneByCredentialIdHash(
                hash('sha256', $otherCredential->getCredentialId()),
            ),
        );
        $this->assertThrows(
            WebAuthnCeremonyException::class,
            fn() => $this->ceremonyService->verifyLoginAssertion(
                $this->loginUrl(),
                $userId,
                new AssertionResponse('', '', '', ''),
            ),
        );
    }

    private function createUser(string $suffix): UserEntity
    {
        return $this->createUserFixture(
            'webauthn-' . $suffix . '-' . bin2hex(random_bytes(4)),
            'WebAuthn ' . $suffix,
        );
    }

    private function signIn(UserEntity $user): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $this->sessionService->startSession();
        }
        $this->sessionService->setAuthenticatedUserData(new SessionUserData(
            IdTestUtils::requireId($user->getId()),
            $user->getDisplayName(),
            $user->getAccessLevel(),
        ));
    }

    private function loginUrl(): Url
    {
        return new Url(protocol: 'https', host: 'localhost', port: 8443, path: '/');
    }

    private function createRealCredential(
        UserEntity $user,
        string $rawCredentialId,
        string $algorithm,
        int $signCount,
        string $name,
        ?string $transports,
    ): WebAuthnCredentialEntity {
        return $this->createWebAuthnCredentialFixture(
            userId: IdTestUtils::requireId($user->getId()),
            credentialId: Base64Url::encode($rawCredentialId),
            publicKey: WebAuthnTestUtils::expectedSpkiBase64Url($algorithm),
            algorithm: $algorithm === 'ES256'
                ? WebAuthnCredentialEntity::ALGORITHM_ES256
                : WebAuthnCredentialEntity::ALGORITHM_RS256,
            signCount: $signCount,
            name: $name,
            transports: $transports,
            createdAt: new DateTime('2026-12-30 09:00:00'),
        );
    }

    private function assertionResponse(
        string $challenge,
        string $rawCredentialId,
        string $algorithm,
        int $signCount,
        int $flags = 0x01,
    ): AssertionResponse {
        $authData = WebAuthnTestUtils::assertionAuthenticatorData($signCount, $flags);
        $clientDataJson = WebAuthnTestUtils::clientDataJson('webauthn.get', $challenge);
        return WebAuthnTestUtils::assertionResponse(
            $challenge,
            $algorithm,
            $authData,
            $clientDataJson,
            $rawCredentialId,
        );
    }

    /** @return list<array<string, mixed>> */
    private function auditEntries(int $userId, AuditActionType $actionType): array
    {
        return $this->auditLogQueryService->getRecentEntriesForUser($userId, 50)
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === $actionType->value,
            )
            |> array_values(...);
    }

    private function serviceWithAllowedHosts(AllowedHosts $allowedHosts): WebAuthnCeremonyService
    {
        return new WebAuthnCeremonyService(
            $this->sessionService,
            $this->credentialEntityService,
            $this->auditLogService,
            $allowedHosts,
            new Clock(),
        );
    }

    private static function assertRelyingParty(
        string $expectedRpId,
        string $expectedOrigin,
        WebAuthnRelyingParty $relyingParty,
    ): void {
        self::assertSame($expectedRpId, $relyingParty->rpId);
        self::assertSame($expectedOrigin, $relyingParty->origin);
    }
}
