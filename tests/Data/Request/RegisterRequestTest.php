<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Request;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\RegisterRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;

class RegisterRequestTest extends SimpleTestCase
{
    private Validator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new Validator(new TestServiceResolver());
    }

    public function testMismatchedPasswordRepeatIsRejected(): void
    {
        $result = $this->validator->validate($this->createRequest(
            password: 'secure-password-123',
            passwordRepeat: 'secure-password-124',
        ));

        self::assertFalse($result->isValid());
        self::assertSame(['passwordRepeat'], array_keys($result->getMessages()));
        self::assertStringContainsString('ValidateSameAs', $result->getMessages()['passwordRepeat']);
    }

    public function testWhitespaceOnlyLoginNameAndDisplayNameAreRejected(): void
    {
        $result = $this->validator->validate(new RegisterRequest(
            $this->rawRequest(),
            password: 'secure-password-123',
            passwordRepeat: 'secure-password-123',
            displayName: '   ',
            loginName: "\u{00A0}",
        ));

        self::assertFalse($result->isValid());
        self::assertSame(['displayName', 'loginName'], array_keys($result->getMessages()));
    }

    public function testSurroundingWhitespaceIsNotMeasuredForLoginNameAndDisplayName(): void
    {
        $result = $this->validator->validate(new RegisterRequest(
            $this->rawRequest(),
            password: 'secure-password-123',
            passwordRepeat: 'secure-password-123',
            displayName: '  ' . str_repeat('D', 69) . '  ',
            loginName: '  amy  ',
        ));

        self::assertTrue($result->isValid());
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

    public function testNulBytesInPasswordsAreRejected(): void
    {
        foreach (["abcdefghi\0", "\0abcdefghi", "abc\0defghi"] as $password) {
            $result = $this->validator->validate($this->createRequest(
                password: $password,
                passwordRepeat: $password,
            ));

            self::assertFalse($result->isValid(), var_export($password, true));
            self::assertSame(['password', 'passwordRepeat'], array_keys($result->getMessages()));
            self::assertStringContainsString('ValidateNoNullBytes', $result->getMessages()['password']);
            self::assertStringContainsString('ValidateNoNullBytes', $result->getMessages()['passwordRepeat']);
        }
    }

    private function createRequest(string $password, string $passwordRepeat): RegisterRequest
    {
        return new RegisterRequest(
            $this->rawRequest(),
            password: $password,
            passwordRepeat: $passwordRepeat,
            displayName: 'Test User',
            loginName: 'test-user',
        );
    }

    private function rawRequest(): Request
    {
        return new Request(
            url: new Url(protocol: 'https', host: 'localhost', path: '/register'),
            method: HttpMethod::POST,
        );
    }
}
