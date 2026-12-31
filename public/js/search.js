/**
 * Reusable comma-separated tag search with debounced backend suggestions.
 * Importing this module has no side effects.
 */
import {get} from './api.js';
import {el} from './dom.js';
import {RoutePath} from './routes.js';
import {createSearchForm} from './searchForm.js';

const TAG_SUGGESTIONS_URL = RoutePath.API_TAG_SUGGEST;
const DEBOUNCE_MS = 250;
const MAX_SUGGESTIONS = 15;

let nextSuggestionsId = 1;

/** Normalize comma-separated tag input for API and URL use. */
export function normalizeTags(value) {
    return String(value ?? '')
        .split(',')
        .map((tag) => tag.trim())
        .filter(Boolean)
        .join(',');
}

/**
 * @param {{
 *   onSearch?: (tags: string) => void,
 *   initialTags?: string,
 *   signal?: AbortSignal|null,
 *   allowMetaTags?: boolean,
 * }} [options]
 * @returns {{
 *   element: HTMLFormElement,
 *   input: HTMLInputElement,
 *   suggestions: HTMLUListElement|null,
 *   getValue: () => string,
 *   setValue: (value: string) => void,
 *   clear: () => void,
 *   close: () => void,
 * }}
 */
export function createSearchView({
    onSearch = () => {},
    initialTags = '',
    signal = null,
    allowMetaTags = true,
} = {}) {
    let autocomplete = {close: () => {}};
    const search = createSearchForm({
        className: 'search-view',
        inputClassName: 'search-input',
        inputType: 'text',
        inputLabel: 'Search tags',
        placeholder: 'Search tags',
        initialValue: initialTags,
        submitText: 'Search tags',
        submitClassName: 'search-submit',
        submitContent: el('span', {
            className: 'search-icon',
            attributes: { 'aria-hidden': 'true' },
        }),
        controlsClassName: 'search-control',
        hasSuggestions: true,
        onSearch(value) {
            autocomplete.close();
            onSearch(normalizeTags(value));
        },
    });
    autocomplete = attachTagSuggestions({
        input: search.input,
        suggestions: search.suggestions,
        container: search.element,
        signal,
        allowMetaTags,
    });
    return {...search, close: () => autocomplete.close()};
}

/**
 * Attach the shared comma-segment completion behavior to a text input.
 *
 * @param {{
 *   input: HTMLInputElement,
 *   suggestions: HTMLUListElement,
 *   container?: HTMLElement,
 *   signal?: AbortSignal|null,
 *   allowMetaTags?: boolean,
 * }} options
 * @returns {{close: () => void}}
 */
