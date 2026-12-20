/**
 * Accessible, dependency-free combobox suggestions with a raw-input first row.
 * Importing this module has no side effects.
 */
import {el} from './dom.js';

export const AUTO_SUGGEST_DEBOUNCE_MS = 250;
export const AUTO_SUGGEST_MIN_QUERY_LENGTH = 3;
export const AUTO_SUGGEST_MAX_SUGGESTIONS = 5;

let nextListboxId = 1;

/**
 * Parse the only non-suggestion mutation value accepted by the task panel:
 * trimmed ASCII decimal digits representing a positive JavaScript safe integer.
 */
export function parseRawId(value) {
    if (typeof value !== 'string' && typeof value !== 'number') {
        return null;
    }
    const normalized = String(value).trim();
    if (!/^[0-9]+$/.test(normalized)) {
        return null;
    }
    const digits = normalized.replace(/^0+(?=[0-9])/, '');
    const id = Number(digits);
    return Number.isSafeInteger(id) && id > 0 ? id : null;
}

/**
 * Attach a combobox/listbox to an existing text input.
 *
 * loadSuggestions(query, {signal}) returns raw suggestion objects. Each object
 * needs a numeric positive safe `id`; formatSuggestion supplies its label.
 * onSubmit(id, rawSuggestion) returns true to clear after success and false to
 * retain the query/selection after an error. The raw row calls onSubmit with a
 * parsed numeric ID and null as the second argument.
 */
