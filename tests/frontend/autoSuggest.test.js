import {assertDeepEqual, assertEqual, assertTrue, settle} from './assert.js';
import {deferred} from './mocks.js';
import {
    attachAutoSuggest,
    AUTO_SUGGEST_DEBOUNCE_MS,
    parseRawId,
} from '../../public/js/autoSuggest.js';

function fakeClock() {
    let now = 0;
    let nextId = 1;
    const timers = new Map();
    return {
        setTimeoutFn(callback, delay) {
            const id = nextId++;
            timers.set(id, {id, callback, at: now + Math.max(0, Number(delay) || 0)});
            return id;
        },
        clearTimeoutFn(id) {
            timers.delete(id);
        },
        advance(milliseconds) {
            const target = now + milliseconds;
            while (true) {
                const due = [...timers.values()]
                    .filter((timer) => timer.at <= target)
                    .sort((left, right) => left.at - right.at || left.id - right.id)[0];
                if (due === undefined) {
                    break;
                }
                now = due.at;
                timers.delete(due.id);
                due.callback();
            }
            now = target;
        },
        get pending() {
            return timers.size;
        },
    };
}

function mount(fixture, {
    loader = async () => [],
    onSubmit = async () => true,
    onInvalid = () => {},
    onLoadError = () => {},
    onSubmitError = () => {},
} = {}) {
    const clock = fakeClock();
    const container = document.createElement('div');
    container.className = 'auto-suggest';
    const input = document.createElement('input');
    input.type = 'text';
    const button = document.createElement('button');
    button.type = 'submit';
    button.textContent = 'Add';
    container.append(input, button);
    fixture.append(container);
    const component = attachAutoSuggest({
        input,
        container,
        submitButton: button,
        loadSuggestions: loader,
        onSubmit,
        onInvalid,
        onLoadError,
        onSubmitError,
        setTimeoutFn: clock.setTimeoutFn,
        clearTimeoutFn: clock.clearTimeoutFn,
    });
    input.focus();
    return {
        clock,
        container,
        input,
        button,
        component,
        cleanup() {
            component.destroy();
            container.remove();
        },
    };
}

function inputValue(input, value) {
    input.value = value;
    input.dispatchEvent(new Event('input', {bubbles: true}));
}

function key(input, keyValue) {
    const event = new KeyboardEvent('keydown', {key: keyValue, bubbles: true, cancelable: true});
    input.dispatchEvent(event);
    return event;
}

function options(component) {
    return [...component.listbox.querySelectorAll('[role="option"]')];
}

export function testRawIdParsingIsStrictAndNormalizesLeadingZeros() {
    const valid = new Map([
        ['1', 1],
        [' 0001 ', 1],
        ['0009007199254740991', Number.MAX_SAFE_INTEGER],
        ['9007199254740991', Number.MAX_SAFE_INTEGER],
    ]);
    for (const [raw, expected] of valid) {
        assertEqual(parseRawId(raw), expected, raw);
    }
    assertEqual(parseRawId(42), 42);
    for (const raw of [
        '', ' ', '0', '000', '-1', '+1', '1.0', '.5', '1e3', '1E3',
        'abc', 'SMC-1', 'Project name', '12x', '9007199254740992',
        '999999999999999999999999', null, undefined, {}, [],
    ]) {
        assertEqual(parseRawId(raw), null, String(raw));
    }
}

