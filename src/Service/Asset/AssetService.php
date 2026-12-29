<?php

declare(strict_types=1);

namespace SmolCms\Service\Asset;

use SmolCms\Service\Core\DeployedCommitHash;
use SmolCms\Service\File\FileSystemAccessService;

readonly class AssetService
{
    private const string HTML_SHELL_FILE = ROOT_DIR . '/private/assets/index.html';
    private const string COMMIT_HASH_META_NAME = 'smolcms-commit-hash';

    public function __construct(
        private FileSystemAccessService $fileSystemAccessService,
        private DeployedCommitHash $deployedCommitHash,
    )
    {
    }

    public function getHtmlShell(): string
    {
        $html = $this->fileSystemAccessService->readFile(self::HTML_SHELL_FILE);
        $commitHash = $this->deployedCommitHash->getHash();
        if ($commitHash === null) {
            return $html;
        }

        $metaTag = sprintf(
            '<meta name="%s" content="%s">',
            self::COMMIT_HASH_META_NAME,
            htmlspecialchars($commitHash, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );

        return str_replace('</head>', "    {$metaTag}\n</head>", $html);
    }
}
