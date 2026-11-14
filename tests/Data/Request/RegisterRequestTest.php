<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Request;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\RegisterRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\SimpleTestCase;

class RegisterRequestTest extends SimpleTestCase
{
    private Validator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new Validator();
    }

    public function testPasswordRepeatOverByteLimitIsRejected(): void
    {
        $result = $this->validator->validate($this->createRequest(
            password: str_repeat('a', 72),
            passwordRepeat: str_repeat('ä', 40),
        ));

        self::assertFalse($result->isValid());
        self::assertArrayHasKey('passwordRepeat', $result->getMessages());
        self::assertStringContainsString('bytes', $result->getMessages()['passwordRepeat']);
    }

    public function test72CharacterMultibytePasswordIsRejectedAsOverByteLimit(): void
    {
        $multibytePassword = str_repeat('ä', 72);
        self::assertSame(144, strlen($multibytePassword));

        $result = $this->validator->validate($this->createRequest(
            password: $multibytePassword,
            passwordRepeat: $multibytePassword,
        ));

        self::assertFalse($result->isValid());
        self::assertArrayHasKey('password', $result->getMessages());
        self::assertStringContainsString('bytes', $result->getMessages()['password']);
    }

    public function testMultibytePasswordAtByteLimitIsAccepted(): void
    {
        $multibytePassword = str_repeat('ä', 36);
        self::assertSame(72, strlen($multibytePassword));

        $result = $this->validator->validate($this->createRequest(
            password: $multibytePassword,
            passwordRepeat: $multibytePassword,
        ));

        self::assertTrue($result->isValid());
    }

    private function createRequest(string $password, string $passwordRepeat): RegisterRequest
    {
        return new RegisterRequest(
            new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/register'),
                method: HttpMethod::POST,
            ),
            email: 'user@example.com',
            password: $password,
            passwordRepeat: $passwordRepeat,
            displayName: 'Test User',
            loginName: 'test-user',
        );
    }
}
