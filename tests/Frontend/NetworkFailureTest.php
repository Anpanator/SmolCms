<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use SmolCms\TestUtils\Chromium\CdpPage;
use SmolCms\TestUtils\Chromium\ChromiumBrowser;
use SmolCms\TestUtils\Chromium\FixtureAppServer;
use SmolCms\TestUtils\SimpleTestCase;

use function is_dir;
use function is_float;
use function is_int;
use function is_string;
use function json_encode;
use function microtime;
use function parse_url;
use function sprintf;
use function usleep;

final class NetworkFailureTest extends SimpleTestCase
{
    private const float WAIT_TIMEOUT = 5.0;
    private const int POLL_INTERVAL_MICROSECONDS = 20_000;

    public function testOfflineProfileAndSettingsRequestsShowErrorsAndRecover(): void
    {
        self::withApp(function (FixtureAppServer $server, CdpPage $page): void {
            self::openHome($page, $server);
            $page->sendCommand('Network.enable');
            self::setOffline($page, true);
            $page->browser()->clearEvents();

            self::openSettingsViaApp($page);
            $failure = self::waitForFailedRequest($page, '/api/profile');
            self::assertStringContainsString('ERR_INTERNET_DISCONNECTED', self::stringParam($failure, 'errorText'));
            self::assertProfileUnavailable($page);

            // A retry while still offline must leave the retry control usable.
            $page->browser()->clearEvents();
            self::clickSelector($page, '.profile-api-key-retry-button');
            $retryFailure = self::waitForFailedRequest($page, '/api/profile');
            self::assertStringContainsString('ERR_INTERNET_DISCONNECTED', self::stringParam($retryFailure, 'errorText'));
            self::assertProfileUnavailable($page);

            $page->evaluate(
                '(() => { document.querySelector(\'input[name="displayName"]\').value = "Offline Name"; '
                . 'document.querySelector(".profile-page form.form").requestSubmit(); })()',
            );
            $settingsFailure = self::waitForFailedRequest($page, '/settings');
            self::assertStringContainsString('ERR_INTERNET_DISCONNECTED', self::stringParam($settingsFailure, 'errorText'));
            self::assertFormMessage($page, 'Something went wrong. Please try again.', 'form-message--error');

            self::setOffline($page, false);
            $page->browser()->clearEvents();
            self::clickSelector($page, '.profile-api-key-retry-button');
            self::assertSame(200, self::waitForSuccessfulResponse($page, '/api/profile'));
            self::assertProfileAvailable($page);

            $page->browser()->clearEvents();
            $page->evaluate('document.querySelector(".profile-page form.form").requestSubmit()');
            self::assertSame(200, self::waitForSuccessfulResponse($page, '/settings'));
            self::assertFormMessage($page, 'Display name updated.', 'form-message--success');
        });
    }

    public function testBlockedProfileRequestShowsErrorAndRecoversAfterUnblock(): void
    {
        self::withApp(function (FixtureAppServer $server, CdpPage $page): void {
            self::openHome($page, $server);
            $page->sendCommand('Network.enable');
            $page->sendCommand('Network.setBlockedURLs', ['urls' => ['*/api/profile*']]);
            $page->browser()->clearEvents();

            self::openSettingsViaApp($page);
            $failure = self::waitForFailedRequest($page, '/api/profile');
            self::assertSame('inspector', self::stringParam($failure, 'blockedReason'));
            self::assertProfileUnavailable($page);

            $page->sendCommand('Network.setBlockedURLs', ['urls' => []]);
            $page->browser()->clearEvents();
            self::clickSelector($page, '.profile-api-key-retry-button');
            self::assertSame(200, self::waitForSuccessfulResponse($page, '/api/profile'));
            self::assertProfileAvailable($page);
        });
    }

