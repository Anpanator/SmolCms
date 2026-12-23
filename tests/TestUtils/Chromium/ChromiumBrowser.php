<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\Chromium;

use InvalidArgumentException;
use SmolCms\TestUtils\FileSystemTestUtils;
use Throwable;

use function array_values;
use function bin2hex;
use function clearstatcache;
use function explode;
use function file_exists;
use function getenv;
use function getmypid;
use function implode;
use function is_array;
use function is_dir;
use function is_executable;
use function is_file;
use function is_link;
use function is_string;
use function mkdir;
use function random_bytes;
use function register_shutdown_function;
use function rtrim;
use function spl_object_id;
use function str_starts_with;

/**
 * Test helper for launching headless Chromium and talking CDP over --remote-debugging-pipe.
 *
 * Each browser owns a unique scratch profile under ~/tmp (never /tmp) and
 * cleans it up together with the Chromium process in close(), even on launch
 * or assertion failures. Use it in a try/finally block:
 *
 *     $browser = ChromiumBrowser::launch();
 *     try {
 *         $page = $browser->createPage('data:text/html,<h1>Hi</h1>');
 *         self::assertSame('Hi', $page->evaluate('document.querySelector("h1").textContent'));
 *     } finally {
 *         $browser->close();
 *     }
 *
 * Browser-level commands (for example Browser.grantPermissions or
 * Target.getTargets) go through sendCommand(); target-scoped commands go
 * through CdpPage::sendCommand(). Protocol events are buffered automatically
 * and can be read with takeEvents() or waitForEvent().
 */
final class ChromiumBrowser
{
    private const string SCRATCH_PREFIX = 'smolcms-chromium-';
    private const float CLOSE_PROTOCOL_TIMEOUT = 2.0;
    private const float CLOSE_EXIT_TIMEOUT = 2.0;
    private const float FORCE_KILL_TIMEOUT = 1.0;

    /** @var array<int, self> */
    private static array $activeBrowsers = [];
    private static bool $shutdownRegistered = false;

    private bool $closed = false;

    /** @var array<string, CdpPage> */
    private array $pages = [];
    private ?CdpPage $defaultPage = null;

    /** @var array<string, mixed> */
    private array $version = [];

    private function __construct(
        private CdpPipeTransport $transport,
        private string $userDataDir,
    ) {
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (Throwable) {
            // Destructors must not throw.
        }
    }

