<?php

declare(strict_types=1);

namespace SmolCms\Test\Frontend;

use SmolCms\TestUtils\Chromium\CdpPage;
use SmolCms\TestUtils\Chromium\ChromiumBrowser;
use SmolCms\TestUtils\Chromium\SharedChromiumBrowserTrait;
use SmolCms\TestUtils\SimpleTestCase;

use function json_encode;
use function strtr;

/**
 * Focused CDP emulation checks against the real fixture page, stylesheet, and
 * app modules. These stay out of the fast runner.html module list.
 */
final class ChromiumEmulationTest extends SimpleTestCase
{
    use SharedChromiumBrowserTrait;

    public function testExplicitThemeAndReducedMotionUnderEmulatedMedia(): void
    {
        $themeModule = self::jsString(self::moduleUrl('theme.js'));
        $browser = self::browser();
        try {
            $page = self::openFixture($browser);
            $page->sendCommand('Emulation.setEmulatedMedia', [
                'features' => [
                    ['name' => 'prefers-color-scheme', 'value' => 'dark'],
                    ['name' => 'prefers-reduced-motion', 'value' => 'reduce'],
                ],
            ]);

            $result = $page->evaluate(<<<JS
(async () => {
    const {applyTheme} = await import($themeModule);
    const root = document.documentElement;
    const snapshot = (theme) => {
        applyTheme(theme);
        return {
            attribute: root.dataset.theme,
            inlineColorScheme: root.style.colorScheme,
            computedColorScheme: getComputedStyle(root).colorScheme,
            bodyColorScheme: getComputedStyle(document.body).colorScheme,
            backgroundVariable: getComputedStyle(root).getPropertyValue('--color-bg').trim(),
            bodyBackground: getComputedStyle(document.body).backgroundColor,
        };
    };
    const fixture = document.getElementById('test-fixture');
    const accountMenu = document.createElement('li');
    accountMenu.className = 'nav-item has-submenu account-menu';
    const accountTrigger = document.createElement('button');
    accountTrigger.className = 'nav-link nav-submenu-trigger';
    accountTrigger.type = 'button';
    accountTrigger.textContent = 'Administrator';
    const accountSubmenu = document.createElement('ul');
    accountSubmenu.className = 'submenu account-submenu';
    const themeMenu = document.createElement('li');
    themeMenu.className = 'nav-item has-submenu account-theme-menu';
    const themeTrigger = document.createElement('button');
    themeTrigger.className = 'nav-link nav-submenu-trigger theme-menu-trigger';
    themeTrigger.type = 'button';
    themeTrigger.textContent = 'Theme';
    const themeSubmenu = document.createElement('ul');
    themeSubmenu.className = 'submenu theme-submenu';
    for (const theme of ['light', 'dark']) {
        const item = document.createElement('li');
        item.className = 'submenu-item';
        const choice = document.createElement('button');
        choice.className = 'nav-link theme-choice theme-option theme-option--' + theme;
        choice.type = 'button';
        choice.textContent = theme === 'light' ? 'Light' : 'Dark';
        item.append(choice);
        themeSubmenu.append(item);
    }
    themeMenu.append(themeTrigger, themeSubmenu);
    accountSubmenu.append(themeMenu);
    accountMenu.append(accountTrigger, accountSubmenu);
    fixture.replaceChildren(accountMenu);
    accountTrigger.focus();
    themeTrigger.focus();
    const deadline = performance.now() + 5000;
    let themeSubmenuStyle = getComputedStyle(themeSubmenu);
    while (themeSubmenuStyle.visibility !== 'visible' || themeSubmenuStyle.opacity !== '1') {
        if (performance.now() >= deadline) {
            break;
        }
        await new Promise((resolve) => setTimeout(resolve, 20));
        themeSubmenuStyle = getComputedStyle(themeSubmenu);
    }
    const themeSubmenuSnapshot = {
        visibility: themeSubmenuStyle.visibility,
        opacity: themeSubmenuStyle.opacity,
        position: themeSubmenuStyle.position,
        focused: document.activeElement === themeTrigger,
    };
    accountMenu.remove();
    return {
        media: {
            dark: matchMedia('(prefers-color-scheme: dark)').matches,
            light: matchMedia('(prefers-color-scheme: light)').matches,
            reduce: matchMedia('(prefers-reduced-motion: reduce)').matches,
            noPreference: matchMedia('(prefers-reduced-motion: no-preference)').matches,
        },
        light: snapshot('light'),
        dark: snapshot('dark'),
        themeSubmenu: themeSubmenuSnapshot,
    };
})()
JS);

            self::assertIsArray($result);
            self::assertSame(
                ['dark' => true, 'light' => false, 'reduce' => true, 'noPreference' => false],
                $result['media'],
            );
            self::assertSame(self::themeSnapshot('light', '#f4f1ea', 'rgb(244, 241, 234)'), $result['light']);
            self::assertSame(self::themeSnapshot('dark', '#1b1e23', 'rgb(27, 30, 35)'), $result['dark']);
            self::assertSame(
                ['visibility' => 'visible', 'opacity' => '1', 'position' => 'fixed', 'focused' => true],
                $result['themeSubmenu'],
                'The account theme submenu must stay usable under emulated dark and reduced-motion preferences.',
            );

            $page->sendCommand('Emulation.setEmulatedMedia', [
                'features' => [
                    ['name' => 'prefers-color-scheme', 'value' => 'light'],
                    ['name' => 'prefers-reduced-motion', 'value' => 'no-preference'],
                ],
            ]);
            $opposite = $page->evaluate(<<<JS
(async () => {
    const {applyTheme} = await import($themeModule);
    const root = document.documentElement;
    const snapshot = (theme) => {
        applyTheme(theme);
        return {
            attribute: root.dataset.theme,
            inlineColorScheme: root.style.colorScheme,
            computedColorScheme: getComputedStyle(root).colorScheme,
            bodyColorScheme: getComputedStyle(document.body).colorScheme,
            backgroundVariable: getComputedStyle(root).getPropertyValue('--color-bg').trim(),
            bodyBackground: getComputedStyle(document.body).backgroundColor,
        };
    };
    return {
        media: {
            dark: matchMedia('(prefers-color-scheme: dark)').matches,
            reduce: matchMedia('(prefers-reduced-motion: reduce)').matches,
        },
        dark: snapshot('dark'),
        light: snapshot('light'),
    };
})()
JS);

            self::assertIsArray($opposite);
            self::assertSame(['dark' => false, 'reduce' => false], $opposite['media']);
            self::assertSame(self::themeSnapshot('dark', '#1b1e23', 'rgb(27, 30, 35)'), $opposite['dark']);
            self::assertSame(self::themeSnapshot('light', '#f4f1ea', 'rgb(244, 241, 234)'), $opposite['light']);
        } finally {
            $browser->closePages();
        }
    }