export async function testThresholdTrailingDebounceRawFirstRowLimitAndAria(fixture) {
    const queries = [];
    const mounted = mount(fixture, {
        loader: async (query) => {
            queries.push(query);
            return Array.from({length: 8}, (_, index) => ({id: index + 1, label: `Row ${index + 1}`}));
        },
    });
    const {clock, input, component, cleanup} = mounted;
    try {
        assertEqual(input.getAttribute('role'), 'combobox');
        assertEqual(input.getAttribute('aria-autocomplete'), 'list');
        assertEqual(input.getAttribute('aria-expanded'), 'false');
        assertEqual(component.listbox.getAttribute('role'), 'listbox');
        assertEqual(input.getAttribute('aria-controls'), component.listbox.id);

        inputValue(input, 'ab');
        clock.advance(1000);
        await settle();
        assertDeepEqual(queries, []);
        assertTrue(component.listbox.hidden);

        inputValue(input, 'abc');
        assertEqual(component.listbox.hidden, false, 'the raw row opens before the request');
        assertEqual(options(component).length, 1);
        assertEqual(options(component)[0].getAttribute('data-row-kind'), 'raw');
        assertEqual(options(component)[0].getAttribute('aria-selected'), 'true');
        assertEqual(input.getAttribute('aria-activedescendant'), options(component)[0].id);
        clock.advance(AUTO_SUGGEST_DEBOUNCE_MS - 1);
        assertDeepEqual(queries, []);

        inputValue(input, 'abcd');
        clock.advance(AUTO_SUGGEST_DEBOUNCE_MS - 1);
        assertDeepEqual(queries, [], 'editing restarts the trailing debounce');
        clock.advance(1);
        await settle();
        assertDeepEqual(queries, ['abcd']);
        assertEqual(options(component).length, 6, 'one raw row and at most five suggestions');
        assertEqual(options(component)[0].getAttribute('data-row-kind'), 'raw');
        assertEqual(options(component)[1].textContent, 'Row 1');
        assertEqual(options(component)[5].getAttribute('data-suggestion-id'), '5');
        assertEqual(options(component)[0].getAttribute('aria-selected'), 'true');
    } finally {
        cleanup();
    }
}

export async function testUnicodeThresholdAndMalformedSuggestionIds(fixture) {
    const queries = [];
    const mounted = mount(fixture, {
        loader: async (query) => {
            queries.push(query);
            return [
                {id: true, label: 'Boolean ID'},
                {id: '0007', label: '<img src=x onerror=alert(1)>'},
                {id: '9007199254740992', label: 'Unsafe ID'},
                {id: 8, label: 'Safe row'},
            ];
        },
    });
    const {clock, input, component, cleanup} = mounted;
    try {
        inputValue(input, '😀😀');
        clock.advance(1000);
        await settle();
        assertDeepEqual(queries, [], 'two Unicode code points do not meet the threshold');
        assertTrue(component.listbox.hidden);

        inputValue(input, '😀😀😀');
        clock.advance(250);
        await settle();
        assertDeepEqual(queries, ['😀😀😀']);
        const rows = options(component);
        assertEqual(rows.length, 3, 'raw plus only valid numeric IDs');
        assertEqual(rows[1].getAttribute('data-suggestion-id'), '7');
        assertEqual(rows[1].textContent, '<img src=x onerror=alert(1)>');
        assertEqual(component.listbox.querySelector('img'), null, 'labels render as text, not markup');
        assertEqual(rows[2].textContent, 'Safe row');
    } finally {
        cleanup();
    }
}

export async function testStaleResponsesAndBelowThresholdInputCannotReplaceOrStealActiveRow(fixture) {
    const requests = [];
    const mounted = mount(fixture, {
        loader: (query, {signal}) => {
            const response = deferred();
            requests.push({query, signal, ...response});
            return response.promise;
        },
    });
    const {clock, input, component, cleanup} = mounted;
    try {
        inputValue(input, 'abc');
        clock.advance(250);
        inputValue(input, 'abcd');
        assertEqual(requests.length, 1);
        assertEqual(requests[0].signal.aborted, true, 'the older request is aborted where possible');
        clock.advance(250);
        assertEqual(requests.length, 2);

        requests[1].resolve([{id: 2, label: 'New result'}]);
        await settle();
        key(input, 'ArrowDown');
        const activeId = input.getAttribute('aria-activedescendant');
        assertEqual(options(component)[1].id, activeId);
        requests[0].resolve([{id: 1, label: 'Stale result'}]);
        await settle();
        assertEqual(options(component).length, 2);
        assertEqual(options(component)[1].textContent, 'New result');
        assertEqual(input.getAttribute('aria-activedescendant'), activeId, 'a stale response cannot steal the active row');

        inputValue(input, 'abcde');
        clock.advance(250);
        assertEqual(requests.length, 3);
        inputValue(input, 'ab');
        assertEqual(requests[2].signal.aborted, true);
        assertTrue(component.listbox.hidden);
        requests[2].resolve([{id: 3, label: 'Too late'}]);
        await settle();
        assertTrue(component.listbox.hidden);
        assertEqual(options(component).length, 0);
    } finally {
        cleanup();
    }
}

