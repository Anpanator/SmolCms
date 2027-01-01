/**
 * Expense calculator page: private calculations, calculation creation, and
 * Monthly, Weekly, and Annual views rendered from API summaries.
 * Importing this module has no side effects.
 */
import {createApiClient, get, isAbortError, postJson} from '../api.js';
import {AccessLevel, hasAccessLevel} from '../accessLevel.js';
import {el} from '../dom.js';
import {normalizeCalculation, positiveId} from '../expenseCalculator/model.js';
import {openShareLinkModal} from '../expenseCalculator/shareLinkModal.js';
import {openTransactionModal} from '../expenseCalculator/transactionModal.js';
import {createExpenseWorkspace} from '../expenseCalculator/workspace.js';
import {
    clearMessage,
    createField,
    createMessageBox,
    messageForStatus,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {projectApiPath, RoutePath} from '../routes.js';
import {LIMITS, validateCalculationTitle} from '../validation.js';

const CALCULATIONS_URL = RoutePath.API_EXPENSE_CALCULATIONS;
const CALCULATIONS_POST_URL = RoutePath.API_EXPENSE_CALCULATIONS_POST;
const CALCULATION_QUERY_PARAM = 'calculation';
const SHARE_QUERY_PARAM = 'share';
// Shared reads use an isolated transport so a public share-link error never
// reaches the owner session's 401 login redirect handler.
const sharedReadClient = createApiClient();

/**
 * @param {{
 *   session?: *,
 *   query?: URLSearchParams|string,
 *   syncUrl?: ((path: string, options?: {replace?: boolean}) => *)|null,
 *   signal?: AbortSignal|null,
 *   onCleanup?: (cleanup: () => void) => void,
 *   now?: (() => Date)|Date,
 * }} [context]
 */
export function createExpenseCalculatorView({
    session = null,
    query = new URLSearchParams(window.location.search),
    syncUrl = null,
    signal = null,
    onCleanup = () => {},
    now = () => new Date(),
} = {}) {
    const initialParams = query instanceof URLSearchParams ? query : new URLSearchParams(query);
    const shareToken = initialParams.get(SHARE_QUERY_PARAM);
    if (shareToken !== null && shareToken !== '') {
        return createSharedExpenseCalculatorView({
            calculationId: parseUrlCalculationId(initialParams.get(CALCULATION_QUERY_PARAM)),
            shareToken,
            signal,
            onCleanup,
            now,
        });
    }

    const user = session?.getUser?.() ?? null;
    if (!hasAccessLevel(user, AccessLevel.NOVICE)) {
        return el('section', {
            className: 'page expense-calculator-page expense-calculator-denied-page',
            attributes: {tabindex: '-1'},
            children: [
                el('h1', {
                    className: 'page-title expense-calculator-page-title',
                    children: 'Expense Calculator',
                }),
                el('p', {
                    className: 'notice notice--warning expense-calculator-denied',
                    children: 'You do not have permission to use the expense calculator.',
                }),
            ],
        });
    }

    const initialCalculation = initialParams.get(CALCULATION_QUERY_PARAM);
    const initialCalculationId = parseUrlCalculationId(initialCalculation);
    const baseQueryParams = new URLSearchParams(initialParams);
    let pendingInitialCalculation = initialCalculation !== null;
    let calculations = [];
    let selectedCalculationId = null;
    let mode = 'empty';
    let modeBeforeAdd = 'empty';
    let listVersion = 0;
    let cleanedUp = false;
    let listButtons = new Map();
    let activeTransactionModal = null;
    let activeShareLinkModal = null;

    const addButton = el('button', {
        className: 'button button--primary expense-calculator-add-button',
        attributes: {type: 'button'},
        children: 'Add calculation',
    });
    const listMessage = createMessageBox();
    const listStatus = el('p', {
        className: 'expense-calculator-list-status',
        attributes: {role: 'status'},
        children: 'Loading calculations…',
    });
    const listEmpty = el('p', {
        className: 'expense-calculator-list-empty',
        attributes: {hidden: 'hidden'},
        children: 'No calculations yet.',
    });
    const calculationList = el('ul', {
        className: 'expense-calculator-list',
        attributes: {hidden: 'hidden'},
    });
    const sidebar = el('aside', {
        className: 'sidebar expense-calculator-sidebar',
        attributes: {'aria-label': 'Calculations'},
        children: [
            el('h2', {className: 'sidebar-title', children: 'Calculations'}),
            addButton,
            listMessage,
            listStatus,
            listEmpty,
            calculationList,
        ],
    });
    const addTransactionButton = el('button', {
        className: 'button button--primary expense-calculator-add-transaction',
        attributes: {type: 'button'},
        children: 'Add Transaction',
    });
    addTransactionButton.disabled = true;
    const shareLinkButton = el('button', {
        className: 'button expense-calculator-share-link-button',
        attributes: {type: 'button'},
        children: 'Share link',
    });
    shareLinkButton.disabled = true;
    const annualSummary = el('section', {
        className: 'expense-calculator-annual-summary',
        attributes: {'aria-label': 'Annual totals'},
    });
    annualSummary.hidden = true;
    const rightSidebar = el('aside', {
        className: 'sidebar expense-calculator-right-sidebar',
        attributes: {'aria-label': 'Actions'},
        children: [addTransactionButton, shareLinkButton, annualSummary],
    });
    const mainBody = el('div', {className: 'expense-calculator-main-body'});
    const mainContent = el('section', {
        className: 'content expense-calculator-main',
        attributes: {'aria-label': 'Calculation'},
        children: [mainBody],
    });
    const page = el('section', {
        className: 'layout expense-calculator-page expense-calculator-layout',
        attributes: {'aria-label': 'Expense Calculator'},
        children: [sidebar, mainContent, rightSidebar],
    });
    const workspace = createExpenseWorkspace({
        page,
        mainBody,
        annualSummary,
        signal,
        now,
        isStale,
        read: get,
        detailUrl: (calculationId) => projectApiPath(
            RoutePath.API_EXPENSE_CALCULATION,
            {calculationId},
        ),
        summaryUrl: (calculationId, params) => projectApiPath(
            RoutePath.API_EXPENSE_CALCULATION_SUMMARY,
            {calculationId},
        ) + `?${params}`,
        onEditOccurrence: editOccurrenceTransaction,
        onDetailStateChange: handleDetailStateChange,
    });

    function handleViewAbort() {
        syncActionButtons();
        closeShareLinkModal();
    }

    onCleanup(() => {
        cleanedUp = true;
        listVersion++;
        workspace.dispose();
        syncActionButtons();
        if (signal !== null) {
            signal.removeEventListener('abort', handleViewAbort);
        }
        closeTransactionModal();
        closeShareLinkModal();
    });
    if (signal !== null) {
        signal.addEventListener('abort', handleViewAbort, {once: true});
    }

    addButton.addEventListener('click', () => showAddView());
    addTransactionButton.addEventListener('click', () => showTransactionModal());
    shareLinkButton.addEventListener('click', () => showShareLinkModal());
    renderMain();
    void loadCalculations();
    return page;

    function isStale() {
        return cleanedUp || signal?.aborted === true;
    }

    function handleDetailStateChange() {
        if (mode === 'calculation') {
            renderMain();
        }
    }

    function updateActiveListItem() {
        for (const [calculationId, button] of listButtons) {
            const active = calculationId === selectedCalculationId;
            button.classList.toggle('expense-calculator-list-item--active', active);
            if (active) {
                button.setAttribute('aria-current', 'true');
            } else {
                button.removeAttribute('aria-current');
            }
        }
    }

    function renderCalculationList() {
        listButtons = new Map();
        if (calculations.length === 0) {
            calculationList.replaceChildren();
            calculationList.hidden = true;
            listEmpty.hidden = false;
            return;
        }
        const items = calculations.map((calculation) => {
            const button = el('button', {
                className: 'expense-calculator-list-item',
                attributes: {
                    type: 'button',
                    'data-calculation-id': String(calculation.id),
                },
                children: calculation.title,
            });
            button.addEventListener('click', () => {
                void selectCalculation(calculation.id);
            });
            listButtons.set(calculation.id, button);
            return el('li', {className: 'expense-calculator-list-entry', children: button});
        });
        calculationList.replaceChildren(...items);
        calculationList.hidden = false;
        listEmpty.hidden = true;
        updateActiveListItem();
    }

    async function loadCalculations() {
        const requestVersion = ++listVersion;
        listStatus.hidden = false;
        listStatus.textContent = 'Loading calculations…';
        calculationList.hidden = true;
        listEmpty.hidden = true;
        clearMessage(listMessage);
        try {
            const data = await get(CALCULATIONS_URL, {signal});
            if (isStale() || requestVersion !== listVersion) {
                return;
            }
            const entries = Array.isArray(data?.calculations) ? data.calculations : [];
            calculations = entries
                .map(normalizeCalculation)
                .filter((calculation) => calculation !== null);
            listStatus.hidden = true;
            renderCalculationList();
            if (pendingInitialCalculation) {
                pendingInitialCalculation = false;
                await applyInitialCalculation();
            }
        } catch (error) {
            if (isStale() || isAbortError(error) || requestVersion !== listVersion) {
                return;
            }
            listStatus.hidden = true;
            showMessage(listMessage, messageForStatus(error?.status ?? 0));
            if (calculations.length > 0) {
                calculationList.hidden = false;
                listEmpty.hidden = true;
            } else {
                calculationList.hidden = true;
                listEmpty.hidden = true;
            }
        }
    }

    async function applyInitialCalculation() {
        if (initialCalculationId !== null
            && calculations.some((calculation) => calculation.id === initialCalculationId)) {
            await selectCalculation(initialCalculationId, {updateUrl: false});
            return;
        }
        clearSelection();
        if (!isStale()) {
            syncCalculationUrl(buildCalculationHref(baseQueryParams, null), true);
        }
    }

    function clearSelection() {
        selectedCalculationId = null;
        mode = 'empty';
        modeBeforeAdd = 'empty';
        workspace.reset();
        closeTransactionModal();
        closeShareLinkModal();
        updateActiveListItem();
        renderMain();
    }

    async function selectCalculation(id, {updateUrl = true} = {}) {
        const calculationId = positiveId(id);
        if (calculationId === null || isStale()) {
            return;
        }
        const alreadySelected = selectedCalculationId === calculationId;
        if (updateUrl && !alreadySelected) {
            syncCalculationUrl(buildCalculationHref(baseQueryParams, calculationId), false);
        }
        closeTransactionModal();
        closeShareLinkModal();
        selectedCalculationId = calculationId;
        mode = 'calculation';
        modeBeforeAdd = 'empty';
        updateActiveListItem();
        await workspace.loadDetail(calculationId, {clear: true});
    }

    function renderMain() {
        workspace.detachView();
        syncActionButtons();
        if (mode === 'add') {
            return;
        }
        if (mode === 'calculation') {
            workspace.hideAnnualSummary();
            if (workspace.hasDetail()) {
                workspace.renderCalculation();
            } else {
                mainBody.replaceChildren(buildCalculationStatusView());
            }
            return;
        }
        workspace.hideAnnualSummary();
        mainBody.replaceChildren(buildEmptyView());
    }

    function syncActionButtons() {
        const disabled = mode !== 'calculation'
            || !workspace.hasDetail()
            || isStale();
        addTransactionButton.disabled = disabled;
        shareLinkButton.disabled = disabled;
    }

    function buildEmptyView() {
        return el('div', {
            className: 'expense-calculator-empty',
            children: [
                el('h2', {className: 'expense-calculator-empty-title', children: 'Select a calculation'}),
                el('p', {
                    children: 'Choose a calculation from the sidebar or add a new one to get started.',
                }),
            ],
        });
    }

    function buildCalculationStatusView() {
        const message = createMessageBox();
        let content = null;
        const detailError = workspace.getDetailError();
        if (detailError !== null) {
            showMessage(message, detailError);
            content = message;
        } else {
            content = el('p', {
                className: 'expense-calculator-status',
                attributes: {role: 'status'},
                children: 'Loading calculation…',
            });
        }
        return el('section', {
            className: 'expense-calculator-calculation expense-calculator-calculation-status',
            attributes: {'aria-label': 'Calculation'},
            children: [content],
        });
    }

    function showAddView() {
        if (mode === 'add') {
            return;
        }
        modeBeforeAdd = mode === 'calculation' ? 'calculation' : 'empty';
        mode = 'add';
        workspace.detachView();
        const {node, titleInput} = buildAddView();
        workspace.hideAnnualSummary();
        syncActionButtons();
        mainBody.replaceChildren(node);
        if (titleInput.isConnected) {
            titleInput.focus({preventScroll: true});
        }
    }

    function cancelAddView() {
        if (mode !== 'add') {
            return;
        }
        mode = modeBeforeAdd === 'calculation' ? 'calculation' : 'empty';
        modeBeforeAdd = 'empty';
        renderMain();
    }

    function buildAddView() {
        const titleField = createField({label: 'Title', name: 'title'});
        titleField.input.required = true;
        titleField.input.maxLength = LIMITS.calculationTitleMax;
        titleField.input.setAttribute('autocomplete', 'off');
        const currencyField = el('div', {
            className: 'field expense-calculator-currency-field',
            children: [
                el('span', {className: 'field-label', children: 'Currency'}),
                el('p', {className: 'expense-calculator-currency', children: 'EUR (€)'}),
            ],
        });
        const addMessage = createMessageBox();
        const saveButton = el('button', {
            className: 'button button--primary expense-calculator-save',
            attributes: {type: 'submit'},
            children: 'Save',
        });
        const cancelButton = el('button', {
            className: 'button expense-calculator-cancel',
            attributes: {type: 'button'},
            children: 'Cancel',
        });
        const form = el('form', {
            className: 'form expense-calculator-add-form',
            attributes: {novalidate: 'novalidate', 'aria-label': 'Add calculation'},
            children: [
                el('h2', {className: 'expense-calculator-add-title', children: 'Add calculation'}),
                titleField.wrapper,
                currencyField,
                addMessage,
                el('div', {
                    className: 'expense-calculator-form-actions',
                    children: [saveButton, cancelButton],
                }),
            ],
        });
        const node = el('section', {
            className: 'expense-calculator-add-view',
            attributes: {'aria-label': 'Add calculation'},
            children: form,
        });
        cancelButton.addEventListener('click', () => cancelAddView());
        form.addEventListener('submit', (event) => {
            void saveCalculation(event);
        });
        return {node, titleInput: titleField.input};

        function isCurrentAddView() {
            return mode === 'add' && mainBody.firstElementChild === node;
        }

        async function saveCalculation(event) {
            event.preventDefault();
            clearMessage(addMessage);
            const rawTitle = titleField.input.value;
            const titleError = validateCalculationTitle(rawTitle);
            setFieldErrors({title: titleField}, {title: titleError});
            if (titleError !== null) {
                showMessage(addMessage, titleError);
                return;
            }
            if (saveButton.disabled) {
                return;
            }
            saveButton.disabled = true;
            try {
                const data = await postJson(CALCULATIONS_POST_URL, {
                    title: rawTitle.trim(),
                    currency: 'EUR',
                });
                if (isStale()) {
                    return;
                }
                const created = normalizeCalculation(data?.calculation ?? data);
                if (created === null) {
                    if (isCurrentAddView()) {
                        showMessage(addMessage, 'The server returned an invalid calculation response.');
                    }
                    return;
                }
                if (isCurrentAddView()) {
                    await loadCalculations();
                    if (isStale()) {
                        return;
                    }
                    await selectCalculation(created.id);
                } else {
                    void loadCalculations();
                }
            } catch (error) {
                if (isStale() || isAbortError(error)) {
                    return;
                }
                if (isCurrentAddView()) {
                    showMessage(addMessage, messageForStatus(error?.status ?? 0));
                }
            } finally {
                if (!isStale() && isCurrentAddView()) {
                    saveButton.disabled = false;
                }
            }
        }
    }

    function closeTransactionModal() {
        if (activeTransactionModal === null) {
            return;
        }
        const modal = activeTransactionModal;
        activeTransactionModal = null;
        modal.close();
    }

    function showTransactionModal(transaction = null) {
        const detail = workspace.getDetail();
        if (detail === null || isStale()) {
            return;
        }
        closeShareLinkModal();
        closeTransactionModal();
        const calculation = detail.calculation;
        const modal = openTransactionModal({
            calculation,
            transaction,
            isStale,
            onChanged: refreshOpenCalculation,
            onClose: () => {
                if (activeTransactionModal === modal) {
                    activeTransactionModal = null;
                }
            },
        });
        activeTransactionModal = modal;
    }

    function closeShareLinkModal() {
        if (activeShareLinkModal === null) {
            return;
        }
        const modal = activeShareLinkModal;
        activeShareLinkModal = null;
        modal.close();
    }

    function showShareLinkModal() {
        const detail = workspace.getDetail();
        if (mode !== 'calculation' || detail === null || isStale()) {
            return;
        }
        closeTransactionModal();
        closeShareLinkModal();
        const modal = openShareLinkModal({
            calculation: detail.calculation,
            signal,
            isStale,
            onClose: () => {
                if (activeShareLinkModal === modal) {
                    activeShareLinkModal = null;
                }
            },
        });
        activeShareLinkModal = modal;
    }

    function editOccurrenceTransaction(transactionId) {
        const detail = workspace.getDetail();
        if (detail === null) {
            return;
        }
        const transaction = detail.transactions.find((entry) => entry.id === transactionId);
        if (transaction === undefined) {
            return;
        }
        showTransactionModal(transaction);
    }

    async function refreshOpenCalculation() {
        if (selectedCalculationId === null || isStale() || mode !== 'calculation') {
            return;
        }
        await workspace.loadDetail(selectedCalculationId);
    }

    function buildCalculationHref(params, calculationId) {
        const next = new URLSearchParams();
        let calculationSet = false;
        for (const [key, value] of params) {
            if (key !== CALCULATION_QUERY_PARAM) {
                next.append(key, value);
            } else if (!calculationSet && calculationId !== null) {
                next.append(CALCULATION_QUERY_PARAM, String(calculationId));
                calculationSet = true;
            }
        }
        if (calculationId !== null && !calculationSet) {
            next.append(CALCULATION_QUERY_PARAM, String(calculationId));
        }
        const search = next.toString();
        return search === '' ? RoutePath.EXPENSE_CALCULATOR : `${RoutePath.EXPENSE_CALCULATOR}?${search}`;
    }

    function syncCalculationUrl(href, replace) {
        if (isStale()) {
            return;
        }
        if (syncUrl !== null) {
            try {
                syncUrl(href, {replace});
            } catch {
                // History API failures must not break the calculator view.
            }
            return;
        }
        try {
            history[replace ? 'replaceState' : 'pushState']({}, '', href);
        } catch {
            // The History API is unavailable on some origins, such as file://.
        }
    }
}

function createSharedExpenseCalculatorView({
    calculationId,
    shareToken,
    signal = null,
    onCleanup = () => {},
    now = () => new Date(),
}) {
    let mode = calculationId === null ? 'invalid' : 'loading';
    let cleanedUp = false;

    const mainBody = el('div', {className: 'expense-calculator-main-body'});
    const mainContent = el('section', {
        className: 'content expense-calculator-main',
        attributes: {'aria-label': 'Calculation'},
        children: [mainBody],
    });
    const annualSummary = el('section', {
        className: 'expense-calculator-annual-summary',
        attributes: {'aria-label': 'Annual totals'},
    });
    annualSummary.hidden = true;
    const rightSidebar = el('aside', {
        className: 'sidebar expense-calculator-right-sidebar',
        attributes: {'aria-label': 'Annual totals'},
        children: [annualSummary],
    });
    rightSidebar.hidden = true;
    const page = el('section', {
        className: 'layout expense-calculator-page expense-calculator-layout '
            + 'expense-calculator-layout--shared expense-calculator-shared-page',
        attributes: {'aria-label': 'Expense Calculator'},
        children: [mainContent, rightSidebar],
    });
    const workspace = createExpenseWorkspace({
        page,
        mainBody,
        annualSummary,
        signal,
        now,
        isStale,
        read: sharedReadClient.get,
        detailUrl: (id) => buildSharedDetailUrl(id, shareToken),
        summaryUrl: (id, params) => buildSharedSummaryUrl(id, shareToken, params),
        buildHeader: (calculation) => el('header', {
            className: 'expense-calculator-calculation-header expense-calculator-shared-header',
            children: [
                el('h2', {
                    className: 'expense-calculator-title',
                    attributes: {'data-calculation-id': String(calculation.id)},
                    children: calculation.title,
                }),
                el('p', {
                    className: 'expense-calculator-shared-notice',
                    children: 'Read-only shared view',
                }),
            ],
        }),
        sectionClassName: 'expense-calculator-calculation expense-calculator-calculation--shared',
        sectionAttributes: (calculation) => ({'data-calculation-id': String(calculation.id)}),
        onEditOccurrence: null,
        onDetailStateChange: handleDetailStateChange,
        onSummaryNotFound: enterInvalidState,
        onAnnualVisibilityChange: (visible) => {
            rightSidebar.hidden = !visible;
            page.classList.toggle('expense-calculator-layout--with-annual', visible);
        },
    });

    onCleanup(() => {
        cleanedUp = true;
        workspace.dispose();
        if (signal !== null) {
            signal.removeEventListener('abort', handleViewAbort);
        }
    });
    if (signal !== null) {
        signal.addEventListener('abort', handleViewAbort, {once: true});
    }

    renderMain();
    if (calculationId !== null) {
        void loadSharedDetail();
    }
    return page;

    function handleViewAbort() {
        // Shared teardown never mutates the rendered view.
    }

    function isStale() {
        return cleanedUp || signal?.aborted === true;
    }

    function handleDetailStateChange(state) {
        if (state.status === 'loading') {
            mode = 'loading';
            renderMain();
            return;
        }
        if (state.status === 'ready') {
            mode = 'calculation';
            renderMain();
            return;
        }
        if (state.status === 'invalid'
            || (state.status === 'error' && state.error?.status === 404)) {
            enterInvalidState();
            return;
        }
        if (state.status === 'error') {
            mode = 'error';
            renderMain();
        }
    }

    function enterInvalidState() {
        workspace.reset();
        mode = 'invalid';
        workspace.hideAnnualSummary();
        renderMain();
    }

    function renderMain() {
        workspace.detachView();
        if (mode === 'calculation' && workspace.hasDetail()) {
            workspace.renderCalculation();
            return;
        }
        workspace.hideAnnualSummary();
        if (mode === 'invalid') {
            mainBody.replaceChildren(buildInvalidLinkView());
            return;
        }
        if (mode === 'error') {
            mainBody.replaceChildren(buildErrorView());
            return;
        }
        mainBody.replaceChildren(buildLoadingView());
    }

    function buildLoadingView() {
        return el('section', {
            className: 'expense-calculator-calculation expense-calculator-calculation-status '
                + 'expense-calculator-shared-loading',
            attributes: {'aria-label': 'Shared calculation'},
            children: [
                el('p', {
                    className: 'expense-calculator-status',
                    attributes: {role: 'status'},
                    children: 'Loading shared calculation…',
                }),
            ],
        });
    }

    function buildInvalidLinkView() {
        return el('section', {
            className: 'expense-calculator-calculation expense-calculator-shared-invalid',
            attributes: {'aria-label': 'Shared calculation'},
            children: [
                el('p', {
                    className: 'notice notice--warning expense-calculator-invalid-link',
                    attributes: {role: 'alert'},
                    children: 'This share link is invalid or has expired.',
                }),
            ],
        });
    }

    function buildErrorView() {
        const message = createMessageBox();
        showMessage(message, workspace.getDetailError() ?? messageForStatus(0));
        return el('section', {
            className: 'expense-calculator-calculation expense-calculator-calculation-status '
                + 'expense-calculator-shared-error',
            attributes: {'aria-label': 'Shared calculation'},
            children: [message],
        });
    }

    async function loadSharedDetail() {
        if (calculationId === null || isStale()) {
            return;
        }
        mode = 'loading';
        await workspace.loadDetail(calculationId, {clear: true});
    }
}

function buildSharedDetailUrl(calculationId, shareToken) {
    const params = new URLSearchParams();
    params.set(CALCULATION_QUERY_PARAM, String(calculationId));
    params.set(SHARE_QUERY_PARAM, shareToken);
    return `${RoutePath.API_SHARED_EXPENSE_CALCULATION}?${params.toString()}`;
}

function buildSharedSummaryUrl(calculationId, shareToken, summaryParams) {
    const params = new URLSearchParams();
    params.set(CALCULATION_QUERY_PARAM, String(calculationId));
    params.set(SHARE_QUERY_PARAM, shareToken);
    for (const [key, value] of summaryParams) {
        params.set(key, value);
    }
    return `${RoutePath.API_SHARED_EXPENSE_CALCULATION_SUMMARY}?${params.toString()}`;
}

function parseUrlCalculationId(value) {
    if (typeof value !== 'string' || !/^[1-9][0-9]*$/.test(value)) {
        return null;
    }
    const parsed = Number(value);
    return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : null;
}