    public function testEmulatedTimezonesKeepDisplayedDatesVerbatim(): void
    {
        $script = <<<'JS'
(async () => {
    const {createUserProfileView} = await import(__USER_PROFILE__);
    const {createImageDetails} = await import(__IMAGE_DETAILS__);
    const profile = __PROFILE__;
    const originalFetch = window.fetch;
    window.fetch = async (url) => {
        if (url === '/api/user/profile?id=2') {
            return new Response(JSON.stringify(profile), {
                status: 200,
                headers: {'Content-Type': 'application/json'},
            });
        }
        throw new Error('unexpected fetch ' + url);
    };
    const fixture = document.getElementById('test-fixture');
    let view = null;
    try {
        view = createUserProfileView({
            session: {getUser: () => null},
            query: new URLSearchParams('id=2'),
        });
        fixture.replaceChildren(view);
        await new Promise((resolve) => setTimeout(resolve, 20));
        const registered = [...view.querySelectorAll('.user-profile-detail')]
            .find((item) => item.querySelector('dt')?.textContent === 'Registered');
        const actionTime = view.querySelector('.user-profile-mod-actions time');
        const imageDetails = createImageDetails();
        imageDetails.update({
            id: 18,
            status: 'accepted',
            uploadDate: '2026-10-12 23:45:00',
            uploaderId: 2,
            uploader: 'Timezone User',
            width: 640,
            height: 480,
            format: 'JPEG',
            fileSize: 1024,
        });
        const uploaded = [...imageDetails.metadata.querySelectorAll('.image-meta-item')]
            .find((item) => item.querySelector('dt')?.textContent === 'Uploaded');
        const instant = new Date('2026-10-12T23:45:00Z');
        return {
            timeZone: Intl.DateTimeFormat().resolvedOptions().timeZone,
            offset: instant.getTimezoneOffset(),
            localDay: instant.getDate(),
            registered: registered?.querySelector('dd')?.textContent ?? null,
            actionTime: actionTime?.textContent ?? null,
            actionDatetime: actionTime?.getAttribute('datetime') ?? null,
            uploaded: uploaded?.querySelector('dd')?.textContent ?? null,
        };
    } finally {
        window.fetch = originalFetch;
        fixture.replaceChildren();
        view?.remove();
    }
})()
JS;
        $script = strtr($script, [
            '__USER_PROFILE__' => self::jsString(self::moduleUrl('views/userProfile.js')),
            '__IMAGE_DETAILS__' => self::jsString(self::moduleUrl('imageDetails.js')),
            '__PROFILE__' => json_encode([
                'user' => [
                    'id' => 2,
                    'displayName' => 'Timezone User',
                    'accessLevel' => 300,
                    'registerDate' => '2026-10-12 23:45:00',
                ],
                'approvedTagSuggestions' => 0,
                'recentUploads' => [],
                'modActions' => [[
                    'id' => 5,
                    'actionType' => 1,
                    'context' => 'Checked date display',
                    'time' => '2026-10-12 23:45:00',
                ]],
            ], JSON_THROW_ON_ERROR),
        ]);

        $browser = self::browser();
        try {
            $page = self::openFixture($browser);
            foreach ([
                'Pacific/Kiritimati' => ['offset' => -840, 'localDay' => 13],
                'America/Los_Angeles' => ['offset' => 420, 'localDay' => 12],
            ] as $zone => $expected) {
                $page->sendCommand('Emulation.setTimezoneOverride', ['timezoneId' => $zone]);
                $result = $page->evaluate($script);

                self::assertIsArray($result);
                self::assertSame($zone, $result['timeZone']);
                self::assertSame($expected['offset'], $result['offset']);
                self::assertSame($expected['localDay'], $result['localDay']);
                self::assertSame('2026-10-12 23:45:00', $result['registered']);
                self::assertStringContainsString('2026-10-12 23:45:00', (string) $result['actionTime']);
                self::assertSame('2026-10-12 23:45:00', $result['actionDatetime']);
                self::assertSame('2026-10-12 23:45:00', $result['uploaded']);
            }
        } finally {
            $browser->closePages();
        }
    }

