<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Request;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\ChangePasswordRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;

class ChangePasswordRequestTest extends SimpleTestCase
{
    private Validator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new Validator(new TestServiceResolver());
    }

    public function testValidMatchingPasswordsAreAccepted(): void
    {
        $password = 'secure-password-123';

        self::assertTrue($this->validator->validate(
            $this->createRequest($password, $password),
        )->isValid());
    }

    public function testMismatchedPasswordRepeatIsRejected(): void
    {
        $result = $this->validator->validate($this->createRequest(
            'secure-password-123',
            'secure-password-124',
        ));

        self::assertFalse($result->isValid());
        self::assertSame(['newPasswordRepeat'], array_keys($result->getMessages()));
        self::assertStringContainsString('ValidateSameAs', $result->getMessages()['newPasswordRepeat']);
    }

    public function testPasswordLimitsMatchRegistrationRules(): void
    {
        foreach ([
            null,
            'short',
            str_repeat('a', 73),
            str_repeat('😀', 19),
        ] as $password) {
            $result = $this->validator->validate($this->createRequest($password, $password));
            self::assertFalse($result->isValid(), var_export($password, true));
            self::assertArrayHasKey('newPassword', $result->getMessages());
        }
    }

    public function testMultibytePasswordAtByteLimitIsAccepted(): void
    {
        $multibytePassword = str_repeat('ä', 36);
        self::assertSame(72, strlen($multibytePassword));

        $result = $this->validator->validate($this->createRequest($multibytePassword, $multibytePassword));

        self::assertTrue($result->isValid());
    }

    public function testNulBytesInPasswordsAreRejected(): void
    {
        foreach (["abcdefghi\0", "\0abcdefghi", "abc\0defghi"] as $password) {
            $result = $this->validator->validate($this->createRequest($password, $password));

            self::assertFalse($result->isValid(), var_export($password, true));
            self::assertSame(['newPassword', 'newPasswordRepeat'], array_keys($result->getMessages()));
            self::assertStringContainsString('ValidateNoNullBytes', $result->getMessages()['newPassword']);
            self::assertStringContainsString('ValidateNoNullBytes', $result->getMessages()['newPasswordRepeat']);
        }
    }

    private function createRequest(?string $newPassword, ?string $newPasswordRepeat): ChangePasswordRequest
    {
        return new ChangePasswordRequest(
            new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/api/profile/password'),
                method: HttpMethod::POST,
            ),
            newPassword: $newPassword,
            newPasswordRepeat: $newPasswordRepeat,
        );
    }
}
