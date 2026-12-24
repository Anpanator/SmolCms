import {assertDeepEqual, assertEqual, assertTrue, settle} from './assert.js';
import {assertNoMarkup, deferred, mockFetch, sessionResponse, submitForm, testUser, useFetch} from './mocks.js';
import {createSession} from '../../public/js/session.js';
import {createGlobalSettingsView} from '../../public/js/views/globalSettings.js';

function defaultSettings() {
    return [
        {
            key: 'auditLogRetentionMonths',
            group: 'Audit log',
            label: 'Audit log retention',
            description: 'Audit log entries older than this period are eligible for cleanup.',
            unit: 'calendar months',
            value: 3,
            default: 3,
            overridden: false,
            min: 1,
            max: 120,
        },
        {
            key: 'rateLimitWindowSeconds',
            group: 'Rate limits',
            label: 'Shared rate-limit window',
            description: 'Window used by login, upload, and API-key limits.',
            unit: 'seconds',
            value: 60,
            default: 60,
            overridden: false,
            min: 1,
            max: 604800,
        },
        {
            key: 'rateLimitLoginMaxFailures',
            group: 'Rate limits',
            label: 'Login max failures',
            description: 'Failed login attempts before the account or client is blocked.',
            unit: 'attempts',
            value: 5,
            default: 5,
            overridden: false,
            min: 1,
            max: 1000,
        },
        {
            key: 'rateLimitLoginCooldownSeconds',
            group: 'Rate limits',
            label: 'Login cooldown',
            description: 'Initial login block duration; it doubles on further failures.',
            unit: 'seconds',
            value: 60,
            default: 60,
            overridden: false,
            min: 1,
            max: 604800,
        },
    ];
}

function settingsResponse(overrides = {}) {
    const settings = defaultSettings().map((setting) => (
        Object.prototype.hasOwnProperty.call(overrides, setting.key)
            ? {...setting, value: overrides[setting.key], overridden: overrides[setting.key] !== setting.default}
            : setting
    ));
    return {status: 200, body: {settings}};
}

async function createLoadedView(handler = () => undefined, {accessLevel = 500} = {}) {
    const fetchMock = mockFetch(async (url, options = {}) => {
        if (url === '/api/session') {
            return sessionResponse(accessLevel === null ? null : testUser({accessLevel}));
        }
        const response = await handler(url, options);
        return response === undefined ? defaultResponse(url, options) : response;
    });
    const restoreFetch = useFetch(fetchMock);
    const session = createSession();
    await session.load();
    const view = createGlobalSettingsView({session});
    await settle();
    return {
        view,
        fetchMock,
        restore() {
            session.dispose();
            restoreFetch();
        },
    };
}

function defaultResponse(url, options = {}) {
    const parsed = new URL(url, 'http://localhost');
    if (parsed.pathname === '/api/global-settings' && (options.method ?? 'GET') === 'GET') {
        return settingsResponse();
    }
    if (parsed.pathname === '/api/global-settings' && options.method === 'POST') {
        return settingsResponse(JSON.parse(options.body));
    }
    return {status: 200, body: null};
}

function settingsCalls(fetchMock, method = 'GET') {
    return fetchMock.calls.filter((call) => (
        new URL(call.url, 'http://localhost').pathname === '/api/global-settings'
        && (call.options.method ?? 'GET') === method
    ));
}

export async function testGlobalSettingsPageIsDeniedBelowModeratorAccess() {
    for (const accessLevel of [null, 100, 400]) {
        const {view, fetchMock, restore} = await createLoadedView((url) => {
            if (url.startsWith('/api/global-settings')) {
                throw new Error('global settings must not be fetched without moderator access');
            }
            return undefined;
        }, {accessLevel});
        try {
            const denied = view.querySelector('.global-settings-denied-page .internal-admin-denied');
            assertTrue(denied !== null, 'lower access should show a denied notice');
            assertTrue(denied.textContent.includes('permission'));
            assertEqual(view.querySelector('.page-title'), null, 'the denied internal page has no title');
            assertEqual(settingsCalls(fetchMock).length, 0, 'denied pages must not call the API');
        } finally {
            restore();
        }
    }
}

