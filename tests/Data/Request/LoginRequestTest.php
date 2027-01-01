<?php

declare(strict_types=1);

namespace SmolCms\Test\Data\Request;

use SmolCms\Data\Business\Url;
use SmolCms\Data\Constant\HttpMethod;
use SmolCms\Data\Request\LoginRequest;
use SmolCms\Data\Request\Request;
use SmolCms\Service\Validation\Validator;
use SmolCms\TestUtils\SimpleTestCase;
use SmolCms\TestUtils\TestServices\TestServiceResolver;

class LoginRequestTest extends SimpleTestCase
{
    private Validator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new Validator(new TestServiceResolver());
    }

    public function testValidCredentialsAreAccepted(): void
    {
        $result = $this->validator->validate($this->createRequest('amy', 'long-enough-password'));

        self::assertTrue($result->isValid());
    }

    public function testNulBytesInPasswordAreRejected(): void
    {
        foreach (["abcdefghi\0", "\0abcdefghi", "abc\0defghi"] as $password) {
            $result = $this->validator->validate($this->createRequest('amy', $password));

            self::assertFalse($result->isValid(), var_export($password, true));
            self::assertSame(['password'], array_keys($result->getMessages()));
            self::assertStringContainsString('ValidateNoNullBytes', $result->getMessages()['password']);
        }
    }

    private function createRequest(string $loginName, string $password): LoginRequest
    {
        return new LoginRequest(
            new Request(
                url: new Url(protocol: 'https', host: 'localhost', path: '/login'),
                method: HttpMethod::POST,
            ),
            loginName: $loginName,
            password: $password,
        );
    }
}