    public function testBlockedSessionRequestShowsStartupErrorPanelAndReloadRecovers(): void
    {
        self::withApp(function (FixtureAppServer $server, CdpPage $page): void {
            $page->sendCommand('Network.enable');
            $page->sendCommand('Network.setBlockedURLs', ['urls' => ['*/api/session*']]);
            $page->browser()->clearEvents();

            $page->navigate($server->url('/'));
            $failure = self::waitForFailedRequest($page, '/api/session');
            self::assertSame('inspector', self::stringParam($failure, 'blockedReason'));

            $panel = self::waitForStartupErrorPanel($page);
            self::assertSame('alert', $panel['role']);
            self::assertSame('assertive', $panel['ariaLive']);
            self::assertSame('Something went wrong', $panel['title']);
            self::assertSame(
                'The page could not be displayed. Reload the page to try again.',
                $panel['text'],
            );
            self::assertSame('Reload', $panel['reloadText']);
            self::assertFalse($panel['reloadHidden']);
            self::assertSame(1, $panel['appChildren']);
            self::assertFalse($panel['hasNav']);
            self::assertFalse($panel['hasViewContainer']);

            $page->sendCommand('Network.setBlockedURLs', ['urls' => []]);
            $page->browser()->clearEvents();
            self::clickSelector($page, '.error-boundary-reload');
            $page->waitForEvent('Page.loadEventFired', null, self::WAIT_TIMEOUT);
            self::assertSame(200, self::waitForSuccessfulResponse($page, '/api/session'));
            self::waitForText($page, '.grid-status', 'No images uploaded yet.');
            self::assertNull($page->evaluate('document.querySelector(".error-boundary")'));
            self::assertSame(
                'Test Wizard',
                $page->evaluate('document.querySelector(".account-menu > .nav-submenu-trigger")?.textContent ?? null'),
            );
        });
    }

    /**
     * @param callable(FixtureAppServer, CdpPage): void $test
     */
    private static function withApp(callable $test): void
    {
        $server = FixtureAppServer::start();
        $serverPid = $server->processId();
        $browser = null;
        $profile = null;
        $pid = null;
        try {
            try {
                $browser = ChromiumBrowser::launch();
                $profile = $browser->userDataDir();
                $pid = $browser->processId();
                $test($server, $browser->createPage());
            } finally {
                if ($browser !== null) {
                    $browser->close();
                }
            }
        } finally {
            $server->close();
        }

        self::assertNotNull($browser);
        self::assertFalse($browser->isRunning());
        self::assertIsString($profile);
        self::assertDirectoryDoesNotExist($profile);
        self::assertIsInt($pid);
        self::assertFalse(is_dir('/proc/' . $pid));
        self::assertFalse(is_dir('/proc/' . $serverPid));
        self::assertFalse($server->isRunning());
    }

    private static function openHome(CdpPage $page, FixtureAppServer $server): void
    {
        $page->navigate($server->url('/'));
        self::waitForText($page, '.grid-status', 'No images uploaded yet.');
        self::assertSame(
            'Test Wizard',
            $page->evaluate('document.querySelector(".account-menu > .nav-submenu-trigger")?.textContent ?? null'),
        );
        self::assertSame(
            'Home · SmolCms',
            $page->evaluate('document.title'),
        );
    }

    private static function setOffline(CdpPage $page, bool $offline): void
    {
        $page->sendCommand('Network.emulateNetworkConditions', [
            'offline' => $offline,
            'latency' => 0,
            'downloadThroughput' => $offline ? 0 : -1,
            'uploadThroughput' => $offline ? 0 : -1,
        ]);
    }

    /**
     * Navigates through the SPA's own internal-link handler so the document
     * stays loaded while the API request runs under the network condition.
     */
    private static function openSettingsViaApp(CdpPage $page): void
    {
        $page->evaluate('document.querySelector(\'.account-submenu a[href="/settings"]\').click()');
        self::waitFor(
            $page,
            'location.pathname === "/settings" && document.querySelector(".profile-page") !== null',
            'settings view navigation',
        );
    }

    /** @return array<string, mixed> */
    private static function waitForFailedRequest(CdpPage $page, string $expectedPath): array
    {
        $requestId = self::waitForRequestId($page, $expectedPath);
        $failure = $page->waitForEvent(
            'Network.loadingFailed',
            static fn (array $event): bool => ($event['params']['requestId'] ?? null) === $requestId,
            self::WAIT_TIMEOUT,
        );
        $params = $failure['params'];
        self::assertIsArray($params);
        return $params;
    }

    private static function waitForSuccessfulResponse(CdpPage $page, string $expectedPath): int
    {
        $requestId = self::waitForRequestId($page, $expectedPath);
        $response = $page->waitForEvent(
            'Network.responseReceived',
            static fn (array $event): bool => ($event['params']['requestId'] ?? null) === $requestId,
            self::WAIT_TIMEOUT,
        );
        $status = $response['params']['response']['status'] ?? null;
        self::assertIsInt($status);
        return $status;
    }

