<?php

declare(strict_types=1);

namespace SmolCms\Service\Core\CliCommand;

use SmolCms\Data\Constant\CliCommandFlag;
use SmolCms\Service\Asset\AssetVersioningService;

final readonly class VersionAssetsExecutor implements CliCommandExecutor
{
    public function __construct(
        private AssetVersioningService $assetVersioningService,
    ) {
    }

    public function handles(): CliCommandFlag
    {
        return CliCommandFlag::VERSION_ASSETS;
    }

    public function helptext(): string
    {
        return 'Append the deployed commit hash (?v=...) to local JavaScript and CSS asset URLs.';
    }

    public function execute(array $arguments, bool $noconfirm = false): void
    {
        $result = $this->assetVersioningService->versionAssets();
        if (!$result['enabled']) {
            echo "SMOLCMS_COMMIT_HASH is empty; asset URLs were left unversioned.\n";
            return;
        }

        $urlLabel = $result['urlsVersioned'] === 1 ? 'URL' : 'URLs';
        $fileLabel = $result['filesUpdated'] === 1 ? 'file' : 'files';
        echo "Versioned {$result['urlsVersioned']} asset $urlLabel across {$result['filesUpdated']} $fileLabel.\n";
    }
}
