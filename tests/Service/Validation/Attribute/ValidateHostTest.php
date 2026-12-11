<?php

declare(strict_types=1);

namespace SmolCms\Test\Service\Validation\Attribute;

use SmolCms\Service\Validation\Attribute\ValidateHost;

class ValidateHostTest extends PropertyValidationAttributeTestCase
{
    public function testValidate_successIPV4AllowAll()
    {
        $validateHost = new ValidateHost(ValidateHost::ALLOW_ALL);
        self::assertTrue($this->validate($validateHost, '192.168.0.1'));
    }

    public function testValidate_successIPV6AllowAll()
    {
        $validateHost = new ValidateHost(ValidateHost::ALLOW_ALL);
        self::assertTrue($this->validate($validateHost, '::1'));
    }

    public function testValidate_acceptsBracketedIpv6LiteralsFromUrlParsing(): void
    {
        $validateHost = new ValidateHost(ValidateHost::IPV4 | ValidateHost::IPV6 | ValidateHost::DOMAIN);

        self::assertTrue($this->validate($validateHost, '[::1]'));
        self::assertTrue($this->validate($validateHost, '[2001:db8::1]'));
        self::assertFalse($this->validate($validateHost, '[bad host]'));
        self::assertFalse($this->validate($validateHost, '[::1'));
        self::assertFalse($this->validate($validateHost, '::1]'));
    }

    public function testValidate_successDomainAllowAll()
    {
        $validateHost = new ValidateHost(ValidateHost::ALLOW_ALL);
        self::assertTrue($this->validate($validateHost, 'example.com'));
    }

    public function testValidate_successIPv4AllowIPv6andIPv4()
    {
        $validateHost = new ValidateHost(ValidateHost::IPV4 | ValidateHost::IPV6);
        self::assertTrue($this->validate($validateHost, '8.8.8.8'));
    }

    public function testValidate_failureIPv4AllowIPv6()
    {
        $validateHost = new ValidateHost(ValidateHost::IPV6);
        self::assertFalse($this->validate($validateHost, '192.168.0.1'));
    }

    public function testValidate_failureIPv6AllowIPv4()
    {
        $validateHost = new ValidateHost(ValidateHost::IPV4);
        self::assertFalse($this->validate($validateHost, '::1'));
    }

    public function testValidate_failureDomainAllowIPv6()
    {
        $validateHost = new ValidateHost(ValidateHost::IPV6);
        self::assertFalse($this->validate($validateHost, 'example.com'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyValidationAttribute = new ValidateHost();
    }

}