export async function testGlobalSettingsRenderGroupedFieldsWithDefaultsAndOverrides() {
    const {view, fetchMock, restore} = await createLoadedView((url) => (
        url === '/api/global-settings' ? settingsResponse({auditLogRetentionMonths: 6}) : undefined
    ));
    try {
        assertEqual(view.querySelector('.page-title')?.textContent, 'Global Settings');
        assertEqual(settingsCalls(fetchMock).length, 1);
        const legends = [...view.querySelectorAll('.global-settings-group-title')].map((node) => node.textContent);
        assertDeepEqual(legends, ['Audit log', 'Rate limits']);
        const auditField = view.querySelector('[data-setting-key="auditLogRetentionMonths"]');
        assertTrue(auditField !== null, 'the audit retention field should render');
        const auditInput = auditField.querySelector('input[name="auditLogRetentionMonths"]');
        assertEqual(auditInput.value, '6');
        assertEqual(auditInput.getAttribute('min'), '1');
        assertEqual(auditInput.getAttribute('max'), '120');
        assertTrue(auditField.textContent.includes('Default: 3 calendar months'));
        assertEqual(auditField.querySelector('.global-setting-status')?.textContent, 'Override active');
        assertTrue(auditField.querySelector('.global-setting-status')?.classList.contains('global-setting-status--overridden'));

        const windowField = view.querySelector('[data-setting-key="rateLimitWindowSeconds"]');
        assertEqual(windowField.querySelector('input').value, '60');
        assertTrue(windowField.textContent.includes('Default: 60 seconds'));
        assertEqual(windowField.querySelector('.global-setting-status')?.textContent, 'Using default');
    } finally {
        restore();
    }
}

export async function testGlobalSettingsSavePostsAllValuesAndUpdatesFeedback() {
    let postedBody = null;
    const {view, fetchMock, restore} = await createLoadedView((url, options) => {
        if (url === '/api/global-settings' && options.method === 'POST') {
            postedBody = JSON.parse(options.body);
            return settingsResponse({
                auditLogRetentionMonths: postedBody.auditLogRetentionMonths,
                rateLimitLoginMaxFailures: postedBody.rateLimitLoginMaxFailures,
            });
        }
        return undefined;
    });
    try {
        view.querySelector('input[name="auditLogRetentionMonths"]').value = '6';
        view.querySelector('input[name="rateLimitLoginMaxFailures"]').value = '9';
        await submitForm(view.querySelector('.global-settings-form'));

        assertTrue(postedBody !== null, 'saving should POST the settings');
        assertEqual(Object.keys(postedBody).length, 4);
        assertEqual(postedBody.auditLogRetentionMonths, 6);
        assertEqual(postedBody.rateLimitLoginMaxFailures, 9);
        assertEqual(postedBody.rateLimitWindowSeconds, 60);
        assertEqual(postedBody.rateLimitLoginCooldownSeconds, 60);
        assertEqual(settingsCalls(fetchMock, 'POST').length, 1);
        assertEqual(view.querySelector('.global-settings-save').disabled, false);
        assertEqual(view.querySelector('input[name="auditLogRetentionMonths"]').value, '6');
        assertEqual(
            view.querySelector('[data-setting-key="auditLogRetentionMonths"] .global-setting-status')?.textContent,
            'Override active',
        );
        assertTrue(view.querySelector('.global-setting-default')?.textContent.includes('Default: 3 calendar months'));
        const message = view.querySelector('.form-message:not([hidden])');
        assertTrue(message?.classList.contains('form-message--success'));
        assertEqual(message.textContent, 'Global settings saved.');
    } finally {
        restore();
    }
}

export async function testGlobalSettingsClientValidationPreventsInvalidPosts() {
    const {view, fetchMock, restore} = await createLoadedView();
    try {
        const input = view.querySelector('input[name="auditLogRetentionMonths"]');
        input.value = '';
        await submitForm(view.querySelector('.global-settings-form'));
        assertEqual(settingsCalls(fetchMock, 'POST').length, 0);
        assertEqual(
            view.querySelector('[data-setting-key="auditLogRetentionMonths"] .field-error:not([hidden])')?.textContent,
            'Audit log retention must be a whole number.',
        );
        assertEqual(
            view.querySelector('.form-message:not([hidden])')?.textContent,
            'Audit log retention must be a whole number.',
        );

        input.value = '0';
        await submitForm(view.querySelector('.global-settings-form'));
        assertEqual(settingsCalls(fetchMock, 'POST').length, 0);
        assertEqual(
            view.querySelector('[data-setting-key="auditLogRetentionMonths"] .field-error:not([hidden])')?.textContent,
            'Audit log retention must be between 1 and 120.',
        );

        input.value = '1.5';
        await submitForm(view.querySelector('.global-settings-form'));
        assertEqual(settingsCalls(fetchMock, 'POST').length, 0);
        assertEqual(
            view.querySelector('[data-setting-key="auditLogRetentionMonths"] .field-error:not([hidden])')?.textContent,
            'Audit log retention must be a whole number.',
        );
    } finally {
        restore();
    }
}

export async function testGlobalSettingsShowServerFailureFeedback() {
    const {view, fetchMock, restore} = await createLoadedView((url, options) => (
        url === '/api/global-settings' && options.method === 'POST'
            ? {status: 403, body: null}
            : undefined
    ));
    try {
        await submitForm(view.querySelector('.global-settings-form'));
        assertEqual(settingsCalls(fetchMock, 'POST').length, 1);
        const message = view.querySelector('.form-message:not([hidden])');
        assertTrue(message?.classList.contains('form-message--error'));
        assertTrue(message.textContent.includes('permission'));
        assertEqual(view.querySelector('.global-settings-save').disabled, false);
    } finally {
        restore();
    }
}

