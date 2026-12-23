<?php

declare(strict_types=1);

namespace SmolCms\TestUtils\Chromium;

use SmolCms\TestUtils\SimpleTestCase;

use function array_column;
use function getenv;
use function getmypid;
use function glob;
use function in_array;
use function is_array;
use function is_dir;
use function microtime;
use function rawurlencode;
use function rtrim;
use function usleep;

final class ChromiumBrowserTest extends SimpleTestCase
{
    public function testLaunchEvaluateEventsInputAndCleanup(): void
    {
        $home = self::requireHome();
        $profilePattern = self::profilePattern($home);
        $profilesBefore = glob($profilePattern) ?: [];

        $browser = ChromiumBrowser::launch();
        $profile = $browser->userDataDir();
        $pid = $browser->processId();
        self::assertStringStartsWith(rtrim($home, '/') . '/tmp/smolcms-chromium-', $profile);
        self::assertDirectoryExists($profile);
        self::assertTrue($browser->isRunning());
        self::assertStringContainsString('Chrome/', (string) ($browser->version()['product'] ?? ''));

        try {
            $targetsBefore = $browser->getTargets();
            self::assertNotEmpty($targetsBefore);

            $page = $browser->createPage();
            self::assertNotEmpty($page->sessionId());
            self::assertContains($page->targetId(), array_column($browser->getTargets(), 'targetId'));

            $defaultPage = $browser->defaultPage();
            self::assertNotSame($page->sessionId(), $defaultPage->sessionId());

            $page->sendCommand('Runtime.enable');
            $browser->clearEvents();

            $html = <<<'HTML'
<input id="field"><button id="button">Go</button>
<script>
window.typedEvents = [];
const field = document.getElementById('field');
field.addEventListener('beforeinput', event => window.typedEvents.push('beforeinput:' + event.inputType + ':' + event.isTrusted));
field.addEventListener('input', event => window.typedEvents.push('input:' + event.inputType + ':' + event.isTrusted));
window.clicks = 0;
window.clickTrusted = false;
document.getElementById('button').addEventListener('click', event => {
    window.clicks++;
    window.clickTrusted = event.isTrusted;
});
</script>
HTML;
            $page->navigate('data:text/html;charset=utf-8,' . rawurlencode($html));

            self::assertSame(3, $page->evaluate('1 + 2'));
            self::assertSame(
                ['answer' => 42, 'items' => [1, 2]],
                $page->evaluate('({answer: 42, items: [1, 2]})'),
            );
            self::assertSame(
                'later',
                $page->evaluate('new Promise(resolve => setTimeout(() => resolve("later"), 10))'),
            );
            $remoteObject = $page->evaluate('"raw"', returnByValue: false);
            self::assertIsArray($remoteObject);
            self::assertSame('string', $remoteObject['type'] ?? null);
            self::assertSame('raw', $remoteObject['value'] ?? null);

            $evaluationError = self::captureCdpException(
                static fn(): mixed => $page->evaluate('throw new Error("cdp-eval-boom")'),
            );
            self::assertStringContainsString('cdp-eval-boom', $evaluationError->getMessage());

            $page->evaluate('console.error("cdp-console-event", 7)');
            $consoleEvent = $page->waitForEvent(
                'Runtime.consoleAPICalled',
                static fn(array $event): bool => ($event['params']['type'] ?? null) === 'error'
                    && ($event['params']['args'][0]['value'] ?? null) === 'cdp-console-event',
                5.0,
            );
            self::assertSame($page->sessionId(), $consoleEvent['sessionId']);
            self::assertSame('cdp-console-event', $consoleEvent['params']['args'][0]['value'] ?? null);

            $events = $browser->takeEvents();
            self::assertIsArray($events);
            $browser->clearEvents();

            $page->evaluate('document.getElementById("field").focus(); "focused"');
            $page->sendCommand('Input.insertText', ['text' => 'hello']);
            self::assertSame(
                '{"value":"hello","events":["beforeinput:insertText:true","input:insertText:true"]}',
                $page->evaluate('JSON.stringify({value: document.getElementById("field").value, events: window.typedEvents})'),
            );

            $button = $page->evaluate(
                '(() => { const rect = document.getElementById("button").getBoundingClientRect(); '
                . 'return {x: rect.left + rect.width / 2, y: rect.top + rect.height / 2}; })()',
            );
            self::assertIsArray($button);
            self::assertArrayHasKey('x', $button);
            self::assertArrayHasKey('y', $button);
            $page->sendCommand('Input.dispatchMouseEvent', [
                'type' => 'mousePressed',
                'x' => $button['x'],
                'y' => $button['y'],
                'button' => 'left',
                'clickCount' => 1,
            ]);
            $page->sendCommand('Input.dispatchMouseEvent', [
                'type' => 'mouseReleased',
                'x' => $button['x'],
                'y' => $button['y'],
                'button' => 'left',
                'clickCount' => 1,
            ]);
            self::assertSame(1, $page->evaluate('window.clicks'));
            self::assertTrue($page->evaluate('window.clickTrusted'));

            $browser->closePages();
            self::assertTrue($browser->isRunning());
            $extraPage = $browser->createPage();
            $extraTargetId = $extraPage->targetId();
            $browser->closePages();
            self::assertTrue($browser->isRunning());
            $deadline = microtime(true) + 2.0;
            do {
                $targetIds = array_column($browser->getTargets(), 'targetId');
                if (!in_array($extraTargetId, $targetIds, true)) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertNotContains($extraTargetId, $targetIds);
        } finally {
            $browser->close();
        }

        self::assertFalse($browser->isRunning());
        self::assertDirectoryDoesNotExist($profile);
        self::assertFalse(is_dir('/proc/' . $pid));
        self::assertIsString($browser->stdout());
        self::assertIsString($browser->stderr());
        self::assertSame($profilesBefore, glob($profilePattern) ?: []);

        $browser->close();
        self::assertFalse($browser->isRunning());
    }

    public function testEvaluateTimeoutThrowsCdpException(): void
    {
        $browser = ChromiumBrowser::launch();
        $profile = $browser->userDataDir();
        $pid = $browser->processId();
        try {
            $page = $browser->createPage();
            $startedAt = microtime(true);
            $exception = self::captureCdpException(
                static fn(): mixed => $page->evaluate('new Promise(() => {})', timeout: 0.25),
            );
            self::assertStringContainsString('Runtime.evaluate', $exception->getMessage());
            self::assertStringContainsString('timed out', $exception->getMessage());
            self::assertGreaterThanOrEqual(0.2, microtime(true) - $startedAt);
        } finally {
            $browser->close();
        }

        self::assertDirectoryDoesNotExist($profile);
        self::assertFalse(is_dir('/proc/' . $pid));
    }

    public function testLaunchFailureReportsErrorAndCleansProfile(): void
    {
        $home = self::requireHome();
        $profilePattern = self::profilePattern($home);
        $profilesBefore = glob($profilePattern) ?: [];

        $exception = self::captureCdpException(
            static fn(): mixed => ChromiumBrowser::launch(binary: PHP_BINARY, launchTimeout: 2.0),
        );
        self::assertStringContainsString('Browser.getVersion', $exception->getMessage());
        self::assertStringContainsString('process exited with code 1', $exception->getMessage());
        self::assertStringContainsString('stderr:', $exception->getMessage());
        self::assertSame($profilesBefore, glob($profilePattern) ?: []);
    }

    public function testShutdownTerminatesUnresponsiveProcess(): void
    {
        $transport = CdpPipeTransport::start([PHP_BINARY, '-r', 'sleep(30);'], 1.0);
        try {
            self::assertTrue($transport->isRunning());
            self::assertGreaterThan(0, $transport->processId());
            $startedAt = microtime(true);
            $transport->shutdown();
            self::assertLessThan(2.0, microtime(true) - $startedAt);
            self::assertFalse($transport->isRunning());
        } finally {
            $transport->shutdown();
        }
        $transport->shutdown();
        self::assertFalse($transport->isRunning());
    }

    private static function requireHome(): string
    {
        $home = getenv('HOME');
        self::assertIsString($home);
        self::assertNotSame('', $home);
        return $home;
    }

    private static function profilePattern(string $home): string
    {
        return rtrim($home, '/') . '/tmp/smolcms-chromium-' . getmypid() . '-*';
    }

    private static function captureCdpException(callable $operation): CdpException
    {
        try {
            $operation();
        } catch (CdpException $exception) {
            return $exception;
        }
        self::fail('Expected CdpException to be thrown.');
    }
}
