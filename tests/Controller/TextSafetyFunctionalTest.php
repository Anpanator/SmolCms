<?php

declare(strict_types=1);

namespace SmolCms\Test\Controller;

use DateTime;
use PDO;
use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\AccessLevel;
use SmolCms\Data\Constant\AuditActionType;
use SmolCms\Data\Constant\HttpContentType;
use SmolCms\Data\Constant\HttpHeader;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Constant\HttpStatus;
use SmolCms\Data\Constant\ImageStatus;
use SmolCms\Data\Constant\ProjectFieldType;
use SmolCms\Data\Constant\TagInputLimits;
use SmolCms\Data\Request\Request;
use SmolCms\Data\Response\Response;
use SmolCms\Exception\BadRequestException;
use SmolCms\Exception\ProjectTaskValidationException;
use SmolCms\Service\DB\ApiKeyService;
use SmolCms\Service\DB\AuditLogQueryService;
use SmolCms\Service\DB\AuditLogService;
use SmolCms\Service\DB\ImageEntityService;
use SmolCms\Service\DB\ProjectTaskFieldEntityService;
use SmolCms\Service\DB\UserService;
use SmolCms\Service\Project\ProjectFieldValueRules;
use SmolCms\Service\Project\ProjectService;
use SmolCms\Service\Project\ProjectTaskFieldFilterService;
use SmolCms\Service\Project\TaskCommentService;
use SmolCms\Service\Project\TaskService;
use SmolCms\Service\Tag\TagAssociationService;
use SmolCms\Service\Tag\TagQueryService;
use SmolCms\Service\Tag\TagService;
use SmolCms\Service\Tag\TagSuggestionService;
use SmolCms\TestUtils\Attributes\Autowire;
use SmolCms\TestUtils\FunctionalTestCase;
use SmolCms\TestUtils\IdTestUtils;
use SmolCms\TestUtils\ImageTestUtils;
use SmolCms\TestUtils\LoginWithAccessLevel;
use SmolCms\TestUtils\ProjectTaskFixtureTrait;
use SmolCms\TestUtils\TaskControllerTestTrait;
use SmolCms\TestUtils\TestLogFiles;
use SmolCms\TestUtils\UserFixtureTrait;

/**
 * Verifies that hostile text is persisted and returned as inert data at the
 * validation, storage, query, JSON, header, and log boundaries.
 */
class TextSafetyFunctionalTest extends FunctionalTestCase
{
    use LoginWithAccessLevel;
    use ProjectTaskFixtureTrait;
    use TaskControllerTestTrait;
    use UserFixtureTrait;

    #[Autowire]
    private UserService $userService;

    #[Autowire]
    private AuditLogService $auditLogService;

    #[Autowire]
    private AuditLogQueryService $auditLogQueryService;

    #[Autowire]
    private ApiKeyService $apiKeyService;

    #[Autowire]
    private PDO $pdo;

    #[Autowire]
    private TagService $tagService;

    #[Autowire]
    private TagQueryService $tagQueryService;

    #[Autowire]
    private TagAssociationService $tagAssociationService;

    #[Autowire]
    private TagSuggestionService $tagSuggestionService;

    #[Autowire]
    private ImageEntityService $imageEntityService;

    #[Autowire]
    private ProjectService $projectService;

    #[Autowire]
    private ProjectTaskFieldEntityService $projectTaskFieldEntityService;

    #[Autowire]
    private ProjectTaskFieldFilterService $projectTaskFieldFilterService;

    #[Autowire]
    private TaskService $taskService;

    #[Autowire]
    private TaskCommentService $taskCommentService;

    private const string HOSTILE_DISPLAY_NAME = "<svg/onload=alert(1)><?php echo 1;?>' OR 1=1;--";
    private const string HOSTILE_UPDATED_DISPLAY_NAME = '<script>alert(1)</script>" onmouseover="x';
    private const string HOSTILE_SHORT_TEXT = '<script>x</script><?php echo 1;?>\' OR 1=1;--';
    private const string HOSTILE_MARKDOWN = "<script>window.__x=1</script>\r\n"
        . "<img src=x onerror=alert(1)>\r\n"
        . "[bad](javascript:alert(1)) [data](data:text/html,alert(1)) [vb](vbscript:msgbox(1))\r\n"
        . "<?php echo 1; ?>\r\n"
        . "' OR 1=1;--";
    private const string HOSTILE_TAG = "<script>window.__x=1</script><?php echo 1;?>' or 1=1;--[bad](javascript:alert(1))";

    protected function setUp(): void
    {
        parent::setUp();
        ImageTestUtils::cleanImageDirs();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        ImageTestUtils::cleanImageDirs();
    }

    public function testUsersAuthProfileAndSecretsStayInert(): void
    {
        $token = bin2hex(random_bytes(4));
        $loginName = '<script>alert(1)</script><?php echo 1;?>\' OR 1=1;--[bad](javascript:alert(1))' . $token;
        $displayName = self::HOSTILE_DISPLAY_NAME;
        $password = 'Sec-pass-' . $token;
        self::assertLessThanOrEqual(69, mb_strlen($displayName));
        self::assertLessThanOrEqual(69, mb_strlen(self::HOSTILE_UPDATED_DISPLAY_NAME));
        self::assertLessThanOrEqual(100, mb_strlen($loginName));

        $register = $this->simulateApiRequest(HttpMethod::POST, '/register', [
            'loginName' => $loginName,
            'displayName' => $displayName,
            'password' => $password,
            'passwordRepeat' => $password,
        ]);
        self::assertSame(HttpStatus::CREATED, $register->getStatus());
        self::assertSame(['created' => true], $this->decode($register));
        self::assertStringNotContainsString($password, (string)$register->getContent());

        $user = $this->userService->findOneByLoginName($loginName);
        self::assertNotNull($user);
        $userId = IdTestUtils::requireId($user->getId());
        self::assertSame($loginName, $user->getLoginName());
        self::assertSame($displayName, $user->getDisplayName());
        self::assertNotSame($password, $user->getPassword());
        self::assertTrue(password_verify($password, $user->getPassword()));
        self::assertSame('light', $user->getTheme());

        // API-key generation and moderation endpoints require WIZARD/MOD; ADMIN covers both.
        $user->setAccessLevel(AccessLevel::ADMIN);
        $this->userService->update($user);

        $login = $this->simulateApiRequest(HttpMethod::POST, '/login', [
            'loginName' => $loginName,
            'password' => $password,
        ]);
        self::assertSame(HttpStatus::OK, $login->getStatus());
        self::assertSame(HttpContentType::JSON->value, $login->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        $loginBody = $this->decode($login);
        self::assertSame($userId, $loginBody['user']['id']);
        self::assertSame($displayName, $loginBody['user']['displayName']);
        self::assertSame(AccessLevel::ADMIN->value, $loginBody['user']['accessLevel']);
        self::assertSame('light', $loginBody['theme']);
        self::assertStringNotContainsString($password, (string)$login->getContent());
        self::assertArrayNotHasKey('password', $loginBody['user']);

        $settings = $this->simulateApiRequest(HttpMethod::POST, '/settings', [
            'displayName' => '  ' . self::HOSTILE_UPDATED_DISPLAY_NAME . '  ',
        ]);
        self::assertSame(HttpStatus::OK, $settings->getStatus());
        $settingsBody = $this->decode($settings);
        self::assertSame(self::HOSTILE_UPDATED_DISPLAY_NAME, $settingsBody['user']['displayName']);
        $storedUser = $this->userService->findOneById($userId);
        self::assertNotNull($storedUser);
        self::assertSame(self::HOSTILE_UPDATED_DISPLAY_NAME, $storedUser->getDisplayName());
        self::assertSame(self::HOSTILE_UPDATED_DISPLAY_NAME, $this->sessionService->getUserData()?->displayName);
        $displayEntries = $this->auditLogQueryService->getRecentEntriesForUser($userId, 20)
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === AuditActionType::USER_DISPLAY_NAME_CHANGED->value,
            )
            |> array_values(...);
        self::assertCount(1, $displayEntries);
        self::assertSame(
            sprintf(
                'target_user_id=%d;display_name=%s->%s',
                $userId,
                $displayName,
                self::HOSTILE_UPDATED_DISPLAY_NAME,
            ),
            $displayEntries[0]['context'],
        );

        $invalidTheme = $this->simulateApiRequest(HttpMethod::PATCH, '/api/profile/theme', [
            'theme' => '<script>alert(1)</script>',
        ]);
        self::assertSame(HttpStatus::BAD_REQUEST, $invalidTheme->getStatus());
        self::assertNull($invalidTheme->getContent());
        $theme = $this->simulateApiRequest(HttpMethod::PATCH, '/api/profile/theme', ['theme' => 'dark']);
        self::assertSame(HttpStatus::OK, $theme->getStatus());
        self::assertSame(['theme' => 'dark'], $this->decode($theme));
        self::assertSame('dark', $this->userService->findOneById($userId)?->getTheme());

        $this->sessionService->setWebAuthnReauthConfirmation($userId);
        $keyResponse = $this->simulateApiRequest(HttpMethod::POST, '/api/profile/api-key', []);
        self::assertSame(HttpStatus::CREATED, $keyResponse->getStatus());
        $apiKey = $this->decode($keyResponse)['apiKey'];
        self::assertIsString($apiKey);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $apiKey);
        $keyEntity = $this->apiKeyService->findForUser($userId);
        self::assertNotNull($keyEntity);
        self::assertSame(hash('sha256', $apiKey), $keyEntity->getKeyHash());
        self::assertNotSame($apiKey, $keyEntity->getKeyHash());
        $apiKeyColumns = $this->pdo->query('PRAGMA table_info(api_key)')->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(
            ['id', 'user_id', 'key_hash', 'created', 'last_used_at', 'expires_at'],
            array_column($apiKeyColumns, 'name'),
            'the api_key table must store only the key hash and metadata, never plaintext keys.',
        );