    /**
     * Launches Chromium with a dedicated test profile and waits for CDP readiness.
     *
     * @param list<string> $extraArguments Additional Chromium flags such as --window-size=1280,720.
     */
    public static function launch(
        array $extraArguments = [],
        ?string $binary = null,
        float $commandTimeout = 10.0,
        float $launchTimeout = 15.0,
    ): self {
        if ($commandTimeout <= 0.0) {
            throw new InvalidArgumentException('The CDP command timeout must be greater than zero.');
        }
        if ($launchTimeout <= 0.0) {
            throw new InvalidArgumentException('The Chromium launch timeout must be greater than zero.');
        }
        foreach ($extraArguments as $argument) {
            if (!is_string($argument)) {
                throw new InvalidArgumentException('Chromium extra arguments must be strings.');
            }
        }

        $binary ??= self::findChromiumBinary();
        if ($binary === null) {
            throw new CdpException(
                'No Chromium binary found. Set CHROMIUM_BINARY or install chromium so it is on PATH.',
            );
        }
        if (!is_file($binary) || !is_executable($binary)) {
            throw new CdpException('Chromium binary is not executable: ' . $binary);
        }

        $userDataDir = self::createUserDataDir();
        $tempDir = $userDataDir . '/tmp';
        if (!mkdir($tempDir, 0700) && !is_dir($tempDir)) {
            self::removeUserDataDirBestEffort($userDataDir);
            throw new CdpException('Could not create the Chromium temporary directory: ' . $tempDir);
        }
        $environment = getenv();
        if (!is_array($environment)) {
            $environment = [];
        }
        $environment['TMPDIR'] = $tempDir;
        $environment['TMP'] = $tempDir;
        $environment['TEMP'] = $tempDir;

        $command = [
            $binary,
            '--headless=new',
            '--no-sandbox',
            '--disable-gpu',
            '--allow-file-access-from-files',
            '--mute-audio',
            '--no-first-run',
            '--no-default-browser-check',
            '--remote-debugging-pipe',
            '--user-data-dir=' . $userDataDir,
            ...$extraArguments,
            'about:blank',
        ];

        try {
            $transport = CdpPipeTransport::start($command, $commandTimeout, $environment);
        } catch (Throwable $error) {
            self::removeUserDataDirBestEffort($userDataDir);
            throw $error instanceof CdpException
                ? $error
                : new CdpException('Could not start Chromium: ' . $error->getMessage(), 0, $error);
        }

        $browser = new self($transport, $userDataDir);
        try {
            $browser->version = $transport->sendCommand('Browser.getVersion', [], null, $launchTimeout);
            self::registerActiveBrowser($browser);
            return $browser;
        } catch (Throwable $error) {
            try {
                $browser->close();
            } catch (Throwable) {
                self::removeUserDataDirBestEffort($userDataDir);
            }
            throw $error instanceof CdpException
                ? $error
                : new CdpException('Chromium CDP readiness failed: ' . $error->getMessage(), 0, $error);
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        unset(self::$activeBrowsers[spl_object_id($this)]);

        $errors = [];
        try {
            if ($this->transport->isRunning()) {
                try {
                    $this->transport->sendCommand('Browser.close', [], null, self::CLOSE_PROTOCOL_TIMEOUT);
                } catch (CdpException) {
                    // The process may exit before its Browser.close response reaches us.
                }
                if (!$this->transport->waitForExit(self::CLOSE_EXIT_TIMEOUT)) {
                    $this->transport->terminate();
                    if (!$this->transport->waitForExit(self::FORCE_KILL_TIMEOUT)) {
                        $this->transport->terminate(9);
                        $this->transport->waitForExit(self::FORCE_KILL_TIMEOUT);
                    }
                }
            }
        } catch (Throwable $error) {
            $errors[] = $error;
        }

        try {
            $this->transport->shutdown();
        } catch (Throwable $error) {
            $errors[] = $error;
        }

        try {
            $this->removeUserDataDir();
        } catch (Throwable $error) {
            $errors[] = $error;
        }

        if ($errors !== []) {
            $messages = [];
            foreach ($errors as $error) {
                $messages[] = $error->getMessage();
            }
            throw new CdpException(
                'Failed to close Chromium cleanly: ' . implode('; ', $messages),
                0,
                $errors[0],
            );
        }
    }

    public function isRunning(): bool
    {
        return !$this->closed && $this->transport->isRunning();
    }

    public function processId(): int
    {
        return $this->transport->processId();
    }

    public function userDataDir(): string
    {
        return $this->userDataDir;
    }

    /** @return array<string, mixed> */
    public function version(): array
    {
        return $this->version;
    }

    public function stdout(): string
    {
        return $this->transport->stdout();
    }

    public function stderr(): string
    {
        return $this->transport->stderr();
    }

    /**
     * Sends a browser-level or session-level CDP command.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function sendCommand(
        string $method,
        array $params = [],
        ?string $sessionId = null,
        ?float $timeout = null,
    ): array {
        if ($this->closed) {
            throw new CdpException('The Chromium browser is closed.');
        }
        return $this->transport->sendCommand($method, $params, $sessionId, $timeout);
    }

    /** @return list<array<string, mixed>> */
    public function getTargets(): array
    {
        $result = $this->sendCommand('Target.getTargets');
        $targets = $result['targetInfos'] ?? [];
        return is_array($targets) ? array_values($targets) : [];
    }

    /** Attaches to the initial page target, creating one if none exists. */
    public function defaultPage(): CdpPage
    {
        if ($this->defaultPage !== null) {
            return $this->defaultPage;
        }

        foreach ($this->getTargets() as $target) {
            $targetId = $target['targetId'] ?? null;
            if (($target['type'] ?? null) === 'page' && is_string($targetId) && $targetId !== '') {
                $this->defaultPage = $this->attachToTarget($targetId);
                return $this->defaultPage;
            }
        }

        $this->defaultPage = $this->createPage();
        return $this->defaultPage;
    }

    /**
     * Creates a new page target, attaches a flat CDP session and optionally navigates it.
     */
    public function createPage(?string $url = null, float $timeout = 10.0): CdpPage
    {
        $result = $this->sendCommand('Target.createTarget', ['url' => 'about:blank'], null, $timeout);
        $targetId = $result['targetId'] ?? null;
        if (!is_string($targetId) || $targetId === '') {
            throw new CdpException('Target.createTarget did not return a targetId.');
        }

        $page = $this->attachToTarget($targetId);
        if ($url !== null && $url !== 'about:blank') {
            $page->navigate($url, $timeout);
        }
        return $page;
    }

    public function attachToTarget(string $targetId): CdpPage
    {
        if (isset($this->pages[$targetId])) {
            return $this->pages[$targetId];
        }

        $result = $this->sendCommand('Target.attachToTarget', [
            'targetId' => $targetId,
            'flatten' => true,
        ]);
        $sessionId = $result['sessionId'] ?? null;
        if (!is_string($sessionId) || $sessionId === '') {
            throw new CdpException('Target.attachToTarget did not return a sessionId.');
        }

        $page = new CdpPage($this, $targetId, $sessionId);
        $this->pages[$targetId] = $page;
        return $page;
    }

    public function closePage(CdpPage $page): void
    {
        if ($page->browser() !== $this) {
            throw new InvalidArgumentException('The page belongs to another ChromiumBrowser instance.');
        }
        if ($this->closed) {
            return;
        }

        try {
            $this->sendCommand('Target.closeTarget', ['targetId' => $page->targetId()]);
        } finally {
            unset($this->pages[$page->targetId()]);
            if ($this->defaultPage === $page) {
                $this->defaultPage = null;
            }
        }
    }

    /** Closes every attached page target while keeping the browser process alive. */
    public function closePages(): void
    {
        if ($this->closed) {
            return;
        }
        foreach (array_values($this->pages) as $page) {
            $page->close();
        }
    }

    /** @return list<array{method: string, params: array<string, mixed>, sessionId: ?string}> */
    public function takeEvents(): array
    {
        return $this->transport->takeEvents();
    }

    /**
     * Waits for and removes the first buffered event matching the method and predicate.
     *
     * @param (callable(array{method: string, params: array<string, mixed>, sessionId: ?string}): bool)|null $predicate
     * @return array{method: string, params: array<string, mixed>, sessionId: ?string}
     */
    public function waitForEvent(string $method, ?callable $predicate = null, float $timeout = 5.0): array
    {
        return $this->transport->waitForEvent($method, $predicate, $timeout);
    }

    public function clearEvents(): void
    {
        $this->transport->clearEvents();
    }

    private static function findChromiumBinary(): ?string
    {
        $envBinary = getenv('CHROMIUM_BINARY');
        if (is_string($envBinary) && $envBinary !== '' && is_executable($envBinary)) {
            return $envBinary;
        }

        $path = getenv('PATH');
        if (!is_string($path) || $path === '') {
            return null;
        }
        foreach (explode(PATH_SEPARATOR, $path) as $directory) {
            if ($directory === '') {
                continue;
            }
            $candidate = rtrim($directory, '/') . '/chromium';
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private static function createUserDataDir(): string
    {
        $home = getenv('HOME');
        if (!is_string($home) || $home === '' || !str_starts_with($home, '/')) {
            throw new CdpException('HOME must be an absolute path to create a Chromium test profile directory.');
        }

        $scratchRoot = rtrim($home, '/') . '/tmp';
        if (!is_dir($scratchRoot) && !mkdir($scratchRoot, 0777, true) && !is_dir($scratchRoot)) {
            throw new CdpException('Could not create the Chromium scratch directory: ' . $scratchRoot);
        }

        do {
            $userDataDir = $scratchRoot
                . '/'
                . self::SCRATCH_PREFIX
                . getmypid()
                . '-'
                . bin2hex(random_bytes(8));
        } while (file_exists($userDataDir));

        if (!mkdir($userDataDir, 0700) && !is_dir($userDataDir)) {
            throw new CdpException('Could not create the Chromium profile directory: ' . $userDataDir);
        }
        return $userDataDir;
    }

    private function removeUserDataDir(): void
    {
        $path = $this->userDataDir;
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (!str_starts_with($path, rtrim((string) getenv('HOME'), '/') . '/tmp/' . self::SCRATCH_PREFIX)) {
            throw new CdpException('Refusing to remove a directory outside the Chromium scratch area: ' . $path);
        }
        FileSystemTestUtils::removeDirectoryRecursive($path);
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            throw new CdpException('Could not remove the Chromium profile directory: ' . $path);
        }
    }

    private static function removeUserDataDirBestEffort(string $userDataDir): void
    {
        if (!file_exists($userDataDir) && !is_link($userDataDir)) {
            return;
        }
        try {
            FileSystemTestUtils::removeDirectoryRecursive($userDataDir);
        } catch (Throwable) {
            // Best effort during launch failure cleanup.
        }
    }

    private static function registerActiveBrowser(self $browser): void
    {
        self::$activeBrowsers[spl_object_id($browser)] = $browser;
        if (self::$shutdownRegistered) {
            return;
        }

        self::$shutdownRegistered = true;
        register_shutdown_function(static function (): void {
            foreach (array_values(self::$activeBrowsers) as $activeBrowser) {
                try {
                    $activeBrowser->close();
                } catch (Throwable) {
                    // Best effort at PHP shutdown.
                }
            }
        });
    }
}