export function attachTagSuggestions({
    input,
    suggestions,
    container = input.parentElement,
    signal = null,
    allowMetaTags = true,
} = {}) {
    const suggestionsId = suggestions.id || input.getAttribute('aria-controls') || `tag-suggestions-${nextSuggestionsId++}`;
    suggestions.id = suggestionsId;
    input.setAttribute('aria-controls', suggestionsId);

    let debounceTimer = null;
    let requestVersion = 0;
    let abortController = null;
    let resultSuggestions = [];
    let resultQuery = '';
    let activeIndex = -1;
    let outsideListenerAttached = false;

    function setSuggestionsVisible(visible) {
        suggestions.hidden = !visible;
        input.setAttribute('aria-expanded', String(visible));
        if (!visible) {
            input.removeAttribute('aria-activedescendant');
        }
    }

    function detachOutsideListener() {
        if (!outsideListenerAttached) {
            return;
        }
        document.removeEventListener('pointerdown', handleOutsidePointerDown);
        outsideListenerAttached = false;
    }

    function attachOutsideListener() {
        if (outsideListenerAttached) {
            return;
        }
        document.addEventListener('pointerdown', handleOutsidePointerDown);
        outsideListenerAttached = true;
    }

    function clearPendingRequest() {
        if (debounceTimer !== null) {
            clearTimeout(debounceTimer);
            debounceTimer = null;
        }
        if (abortController !== null) {
            abortController.abort();
            abortController = null;
        }
        requestVersion++;
    }

    function closeSuggestions() {
        clearPendingRequest();
        resultSuggestions = [];
        resultQuery = '';
        activeIndex = -1;
        suggestions.replaceChildren();
        setSuggestionsVisible(false);
        detachOutsideListener();
    }

    function handleOutsidePointerDown(event) {
        if (!container?.contains(event.target)) {
            closeSuggestions();
        }
    }

    function updateActiveSuggestion() {
        const options = suggestions.querySelectorAll('[role="option"]');
        options.forEach((option, index) => {
            const active = index === activeIndex;
            option.classList.toggle('search-suggestion--active', active);
            option.setAttribute('aria-selected', String(active));
        });
        if (activeIndex >= 0) {
            input.setAttribute('aria-activedescendant', `${suggestionsId}-option-${activeIndex}`);
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    }

    function renderSuggestions() {
        suggestions.replaceChildren(...resultSuggestions.map((suggestion, index) => {
            const isMeta = suggestion.kind === 'meta';
            const option = el('li', {
                className: `search-suggestion${isMeta ? ' search-suggestion--meta' : ''}`,
                attributes: {
                    id: `${suggestionsId}-option-${index}`,
                    role: 'option',
                    'aria-selected': 'false',
                    'data-tag': suggestion.name,
                    ...(isMeta ? {'data-meta-tag': suggestion.name} : {}),
                },
            });
            appendHighlightedText(option, suggestion.name, resultQuery);
            option.addEventListener('mousedown', (event) => event.preventDefault());
            option.addEventListener('click', () => selectSuggestion(suggestion));
            return option;
        }));

        const visible = resultSuggestions.length > 0;
        setSuggestionsVisible(visible);
        if (visible) {
            attachOutsideListener();
            updateActiveSuggestion();
        } else {
            detachOutsideListener();
        }
    }

    function selectSuggestion(suggestion) {
        const {commaIndex, negated} = parseActiveSegment(input.value);
        const prefix = commaIndex >= 0 ? `${input.value.slice(0, commaIndex + 1)} ` : '';
        const negation = negated ? '-' : '';
        const suffix = suggestion.kind === 'meta' ? ': ' : ', ';
        input.value = `${prefix}${negation}${suggestion.name}${suffix}`;
        closeSuggestions();
        input.focus();
        input.setSelectionRange(input.value.length, input.value.length);
    }

    function scheduleSuggestions() {
        clearPendingRequest();
        const version = requestVersion;
        resultSuggestions = [];
        resultQuery = '';
        activeIndex = -1;
        suggestions.replaceChildren();
        setSuggestionsVisible(false);
        detachOutsideListener();

        const {query} = parseActiveSegment(input.value);
        if (query.length < 2 || signal?.aborted) {
            return;
        }

        debounceTimer = setTimeout(async () => {
            debounceTimer = null;
            if (version !== requestVersion || signal?.aborted) {
                return;
            }
            const controller = typeof AbortController === 'undefined' ? null : new AbortController();
            abortController = controller;
            const abortOnExternal = () => controller?.abort();
            if (signal !== null) {
                signal.addEventListener('abort', abortOnExternal, {once: true});
            }
            try {
                const data = await get(`${TAG_SUGGESTIONS_URL}?q=${encodeURIComponent(query)}`, {
                    signal: controller?.signal ?? signal,
                });
                if (version !== requestVersion || signal?.aborted) {
                    return;
                }
                const regularTags = normalizeSuggestionNames(data?.tags);
                const metaTags = allowMetaTags ? normalizeSuggestionNames(data?.metaTags) : [];
                resultSuggestions = [
                    ...metaTags.map((name) => ({name, kind: 'meta'})),
                    ...regularTags.map((name) => ({name, kind: 'tag'})),
                ];
                resultQuery = query.replace(/\s+/g, ' ').trim();
                renderSuggestions();
            } catch {
                if (version === requestVersion && !signal?.aborted && controller?.signal.aborted !== true) {
                    resultSuggestions = [];
                    resultQuery = '';
                    renderSuggestions();
                }
            } finally {
                if (signal !== null) {
                    signal.removeEventListener('abort', abortOnExternal);
                }
                if (abortController === controller) {
                    abortController = null;
                }
            }
        }, DEBOUNCE_MS);
    }

    input.addEventListener('input', scheduleSuggestions);
    input.addEventListener('blur', closeSuggestions);
    input.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown' && resultSuggestions.length > 0) {
            event.preventDefault();
            activeIndex = (activeIndex + 1) % resultSuggestions.length;
            updateActiveSuggestion();
            return;
        }
        if (event.key === 'ArrowUp' && resultSuggestions.length > 0) {
            event.preventDefault();
            activeIndex = activeIndex <= 0 ? resultSuggestions.length - 1 : activeIndex - 1;
            updateActiveSuggestion();
            return;
        }
        if (event.key === 'Enter' && !suggestions.hidden && activeIndex >= 0) {
            event.preventDefault();
            selectSuggestion(resultSuggestions[activeIndex]);
            return;
        }
        if (event.key === 'Escape' && !suggestions.hidden) {
            event.preventDefault();
            closeSuggestions();
        }
    });

    return {close: closeSuggestions};
}

function parseActiveSegment(value) {
    const commaIndex = value.lastIndexOf(',');
    const trimmed = value.slice(commaIndex + 1).replace(/^\s+/, '');
    const negated = trimmed.startsWith('-');
    const query = negated ? trimmed.slice(1).replace(/^\s+/, '') : trimmed;
    return {commaIndex, negated, query};
}

function normalizeSuggestionNames(value) {
    return (Array.isArray(value) ? value : [])
        .filter((name) => typeof name === 'string' && name.length > 0)
        .slice(0, MAX_SUGGESTIONS);
}

function appendHighlightedText(container, text, query) {
    const normalizedText = text.toLowerCase();
    const normalizedQuery = String(query ?? '').toLowerCase();
    const matchIndex = normalizedQuery === '' ? -1 : normalizedText.indexOf(normalizedQuery);
    if (matchIndex < 0) {
        container.append(text);
        return;
    }
    if (matchIndex > 0) {
        container.append(text.slice(0, matchIndex));
    }
    container.append(el('strong', {
        className: 'search-suggestion-match',
        children: text.slice(matchIndex, matchIndex + normalizedQuery.length),
    }));
    if (matchIndex + normalizedQuery.length < text.length) {
        container.append(text.slice(matchIndex + normalizedQuery.length));
    }
}