        $profile = $this->simulateApiRequest(HttpMethod::GET, '/api/profile');
        self::assertSame(HttpStatus::OK, $profile->getStatus());
        self::assertTrue($this->decode($profile)['hasApiKey']);
        $publicProfile = $this->simulateApiRequest(HttpMethod::GET, '/api/user/profile', ['id' => (string)$userId]);
        self::assertSame(HttpStatus::OK, $publicProfile->getStatus());
        $publicBody = $this->decode($publicProfile);
        self::assertSame(self::HOSTILE_UPDATED_DISPLAY_NAME, $publicBody['user']['displayName']);
        $session = $this->simulateApiRequest(HttpMethod::GET, '/api/session');
        self::assertSame(HttpStatus::OK, $session->getStatus());
        $users = $this->simulateApiRequest(HttpMethod::GET, '/api/users', ['q' => self::HOSTILE_UPDATED_DISPLAY_NAME]);
        self::assertSame(HttpStatus::OK, $users->getStatus());
        $usersBody = $this->decode($users);
        $matchingUser = $usersBody['users']
            |> array_filter(?, static fn(array $entry): bool => $entry['id'] === $userId)
            |> array_values(...);
        self::assertCount(1, $matchingUser);
        self::assertSame($loginName, $matchingUser[0]['loginName']);
        self::assertSame(self::HOSTILE_UPDATED_DISPLAY_NAME, $matchingUser[0]['displayName']);
        $auditResponse = $this->simulateApiRequest(HttpMethod::GET, '/api/audit-log', ['q' => $loginName]);
        self::assertSame(HttpStatus::OK, $auditResponse->getStatus());

        foreach ([$register, $login, $settings, $theme, $profile, $publicProfile, $session, $users, $auditResponse] as $response) {
            $content = (string)$response->getContent();
            self::assertStringNotContainsString($password, $content);
            self::assertStringNotContainsString($apiKey, $content);
        }
        self::assertStringContainsString($apiKey, (string)$keyResponse->getContent());