export async function testGlobalSettingsLoadFailureRetriesFromSave() {
    let getCount = 0;
    const {view, fetchMock, restore} = await createLoadedView((url, options) => {
        if (url === '/api/global-settings' && (options.method ?? 'GET') === 'GET') {
            getCount++;
            return getCount === 1 ? {status: 500, body: null} : settingsResponse();
        }
        return undefined;
    });
    try {
        assertEqual(view.querySelector('.global-settings-retry'), null, 'the separate retry control should not exist');
        assertEqual(
            view.querySelector('input[name="auditLogRetentionMonths"]'),
            null,
            'settings fields should not render after a failed load',
        );
        assertEqual(view.querySelector('.global-settings-error')?.textContent, 'Could not load global settings.');
        const message = view.querySelector('.form-message:not([hidden])');
        assertTrue(message?.classList.contains('form-message--error'));
        assertEqual(message?.textContent, 'Could not load global settings. Save to try again.');
        const saveButton = view.querySelector('.global-settings-save');
        assertTrue(saveButton !== null && !saveButton.disabled, 'the primary Save action should retry the load');

        await submitForm(view.querySelector('.global-settings-form'));

        assertEqual(settingsCalls(fetchMock).length, 2);
        assertEqual(settingsCalls(fetchMock, 'POST').length, 0, 'retrying the load must not post settings');
        assertTrue(view.querySelector('input[name="auditLogRetentionMonths"]') !== null, 'Save should render the form');
        assertEqual(view.querySelector('.global-settings-retry'), null);
        assertEqual(view.querySelector('.form-message:not([hidden])'), null);
        assertEqual(view.querySelector('.global-settings-save').disabled, false);
    } finally {
        restore();
    }
}

export async function testGlobalSettingsInvalidLoadResponseRetriesFromSave() {
    let getCount = 0;
    const {view, fetchMock, restore} = await createLoadedView((url, options) => {
        if (url === '/api/global-settings' && (options.method ?? 'GET') === 'GET') {
            getCount++;
            return getCount === 1 ? {status: 200, body: {settings: []}} : settingsResponse();
        }
        return undefined;
    });
    try {
        assertEqual(view.querySelector('.global-settings-retry'), null);
        assertEqual(view.querySelector('.global-settings-error')?.textContent, 'Global settings are unavailable.');
        assertEqual(
            view.querySelector('.form-message:not([hidden])')?.textContent,
            'Could not load global settings. Save to try again.',
        );

        await submitForm(view.querySelector('.global-settings-form'));

        assertEqual(settingsCalls(fetchMock).length, 2);
        assertEqual(settingsCalls(fetchMock, 'POST').length, 0);
        assertTrue(view.querySelector('input[name="auditLogRetentionMonths"]') !== null);
    } finally {
        restore();
    }
}

export async function testGlobalSettingsSaveRetryIgnoresDuplicateSubmits() {
    let getCount = 0;
    const retryResponse = deferred();
    const {view, fetchMock, restore} = await createLoadedView((url, options) => {
        if (url === '/api/global-settings' && (options.method ?? 'GET') === 'GET') {
            getCount++;
            if (getCount === 1) {
                return {status: 500, body: null};
            }
            if (getCount === 2) {
                return retryResponse.promise;
            }
        }
        return undefined;
    });
    try {
        const failedForm = view.querySelector('.global-settings-form');
        failedForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(getCount, 2);
        assertEqual(view.querySelector('.global-settings-loading')?.textContent, 'Loading global settings…');

        failedForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        await settle();
        assertEqual(getCount, 2, 'a pending retry must not issue duplicate loads');

        retryResponse.resolve(settingsResponse());
        await settle();
        assertTrue(view.querySelector('input[name="auditLogRetentionMonths"]') !== null);
        assertEqual(getCount, 2);
        assertEqual(settingsCalls(fetchMock, 'POST').length, 0);
    } finally {
        restore();
    }
}

export async function testHostileGlobalSettingTextRendersAsText() {
    const hostileSettings = defaultSettings();
    hostileSettings[0] = {
        ...hostileSettings[0],
        label: '<img src=x onerror="window.__hostileSetting = 1">',
        description: '<script>window.__hostileSetting = 1</script>',
        unit: '"months" <b>bold</b>',
    };
    const {view, restore} = await createLoadedView((url) => (
        url === '/api/global-settings' ? {status: 200, body: {settings: hostileSettings}} : undefined
    ));
    try {
        const field = view.querySelector('[data-setting-key="auditLogRetentionMonths"]');
        assertTrue(field.textContent.includes(hostileSettings[0].label));
        assertTrue(field.textContent.includes(hostileSettings[0].description));
        assertNoMarkup(view);
        assertEqual(window.__hostileSetting, undefined, 'hostile setting text must not execute');
    } finally {
        restore();
    }
}
