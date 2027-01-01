<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\Startup;

use SmolCms\Exception\ClientVersionMismatchException;
use SmolCms\Service\Core\ContextService;
use SmolCms\Service\Core\DeployedCommitHash;
use SmolCms\Service\Core\RequestInput;

/**
 * Rejects stale browser builds before session state is resumed or mutated.
 *
 * Runs before request mapping, so it reads the raw server variable from the
 * shared request input snapshot. The presented value is untrusted input: it
 * is never included in an exception message or log message.
 */
readonly class CheckClientVersionStartupAction implements StartupAction
{
    public const string SERVER_VARIABLE = 'HTTP_X_SMOLCMS_COMMIT_HASH';
    private const int MAX_HASH_LENGTH = 40;

    public function __construct(
        private DeployedCommitHash $deployedCommitHash,
        private ContextService $contextService,
        private RequestInput $requestInput,
    )
    {
    }

    public function runAction(): void
    {
        if ($this->contextService->isCliMode()) {
            return;
        }

        $deployedHash = $this->deployedCommitHash->getHash();
        if ($deployedHash === null) {
            return;
        }

        $serverVariables = $this->requestInput->getServer();
        if (!array_key_exists(self::SERVER_VARIABLE, $serverVariables)) {
            return;
        }
        $presented = $serverVariables[self::SERVER_VARIABLE];
        if ($presented === null) {
            return;
        }
        if (!is_string($presented)) {
            throw new ClientVersionMismatchException();
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $presented) === 1) {
            throw new ClientVersionMismatchException();
        }

        $hash = trim($presented);
        if ($hash === '') {
            return;
        }
        if (strlen($hash) > self::MAX_HASH_LENGTH
            || preg_match(DeployedCommitHash::HASH_PATTERN, $hash) !== 1
            || !hash_equals($deployedHash, $hash)) {
            throw new ClientVersionMismatchException();
        }
    }
}