export function attachAutoSuggest({
    input,
    container = input?.parentElement,
    loadSuggestions,
    onSubmit = async () => false,
    onInvalid = () => {},
    onLoadError = () => {},
    onSubmitError = () => {},
    formatSuggestion = (suggestion) => String(suggestion?.label ?? ''),
    filterSuggestions = () => true,
    rawLabel = (query) => `Use "${query}"`,
    submitButton = null,
    debounceMs = AUTO_SUGGEST_DEBOUNCE_MS,
    minQueryLength = AUTO_SUGGEST_MIN_QUERY_LENGTH,
    maxSuggestions = AUTO_SUGGEST_MAX_SUGGESTIONS,
    setTimeoutFn = (callback, delay) => window.setTimeout(callback, delay),
    clearTimeoutFn = (timerId) => window.clearTimeout(timerId),
} = {}) {
    if (!(input instanceof HTMLInputElement) || !(container instanceof HTMLElement)) {
        throw new TypeError('attachAutoSuggest needs an input and a container element.');
    }
    if (typeof loadSuggestions !== 'function') {
        throw new TypeError('attachAutoSuggest needs a loadSuggestions callback.');
    }

    const listboxId = `auto-suggest-${nextListboxId++}`;
    const listbox = el('ul', {
        className: 'search-suggestions auto-suggest__listbox',
        attributes: {id: listboxId, role: 'listbox', hidden: 'hidden'},
    });
    container.append(listbox);
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-haspopup', 'listbox');
    input.setAttribute('aria-controls', listboxId);
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('autocomplete', 'off');

    let debounceTimer = null;
    let generation = 0;
    let abortController = null;
    let suggestions = [];
    let rows = [];
    let activeIndex = 0;
    let selected = null;
    let selectedInputValue = '';
    let pending = false;
    let destroyed = false;
    let outsideListenerAttached = false;

    function cancelQuery() {
        generation++;
        if (debounceTimer !== null) {
            clearTimeoutFn(debounceTimer);
            debounceTimer = null;
        }
        if (abortController !== null) {
            abortController.abort();
            abortController = null;
        }
    }

    function handleOutside(event) {
        if (!container.contains(event.target)) {
            close();
        }
    }

    function attachOutsideListener() {
        if (outsideListenerAttached) {
            return;
        }
        document.addEventListener('pointerdown', handleOutside);
        document.addEventListener('mousedown', handleOutside);
        document.addEventListener('click', handleOutside);
        outsideListenerAttached = true;
    }

    function detachOutsideListener() {
        if (!outsideListenerAttached) {
            return;
        }
        document.removeEventListener('pointerdown', handleOutside);
        document.removeEventListener('mousedown', handleOutside);
        document.removeEventListener('click', handleOutside);
        outsideListenerAttached = false;
    }

    function setOpen(open) {
        listbox.hidden = !open;
        input.setAttribute('aria-expanded', String(open));
        if (open) {
            attachOutsideListener();
        } else {
            input.removeAttribute('aria-activedescendant');
            detachOutsideListener();
        }
    }

    function close() {
        if (destroyed) {
            return;
        }
        cancelQuery();
        suggestions = [];
        rows = [];
        activeIndex = 0;
        listbox.replaceChildren();
        setOpen(false);
    }

    function clear() {
        if (destroyed) {
            return;
        }
        close();
        selected = null;
        selectedInputValue = '';
        input.value = '';
    }

    function updateActiveRow() {
        const options = listbox.querySelectorAll('[role="option"]');
        options.forEach((option, index) => {
            const active = index === activeIndex;
            option.classList.toggle('search-suggestion--active', active);
            option.classList.toggle('auto-suggest__option--active', active);
            option.setAttribute('aria-selected', String(active));
        });
        const activeRow = rows[activeIndex];
        if (!listbox.hidden && activeRow !== undefined) {
            input.setAttribute('aria-activedescendant', `${listboxId}-option-${activeIndex}`);
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    }

    function setActiveRow(index) {
        if (rows.length === 0) {
            return;
        }
        activeIndex = (index + rows.length) % rows.length;
        updateActiveRow();
    }

    function createRow(row, index) {
        const raw = row.kind === 'raw';
        const option = el('li', {
            className: `search-suggestion auto-suggest__option${raw ? ' auto-suggest__option--raw' : ''}`,
            attributes: {
                id: `${listboxId}-option-${index}`,
                role: 'option',
                'aria-selected': 'false',
                'data-row-kind': row.kind,
                ...(raw ? {} : {'data-suggestion-id': String(row.suggestion.id)}),
            },
            children: row.label,
        });
        option.addEventListener('mousedown', (event) => event.preventDefault());
        option.addEventListener('mouseover', () => setActiveRow(index));
        option.addEventListener('mousemove', () => setActiveRow(index));
        option.addEventListener('click', (event) => {
            event.preventDefault();
            void activateRow(index);
        });
        return option;
    }

    function renderRows() {
        rows = [
            {kind: 'raw', label: String(rawLabel(input.value.trim(), input.value))},
            ...suggestions.map((suggestion) => ({
                kind: 'suggestion',
                label: suggestion.label,
                suggestion,
            })),
        ];
        activeIndex = Math.min(activeIndex, rows.length - 1);
        listbox.replaceChildren(...rows.map(createRow));
        setOpen(true);
        updateActiveRow();
    }

    function updatePending() {
        input.setAttribute('aria-busy', String(pending));
        container.classList.toggle('auto-suggest--pending', pending);
        if (submitButton !== null) {
            // Keep focus on the Add button for the panel's established view-
            // state restoration; the submission guard blocks duplicate work.
            submitButton.setAttribute('aria-disabled', String(pending));
            submitButton.classList.toggle('auto-suggest__submit--pending', pending);
        }
    }

    async function commit(id, rawSuggestion) {
        if (destroyed || pending) {
            return false;
        }
        pending = true;
        updatePending();
        close();
        let succeeded = false;
        try {
            succeeded = await onSubmit(id, rawSuggestion) === true;
        } catch (error) {
            if (!destroyed) {
                onSubmitError(error, {id, suggestion: rawSuggestion});
            }
        } finally {
            if (!destroyed) {
                pending = false;
                updatePending();
            }
        }
        if (succeeded && !destroyed) {
            clear();
        }
        return succeeded;
    }

    function submitRaw() {
        if (destroyed || pending) {
            return Promise.resolve(false);
        }
        const rawValue = input.value;
        const id = parseRawId(rawValue);
        if (id === null) {
            onInvalid(rawValue);
            return Promise.resolve(false);
        }
        selected = null;
        selectedInputValue = '';
        return commit(id, null);
    }

    function submitStoredOrRaw() {
        if (destroyed || pending) {
            return Promise.resolve(false);
        }
        if (selected !== null) {
            if (input.value === selectedInputValue) {
                return commit(selected.id, selected.source);
            }
            selected = null;
            selectedInputValue = '';
        }
        return submitRaw();
    }

    /** Restore a suggestion retained across an action-owned panel refresh. */
    function restoreSelection(suggestion, value = suggestion?.label ?? '') {
        if (destroyed || suggestion === null || suggestion === undefined) {
            return;
        }
        const id = Number(suggestion.id);
        if (!Number.isSafeInteger(id) || id <= 0) {
            return;
        }
        close();
        selected = {
            id,
            label: String(suggestion.label ?? value),
            source: suggestion.source ?? suggestion,
        };
        selectedInputValue = String(value);
        input.value = selectedInputValue;
    }

    function activateRow(index) {
        if (destroyed || pending || rows[index] === undefined) {
            return Promise.resolve(false);
        }
        const row = rows[index];
        if (row.kind === 'raw') {
            return submitRaw();
        }
        selected = row.suggestion;
        selectedInputValue = row.label;
        input.value = row.label;
        return commit(selected.id, selected.source);
    }

    async function runQuery(query, version) {
        const controller = typeof AbortController === 'undefined' ? null : new AbortController();
        abortController = controller;
        try {
            const data = await loadSuggestions(query, {signal: controller?.signal});
            if (destroyed || version !== generation || input.value.trim() !== query) {
                return;
            }
            const normalized = [];
            const ids = new Set();
            const limit = Math.max(0, Math.floor(maxSuggestions));
            for (const source of Array.isArray(data) ? data : []) {
                if (normalized.length >= limit) {
                    break;
                }
                if (source === null || typeof source !== 'object' || !filterSuggestions(source, query)) {
                    continue;
                }
                const rawId = source.id;
                if ((typeof rawId !== 'number' && typeof rawId !== 'string')
                    || (typeof rawId === 'string' && !/^[0-9]+$/.test(rawId.trim()))) {
                    continue;
                }
                const id = Number(rawId);
                const label = String(formatSuggestion(source));
                if (!Number.isSafeInteger(id) || id <= 0 || label === '' || ids.has(id)) {
                    continue;
                }
                ids.add(id);
                normalized.push({id, label, source});
            }
            suggestions = normalized;
            renderRows();
        } catch (error) {
            if (destroyed || version !== generation || controller?.signal.aborted === true) {
                return;
            }
            suggestions = [];
            renderRows();
            onLoadError(error, query);
        } finally {
            if (abortController === controller) {
                abortController = null;
            }
        }
    }

    function scheduleSuggestions() {
        if (destroyed) {
            return;
        }
        cancelQuery();
        suggestions = [];
        activeIndex = 0;
        const query = input.value.trim();
        if (Array.from(query).length < minQueryLength) {
            close();
            return;
        }

        // The raw row is available immediately, including while loading/errors.
        renderRows();
        const version = generation;
        debounceTimer = setTimeoutFn(() => {
            debounceTimer = null;
            void runQuery(query, version);
        }, debounceMs);
    }

    function handleInput() {
        selected = null;
        selectedInputValue = '';
        scheduleSuggestions();
    }

    function handleKeydown(event) {
        if (destroyed || event.isComposing) {
            return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            if (listbox.hidden) {
                if (Array.from(input.value.trim()).length >= minQueryLength) {
                    event.preventDefault();
                    scheduleSuggestions();
                }
                return;
            }
            if (rows.length > 0) {
                event.preventDefault();
                setActiveRow(activeIndex + (event.key === 'ArrowDown' ? 1 : -1));
            }
            return;
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            if (pending) {
                return;
            }
            if (!listbox.hidden && rows.length > 0) {
                void activateRow(activeIndex);
            } else {
                void submitStoredOrRaw();
            }
            return;
        }
        if (event.key === 'Escape' && !listbox.hidden) {
            event.preventDefault();
            close();
            return;
        }
        if (event.key === 'Tab' && !listbox.hidden) {
            close();
        }
    }

    function handleBlur() {
        close();
    }

    function destroy() {
        if (destroyed) {
            return;
        }
        close();
        destroyed = true;
        input.removeEventListener('input', handleInput);
        input.removeEventListener('keydown', handleKeydown);
        input.removeEventListener('blur', handleBlur);
        detachOutsideListener();
        listbox.remove();
        input.removeAttribute('role');
        input.removeAttribute('aria-autocomplete');
        input.removeAttribute('aria-haspopup');
        input.removeAttribute('aria-controls');
        input.removeAttribute('aria-expanded');
        input.removeAttribute('aria-activedescendant');
        input.removeAttribute('aria-busy');
        container.classList.remove('auto-suggest--pending');
        if (submitButton !== null) {
            submitButton.removeAttribute('aria-disabled');
            submitButton.classList.remove('auto-suggest__submit--pending');
        }
    }

    input.addEventListener('input', handleInput);
    input.addEventListener('keydown', handleKeydown);
    input.addEventListener('blur', handleBlur);
    updatePending();

    return {
        listbox,
        close,
        clear,
        submit: submitStoredOrRaw,
        restoreSelection,
        destroy,
        get pending() {
            return pending;
        },
        get selectedId() {
            return selected?.id ?? null;
        },
    };
}