    public function testEmulatedLocalesDriveLocaleSensitiveTagOrdering(): void
    {
        $script = strtr(<<<'JS'
(async () => {
    const {createTagList} = await import(__TAG_LIST__);
    const fixture = document.getElementById('test-fixture');
    const list = createTagList({session: {getUser: () => null}});
    try {
        list.update({id: 7, tags: ['z', 'ä', 'a', 'ä']});
        fixture.replaceChildren(list.element);
        return {
            locale: Intl.DateTimeFormat().resolvedOptions().locale,
            timeZone: Intl.DateTimeFormat().resolvedOptions().timeZone,
            date: new Intl.DateTimeFormat().format(new Date('2026-10-12T12:00:00Z')),
            order: [...list.element.querySelectorAll('.tags-link')].map((link) => link.textContent),
        };
    } finally {
        fixture.replaceChildren();
    }
})()
JS, [
            '__TAG_LIST__' => self::jsString(self::moduleUrl('tagList.js')),
        ]);

        $browser = self::browser();
        try {
            $page = self::openFixture($browser);
            $page->sendCommand('Emulation.setTimezoneOverride', ['timezoneId' => 'UTC']);
            foreach ([
                'en-US' => ['order' => ['a', 'ä', 'z'], 'date' => '10/12/2026'],
                'sv-SE' => ['order' => ['a', 'z', 'ä'], 'date' => '2026-10-12'],
            ] as $locale => $expected) {
                $page->sendCommand('Emulation.setLocaleOverride', ['locale' => $locale]);
                $result = $page->evaluate($script);

                self::assertIsArray($result);
                self::assertSame($locale, $result['locale']);
                self::assertSame('UTC', $result['timeZone']);
                self::assertSame($expected['date'], $result['date']);
                self::assertSame($expected['order'], $result['order']);
            }
        } finally {
            $browser->closePages();
        }
    }

    /** @return array<string, string> */
    private static function themeSnapshot(string $theme, string $background, string $bodyBackground): array
    {
        return [
            'attribute' => $theme,
            'inlineColorScheme' => $theme,
            'computedColorScheme' => $theme,
            'bodyColorScheme' => $theme,
            'backgroundVariable' => $background,
            'bodyBackground' => $bodyBackground,
        ];
    }

    private static function openFixture(ChromiumBrowser $browser): CdpPage
    {
        $page = $browser->createPage();
        $page->navigate('file://' . ROOT_DIR . '/tests/frontend/fixtures/chromiumEmulation.html');
        return $page;
    }

    private static function moduleUrl(string $path): string
    {
        return 'file://' . ROOT_DIR . '/public/js/' . $path;
    }

    private static function jsString(string $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}
