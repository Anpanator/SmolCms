<?php

declare(strict_types=1);

namespace SmolCms\Test\Architecture;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use SensitiveParameter;
use SmolCms\TestUtils\SimpleTestCase;
use SplFileInfo;

class SensitiveParameterTest extends SimpleTestCase
{
    private const array SENSITIVE_PARAMETERS = [
        'SmolCms\Controller\ProfileWebAuthnController::deleteAction' => ['credentialId'],
        'SmolCms\Data\Persistence\ApiKeyEntity::__construct' => ['keyHash'],
        'SmolCms\Data\Persistence\ApiKeyEntity::setKeyHash' => ['keyHash'],
        'SmolCms\Data\Persistence\SessionEntity::__construct' => ['sessionId', 'data'],
        'SmolCms\Data\Persistence\SessionEntity::setData' => ['data'],
        'SmolCms\Data\Persistence\SessionEntity::setSessionId' => ['sessionId'],
        'SmolCms\Data\Persistence\ShareLinkEntity::__construct' => ['secret'],
        'SmolCms\Data\Persistence\ShareLinkEntity::setSecret' => ['secret'],
        'SmolCms\Data\Persistence\UserEntity::__construct' => ['password'],
        'SmolCms\Data\Persistence\UserEntity::setPassword' => ['password'],
        'SmolCms\Data\Persistence\WebAuthnAssertionClaimEntity::__construct' => ['assertionHash'],
        'SmolCms\Data\Persistence\WebAuthnChallengeClaimEntity::__construct' => ['challengeHash'],
        'SmolCms\Data\Persistence\WebAuthnCredentialEntity::__construct' => ['credentialId', 'credentialIdHash', 'publicKey'],
        'SmolCms\Data\Persistence\WebAuthnCredentialEntity::setCredentialId' => ['credentialId'],
        'SmolCms\Data\Persistence\WebAuthnCredentialEntity::setCredentialIdHash' => ['credentialIdHash'],
        'SmolCms\Data\Persistence\WebAuthnCredentialEntity::setPublicKey' => ['publicKey'],
        'SmolCms\Data\Request\ChangePasswordRequest::__construct' => ['newPassword', 'newPasswordRepeat'],
        'SmolCms\Data\Request\LoginRequest::__construct' => ['password'],
        'SmolCms\Data\Request\LoginWebAuthnRequest::__construct' => ['assertion'],
        'SmolCms\Data\Request\ReauthRequest::__construct' => ['password', 'credential'],
        'SmolCms\Data\Request\RegisterRequest::__construct' => ['password', 'passwordRepeat'],
        'SmolCms\Data\Request\ShareLink\SharedExpenseCalculationRequest::__construct' => ['share'],
        'SmolCms\Data\Request\ShareLink\SharedExpenseSummaryRequest::__construct' => ['share'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload::assertOnlyFields' => ['payload'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload::assertionResponse' => ['credentialId', 'clientDataJson', 'authenticatorData', 'signature'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload::base64UrlField' => ['value'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload::optionalUserHandle' => ['payload'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload::parse' => ['payload'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload::parseFlat' => ['payload'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload::parseNested' => ['payload'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnAssertionPayload::parseResponseFields' => ['response', 'credentialId'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationPayload::assertOnlyFields' => ['payload'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationPayload::base64UrlField' => ['value'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationPayload::credentialId' => ['value'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationPayload::optionalTransports' => ['payload'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationPayload::parse' => ['payload'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationPayload::parseFlat' => ['payload'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationPayload::parseNested' => ['payload'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationPayload::parseResponseFields' => ['response', 'credentialId'],
        'SmolCms\Data\Request\WebAuthn\WebAuthnRegistrationRequest::__construct' => ['credential'],
        'SmolCms\Service\Core\Authentication\AuthenticationService::authenticate' => ['password'],
        'SmolCms\Service\Core\Authentication\AuthenticationService::authenticateUnknownUser' => ['password'],
        'SmolCms\Service\Core\Authentication\PasswordService::hash' => ['password'],
        'SmolCms\Service\Core\Authentication\PasswordService::verifyAndRehashIfNeeded' => ['password'],
        'SmolCms\Service\Core\Authentication\PasswordService::verifyDummy' => ['password'],
        'SmolCms\Service\Core\Authentication\ReauthenticationService::verify' => ['password', 'assertion'],
        'SmolCms\Service\Core\Authentication\WebAuthnLoginService::verify' => ['assertion'],
        'SmolCms\Service\Core\DatabaseConnection::__construct' => ['password'],
        'SmolCms\Service\Core\Session\SessionHandler::claimWebAuthnChallenge' => ['challenge', 'expectedData'],
        'SmolCms\Service\Core\Session\SessionHandler::createValidatedSession' => ['id', 'data'],
        'SmolCms\Service\Core\Session\SessionHandler::destroy' => ['id'],
        'SmolCms\Service\Core\Session\SessionHandler::discardWrite' => ['sessionId'],
        'SmolCms\Service\Core\Session\SessionHandler::insertNewSession' => ['id', 'data'],
        'SmolCms\Service\Core\Session\SessionHandler::loadSession' => ['id'],
        'SmolCms\Service\Core\Session\SessionHandler::read' => ['id'],
        'SmolCms\Service\Core\Session\SessionHandler::rememberCachedSession' => ['id'],
        'SmolCms\Service\Core\Session\SessionHandler::resolveWebAuthnRowId' => ['sessionId'],
        'SmolCms\Service\Core\Session\SessionHandler::updateExistingSession' => ['id', 'data'],
        'SmolCms\Service\Core\Session\SessionHandler::updateTimestamp' => ['id', 'data'],
        'SmolCms\Service\Core\Session\SessionHandler::validateId' => ['id'],
        'SmolCms\Service\Core\Session\SessionHandler::write' => ['id', 'data'],
        'SmolCms\Service\Core\Session\SessionHandler::writeWebAuthnState' => ['id', 'data'],
        'SmolCms\Service\Core\Session\SessionService::consumeWebAuthnChallengeState' => ['state'],
        'SmolCms\Service\Core\Session\SessionService::consumeWebAuthnLoginChallenge' => ['presentedChallenge'],
        'SmolCms\Service\Core\Session\SessionService::consumeWebAuthnReauthChallenge' => ['presentedChallenge'],
        'SmolCms\Service\Core\Session\SessionService::consumeWebAuthnRegistrationChallenge' => ['presentedChallenge'],
        'SmolCms\Service\Core\Session\SessionService::emitCookie' => ['value'],
        'SmolCms\Service\Core\Session\SessionService::setWebAuthnState' => ['state'],
        'SmolCms\Service\Core\Session\SessionService::validateCsrfToken' => ['presentedToken'],
        'SmolCms\Service\Core\Session\SessionService::validateWebAuthnChallengeEntry' => ['entry', 'presentedChallenge'],
        'SmolCms\Service\Core\Session\SessionService::validateWebAuthnPendingLogin' => ['entry'],
        'SmolCms\Service\Core\Session\SessionService::validateWebAuthnReauthConfirmation' => ['entry'],
        'SmolCms\Service\Core\Session\SessionService::writeWebAuthnState' => ['state'],
        'SmolCms\Service\DB\ApiKeyService::findUserDataByApiKey' => ['apiKey'],
        'SmolCms\Service\DB\SessionEntityService::claimWebAuthnChallenge' => ['sessionId', 'expectedData', 'newData', 'challengeHash'],
        'SmolCms\Service\DB\SessionEntityService::deleteBySessionId' => ['sessionId'],
        'SmolCms\Service\DB\SessionEntityService::findOneBySessionId' => ['sessionId'],
        'SmolCms\Service\DB\SessionEntityService::insert' => ['sessionId', 'data'],
        'SmolCms\Service\DB\SessionEntityService::insertForGeneration' => ['sessionId', 'data'],
        'SmolCms\Service\DB\SessionEntityService::sessionIdExists' => ['sessionId'],
        'SmolCms\Service\DB\SessionEntityService::sessionUserId' => ['data'],
        'SmolCms\Service\DB\SessionEntityService::touchBySessionId' => ['sessionId'],
        'SmolCms\Service\DB\SessionEntityService::updateBySessionId' => ['sessionId', 'data'],
        'SmolCms\Service\DB\SessionEntityService::updateBySessionIdAndData' => ['sessionId', 'data', 'expectedData'],
        'SmolCms\Service\DB\UserService::changePassword' => ['newPassword', 'expectedPassword'],
        'SmolCms\Service\DB\UserService::updatePassword' => ['newPassword', 'expectedPassword'],
        'SmolCms\Service\DB\WebAuthnCredentialEntityService::claimAssertion' => ['assertionHash'],
        'SmolCms\Service\DB\WebAuthnCredentialEntityService::findOneByCredentialIdHash' => ['credentialIdHash'],
        'SmolCms\Service\DB\WebAuthnCredentialEntityService::updateSignCount' => ['assertionHash'],
        'SmolCms\Service\ShareLink\ShareLinkAccessService::resolve' => ['token'],
        'SmolCms\Service\ShareLink\ShareLinkAccessService::validateLink' => ['signature'],
        'SmolCms\Service\ShareLink\ShareLinkService::appendQueryParameterSorted' => ['value'],
        'SmolCms\Service\ShareLink\ShareLinkSignatureService::buildToken' => ['signature'],
        'SmolCms\Service\ShareLink\ShareLinkSignatureService::decodeSecret' => ['secret'],
        'SmolCms\Service\ShareLink\ShareLinkSignatureService::isValidSecret' => ['secret'],
        'SmolCms\Service\ShareLink\ShareLinkSignatureService::isValidSignature' => ['signature'],
        'SmolCms\Service\ShareLink\ShareLinkSignatureService::parseToken' => ['token'],
        'SmolCms\Service\ShareLink\ShareLinkSignatureService::sign' => ['secret'],
        'SmolCms\Service\ShareLink\ShareLinkSignatureService::verify' => ['secret', 'signature'],
        'SmolCms\Service\Validation\Attribute\ValidateSameAs::validate' => ['value'],
        'SmolCms\Service\Validation\Attribute\ValidateWebAuthnAssertion::validate' => ['value'],
        'SmolCms\Service\Validation\Attribute\ValidateWebAuthnRegistration::validate' => ['value'],
        'SmolCms\Service\WebAuthn\AssertionResponse::__construct' => ['credentialId', 'clientDataJson', 'authenticatorData', 'signature'],
        'SmolCms\Service\WebAuthn\AttestedCredentialData::__construct' => ['credentialId', 'publicKey'],
        'SmolCms\Service\WebAuthn\AuthenticatorData::__construct' => ['attestedCredentialData'],
        'SmolCms\Service\WebAuthn\AuthenticatorDataParser::parse' => ['authenticatorData'],
        'SmolCms\Service\WebAuthn\AuthenticatorDataParser::readUint16' => ['data'],
        'SmolCms\Service\WebAuthn\AuthenticatorDataParser::readUint32' => ['data'],
        'SmolCms\Service\WebAuthn\Base64Url::decode' => ['encoded'],
        'SmolCms\Service\WebAuthn\Base64Url::encode' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::assertInputSize' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::decode' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::decodeArray' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::decodeIndefiniteString' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::decodeItem' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::decodeMap' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::decodeMapItem' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::decodeMapPrefix' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::decodePrefix' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::decodePrefixValue' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::decodeString' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::decodeValue' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::insertMapEntry' => ['entries', 'seenKeys', 'key', 'value'],
        'SmolCms\Service\WebAuthn\CborDecoder::mapKeySignature' => ['key'],
        'SmolCms\Service\WebAuthn\CborDecoder::readUnsignedArgument' => ['data'],
        'SmolCms\Service\WebAuthn\CborDecoder::readUnsignedBytes' => ['data'],
        'SmolCms\Service\WebAuthn\CborMapEntry::__construct' => ['key', 'value'],
        'SmolCms\Service\WebAuthn\CborValue::__construct' => ['value'],
        'SmolCms\Service\WebAuthn\CborValue::array' => ['items'],
        'SmolCms\Service\WebAuthn\CborValue::byteString' => ['value'],
        'SmolCms\Service\WebAuthn\CborValue::map' => ['entries'],
        'SmolCms\Service\WebAuthn\CborValue::textString' => ['value'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::assertAllowedLabels' => ['entries'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::encodeDerBitString' => ['content'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::encodeDerInteger' => ['unsignedBigEndian'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::encodeDerSequence' => ['items'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::extractIntegerEntries' => ['map'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::parse' => ['coseKeyBytes'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::parseEc2' => ['entries'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::parseMap' => ['map'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::parseRsa' => ['entries'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::requireAlgorithm' => ['entries'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::requireBytes' => ['entries'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::requireInt' => ['entries'],
        'SmolCms\Service\WebAuthn\CoseKeyParser::unsignedBytesToInt' => ['bytes'],
        'SmolCms\Service\WebAuthn\RegistrationResponse::__construct' => ['credentialId', 'clientDataJson', 'attestationObject'],
        'SmolCms\Service\WebAuthn\RegistrationResult::__construct' => ['credentialId', 'publicKey'],
        'SmolCms\Service\WebAuthn\SpkiKeyLoader::load' => ['key'],
        'SmolCms\Service\WebAuthn\SpkiKeyLoader::loadDer' => ['der'],
        'SmolCms\Service\WebAuthn\StoredWebAuthnCredential::__construct' => ['credentialId', 'publicKey'],
        'SmolCms\Service\WebAuthn\WebAuthnCeremonyService::assertionHash' => ['response'],
        'SmolCms\Service\WebAuthn\WebAuthnCeremonyService::assertionOptions' => ['challenge'],
        'SmolCms\Service\WebAuthn\WebAuthnCeremonyService::completeRegistration' => ['response'],
        'SmolCms\Service\WebAuthn\WebAuthnCeremonyService::removeCredential' => ['credentialId'],
        'SmolCms\Service\WebAuthn\WebAuthnCeremonyService::verifyAssertionForUser' => ['challenge', 'response'],
        'SmolCms\Service\WebAuthn\WebAuthnCeremonyService::verifyLoginAssertion' => ['response', 'claimedChallenge'],
        'SmolCms\Service\WebAuthn\WebAuthnCeremonyService::verifyReauthAssertion' => ['response', 'claimedChallenge'],
        'SmolCms\Service\WebAuthn\WebAuthnPublicKey::__construct' => ['spkiBase64Url'],
        'SmolCms\Service\WebAuthn\WebAuthnPublicKey::fromStored' => ['spkiBase64Url'],
        'SmolCms\Service\WebAuthn\WebAuthnVerifier::decodeBoundedField' => ['encodedBase64Url'],
        'SmolCms\Service\WebAuthn\WebAuthnVerifier::extractAuthenticatorData' => ['attestationObject'],
        'SmolCms\Service\WebAuthn\WebAuthnVerifier::isStrictDerEcdsaSignature' => ['signature'],
        'SmolCms\Service\WebAuthn\WebAuthnVerifier::validateClientData' => ['clientDataJson', 'expectedChallengeBytes'],
        'SmolCms\Service\WebAuthn\WebAuthnVerifier::validateExpectedContext' => ['expectedChallenge'],
        'SmolCms\Service\WebAuthn\WebAuthnVerifier::verifyAssertion' => ['expectedChallenge', 'response', 'credential'],
        'SmolCms\Service\WebAuthn\WebAuthnVerifier::verifyRegistration' => ['expectedChallenge', 'response'],
        'SmolCms\Service\WebAuthn\WebAuthnVerifier::verifySignature' => ['publicKey', 'signedData', 'signature'],
    ];

    private const array SOURCE_SCAN_EXCLUSIONS = [
        'src/Data/Persistence/WebAuthnAssertionClaimEntity.php::__construct::$credentialId' => 'Internal numeric credential row ID.',
        'src/Data/Request/GlobalSettingsUpdateRequest.php::__construct::$rateLimitApiKeyMaxAttempts' => 'Rate-limit setting, not an API key.',
        'src/Data/Request/GlobalSettingsUpdateRequest.php::__construct::$rateLimitApiKeyCooldownSeconds' => 'Rate-limit setting, not an API key.',
        'src/Service/Core/Session/SessionService.php::regenerateId::$rotateCsrfToken' => 'Boolean rotation flag, not the token value.',
        'src/Service/Core/Authentication/ApiKeyAuthenticationService.php::__construct::$apiKeyService' => 'Service object graph, not a key value.',
        'src/Service/Core/Authentication/AuthenticationService.php::__construct::$passwordService' => 'Service object graph, not a password value.',
        'src/Service/Core/CorsService.php::containsToken::$tokens' => 'CORS header tokens are deliberately excluded.',
        'src/Service/Core/Action/AuthorizationPreControllerAction.php::__construct::$apiKeyAuthenticationService' => 'Service object graph, not a key value.',
        'src/Service/Image/ImageStorageService.php::storeTemporaryBytes::$token' => 'Random temporary-file suffix, not a credential.',
        'src/Service/Image/ImageVariantGenerator.php::storeTemporaryVariants::$token' => 'Random temporary-file suffix, not a credential.',
        'src/Service/WebAuthn/WebAuthnAssertionVerification.php::__construct::$credential' => 'Persistence entity object graph.',
        'src/Service/WebAuthn/WebAuthnCeremonyService.php::__construct::$credentialEntityService' => 'Service object graph.',
        'src/Service/WebAuthn/WebAuthnCeremonyService.php::assertionOptions::$credentials' => 'List of persistence entities, not raw credential values.',
        'src/Service/WebAuthn/WebAuthnCeremonyService.php::credentialDescriptor::$credential' => 'Persistence entity object graph.',
        'src/Service/WebAuthn/WebAuthnCeremonyService.php::serializeCredential::$credential' => 'Persistence entity object graph.',
        'src/Service/ShareLink/ShareLinkAccessService.php::__construct::$shareLinkEntityService' => 'Service object graph.',
        'src/Service/ShareLink/ShareLinkAccessService.php::__construct::$signatureService' => 'Service object graph.',
        'src/Service/ShareLink/ShareLinkService.php::__construct::$shareLinkEntityService' => 'Service object graph.',
        'src/Service/ShareLink/ShareLinkService.php::__construct::$signatureService' => 'Service object graph.',
        'src/Service/ShareLink/ShareLinkService.php::deleteForOwner::$shareLinkId' => 'Internal numeric share-link ID.',
        'src/Service/DB/WebAuthnCredentialEntityService.php::saveAsNewIfUnique::$credential' => 'Persistence entity object graph.',
        'src/Service/DB/WebAuthnCredentialEntityService.php::claimAssertion::$credentialId' => 'Internal numeric credential row ID.',
        'src/Controller/RegisterController.php::__construct::$passwordService' => 'Service object graph, not a password value.',
        'src/Controller/ShareLink/ShareLinkController.php::__construct::$shareLinkService' => 'Service object graph.',
        'src/Controller/ShareLink/ShareLinkController.php::deleteAction::$shareLinkId' => 'Internal numeric share-link ID.',
        'src/Controller/ProfileController.php::__construct::$apiKeyService' => 'Service object graph, not a key value.',
        'src/Controller/Shared/SharedExpenseCalculatorController.php::__construct::$shareLinkAccessService' => 'Service object graph.',
        'src/Controller/ProfilePasswordController.php::__construct::$passwordService' => 'Service object graph, not a password value.',
    ];

    private const string HIGH_CONFIDENCE_PARAMETER_PATTERN = '/password|apiKey|keyHash|token|share|secret|signature|challenge|assertion|credential|sessionId/i';

    public function testSensitiveParametersAreDeclaredOnParameters(): void
    {
        foreach (self::SENSITIVE_PARAMETERS as $methodName => $parameterNames) {
            [$className, $method] = explode('::', $methodName, 2);
            $reflection = new ReflectionMethod($className, $method);
            $parameters = [];
            foreach ($reflection->getParameters() as $parameter) {
                $parameters[$parameter->getName()] = $parameter;
            }
            foreach ($parameterNames as $parameterName) {
                self::assertArrayHasKey($parameterName, $parameters, "$methodName has no parameter \$$parameterName.");
                self::assertNotEmpty(
                    $parameters[$parameterName]->getAttributes(SensitiveParameter::class),
                    "$methodName parameter \$$parameterName must have #[SensitiveParameter].",
                );
            }
        }
    }

    public function testHighConfidenceSecretParametersAreAnnotatedOrExplicitlyExcluded(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(ROOT_DIR . '/src'),
        );
        $unannotated = [];
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relativePath = substr($file->getPathname(), strlen(ROOT_DIR) + 1);
            if ($relativePath === 'src/app.php') {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            self::assertIsString($contents);
            foreach ($this->findNamedFunctionParameters($contents) as $parameter) {
                if (preg_match(self::HIGH_CONFIDENCE_PARAMETER_PATTERN, $parameter['name']) !== 1) {
                    continue;
                }
                $key = $relativePath . '::' . $parameter['method'] . '::$' . $parameter['name'];
                if (array_key_exists($key, self::SOURCE_SCAN_EXCLUSIONS)) {
                    continue;
                }
                if (!$parameter['sensitive']) {
                    $unannotated[] = $key;
                }
            }
        }

        self::assertSame(
            [],
            $unannotated,
            "Unannotated high-confidence parameters:\n" . implode("\n", $unannotated),
        );
    }

    /**
     * @return list<array{method: string, name: string, sensitive: bool}>
     */
    private function findNamedFunctionParameters(string $source): array
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $parameters = [];
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_FUNCTION) {
                continue;
            }

            $previous = $i - 1;
            while ($previous >= 0
                && is_array($tokens[$previous])
                && in_array($tokens[$previous][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $previous--;
            }
            if ($previous >= 0 && is_array($tokens[$previous]) && $tokens[$previous][0] === T_USE) {
                continue;
            }

            $j = $i + 1;
            while ($j < $count
                && is_array($tokens[$j])
                && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $j++;
            }
            if ($j < $count && $tokens[$j] === '&') {
                $j++;
                while ($j < $count
                    && is_array($tokens[$j])
                    && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $j++;
                }
            }
            if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
                continue;
            }
            $method = $tokens[$j][1];
            while ($j < $count && $tokens[$j] !== '(') {
                $j++;
            }
            if ($j >= $count) {
                continue;
            }

            foreach ($this->parameterSegments($tokens, $j) as $segment) {
                $name = null;
                $sensitive = false;
                foreach ($segment as $parameterToken) {
                    if (!is_array($parameterToken)) {
                        continue;
                    }
                    if ($parameterToken[0] === T_VARIABLE && $name === null) {
                        $name = substr($parameterToken[1], 1);
                    }
                    if (($parameterToken[0] === T_STRING || $parameterToken[0] === T_NAME_FULLY_QUALIFIED)
                        && ltrim($parameterToken[1], '\\') === 'SensitiveParameter') {
                        $sensitive = true;
                    }
                }
                if ($name !== null) {
                    $parameters[] = [
                        'method' => $method,
                        'name' => $name,
                        'sensitive' => $sensitive,
                    ];
                }
            }
        }

        return $parameters;
    }

    /**
     * @return list<list<array{int, string, int}|string>>
     */
    private function parameterSegments(array $tokens, int $openingParenthesis): array
    {
        $count = count($tokens);
        $segments = [];
        $segment = [];
        $parentheses = 0;
        $brackets = 0;
        $braces = 0;
        for ($j = $openingParenthesis + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            $text = is_array($token) ? $token[1] : $token;
            if (is_array($token) && $token[0] === T_ATTRIBUTE) {
                $brackets++;
                $segment[] = $token;
                continue;
            }
            if ($text === '(') {
                $parentheses++;
                $segment[] = $token;
                continue;
            }
            if ($text === ')') {
                if ($parentheses === 0 && $brackets === 0 && $braces === 0) {
                    $segments[] = $segment;
                    break;
                }
                if ($parentheses > 0) {
                    $parentheses--;
                }
                $segment[] = $token;
                continue;
            }
            if ($text === '[') {
                $brackets++;
            } elseif ($text === ']' && $brackets > 0) {
                $brackets--;
            } elseif ($text === '{') {
                $braces++;
            } elseif ($text === '}' && $braces > 0) {
                $braces--;
            }
            if ($text === ',' && $parentheses === 0 && $brackets === 0 && $braces === 0) {
                $segments[] = $segment;
                $segment = [];
                continue;
            }
            $segment[] = $token;
        }

        return $segments;
    }
}