    private static function waitForRequestId(CdpPage $page, string $expectedPath): string
    {
        $request = $page->waitForEvent(
            'Network.requestWillBeSent',
            static function (array $event) use ($expectedPath): bool {
                $url = $event['params']['request']['url'] ?? null;
                if (!is_string($url)) {
                    return false;
                }
                return parse_url($url, PHP_URL_PATH) === $expectedPath;
            },
            self::WAIT_TIMEOUT,
        );
        $requestId = $request['params']['requestId'] ?? null;
        self::assertIsString($requestId);
        return $requestId;
    }

    /** @return array<string, mixed> */
    private static function waitForProfileState(CdpPage $page, string $state): array
    {
        $expression = match ($state) {
            'unavailable' => <<<'JS'
(() => {
    const profile = document.querySelector('.profile-page');
    const apiKey = profile?.querySelector('.profile-api-key');
    const message = apiKey?.querySelector('.form-message');
    const retry = apiKey?.querySelector('.profile-api-key-retry-button');
    const generate = apiKey?.querySelector('.profile-api-key-generate-button');
    const deleteButton = apiKey?.querySelector('.profile-api-key-delete-button');
    const suggestions = profile?.querySelector('input[name="approvedTagSuggestions"]');
    const recent = profile?.querySelector('.profile-recent-uploads-status');
    if (!apiKey || !message || !retry || !generate || !deleteButton || !suggestions || !recent) return null;
    if (message.hidden || retry.hidden || retry.disabled) return null;
    if (generate.textContent !== 'API key status unavailable' || !generate.disabled) return null;
    return {
        message: message.textContent,
        retryHidden: retry.hidden,
        retryDisabled: retry.disabled,
        generateText: generate.textContent,
        generateDisabled: generate.disabled,
        deleteHidden: deleteButton.hidden,
        suggestionsValue: suggestions.value,
        recentText: recent.textContent,
    };
})()
JS,
            'available' => <<<'JS'
(() => {
    const profile = document.querySelector('.profile-page');
    const apiKey = profile?.querySelector('.profile-api-key');
    const message = apiKey?.querySelector('.form-message');
    const retry = apiKey?.querySelector('.profile-api-key-retry-button');
    const generate = apiKey?.querySelector('.profile-api-key-generate-button');
    const deleteButton = apiKey?.querySelector('.profile-api-key-delete-button');
    const suggestions = profile?.querySelector('input[name="approvedTagSuggestions"]');
    const recent = profile?.querySelector('.profile-recent-uploads-status');
    if (!apiKey || !message || !retry || !generate || !deleteButton || !suggestions || !recent) return null;
    if (!message.hidden || !retry.hidden || retry.disabled || generate.disabled) return null;
    if (generate.textContent !== 'Generate API key' || suggestions.value !== '4') return null;
    if (recent.textContent !== 'No uploads yet.') return null;
    return {
        messageHidden: message.hidden,
        retryHidden: retry.hidden,
        retryDisabled: retry.disabled,
        generateText: generate.textContent,
        generateDisabled: generate.disabled,
        deleteHidden: deleteButton.hidden,
        suggestionsValue: suggestions.value,
        recentText: recent.textContent,
    };
})()
JS,
            default => throw new \InvalidArgumentException('Unknown profile state: ' . $state),
        };

        $result = self::waitFor($page, $expression, 'profile ' . $state . ' state');
        self::assertIsArray($result);
        return $result;
    }

    /** @return array<string, mixed> */
    private static function assertProfileUnavailable(CdpPage $page): array
    {
        $state = self::waitForProfileState($page, 'unavailable');
        self::assertSame(
            'Could not check whether an API key exists. Retry before changing the key.',
            $state['message'],
        );
        self::assertFalse($state['retryHidden']);
        self::assertFalse($state['retryDisabled']);
        self::assertSame('API key status unavailable', $state['generateText']);
        self::assertTrue($state['generateDisabled']);
        self::assertTrue($state['deleteHidden']);
        self::assertSame('Unavailable', $state['suggestionsValue']);
        self::assertSame('Recent uploads are unavailable.', $state['recentText']);
        return $state;
    }

    /** @return array<string, mixed> */
    private static function assertProfileAvailable(CdpPage $page): array
    {
        $state = self::waitForProfileState($page, 'available');
        self::assertTrue($state['messageHidden']);
        self::assertTrue($state['retryHidden']);
        self::assertFalse($state['retryDisabled']);
        self::assertSame('Generate API key', $state['generateText']);
        self::assertFalse($state['generateDisabled']);
        self::assertTrue($state['deleteHidden']);
        self::assertSame('4', $state['suggestionsValue']);
        self::assertSame('No uploads yet.', $state['recentText']);
        return $state;
    }