export async function testKeyboardMouseAriaAndPendingGuardTriggerExactlyOneSelection(fixture) {
    const mutation = deferred();
    const submissions = [];
    const mounted = mount(fixture, {
        loader: async () => Array.from({length: 6}, (_, index) => ({id: index + 1, label: `Row ${index + 1}`})),
        onSubmit: (id, suggestion) => {
            submissions.push({id, suggestion});
            return mutation.promise;
        },
    });
    const {clock, input, button, component, cleanup} = mounted;
    try {
        inputValue(input, 'abc');
        clock.advance(250);
        await settle();
        assertEqual(document.activeElement, input);
        key(input, 'ArrowDown');
        key(input, 'ArrowDown');
        key(input, 'ArrowUp');
        assertEqual(input.getAttribute('aria-activedescendant'), options(component)[1].id);
        assertEqual(document.activeElement, input, 'arrows never leave the text input');

        options(component)[3].dispatchEvent(new MouseEvent('mouseover', {bubbles: true}));
        assertEqual(input.getAttribute('aria-activedescendant'), options(component)[3].id);
        options(component)[3].dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true}));
        options(component)[3].click();
        assertEqual(submissions.length, 1);
        assertEqual(submissions[0].id, 3);
        assertEqual(typeof submissions[0].id, 'number');
        assertEqual(submissions[0].suggestion.label, 'Row 3');
        assertEqual(input.value, 'Row 3');
        assertEqual(component.selectedId, 3);
        assertTrue(component.listbox.hidden);
        assertEqual(button.getAttribute('aria-disabled'), 'true');

        key(input, 'Enter');
        await component.submit();
        options(component)[3]?.click();
        assertEqual(submissions.length, 1, 'pending submission cannot be duplicated');
        mutation.resolve(true);
        await settle();
        assertEqual(input.value, '', 'success clears the query');
        assertEqual(component.selectedId, null);
        assertEqual(button.getAttribute('aria-disabled'), 'false');
    } finally {
        mutation.resolve(false);
        cleanup();
    }
}

export async function testRawEnterAndAddSubmitStrictIdsIncludingShortInputs(fixture) {
    const submissions = [];
    const invalid = [];
    const queries = [];
    const mounted = mount(fixture, {
        loader: async (query) => {
            queries.push(query);
            return [];
        },
        onSubmit: async (id) => {
            submissions.push(id);
            return false;
        },
        onInvalid: (value) => invalid.push(value),
    });
    const {input, component, cleanup} = mounted;
    try {
        inputValue(input, '0007');
        key(input, 'Enter');
        await settle();
        assertDeepEqual(submissions, [7], 'raw Enter normalizes leading zeros');
        assertEqual(input.value, '0007', 'a failed raw mutation retains its query');
        await component.submit();
        assertDeepEqual(submissions, [7, 7], 'Add retries the retained raw value');

        inputValue(input, '7');
        key(input, 'Enter');
        await settle();
        assertDeepEqual(submissions, [7, 7, 7], 'a one-character raw ID works without suggestions');
        assertDeepEqual(queries, [], 'raw submission cancels debounced suggestion work');

        for (const value of ['0', '-1', '1.2', '1e3', 'abc', 'SMC-1', '9007199254740992']) {
            inputValue(input, value);
            key(input, 'Enter');
            await component.submit();
        }
        assertEqual(submissions.length, 3, 'invalid raw values never send a mutation');
        assertDeepEqual(invalid, ['0', '0', '-1', '-1', '1.2', '1.2', '1e3', '1e3', 'abc', 'abc', 'SMC-1', 'SMC-1', '9007199254740992', '9007199254740992']);
    } finally {
        cleanup();
    }
}