        $auditEntries = $this->auditLogQueryService->getEntries(1, $loginName)['entries'];
        $auditJson = json_encode($auditEntries, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($password, $auditJson);
        self::assertStringNotContainsString($apiKey, $auditJson);
        foreach ([TestLogFiles::getInfoLogFilePath(), TestLogFiles::getErrorLogFilePath()] as $logPath) {
            $log = is_file($logPath) ? (string)file_get_contents($logPath) : '';
            self::assertStringNotContainsString($password, $log);
            self::assertStringNotContainsString($apiKey, $log);
        }

        // Public profile and moderation-action payloads keep hostile audit contexts literal.
        $targetLogin = 'target-login-' . $token;
        $targetDisplay = '<img src=x onerror=alert(1)>Target';
        $target = $this->createUserFixture($targetLogin, $targetDisplay, AccessLevel::NOVICE);
        $targetId = IdTestUtils::requireId($target->getId());
        $hostileContext = "image_id=1;tag=<script>alert(1)</script>\r\n<?php echo 1;?>";
        $this->auditLogService->record($targetId, AuditActionType::TAG_ADDED, $hostileContext);

        $targetProfile = $this->simulateApiRequest(HttpMethod::GET, '/api/user/profile', ['id' => (string)$targetId]);
        self::assertSame(HttpStatus::OK, $targetProfile->getStatus());
        $targetBody = $this->decode($targetProfile);
        self::assertSame($targetDisplay, $targetBody['user']['displayName']);
        self::assertSame([$hostileContext], array_column($targetBody['modActions'], 'context'));
        $auditTarget = $this->simulateApiRequest(HttpMethod::GET, '/api/audit-log', ['q' => $targetLogin]);
        self::assertSame(HttpStatus::OK, $auditTarget->getStatus());
        $targetEntries = $this->decode($auditTarget)['entries']
            |> array_filter(?, static fn(array $entry): bool => $entry['user']['id'] === $targetId)
            |> array_values(...);
        self::assertCount(1, $targetEntries);
        self::assertSame($targetLogin, $targetEntries[0]['user']['loginName']);
        self::assertSame($targetDisplay, $targetEntries[0]['user']['displayName']);
        self::assertSame($hostileContext, $targetEntries[0]['context']);

        // User management update stores hostile login/display text literally.
        $newLogin = '<svg/onload=alert(1)>\' OR 1=1;--' . $token;
        $newDisplay = '<script>alert(1)</script>" updated "';
        self::assertLessThanOrEqual(69, mb_strlen($newDisplay));
        $actorId = IdTestUtils::requireId($this->sessionService->getUserData()?->id);
        $this->sessionService->setWebAuthnReauthConfirmation($actorId);
        $userUpdate = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/users/update'),
            method: HttpMethod::POST,
            getParams: ['id' => (string)$targetId],
            postParams: [
                'loginName' => $newLogin,
                'displayName' => $newDisplay,
                'accessLevel' => AccessLevel::NOVICE->value,
            ],
        ));
        self::assertSame(HttpStatus::OK, $userUpdate->getStatus());
        self::assertSame([
            'user' => [
                'id' => $targetId,
                'loginName' => $newLogin,
                'displayName' => $newDisplay,
                'accessLevel' => AccessLevel::NOVICE->value,
            ],
        ], $this->decode($userUpdate));
        $updatedTarget = $this->userService->findOneById($targetId);
        self::assertNotNull($updatedTarget);
        self::assertSame($newLogin, $updatedTarget->getLoginName());
        self::assertSame($newDisplay, $updatedTarget->getDisplayName());

        // Invalid UTF-8, overlong values, and wrong types are rejected with an empty 400.
        foreach ([
            ['/register', [
                'loginName' => "\xFF",
                'displayName' => 'Valid',
                'password' => $password,
                'passwordRepeat' => $password,
            ]],
            ['/register', [
                'loginName' => 'overlong-' . str_repeat('x', 250),
                'displayName' => 'Valid',
                'password' => $password,
                'passwordRepeat' => $password,
            ]],
            ['/register', [
                'loginName' => 'valid-login',
                'displayName' => ['not-a-string'],
                'password' => $password,
                'passwordRepeat' => $password,
            ]],
            ['/settings', ['displayName' => "\xFF"]],
            ['/settings', ['displayName' => str_repeat('x', 70)]],
            ['/settings', ['displayName' => ['nested']]],
        ] as [$path, $params]) {
            $invalid = $this->simulateApiRequest(HttpMethod::POST, $path, $params);
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), $path);
            self::assertNull($invalid->getContent(), $path);
        }
        foreach ([
            ['displayName' => "\xFF", 'accessLevel' => AccessLevel::NOVICE->value],
            ['displayName' => 'Valid', 'accessLevel' => AccessLevel::NOVICE->value, 'loginName' => "\xFF"],
            ['displayName' => str_repeat('x', 70), 'accessLevel' => AccessLevel::NOVICE->value],
            ['displayName' => 'Valid', 'accessLevel' => AccessLevel::NOVICE->value, 'loginName' => str_repeat('x', 256)],
            ['displayName' => ['nested'], 'accessLevel' => AccessLevel::NOVICE->value],
        ] as $params) {
            $invalid = $this->simulateRequest(new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/api/users/update'),
                method: HttpMethod::POST,
                getParams: ['id' => (string)$targetId],
                postParams: $params,
            ));
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus());
            self::assertNull($invalid->getContent());
        }
    }

    public function testTrimNormalizedUserFieldsAreNormalizedConsistently(): void
    {
        $token = bin2hex(random_bytes(4));
        $loginName = 'trim-login-' . $token;
        $displayName = 'Trim Display ' . $token;
        $password = 'Sec-pass-' . $token;

        $register = $this->simulateApiRequest(HttpMethod::POST, '/register', [
            'loginName' => '  ' . $loginName . '  ',
            'displayName' => '  ' . $displayName . '  ',
            'password' => $password,
            'passwordRepeat' => $password,
        ]);
        self::assertSame(HttpStatus::CREATED, $register->getStatus());
        $user = $this->userService->findOneByLoginName($loginName);
        self::assertNotNull($user);
        self::assertSame($loginName, $user->getLoginName());
        self::assertSame($displayName, $user->getDisplayName());

        $login = $this->simulateApiRequest(HttpMethod::POST, '/login', [
            'loginName' => '  ' . $loginName . '  ',
            'password' => $password,
        ]);
        self::assertSame(HttpStatus::OK, $login->getStatus());
        self::assertSame($displayName, $this->decode($login)['user']['displayName']);

        $settings = $this->simulateApiRequest(HttpMethod::POST, '/settings', [
            'displayName' => '  ' . $displayName . ' Updated  ',
        ]);
        self::assertSame(HttpStatus::OK, $settings->getStatus());
        self::assertSame($displayName . ' Updated', $this->decode($settings)['user']['displayName']);
        self::assertSame($displayName . ' Updated', $this->userService->findOneById($user->getId())?->getDisplayName());

        $modLogin = 'trim-mod-' . $token;
        $this->loginUserWithAccessLevel($modLogin, 'Trim Mod', AccessLevel::MOD);
        $targetLogin = 'trim-target-' . $token;
        $target = $this->createUserFixture($targetLogin, 'Trim Target', AccessLevel::NOVICE);
        $updatedLogin = 'trim-target-updated-' . $token;
        $actorId = IdTestUtils::requireId($this->sessionService->getUserData()?->id);
        $this->sessionService->setWebAuthnReauthConfirmation($actorId);
        $response = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/users/update'),
            method: HttpMethod::POST,
            getParams: ['id' => (string)$target->getId()],
            postParams: [
                'loginName' => '  ' . $updatedLogin . '  ',
                'displayName' => '  Trim Target Updated  ',
                'accessLevel' => AccessLevel::NOVICE->value,
            ],
        ));
        self::assertSame(HttpStatus::OK, $response->getStatus());
        self::assertSame([
            'user' => [
                'id' => $target->getId(),
                'loginName' => $updatedLogin,
                'displayName' => 'Trim Target Updated',
                'accessLevel' => AccessLevel::NOVICE->value,
            ],
        ], $this->decode($response));
        $savedTarget = $this->userService->findOneById($target->getId());
        self::assertNotNull($savedTarget);
        self::assertSame($updatedLogin, $savedTarget->getLoginName());
        self::assertSame('Trim Target Updated', $savedTarget->getDisplayName());
    }

    public function testProjectsTasksCommentsAndFieldValuesPersistHostileText(): void
    {
        $token = bin2hex(random_bytes(4));
        $ownerLogin = 'text-owner-' . $token;
        $ownerDisplay = '<img src=x onerror=alert(1)>Owner';
        $this->loginUser($ownerLogin, $ownerDisplay);
        $ownerId = IdTestUtils::requireId($this->userService->findOneByLoginName($ownerLogin)?->getId());
        self::assertSame($ownerId, $this->sessionService->getUserData()?->id);

        $projectName = self::HOSTILE_SHORT_TEXT;
        $projectSlug = 'text-safety-' . $token;
        $taskShort = 'T' . strtoupper(substr($token, 0, 6));
        $createdResponse = $this->simulateApiRequest(HttpMethod::POST, '/api/projects', [
            'name' => '  ' . $projectName . '  ',
            'slug' => $projectSlug,
            'taskShort' => $taskShort,
        ]);
        self::assertSame(HttpStatus::CREATED, $createdResponse->getStatus());
        $created = $this->decode($createdResponse);
        $projectId = $created['project']['id'];
        self::assertSame($projectName, $created['project']['name']);
        self::assertSame($projectSlug, $created['project']['slug']);
        self::assertSame($taskShort, $created['project']['taskShort']);
        self::assertSame($ownerDisplay, $created['project']['owner']['displayName']);
        self::assertIsInt($created['project']['owner']['id']);

        $memberLogin = 'text-member-' . $token;
        $memberDisplay = '<script>alert(1)</script>Member';
        $member = $this->createUserFixture($memberLogin, $memberDisplay, AccessLevel::NOVICE);
        $memberId = IdTestUtils::requireId($member->getId());
        $memberResponse = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/members',
            ['userId' => $memberId],
        );
        self::assertSame(HttpStatus::OK, $memberResponse->getStatus());
        $memberDetail = $this->decode($memberResponse);
        self::assertSame(
            ['id' => $memberId, 'displayName' => $memberDisplay],
            $memberDetail['project']['members'][0],
        );
        self::assertSame($ownerDisplay, $memberDetail['project']['owner']['displayName']);

        $stateName = '<script>alert(1)</script>" state';
        $stateResponse = $this->simulateApiRequest(
            HttpMethod::POST,
            '/api/projects/' . $projectId . '/states',
            ['name' => $stateName],
        );
        self::assertSame(HttpStatus::OK, $stateResponse->getStatus());
        $stateBody = $this->decode($stateResponse);
        $createdState = $stateBody['states']
            |> array_filter(?, static fn(array $state): bool => $state['name'] === $stateName)
            |> array_values(...);
        self::assertCount(1, $createdState);
        $stateId = $createdState[0]['id'];

        $textFieldName = '<script>alert(1)</script><?php echo 1;?>';
        $numberFieldName = 'Number "field"';
        $dateFieldName = 'Date field';
        $selectFieldName = '<svg/onload=alert(1)>Select';
        $checkboxFieldName = 'Checkbox field';
        $optionOne = '<img src=x onerror=alert(1)><?php echo 1;?>';
        $optionTwo = '<script>alert(1)</script>"\' OR 1=1;--';
        self::assertLessThanOrEqual(100, mb_strlen($textFieldName));
        self::assertLessThanOrEqual(100, mb_strlen($selectFieldName));
        self::assertLessThanOrEqual(100, mb_strlen($optionOne));
        self::assertLessThanOrEqual(100, mb_strlen($optionTwo));

        $fields = [];
        foreach ([
            [$textFieldName, 'text', null],
            [$numberFieldName, 'number', null],
            [$dateFieldName, 'date', null],
            [$selectFieldName, 'select', [$optionOne, $optionTwo]],
            [$checkboxFieldName, 'checkbox', null],
        ] as [$name, $fieldType, $options]) {
            $body = ['name' => $name, 'fieldType' => $fieldType];
            if ($options !== null) {
                $body['options'] = $options;
            }
            $fieldResponse = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/' . $projectId . '/fields',
                $body,
            );
            self::assertSame(HttpStatus::OK, $fieldResponse->getStatus(), $name);
            $field = $this->decode($fieldResponse)['fields']
                |> array_filter(?, static fn(array $item): bool => $item['name'] === $name)
                |> array_values(...);
            self::assertCount(1, $field);
            $fields[$fieldType] = $field[0];
        }
        self::assertSame([$optionOne, $optionTwo], $fields['select']['options']);
        self::assertSame($textFieldName, $fields['text']['name']);
        $storedFields = $this->projectTaskFieldEntityService->findForProject($projectId);
        $selectedFields = $storedFields
            |> array_filter(
                ?,
                static fn($field): bool => $field->getFieldType() === ProjectFieldType::SELECT,
            )
            |> array_values(...);
        $storedSelect = $selectedFields[0] ?? null;
        self::assertNotNull($storedSelect);
        self::assertSame(json_encode([$optionOne, $optionTwo], JSON_THROW_ON_ERROR), $storedSelect->getOptions());

        $title = '<script>window.__x=1</script><?php echo 1;?>' . "\r\n" . '<img src=x onerror=alert(1)>';
        $fieldText = "<script>window.__x=1</script>\r\n<?php echo 1;?>' OR 1=1;--";
        $createResponse = $this->simulateApiRequest(HttpMethod::POST, '/api/projects/tasks', [
            'title' => $title,
            'description' => self::HOSTILE_MARKDOWN,
            'priority' => 6,
            'projectIds' => [$projectId],
            'initialStates' => [$projectId => $stateId],
            'fieldValues' => [
                $fields['text']['id'] => $fieldText,
                $fields['number']['id'] => 42,
                $fields['date']['id'] => '2026-12-31',
                $fields['select']['id'] => $optionOne,
                $fields['checkbox']['id'] => true,
            ],
        ]);
        self::assertSame(HttpStatus::CREATED, $createResponse->getStatus());
        $task = $this->decode($createResponse);
        $taskId = $task['id'];
        self::assertSame($title, $task['title']);
        self::assertSame(self::HOSTILE_MARKDOWN, $task['description']);
        self::assertSame($fieldText, $task['fieldValues'][$fields['text']['id']]);
        self::assertSame('42', $task['fieldValues'][$fields['number']['id']]);
        self::assertSame('2026-12-31', $task['fieldValues'][$fields['date']['id']]);
        self::assertSame($optionOne, $task['fieldValues'][$fields['select']['id']]);
        self::assertSame('1', $task['fieldValues'][$fields['checkbox']['id']]);
        self::assertSame($projectName, $task['projects'][0]['projectName']);
        self::assertSame($stateName, $task['projects'][0]['stateName']);
        self::assertIsInt($task['projects'][0]['projectId']);
        self::assertIsInt($task['projects'][0]['stateId']);
        $availableText = $this->findField($task['availableFields'], $fields['text']['id']);
        self::assertSame($textFieldName, $availableText['name']);
        $availableSelect = $this->findField($task['availableFields'], $fields['select']['id']);
        self::assertSame([$optionOne, $optionTwo], $availableSelect['options']);
        $taskDetailResponse = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/' . $taskId);
        self::assertSame(HttpStatus::OK, $taskDetailResponse->getStatus());
        $reloadedTask = $this->decode($taskDetailResponse);
        self::assertSame($title, $reloadedTask['title']);
        self::assertSame(self::HOSTILE_MARKDOWN, $reloadedTask['description']);
        self::assertSame($fieldText, $reloadedTask['fieldValues'][$fields['text']['id']]);

        $updatedTitle = '<svg/onload=alert(1)>Updated<?php echo 1;?>';
        $updatedBody = self::HOSTILE_MARKDOWN . "\r\nUpdated";
        $updatedTask = $this->simulateApiRequest(HttpMethod::PATCH, '/api/projects/tasks/' . $taskId, [
            'revision' => 1,
            'title' => $updatedTitle,
            'description' => $updatedBody,
        ]);
        self::assertSame(HttpStatus::OK, $updatedTask->getStatus());
        self::assertSame($updatedTitle, $this->decode($updatedTask)['title']);
        self::assertSame($updatedBody, $this->decode($updatedTask)['description']);

        $commentsPath = '/api/projects/tasks/' . $taskId . '/comments';
        $decisionLabel = '<script>alert(1)</script>Option';
        $decisionText = '<img src=x onerror=alert(1)><?php echo 1;?>';
        $decisionComment = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, [
            'body' => self::HOSTILE_MARKDOWN,
            'decision' => [
                'type' => 'options',
                'options' => [
                    ['label' => $decisionLabel, 'text' => $decisionText],
                    ['label' => 'Second', 'text' => 'Second text'],
                ],
            ],
        ]);
        self::assertSame(HttpStatus::CREATED, $decisionComment->getStatus());
        $createdDecision = $this->decode($decisionComment);
        self::assertSame(self::HOSTILE_MARKDOWN, $createdDecision['body']);
        self::assertSame($decisionLabel, $createdDecision['decision']['options'][0]['label']);
        self::assertSame($decisionText, $createdDecision['decision']['options'][0]['text']);
        self::assertSame($ownerDisplay, $createdDecision['authorDisplayName']);

        $updatedComment = $this->simulateApiRequest(
            HttpMethod::PATCH,
            $commentsPath . '/' . $createdDecision['id'],
            ['body' => self::HOSTILE_MARKDOWN . "\r\nUpdated comment"],
        );
        self::assertSame(HttpStatus::OK, $updatedComment->getStatus());
        self::assertSame(
            self::HOSTILE_MARKDOWN . "\r\nUpdated comment",
            $this->decode($updatedComment)['body'],
        );

        $simpleDecision = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, [
            'body' => 'Simple decision',
            'decision' => ['type' => 'simple'],
        ]);
        self::assertSame(HttpStatus::CREATED, $simpleDecision->getStatus());
        $simpleCommentId = $this->decode($simpleDecision)['id'];
        $customText = '<script>alert(1)</script><?php echo 1;?>\' OR 1=1;--';
        self::assertLessThanOrEqual(128, mb_strlen($customText));
        $resolved = $this->simulateApiRequest(
            HttpMethod::POST,
            $commentsPath . '/' . $simpleCommentId . '/decision',
            ['customText' => $customText],
        );
        self::assertSame(HttpStatus::OK, $resolved->getStatus());
        $resolvedBody = $this->decode($resolved);
        self::assertCount(3, $resolvedBody['decision']['options']);
        self::assertSame('Custom decision', $resolvedBody['decision']['options'][2]['label']);
        self::assertSame($customText, $resolvedBody['decision']['options'][2]['text']);
        self::assertSame($ownerDisplay, $resolvedBody['decision']['decidedByDisplayName']);

        $listedComments = $this->decode($this->simulateApiRequest(HttpMethod::GET, $commentsPath));
        self::assertSame(
            [$createdDecision['id'], $simpleCommentId],
            array_column($listedComments['comments'], 'id'),
        );
        self::assertSame($customText, $listedComments['comments'][1]['decision']['options'][2]['text']);

        // Invalid UTF-8, overlong values, and wrong types return empty 400 responses.
        $invalidTaskRequests = [
            ['title' => "\xFF"],
            ['title' => str_repeat('x', 256)],
            ['title' => ['nested']],
            ['description' => "\xFF"],
            ['description' => str_repeat('x', 10001)],
            ['description' => ['nested']],
            ['fieldValues' => [$fields['text']['id'] => "\xFF"]],
            ['fieldValues' => [$fields['text']['id'] => str_repeat('x', 1001)]],
            ['fieldValues' => [$fields['text']['id'] => ['nested']]],
            ['fieldValues' => [$fields['number']['id'] => "' OR 1=1;--"]],
            ['fieldValues' => [$fields['date']['id'] => "' OR 1=1;--"]],
            ['fieldValues' => [$fields['date']['id'] => '2026-02-30']],
            ['fieldValues' => [$fields['select']['id'] => 'not-an-option']],
            ['fieldValues' => [$fields['checkbox']['id'] => "' OR 1=1;--"]],
            ['fieldValues' => 'not-a-map'],
        ];
        foreach ($invalidTaskRequests as $overrides) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/tasks',
                [
                    'title' => 'Valid title',
                    'description' => '',
                    'priority' => 5,
                    'projectIds' => [$projectId],
                    ...$overrides,
                ],
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($overrides));
            self::assertNull($invalid->getContent(), self::describe($overrides));
        }
        foreach ([
            ['title' => "\xFF"],
            ['title' => str_repeat('x', 256)],
            ['description' => "\xFF"],
            ['description' => str_repeat('x', 10001)],
            ['fieldValues' => [$fields['text']['id'] => "\xFF"]],
            ['fieldValues' => [$fields['text']['id'] => str_repeat('x', 1001)]],
        ] as $overrides) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/projects/tasks/' . $taskId,
                ['revision' => 2, ...$overrides],
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($overrides));
            self::assertNull($invalid->getContent(), self::describe($overrides));
        }
        foreach ([
            ['body' => "\xFF"],
            ['body' => ['nested']],
            ['body' => str_repeat('x', TaskCommentService::MAX_BODY_LENGTH + 1)],
            ['body' => 'Valid', 'decision' => [
                'type' => 'options',
                'options' => [['label' => "\xFF", 'text' => 'Text']],
            ]],
            ['body' => 'Valid', 'decision' => [
                'type' => 'options',
                'options' => [['label' => 'Label', 'text' => "\xFF"]],
            ]],
            ['body' => 'Valid', 'decision' => [
                'type' => 'options',
                'options' => [['label' => ['nested'], 'text' => 'Text']],
            ]],
        ] as $payload) {
            $invalid = $this->simulateApiRequest(HttpMethod::POST, $commentsPath, $payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
        foreach ([
            ['customText' => "\xFF"],
            ['customText' => str_repeat('x', 129)],
            ['customText' => ['nested']],
        ] as $payload) {
            $unresolved = $this->decode($this->simulateApiRequest(HttpMethod::POST, $commentsPath, [
                'body' => 'Unresolved decision',
                'decision' => ['type' => 'simple'],
            ]));
            $invalid = $this->simulateApiRequest(
                HttpMethod::POST,
                $commentsPath . '/' . $unresolved['id'] . '/decision',
                $payload,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
        foreach ([
            ['name' => $textFieldName . ' 2', 'fieldType' => 'select', 'options' => ["\xFF"]],
            ['name' => $textFieldName . ' 3', 'fieldType' => 'select', 'options' => [str_repeat('x', 101)]],
            ['name' => "\xFF", 'fieldType' => 'text'],
            ['name' => ['nested'], 'fieldType' => 'text'],
        ] as $payload) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/' . $projectId . '/fields',
                $payload,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
        foreach ([
            ['name' => "\xFF", 'fieldType' => 'text'],
            ['name' => str_repeat('x', ProjectService::FIELD_NAME_MAX_LENGTH + 1), 'fieldType' => 'text'],
            ['name' => ['nested'], 'fieldType' => 'text'],
            ['name' => 'Valid select', 'fieldType' => 'select', 'options' => ["\xFF"]],
            [
                'name' => 'Valid select 2',
                'fieldType' => 'select',
                'options' => [str_repeat('x', ProjectFieldValueRules::FIELD_OPTION_MAX_LENGTH + 1)],
            ],
        ] as $payload) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/projects/' . $projectId . '/fields/' . $fields['text']['id'],
                $payload,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
        foreach ([
            ['name' => "\xFF"],
            ['name' => str_repeat('x', ProjectService::STATE_NAME_MAX_LENGTH + 1)],
            ['name' => ['nested']],
        ] as $payload) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::POST,
                '/api/projects/' . $projectId . '/states',
                $payload,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
        foreach ([
            ['name' => "\xFF"],
            ['name' => str_repeat('x', ProjectService::NAME_MAX_LENGTH + 1)],
            ['name' => ['nested']],
        ] as $payload) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::PATCH,
                '/api/projects/' . $projectId,
                $payload,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
        foreach ([
            ['body' => "\xFF"],
            ['body' => ['nested']],
            ['body' => str_repeat('x', TaskCommentService::MAX_BODY_LENGTH + 1)],
            ['body' => 'Valid', 'decision' => ['type' => 'simple']],
        ] as $payload) {
            $invalid = $this->simulateApiRequest(
                HttpMethod::PATCH,
                $commentsPath . '/' . $createdDecision['id'],
                $payload,
            );
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
        foreach ([
            ['name' => "\xFF", 'slug' => 'valid-slug', 'taskShort' => 'VS'],
            ['name' => 'Valid', 'slug' => 'bad slug', 'taskShort' => 'VS'],
            ['name' => 'Valid', 'slug' => 'valid-slug', 'taskShort' => '1'],
            ['name' => str_repeat('x', 101), 'slug' => 'valid-slug', 'taskShort' => 'VS'],
            ['name' => 'Valid', 'slug' => "'; DROP TABLE project;--", 'taskShort' => 'VS'],
            ['name' => 'Valid', 'slug' => 'valid-slug', 'taskShort' => '<script>'],
        ] as $payload) {
            $invalid = $this->simulateApiRequest(HttpMethod::POST, '/api/projects', $payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
    }

    public function testDirectServiceValidatorsRejectInvalidUtf8AndOverlongNestedText(): void
    {
        $token = bin2hex(random_bytes(4));
        $ownerLogin = 'direct-owner-' . $token;
        $this->loginUser($ownerLogin, 'Direct Owner');
        $ownerId = IdTestUtils::requireId($this->userService->findOneByLoginName($ownerLogin)?->getId());

        $project = $this->createProjectFixture($ownerId, 'DIR', nextTaskNumber: 2, name: 'Direct Project');
        $projectId = IdTestUtils::requireId($project['project']->getId());
        $textField = $this->createTaskFieldFixture($projectId, 'Text', ProjectFieldType::TEXT);
        $textFieldId = IdTestUtils::requireId($textField->getId());
        $task = $this->createTaskFixture('Direct task', 5);
        $taskId = IdTestUtils::requireId($task->getId());
        $this->addTaskToProjectFixture(
            $projectId,
            $taskId,
            $project['states']['TODO']->getId(),
            'DIR-1',
        );

        foreach ([
            fn() => $this->taskService->createTask($ownerId, "\xFF", '', 5, [$projectId]),
            fn() => $this->taskService->createTask($ownerId, 'Title', "\xFF", 5, [$projectId]),
            fn() => $this->taskService->createTask(
                $ownerId,
                'Title',
                '',
                5,
                [$projectId],
                fieldValues: [$textFieldId => "\xFF"],
            ),
            fn() => $this->taskService->createTask(
                $ownerId,
                'Title',
                '',
                5,
                [$projectId],
                fieldValues: [$textFieldId => str_repeat('x', 1001)],
            ),
        ] as $call) {
            try {
                $call();
                self::fail('Expected a validation exception.');
            } catch (ProjectTaskValidationException) {
            }
        }

        try {
            $this->projectService->createProject($ownerId, "\xFF", 'valid-slug', 'VS');
            self::fail('Expected a bad request for an invalid UTF-8 project name.');
        } catch (BadRequestException) {
        }
        foreach ([["\xFF"], [str_repeat('x', 101)]] as $options) {
            try {
                $this->projectService->createField(
                    $ownerId,
                    $projectId,
                    'Select ' . bin2hex(random_bytes(2)),
                    ProjectFieldType::SELECT,
                    $options,
                    false,
                );
                self::fail('Expected a bad request for invalid select options.');
            } catch (BadRequestException) {
            }
        }
        foreach ([
            fn() => $this->projectTaskFieldFilterService->normalize($projectId, [$textFieldId => "\xFF"]),
            fn() => $this->projectTaskFieldFilterService->normalize($projectId, [$textFieldId => str_repeat('x', 1001)]),
        ] as $call) {
            try {
                $call();
                self::fail('Expected a bad request for an invalid text filter.');
            } catch (BadRequestException) {
            }
        }

        foreach ([
            fn() => $this->taskCommentService->createComment($ownerId, $taskId, "\xFF"),
            fn() => $this->taskCommentService->createComment(
                $ownerId,
                $taskId,
                'Valid body',
                ['type' => 'options', 'options' => [['label' => "\xFF", 'text' => 'Text']]],
            ),
            fn() => $this->taskCommentService->createComment(
                $ownerId,
                $taskId,
                'Valid body',
                ['type' => 'options', 'options' => [['label' => 'Label', 'text' => "\xFF"]]],
            ),
        ] as $call) {
            try {
                $call();
                self::fail('Expected a validation exception.');
            } catch (ProjectTaskValidationException) {
            }
        }

        $comment = $this->taskCommentService->createComment(
            $ownerId,
            $taskId,
            'Direct decision',
            ['type' => 'simple'],
        );
        self::assertNotNull($comment);
        try {
            $this->taskCommentService->resolveDecision(
                $ownerId,
                $taskId,
                $comment['id'],
                null,
                "\xFF",
            );
            self::fail('Expected a validation exception for invalid UTF-8 custom decision text.');
        } catch (ProjectTaskValidationException) {
        }
        $afterAttempt = $this->taskCommentService->listComments($ownerId, $taskId);
        self::assertNotNull($afterAttempt);
        self::assertSame('undecided', $afterAttempt[0]['decision']['status']);
    }

    public function testTagsSuggestionsAndAuditContextsPersistHostileText(): void
    {
        $token = bin2hex(random_bytes(4));
        $adminLogin = 'tag-safety-admin-' . $token;
        $adminDisplay = '<script>alert(1)</script>Admin';
        $this->loginUserWithAccessLevel($adminLogin, $adminDisplay, AccessLevel::ADMIN);
        $adminId = IdTestUtils::requireId($this->userService->findOneByLoginName($adminLogin)?->getId());

        $categoryName = '<svg/onload=alert(1)>"cat"<?php echo 1;?>';
        $categoryResponse = $this->simulateApiRequest(HttpMethod::POST, '/api/tag-categories', [
            'name' => '  ' . $categoryName . '  ',
        ]);
        self::assertSame(HttpStatus::CREATED, $categoryResponse->getStatus());
        self::assertSame(['category' => $categoryName], $this->decode($categoryResponse));

        $tagName = self::HOSTILE_TAG;
        self::assertLessThanOrEqual(TagInputLimits::MAX_TAG_LENGTH, mb_strlen($tagName));
        $tagResponse = $this->simulateApiRequest(HttpMethod::POST, '/api/tags', [
            'name' => '  ' . $tagName . '  ',
            'category' => $categoryName,
        ]);
        self::assertSame(HttpStatus::CREATED, $tagResponse->getStatus());
        self::assertSame(
            ['tag' => ['name' => $tagName, 'category' => $categoryName, 'usageCount' => 0]],
            $this->decode($tagResponse),
        );
        self::assertSame($tagName, $this->tagService->findTagByName($tagName)?->getName());
        $browse = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/tags', ['q' => $tagName]));
        $matchingTags = $browse['tags']
            |> array_filter(?, static fn(array $tag): bool => $tag['name'] === $tagName)
            |> array_values(...);
        self::assertCount(1, $matchingTags);
        self::assertSame($categoryName, $matchingTags[0]['category']);
        self::assertSame(
            [$tagName],
            $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/tags/suggest', ['q' => $tagName]))['tags'],
        );

        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $adminId,
            status: ImageStatus::ACCEPTED,
        );
        $imageId = IdTestUtils::requireId($image->getId());
        $addTags = $this->simulateApiRequest(HttpMethod::POST, '/api/image/tags', [
            'imageId' => $imageId,
            'tags' => $tagName,
        ]);
        self::assertSame(HttpStatus::OK, $addTags->getStatus());
        self::assertSame(
            ['applied' => [$tagName], 'unknown' => []],
            $this->decode($addTags),
        );
        self::assertSame([$tagName], $this->tagAssociationService->getTagsForImage($imageId));

        $suggestionName = '<svg/onload=alert(1)>suggest<?php echo 1;?>\' or 1=1;--';
        self::assertLessThanOrEqual(TagInputLimits::MAX_TAG_LENGTH, mb_strlen($suggestionName));
        $suggestions = $this->simulateApiRequest(HttpMethod::POST, '/api/tag-suggestions', [
            'imageId' => $imageId,
            'tags' => $suggestionName,
        ]);
        self::assertSame(HttpStatus::CREATED, $suggestions->getStatus());
        self::assertSame(['suggested' => [$suggestionName]], $this->decode($suggestions));
        $queue = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/tag-suggestions/queue'));
        $queued = $queue['suggestions']
            |> array_filter(?, static fn(array $item): bool => $item['tagName'] === $suggestionName)
            |> array_values(...);
        self::assertCount(1, $queued);
        self::assertSame($adminId, $queued[0]['suggestedBy']['id']);
        self::assertSame($adminDisplay, $queued[0]['suggestedBy']['displayName']);
        $suggestionId = $queued[0]['id'];

        $approve = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/tag-suggestions/approve'),
            method: HttpMethod::POST,
            getParams: ['id' => (string)$suggestionId],
        ));
        self::assertSame(HttpStatus::NO_CONTENT, $approve->getStatus());
        self::assertNull($approve->getContent());
        self::assertContains($suggestionName, $this->tagAssociationService->getTagsForImage($imageId));

        $entries = $this->auditLogQueryService->getRecentEntriesForUser($adminId, 100);
        $tagAdded = $entries
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === AuditActionType::TAG_ADDED->value
                    && $entry['context'] === "image_id=$imageId;tag=$tagName",
            )
            |> array_values(...);
        self::assertCount(1, $tagAdded);
        $approved = $entries
            |> array_filter(
                ?,
                static fn(array $entry): bool => $entry['actionType'] === AuditActionType::TAG_SUGGESTION_APPROVED->value
                    && str_contains($entry['context'], "tag=$suggestionName"),
            )
            |> array_values(...);
        self::assertCount(1, $approved);
        $auditBody = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/audit-log'));
        self::assertSame($adminDisplay, $auditBody['entries'][0]['user']['displayName']);
        $auditContexts = array_column($auditBody['entries'], 'context');
        self::assertContains("image_id=$imageId;tag=$tagName", $auditContexts);
        self::assertTrue(
            $auditContexts
                |> array_filter(?, static fn(string $context): bool => str_contains($context, "tag=$suggestionName"))
                |> count(...) > 0,
        );

        foreach ([
            ['name' => "comma,tag"],
            ['name' => "\xFF"],
            ['name' => str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)],
            ['name' => ['nested']],
        ] as $payload) {
            $invalid = $this->simulateApiRequest(HttpMethod::POST, '/api/tags', $payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
        foreach ([
            ['name' => "\xFF"],
            ['name' => str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)],
            ['name' => ['nested']],
        ] as $payload) {
            $invalid = $this->simulateApiRequest(HttpMethod::POST, '/api/tag-categories', $payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
        foreach ([
            ['imageId' => $imageId, 'tags' => "\xFF"],
            ['imageId' => $imageId, 'tags' => 'valid, ' . str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)],
            ['imageId' => $imageId, 'tags' => ['nested']],
        ] as $payload) {
            $invalid = $this->simulateApiRequest(HttpMethod::POST, '/api/image/tags', $payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
        foreach ([
            ['imageId' => $imageId, 'tags' => "\xFF"],
            ['imageId' => $imageId, 'tags' => 'valid, ' . str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)],
            ['imageId' => $imageId, 'tags' => ['nested']],
        ] as $payload) {
            $invalid = $this->simulateApiRequest(HttpMethod::POST, '/api/tag-suggestions', $payload);
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($payload));
            self::assertNull($invalid->getContent(), self::describe($payload));
        }
    }

    public function testQueryFiltersAreBoundLiterallyAndRejectInvalidInput(): void
    {
        $token = bin2hex(random_bytes(4));
        $adminLogin = 'filter-admin-' . $token;
        $this->loginUserWithAccessLevel($adminLogin, 'Filter Admin', AccessLevel::ADMIN);
        $adminId = IdTestUtils::requireId($this->userService->findOneByLoginName($adminLogin)?->getId());

        $projectFixture = $this->createProjectFixture($adminId, 'FLT', nextTaskNumber: 2, name: 'Filter Project');
        $projectId = IdTestUtils::requireId($projectFixture['project']->getId());
        $textField = $this->createTaskFieldFixture($projectId, 'Filter Text', ProjectFieldType::TEXT);
        $textFieldId = IdTestUtils::requireId($textField->getId());
        $taskFixture = $this->createTaskFixture('Decoy task', 5);
        $decoyTaskId = IdTestUtils::requireId($taskFixture->getId());
        $this->addTaskToProjectFixture(
            $projectId,
            $decoyTaskId,
            $projectFixture['states']['TODO']->getId(),
            'FLT-1',
        );
        $this->createTaskFixture('Another decoy', 5);
        $sqlPayload = "' or 1=1;--";
        $createdTask = $this->createTaskViaApi('Hostile ' . $sqlPayload, [$projectId], [
            'description' => 'Filter tests',
            'fieldValues' => [$textFieldId => 'Needle ' . self::HOSTILE_SHORT_TEXT],
        ]);
        $taskId = $createdTask['id'];
        $percentTask = $this->createTaskViaApi('Literal % task', [$projectId]);
        $percentTaskId = $percentTask['id'];

        $search = $this->searchTasks(['q' => $sqlPayload]);
        self::assertSame([$taskId], array_column($search['tasks'], 'id'));
        self::assertSame('Hostile ' . $sqlPayload, $search['tasks'][0]['title']);
        self::assertSame($projectId, $search['tasks'][0]['projects'][0]['projectId']);
        self::assertSame('FLT-2', $search['tasks'][0]['projects'][0]['projectIdValue']);
        self::assertSame('TODO', $search['tasks'][0]['projects'][0]['stateName']);
        self::assertSame([$percentTaskId], array_column($this->searchTasks(['q' => '%'])['tasks'], 'id'));
        $byField = $this->searchTasks([
            'projectId' => (string)$projectId,
            'fieldValues' => [$textFieldId => self::HOSTILE_SHORT_TEXT],
        ]);
        self::assertSame([$taskId], array_column($byField['tasks'], 'id'));
        self::assertSame(0, $this->searchTasks(['q' => self::HOSTILE_SHORT_TEXT])['total']);
        self::assertSame(
            [],
            $this->searchTasks(['state' => $sqlPayload])['tasks'],
        );
        self::assertSame(
            [],
            $this->searchTasks(['projectIdValue' => $sqlPayload])['tasks'],
        );
        $suggest = $this->simulateApiRequest(HttpMethod::GET, '/api/projects/tasks/suggest', [
            'q' => 'Hostile ' . $sqlPayload,
        ]);
        self::assertSame(HttpStatus::OK, $suggest->getStatus());
        $suggested = $this->decode($suggest);
        self::assertSame([$taskId], array_column($suggested['tasks'], 'id'));
        self::assertSame('Hostile ' . $sqlPayload, $suggested['tasks'][0]['title']);
        self::assertSame('Filter Project', $suggested['tasks'][0]['projects'][0]['projectName']);

        $board = $this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/' . $projectId . '/board',
            ['q' => $sqlPayload, 'fieldValues' => [$textFieldId => self::HOSTILE_SHORT_TEXT]],
        );
        self::assertSame(HttpStatus::OK, $board->getStatus());
        $boardBody = $this->decode($board);
        $boardTaskIds = [];
        foreach ($boardBody['columns'] as $column) {
            foreach ($column['tasks'] as $boardTask) {
                $boardTaskIds[] = $boardTask['id'];
            }
        }
        self::assertSame([$taskId], $boardTaskIds);
        $boardDefault = $this->decode($this->simulateApiRequest(
            HttpMethod::GET,
            '/api/projects/' . $projectId . '/board',
            ['q' => '%'],
        ));
        $percentTaskIds = [];
        foreach ($boardDefault['columns'] as $column) {
            foreach ($column['tasks'] as $boardTask) {
                $percentTaskIds[] = $boardTask['id'];
            }
        }
        self::assertSame([$percentTaskId], $percentTaskIds);
        self::assertNotContains($decoyTaskId, $percentTaskIds);
        self::assertNotContains($taskId, $percentTaskIds);

        $projectSearch = $this->simulateApiRequest(HttpMethod::GET, '/api/projects', ['q' => $sqlPayload]);
        self::assertSame(HttpStatus::OK, $projectSearch->getStatus());
        self::assertSame([], $this->decode($projectSearch)['owned']);
        $namedProject = $this->decode($this->simulateApiRequest(HttpMethod::POST, '/api/projects', [
            'name' => 'Filtered ' . $sqlPayload,
            'slug' => 'filtered-' . $token,
            'taskShort' => 'F' . strtoupper(substr($token, 0, 6)),
        ]))['project']['id'];
        $projectMatch = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/projects', [
            'q' => 'Filtered ' . $sqlPayload,
        ]));
        self::assertContains($namedProject, array_column($projectMatch['owned'], 'id'));
        self::assertNotContains($projectId, array_column($projectMatch['owned'], 'id'));

        $tagName = $sqlPayload . '-filter-tag-' . $token;
        $this->tagService->createTag($tagName);
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $adminId,
            status: ImageStatus::ACCEPTED,
        );
        $imageId = IdTestUtils::requireId($image->getId());
        $this->tagAssociationService->attachTagToImage($imageId, $tagName);
        $decoyImage = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $adminId,
            status: ImageStatus::ACCEPTED,
        );
        $imageList = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/images', [
            'tags' => $tagName,
        ]));
        self::assertSame([$imageId], array_column($imageList['images'], 'id'));
        self::assertNotContains($decoyImage->getId(), array_column($imageList['images'], 'id'));
        self::assertSame($tagName, $imageList['tags'][0]['name']);
        $noMatchImages = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/images', [
            'tags' => $sqlPayload,
        ]));
        self::assertSame([], $noMatchImages['images']);
        self::assertSame(0, $noMatchImages['total']);

        $tagBrowse = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/tags', ['q' => $sqlPayload]));
        self::assertContains($tagName, array_column($tagBrowse['tags'], 'name'));
        $tagSuggest = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/tags/suggest', [
            'q' => $sqlPayload,
        ]));
        self::assertContains($tagName, $tagSuggest['tags']);

        $targetLogin = 'filter-target-' . $token;
        $targetDisplay = 'Filter Target ' . self::HOSTILE_SHORT_TEXT;
        $target = $this->createUserFixture($targetLogin, $targetDisplay, AccessLevel::NOVICE);
        $targetId = IdTestUtils::requireId($target->getId());
        $this->auditLogService->record($targetId, AuditActionType::TAG_ADDED, 'context-' . self::HOSTILE_SHORT_TEXT);
        $usersBySql = $this->simulateApiRequest(HttpMethod::GET, '/api/users', ['q' => $sqlPayload]);
        self::assertSame(HttpStatus::OK, $usersBySql->getStatus());
        $matchingUsers = $this->decode($usersBySql)['users']
            |> array_filter(?, static fn(array $user): bool => $user['id'] === $targetId)
            |> array_values(...);
        self::assertCount(1, $matchingUsers);
        self::assertSame($targetLogin, $matchingUsers[0]['loginName']);
        self::assertSame($targetDisplay, $matchingUsers[0]['displayName']);
        $auditBySql = $this->simulateApiRequest(HttpMethod::GET, '/api/audit-log', ['q' => $sqlPayload]);
        self::assertSame(HttpStatus::OK, $auditBySql->getStatus());
        $matchingEntries = $this->decode($auditBySql)['entries']
            |> array_filter(?, static fn(array $entry): bool => $entry['user']['id'] === $targetId)
            |> array_values(...);
        self::assertNotEmpty($matchingEntries);
        self::assertSame($targetDisplay, $matchingEntries[0]['user']['displayName']);
        $usersPercent = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/users', ['q' => '%']));
        self::assertNotContains($targetId, array_column($usersPercent['users'], 'id'));

        foreach ([
            ['/api/projects/tasks/search', ['q' => "\xFF"]],
            ['/api/projects/tasks/search', ['q' => str_repeat('x', 256)]],
            ['/api/projects/tasks/search', ['q' => ['nested']]],
            ['/api/projects/tasks/search', ['projectIdValue' => "\xFF"]],
            ['/api/projects/tasks/search', ['projectIdValue' => str_repeat('x', 256)]],
            ['/api/projects/tasks/search', ['state' => "\xFF"]],
            ['/api/projects/tasks/search', ['state' => str_repeat('x', 101)]],
            ['/api/projects/tasks/search', ['priorityMin' => $sqlPayload]],
            ['/api/projects/tasks/search', ['priorityMax' => '11']],
            ['/api/projects/tasks/search', ['createdFrom' => $sqlPayload]],
            ['/api/projects/tasks/search', ['createdTo' => '2026-13-01']],
            ['/api/projects/tasks/search', ['page' => $sqlPayload]],
            ['/api/projects/tasks/search', ['perPage' => '101']],
            ['/api/projects/tasks/search', ['projectId' => $sqlPayload]],
            ['/api/projects/tasks/search', [
                'projectId' => (string)$projectId,
                'fieldValues' => [$textFieldId => "\xFF"],
            ]],
            ['/api/projects/tasks/search', [
                'projectId' => (string)$projectId,
                'fieldValues' => [$textFieldId => str_repeat('x', 1001)],
            ]],
            ['/api/projects/tasks/search', [
                'projectId' => (string)$projectId,
                'fieldValues' => [$textFieldId => ['nested']],
            ]],
            ['/api/projects/tasks/suggest', ['q' => "\xFF"]],
            ['/api/projects/tasks/suggest', ['q' => str_repeat('x', 256)]],
            ['/api/projects/tasks/suggest', ['q' => 'ab']],
            ['/api/projects/tasks/suggest', ['q' => ['nested']]],
            ['/api/projects', ['q' => "\xFF"]],
            ['/api/projects', ['q' => str_repeat('x', 101)]],
            ['/api/projects', ['q' => ['nested']]],
            ['/api/projects/' . $projectId . '/board', ['q' => "\xFF"]],
            ['/api/projects/' . $projectId . '/board', ['q' => str_repeat('x', 256)]],
            ['/api/projects/' . $projectId . '/board', ['q' => ['nested']]],
            ['/api/projects/' . $projectId . '/board', ['doneLimit' => $sqlPayload]],
            ['/api/projects/' . $projectId . '/board', ['doneOffset' => '-1']],
            ['/api/projects/' . $projectId . '/board', [
                'fieldValues' => [$textFieldId => "\xFF"],
            ]],
            ['/api/projects/' . $projectId . '/board', [
                'fieldValues' => [$textFieldId => str_repeat('x', 1001)],
            ]],
            ['/api/projects/' . $projectId . '/board', [
                'fieldValues' => [$textFieldId => ['nested']],
            ]],
            ['/api/tags', ['q' => "\xFF"]],
            ['/api/tags', ['q' => str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)]],
            ['/api/tags/suggest', ['q' => "\xFF"]],
            ['/api/tags/suggest', ['q' => str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)]],
            ['/api/images', ['tags' => "\xFF"]],
            ['/api/images', ['tags' => str_repeat('x', TagInputLimits::MAX_TAG_LIST_LENGTH + 1)]],
            ['/api/images', ['tags' => 'valid, ' . str_repeat('x', TagInputLimits::MAX_TAG_LENGTH + 1)]],
            ['/api/audit-log', ['q' => "\xFF"]],
            ['/api/audit-log', ['q' => str_repeat('x', 101)]],
            ['/api/audit-log', ['q' => ['nested']]],
            ['/api/users', ['q' => "\xFF"]],
            ['/api/users', ['q' => str_repeat('x', 101)]],
            ['/api/users', ['q' => ['nested']]],
        ] as [$path, $query]) {
            $invalid = $this->simulateApiRequest(HttpMethod::GET, $path, $query);
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), $path . ' ' . self::describe($query));
            self::assertNull($invalid->getContent(), $path . ' ' . self::describe($query));
        }
    }

    public function testImageResponsesAndDownloadHeadersStayInert(): void
    {
        $token = bin2hex(random_bytes(4));
        $ownerLogin = 'image-safety-' . $token;
        $ownerDisplay = '<script>alert(1)</script>Uploader';
        $this->loginUser($ownerLogin, $ownerDisplay);
        $ownerId = IdTestUtils::requireId($this->userService->findOneByLoginName($ownerLogin)?->getId());

        $columns = $this->pdo->query('PRAGMA table_info(image)')->fetchAll(PDO::FETCH_ASSOC);
        $columnNames = array_column($columns, 'name');
        self::assertNotContains('filename', $columnNames);
        self::assertNotContains('original_filename', $columnNames);
        self::assertContains('original_extension', $columnNames);
        self::assertContains('checksum', $columnNames);

        $thumbFilename = ImageTestUtils::storedFileName('thumb');
        $sampleFilename = ImageTestUtils::storedFileName('sample');
        $downloadFilename = ImageTestUtils::storedFileName('download');
        $image = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $ownerId,
            status: ImageStatus::ACCEPTED,
            thumbFilename: $thumbFilename,
            sampleFilename: $sampleFilename,
            downloadFilename: $downloadFilename,
        );
        $imageId = IdTestUtils::requireId($image->getId());
        ImageTestUtils::writeImageFile(IMAGE_THUMB_DIR, $thumbFilename);
        ImageTestUtils::writeImageFile(IMAGE_SAMPLE_DIR, $sampleFilename);
        ImageTestUtils::writeImageFile(IMAGE_DOWNLOAD_DIR, $downloadFilename);
        $tagName = "image-tag-<script>x</script><?php echo 1;?>' or 1=1;--";
        $this->tagService->createTag($tagName);
        $this->tagAssociationService->attachTagToImage($imageId, $tagName);

        $detailResponse = $this->simulateApiRequest(HttpMethod::GET, '/api/image/detail', [
            'id' => (string)$imageId,
        ]);
        self::assertSame(HttpStatus::OK, $detailResponse->getStatus());
        self::assertSame(HttpContentType::JSON->value, $detailResponse->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        $detail = $this->decode($detailResponse)['image'];
        self::assertSame($ownerDisplay, $detail['uploader']);
        self::assertSame($ownerId, $detail['uploaderId']);
        self::assertSame([$tagName], $detail['tags']);
        self::assertSame('/api/image/sample?name=' . rawurlencode($sampleFilename), $detail['sampleSrc']);
        self::assertSame('/api/image/download?name=' . rawurlencode($downloadFilename), $detail['downloadSrc']);

        $encoded = ImageTestUtils::createImageEntity(
            $this->imageEntityService,
            userId: $ownerId,
            status: ImageStatus::ACCEPTED,
            sampleFilename: '"><script>alert(1)</script>.jpeg',
        );
        $encodedDetail = $this->decode($this->simulateApiRequest(HttpMethod::GET, '/api/image/detail', [
            'id' => (string)$encoded->getId(),
        ]))['image'];
        self::assertSame(
            '/api/image/sample?name=' . rawurlencode('"><script>alert(1)</script>.jpeg'),
            $encodedDetail['sampleSrc'],
        );
        self::assertStringNotContainsString('"><script', $encodedDetail['sampleSrc']);

        $download = $this->simulateApiRequest(HttpMethod::GET, '/api/image/download', [
            'name' => $downloadFilename,
        ]);
        self::assertSame(HttpStatus::OK, $download->getStatus());
        self::assertSame('attachment; filename="' . $downloadFilename . '"; filename*=UTF-8\'\'' . $downloadFilename,
            $download->getHeaders()[HttpHeader::CONTENT_DISPOSITION->value]);
        self::assertSame('image/jpeg', $download->getHeaders()[HttpHeader::CONTENT_TYPE->value]);
        self::assertStringStartsWith('/internal/img/dl/', $download->getHeaders()[HttpHeader::X_ACCEL_REDIRECT->value]);
        foreach ([
            ['name' => '../' . $downloadFilename],
            ['name' => '"><script>alert(1)</script>.jpeg'],
            ['name' => str_repeat('a', 64) . '.gif'],
        ] as $invalidDownload) {
            $invalid = $this->simulateApiRequest(HttpMethod::GET, '/api/image/download', $invalidDownload);
            self::assertSame(HttpStatus::BAD_REQUEST, $invalid->getStatus(), self::describe($invalidDownload));
            self::assertNull($invalid->getContent(), self::describe($invalidDownload));
        }
    }

    public function testApiRejectsNonJsonBodiesButAllowsMultipartUploads(): void
    {
        foreach ([
            '/api/tags',
            '/api/tag-categories',
            '/api/projects',
            '/api/projects/tasks',
            '/api/session/quick-tags',
            '/api/profile/api-key',
        ] as $path) {
            foreach (['text/plain', 'application/x-www-form-urlencoded'] as $contentType) {
                $response = $this->simulateRequest(new Request(
                    url: new Url(protocol: 'https', host: 'localhost', path: $path),
                    method: HttpMethod::POST,
                    headers: [HttpHeader::CONTENT_TYPE->value => $contentType],
                    postParams: ['name' => 'should-not-run'],
                    contentType: $contentType,
                    bodyPresent: true,
                ));
                self::assertSame(HttpStatus::UNSUPPORTED_MEDIA_TYPE, $response->getStatus(), "$path $contentType");
                self::assertNull($response->getContent(), "$path $contentType");
            }
            $json = $this->simulateRequest(new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: $path),
                method: HttpMethod::POST,
                headers: [HttpHeader::CONTENT_TYPE->value => 'application/json'],
                postParams: ['name' => 'json-routed'],
                contentType: 'application/json',
                bodyPresent: true,
            ));
            self::assertNotSame(HttpStatus::UNSUPPORTED_MEDIA_TYPE, $json->getStatus(), $path);
            self::assertNull($json->getContent(), $path);
        }

        $multipart = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/upload-image'),
            method: HttpMethod::POST,
            headers: [HttpHeader::CONTENT_TYPE->value => 'multipart/form-data; boundary=test'],
            files: [],
            contentType: 'multipart/form-data; boundary=test',
            bodyPresent: true,
        ));
        self::assertNotSame(HttpStatus::UNSUPPORTED_MEDIA_TYPE, $multipart->getStatus());
        self::assertSame(HttpStatus::UNAUTHORIZED, $multipart->getStatus());
        self::assertNull($multipart->getContent());

        $emptyBody = $this->simulateRequest(new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/api/tags'),
            method: HttpMethod::POST,
            contentType: 'text/plain',
            bodyPresent: false,
        ));
        self::assertSame(HttpStatus::UNAUTHORIZED, $emptyBody->getStatus());
        self::assertNull($emptyBody->getContent());
    }

    private static function describe(mixed $value): string
    {
        return (string)json_encode(
            $value,
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }
}