    private static function assertFormMessage(CdpPage $page, string $expectedText, string $expectedClass): void
    {
        $quotedText = json_encode($expectedText, JSON_THROW_ON_ERROR);
        $quotedClass = json_encode($expectedClass, JSON_THROW_ON_ERROR);
        $expression = sprintf(<<<'JS'
(() => {
    const message = document.querySelector('.profile-page form.form .form-message');
    if (!message || message.hidden) return null;
    if (message.textContent !== %s || !message.classList.contains(%s)) return null;
    return {
        text: message.textContent,
        className: message.className,
        hidden: message.hidden,
    };
})()
JS, $quotedText, $quotedClass);
        $state = self::waitFor($page, $expression, 'form message ' . $expectedText);
        self::assertIsArray($state);
        self::assertSame($expectedText, $state['text']);
        self::assertFalse($state['hidden']);
        self::assertStringContainsString($expectedClass, self::stringParam($state, 'className'));
    }

    /** @return array<string, mixed> */
    private static function waitForStartupErrorPanel(CdpPage $page): array
    {
        $state = self::waitFor($page, <<<'JS'
(() => {
    const panel = document.querySelector('.error-boundary');
    if (!panel) return null;
    const reload = panel.querySelector('.error-boundary-reload');
    if (!reload) return null;
    return {
        role: panel.getAttribute('role'),
        ariaLive: panel.getAttribute('aria-live'),
        title: panel.querySelector('.page-title')?.textContent ?? null,
        text: panel.querySelector('.not-found-text')?.textContent ?? null,
        reloadText: reload.textContent,
        reloadHidden: reload.hidden,
        appChildren: document.getElementById('app')?.children.length ?? -1,
        hasNav: document.querySelector('.top-nav') !== null,
        hasViewContainer: document.querySelector('.view-container') !== null,
    };
})()
JS, 'startup error panel');
        self::assertIsArray($state);
        return $state;
    }

    private static function waitForText(CdpPage $page, string $selector, string $expected): void
    {
        $expression = sprintf(
            '(() => { const node = document.querySelector(%s); return node?.textContent === %s; })()',
            json_encode($selector, JSON_THROW_ON_ERROR),
            json_encode($expected, JSON_THROW_ON_ERROR),
        );
        self::waitFor($page, $expression, sprintf('%s text %s', $selector, $expected));
    }

    private static function clickSelector(CdpPage $page, string $selector): void
    {
        $expression = sprintf(<<<'JS'
(() => {
    const element = document.querySelector(%s);
    if (!element) return null;
    element.scrollIntoView({block: 'center', inline: 'center'});
    const rect = element.getBoundingClientRect();
    if (rect.width === 0 || rect.height === 0) return null;
    return {x: rect.left + rect.width / 2, y: rect.top + rect.height / 2};
})()
JS, json_encode($selector, JSON_THROW_ON_ERROR));
        $point = self::waitFor($page, $expression, 'clickable ' . $selector);
        self::assertIsArray($point);
        $x = $point['x'] ?? null;
        $y = $point['y'] ?? null;
        self::assertTrue(is_int($x) || is_float($x), 'The click target x coordinate must be numeric.');
        self::assertTrue(is_int($y) || is_float($y), 'The click target y coordinate must be numeric.');
        foreach (['mousePressed', 'mouseReleased'] as $type) {
            $page->sendCommand('Input.dispatchMouseEvent', [
                'type' => $type,
                'x' => $x,
                'y' => $y,
                'button' => 'left',
                'clickCount' => 1,
            ]);
        }
    }

    private static function waitFor(CdpPage $page, string $expression, string $description): mixed
    {
        $deadline = microtime(true) + self::WAIT_TIMEOUT;
        while (true) {
            $value = $page->evaluate($expression);
            if ($value !== null && $value !== false) {
                return $value;
            }
            if (microtime(true) >= $deadline) {
                self::fail(sprintf(
                    'Timed out waiting for %s; last value: %s',
                    $description,
                    json_encode($value, JSON_THROW_ON_ERROR),
                ));
            }
            usleep(self::POLL_INTERVAL_MICROSECONDS);
        }
    }

    /** @param array<string, mixed> $params */
    private static function stringParam(array $params, string $key): string
    {
        $value = $params[$key] ?? null;
        self::assertIsString($value, sprintf('Expected CDP event param "%s" to be a string.', $key));
        return $value;
    }
}
