/**
 * Internal instance-wide global settings for moderators and administrators.
 * Importing this module has no side effects.
 */
import {get, postJson} from '../api.js';
import {AccessLevel, hasAccessLevel} from '../accessLevel.js';
import {el} from '../dom.js';
import {
    clearMessage,
    createControlField,
    createMessageBox,
    messageForStatus,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {SETTING_LIMITS, validateGlobalSettingValue} from '../validation.js';
import {RoutePath} from '../routes.js';

const SETTINGS_URL = RoutePath.API_GLOBAL_SETTINGS;
const SAVE_URL = RoutePath.API_GLOBAL_SETTINGS_POST;

/**
 * @param {{
 *   session: *,
 *   signal?: AbortSignal|null,
 * }} [context]
 */
export function createGlobalSettingsView({session, signal = null} = {}) {
    if (!hasAccessLevel(session?.getUser?.(), AccessLevel.MOD)) {
        return el('section', {
            className: 'internal-admin-denied-page global-settings-denied-page',
            attributes: {tabindex: '-1', 'aria-label': 'Global settings'},
            children: el('p', {
                className: 'notice notice--warning internal-admin-denied',
                children: 'You do not have permission to change global settings.',
            }),
        });
    }

    const message = createMessageBox();
    const formContainer = el('div', {className: 'global-settings-form-container'});
    const page = el('section', {
        className: 'internal-admin-page global-settings-page',
        attributes: {'aria-label': 'Global settings'},
        children: [
            el('h1', {className: 'page-title', children: 'Global Settings'}),
            el('p', {
                className: 'global-settings-intro',
                children: 'Instance-wide runtime policy values. Values without an override fall back to the '
                    + 'defaults in config.php; setting a field to its default removes the override.',
            }),
            message,
            formContainer,
        ],
    });

    let form = null;
    let saveButton = null;
    let fields = new Map();
    let settingsLoaded = false;
    let loadPending = false;
    let savePending = false;
    let loadVersion = 0;

    function normalizeSettings(rawSettings) {
        if (!Array.isArray(rawSettings)) {
            return [];
        }
        return rawSettings.filter((setting) => (
            setting !== null
            && typeof setting === 'object'
            && typeof setting.key === 'string'
            && setting.key !== ''
            && Number.isSafeInteger(setting.value)
            && Number.isSafeInteger(setting.default)
        ));
    }

    function buildField(setting) {
        const limits = SETTING_LIMITS[setting.key] ?? {
            min: Number.isSafeInteger(setting.min) ? setting.min : 1,
            max: Number.isSafeInteger(setting.max) ? setting.max : Number.MAX_SAFE_INTEGER,
        };
        const input = el('input', {
            className: 'field-input',
            attributes: {
                name: setting.key,
                id: `field-setting-${setting.key}`,
                type: 'number',
                step: '1',
                inputmode: 'numeric',
                min: String(limits.min),
                max: String(limits.max),
            },
        });
        input.value = String(setting.value);
        const control = createControlField({
            label: setting.label ?? setting.key,
            name: setting.key,
            control: input,
            errorElement: el('p', {className: 'field-error', attributes: {hidden: 'hidden'}}),
            className: 'field global-setting-field',
        });
        const description = el('span', {
            className: 'global-setting-description',
            children: setting.description ?? '',
        });
        const defaultText = el('span', {
            className: 'global-setting-default',
            children: `Default: ${setting.default} ${setting.unit ?? ''}`.trim(),
        });
        const status = el('span', {
            className: `global-setting-status${setting.overridden ? ' global-setting-status--overridden' : ''}`,
            children: setting.overridden ? 'Override active' : 'Using default',
        });
        const meta = el('p', {
            className: 'global-setting-meta',
            children: [description, defaultText, status],
        });
        control.wrapper.dataset.settingKey = setting.key;
        control.wrapper.append(meta);
        fields.set(setting.key, {
            ...control,
            setting,
            defaultText,
            status,
        });
        return control.wrapper;
    }

    function createSaveButton() {
        return el('button', {
            className: 'button button--primary global-settings-save',
            attributes: {type: 'submit'},
            children: 'Save settings',
        });
    }

    function createForm(content) {
        const nextForm = el('form', {
            className: 'form global-settings-form',
            attributes: {novalidate: 'novalidate'},
            children: [
                ...content,
                el('div', {
                    className: 'form-actions global-settings-actions',
                    children: saveButton,
                }),
            ],
        });
        nextForm.addEventListener('submit', (event) => void saveSettings(event));
        return nextForm;
    }

    function renderForm(settings) {
        fields = new Map();
        settingsLoaded = true;
        const groups = new Map();
        for (const setting of settings) {
            const group = typeof setting.group === 'string' && setting.group !== ''
                ? setting.group
                : 'Settings';
            if (!groups.has(group)) {
                groups.set(group, []);
            }
            groups.get(group).push(setting);
        }

        const groupsContent = [...groups.entries()].map(([groupName, groupSettings]) => el('fieldset', {
            className: 'global-settings-group',
            children: [
                el('legend', {className: 'global-settings-group-title', children: groupName}),
                ...groupSettings.map(buildField),
            ],
        }));
        saveButton = createSaveButton();
        form = createForm(groupsContent);
        formContainer.replaceChildren(form);
    }

    function renderLoadFailure(errorText, messageText) {
        fields = new Map();
        settingsLoaded = false;
        saveButton = createSaveButton();
        form = createForm([el('p', {className: 'global-settings-error', children: errorText})]);
        formContainer.replaceChildren(form);
        showMessage(message, messageText);
    }

    function updateRenderedSettings(settings) {
        const byKey = new Map(settings.map((setting) => [setting.key, setting]));
        const clearedErrors = {};
        for (const [key, entry] of fields) {
            clearedErrors[key] = null;
            const fresh = byKey.get(key);
            if (!fresh) {
                continue;
            }
            entry.setting = fresh;
            entry.input.value = String(fresh.value);
            entry.defaultText.textContent = `Default: ${fresh.default} ${fresh.unit ?? ''}`.trim();
            entry.status.textContent = fresh.overridden ? 'Override active' : 'Using default';
            entry.status.className = `global-setting-status${fresh.overridden ? ' global-setting-status--overridden' : ''}`;
        }
        setFieldErrors(Object.fromEntries(fields), clearedErrors);
    }

    async function saveSettings(event) {
        event.preventDefault();
        if (savePending || loadPending) {
            return;
        }
        if (!settingsLoaded) {
            load();
            return;
        }
        if (form === null) {
            return;
        }
        clearMessage(message);

        const errors = {};
        const values = {};
        for (const [key, entry] of fields) {
            const rawValue = entry.input.value.trim();
            const error = validateGlobalSettingValue(key, rawValue, entry.setting.label ?? key);
            errors[key] = error;
            if (error === null) {
                values[key] = Number(rawValue);
            }
        }
        setFieldErrors(Object.fromEntries(fields), errors);
        const firstError = Object.values(errors).find(Boolean);
        if (firstError) {
            showMessage(message, firstError);
            return;
        }

        savePending = true;
        saveButton.disabled = true;
        try {
            const data = await postJson(SAVE_URL, values);
            if (signal?.aborted) {
                return;
            }
            const settings = normalizeSettings(data?.settings);
            if (settings.length === 0) {
                showMessage(message, 'The server returned an invalid settings response.');
                return;
            }
            updateRenderedSettings(settings);
            showMessage(message, 'Global settings saved.', 'success');
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            showMessage(message, messageForStatus(error?.status ?? 0));
        } finally {
            savePending = false;
            if (!signal?.aborted && saveButton !== null) {
                saveButton.disabled = false;
            }
        }
    }

    function load() {
        if (loadPending) {
            return;
        }
        loadPending = true;
        const version = ++loadVersion;
        clearMessage(message);
        if (!settingsLoaded) {
            form = null;
            saveButton = null;
            fields = new Map();
            formContainer.replaceChildren(el('p', {
                className: 'global-settings-loading',
                children: 'Loading global settings…',
            }));
        }
        get(SETTINGS_URL, {signal})
            .then((data) => {
                if (signal?.aborted || version !== loadVersion) {
                    return;
                }
                const settings = normalizeSettings(data?.settings);
                if (settings.length === 0) {
                    renderLoadFailure(
                        'Global settings are unavailable.',
                        'Could not load global settings. Save to try again.',
                    );
                    return;
                }
                renderForm(settings);
                clearMessage(message);
            })
            .catch(() => {
                if (signal?.aborted || version !== loadVersion) {
                    return;
                }
                renderLoadFailure(
                    'Could not load global settings.',
                    'Could not load global settings. Save to try again.',
                );
            })
            .finally(() => {
                if (version === loadVersion) {
                    loadPending = false;
                }
            });
    }

    load();
    return page;
}