export async function testSelectionErrorRetainsInternalIdForRetryAndEditingClearsIt(fixture) {
    const submissions = [];
    const invalid = [];
    const mounted = mount(fixture, {
        loader: async () => [{id: 42, label: 'Project ID / Task title'}],
        onSubmit: async (id) => {
            submissions.push(id);
            return false;
        },
        onInvalid: (value) => invalid.push(value),
    });
    const {clock, input, component, cleanup} = mounted;
    try {
        inputValue(input, 'task');
        clock.advance(250);
        await settle();
        key(input, 'ArrowDown');
        key(input, 'Enter');
        await settle();
        assertDeepEqual(submissions, [42]);
        assertEqual(input.value, 'Project ID / Task title');
        assertEqual(component.selectedId, 42);

        await component.submit();
        assertDeepEqual(submissions, [42, 42], 'Add retries the selected numeric ID, not its display label');
        inputValue(input, 'Project ID / Task title edited');
        assertEqual(component.selectedId, null, 'editing clears the stored internal ID');
        await component.submit();
        assertEqual(submissions.length, 2);
        assertDeepEqual(invalid, ['Project ID / Task title edited']);
    } finally {
        cleanup();
    }
}

export async function testEscapeTabAndOutsideClickCloseWithoutMutating(fixture) {
    let submissions = 0;
    const mounted = mount(fixture, {
        loader: async () => [{id: 9, label: 'Suggestion'}],
        onSubmit: async () => {
            submissions++;
            return true;
        },
    });
    const {clock, input, component, cleanup} = mounted;
    try {
        inputValue(input, 'abc');
        clock.advance(250);
        await settle();
        key(input, 'Escape');
        assertTrue(component.listbox.hidden);
        assertEqual(input.value, 'abc');
        assertEqual(submissions, 0);

        key(input, 'ArrowDown');
        clock.advance(250);
        await settle();
        assertEqual(component.listbox.hidden, false);
        key(input, 'Tab');
        assertTrue(component.listbox.hidden);
        assertEqual(submissions, 0);

        key(input, 'ArrowDown');
        clock.advance(250);
        await settle();
        document.body.dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
        assertTrue(component.listbox.hidden, 'outside mouse interaction closes the popover');
        assertEqual(submissions, 0);
    } finally {
        cleanup();
    }
}

export async function testLoadAndSubmitErrorsAreContainedAndKeepRawCorrectionPaths(fixture) {
    const loadErrors = [];
    const submitErrors = [];
    const submissions = [];
    const mounted = mount(fixture, {
        loader: async () => {
            throw new Error('offline');
        },
        onLoadError: (error) => loadErrors.push(error.message),
        onSubmit: async (id) => {
            submissions.push(id);
            throw new Error('mutation failed');
        },
        onSubmitError: (error) => submitErrors.push(error.message),
    });
    const {clock, input, component, cleanup} = mounted;
    try {
        inputValue(input, 'abc');
        clock.advance(250);
        await settle();
        assertDeepEqual(loadErrors, ['offline']);
        assertEqual(component.listbox.hidden, false);
        assertEqual(options(component).length, 1, 'the raw row remains available after a load error');
        assertEqual(options(component)[0].getAttribute('data-row-kind'), 'raw');

        inputValue(input, '123');
        key(input, 'Enter');
        await settle();
        assertDeepEqual(submissions, [123]);
        assertDeepEqual(submitErrors, ['mutation failed']);
        assertEqual(input.value, '123', 'a thrown mutation error retains the raw query');
    } finally {
        cleanup();
    }
}

export async function testRestoreSelectionRetainsNumericSubmissionAfterRefresh(fixture) {
    const submissions = [];
    const mounted = mount(fixture, {
        onSubmit: async (id, source) => {
            submissions.push({id, source});
            return true;
        },
    });
    const {input, component, cleanup} = mounted;
    try {
        const suggestion = {id: 42, label: 'ALP-42 / Restored task', projectIdValue: 'ALP-42'};
        component.restoreSelection(suggestion, suggestion.label);
        assertEqual(input.value, suggestion.label);
        assertEqual(component.selectedId, 42);
        assertTrue(component.listbox.hidden);
        assertEqual(await component.submit(), true);
        assertDeepEqual(submissions, [{id: 42, source: suggestion}]);
        assertEqual(input.value, '', 'a successful restored submission clears through the normal path');
    } finally {
        cleanup();
    }
}
