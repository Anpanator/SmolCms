/**
 * Expense calculator page: private calculations, calculation creation, and
 * Monthly, Weekly, and Annual views rendered from API summaries.
 * Importing this module has no side effects.
 */
import {createApiClient, get, isAbortError, postJson} from '../api.js';
import {AccessLevel, hasAccessLevel} from '../accessLevel.js';
import {el} from '../dom.js';
import {formatEuroCents} from '../expenseCalculator/money.js';
import {openShareLinkModal} from '../expenseCalculator/shareLinkModal.js';
import {openTransactionModal} from '../expenseCalculator/transactionModal.js';
import {
    clearMessage,
    createField,
    createMessageBox,
    messageForStatus,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {registerViewHotkeys} from '../hotkeys.js';
import {projectApiPath, RoutePath} from '../routes.js';
import {LIMITS, validateCalculationTitle} from '../validation.js';

const CALCULATIONS_URL = RoutePath.API_EXPENSE_CALCULATIONS;
const CALCULATIONS_POST_URL = RoutePath.API_EXPENSE_CALCULATIONS_POST;
const CALCULATION_QUERY_PARAM = 'calculation';
const SHARE_QUERY_PARAM = 'share';
// Shared reads use an isolated transport so a public share-link error never
// reaches the owner session's 401 login redirect handler.
const sharedReadClient = createApiClient();
const DEFAULT_VIEW = 'monthly';
const MONTH_NAMES = Object.freeze([
    'January',
    'February',
    'March',
    'April',
    'May',
    'June',
    'July',
    'August',
    'September',
    'October',
    'November',
    'December',
]);
const VIEW_OPTIONS = Object.freeze([
    {value: 'annual', label: 'Annual'},
    {value: 'monthly', label: 'Monthly'},
    {value: 'weekly', label: 'Weekly'},
]);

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
    let currentView = DEFAULT_VIEW;
    let cursor = currentLocalDate();
    let calculations = [];
    let selectedCalculationId = null;
    let currentDetail = null;
    let currentSummary = null;
    let mode = 'empty';
    let modeBeforeAdd = 'empty';
    let detailLoading = false;
    let detailError = null;
    let summaryLoading = false;
    let summaryError = null;
    let listVersion = 0;
    let detailVersion = 0;
    let summaryVersion = 0;
    let cleanedUp = false;
    let listButtons = new Map();
    let calculationRefs = null;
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
    const unregisterHotkeys = registerViewHotkeys(page, {
        ArrowLeft: handleNavigationKey,
        ArrowRight: handleNavigationKey,
        ArrowUp: handleNavigationKey,
        ArrowDown: handleNavigationKey,
    });

    function handleViewAbort() {
        syncActionButtons();
        closeShareLinkModal();
    }

    onCleanup(() => {
        cleanedUp = true;
        listVersion++;
        detailVersion++;
        summaryVersion++;
        calculationRefs = null;
        syncActionButtons();
        if (signal !== null) {
            signal.removeEventListener('abort', handleViewAbort);
        }
        unregisterHotkeys();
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

    function currentLocalDate() {
        return localDateFromNow(now);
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
        detailVersion++;
        summaryVersion++;
        selectedCalculationId = null;
        currentDetail = null;
        currentSummary = null;
        detailLoading = false;
        detailError = null;
        summaryLoading = false;
        summaryError = null;
        mode = 'empty';
        modeBeforeAdd = 'empty';
        calculationRefs = null;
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
        const requestVersion = ++detailVersion;
        summaryVersion++;
        selectedCalculationId = calculationId;
        currentDetail = null;
        currentSummary = null;
        detailLoading = true;
        detailError = null;
        summaryLoading = false;
        summaryError = null;
        mode = 'calculation';
        modeBeforeAdd = 'empty';
        calculationRefs = null;
        updateActiveListItem();
        renderMain();
        await loadDetail(calculationId, requestVersion);
    }

    async function loadDetail(calculationId, requestVersion) {
        const detailUrl = projectApiPath(
            RoutePath.API_EXPENSE_CALCULATION,
            {calculationId},
        );
        try {
            const data = await get(detailUrl, {signal});
            if (isStale()
                || requestVersion !== detailVersion
                || selectedCalculationId !== calculationId) {
                return;
            }
            const detail = normalizeDetail(data);
            if (detail === null) {
                detailLoading = false;
                detailError = 'The server returned an invalid calculation response.';
                if (mode === 'calculation') {
                    renderMain();
                }
                return;
            }
            currentDetail = detail;
            detailLoading = false;
            detailError = null;
            currentSummary = null;
            summaryError = null;
            summaryLoading = true;
            if (mode === 'calculation') {
                renderMain();
            }
            if (!isStale()
                && requestVersion === detailVersion
                && selectedCalculationId === calculationId) {
                await loadSummary();
            }
        } catch (error) {
            if (isStale()
                || isAbortError(error)
                || requestVersion !== detailVersion
                || selectedCalculationId !== calculationId) {
                return;
            }
            detailLoading = false;
            detailError = messageForStatus(error?.status ?? 0);
            if (mode === 'calculation') {
                renderMain();
            }
        }
    }

    async function loadSummary() {
        if (selectedCalculationId === null) {
            return;
        }
        const requestVersion = ++summaryVersion;
        const calculationId = selectedCalculationId;
        const view = currentView;
        const params = buildSummaryParams(view, cursor);
        const summaryUrl = projectApiPath(
            RoutePath.API_EXPENSE_CALCULATION_SUMMARY,
            {calculationId},
        ) + `?${params}`;
        summaryLoading = true;
        summaryError = null;
        currentSummary = null;
        if (mode === 'calculation' && calculationRefs !== null) {
            syncCalculationControls();
            renderSummaryArea();
        }
        try {
            const data = await get(summaryUrl, {signal});
            if (isStale()
                || requestVersion !== summaryVersion
                || selectedCalculationId !== calculationId
                || currentView !== view) {
                return;
            }
            const summary = normalizeSummary(data);
            if (summary === null) {
                summaryLoading = false;
                summaryError = 'The server returned an invalid summary response.';
                if (mode === 'calculation') {
                    renderSummaryArea();
                }
                return;
            }
            currentSummary = summary;
            summaryLoading = false;
            summaryError = null;
            if (mode === 'calculation') {
                renderSummaryArea();
            }
        } catch (error) {
            if (isStale()
                || isAbortError(error)
                || requestVersion !== summaryVersion
                || selectedCalculationId !== calculationId
                || currentView !== view) {
                return;
            }
            summaryLoading = false;
            currentSummary = null;
            summaryError = messageForStatus(error?.status ?? 0);
            if (mode === 'calculation') {
                renderSummaryArea();
            }
        }
    }

    function renderMain() {
        calculationRefs = null;
        syncActionButtons();
        if (mode === 'add') {
            return;
        }
        if (mode === 'calculation') {
            hideAnnualSummary();
            if (currentDetail !== null) {
                mainBody.replaceChildren(buildCalculationView());
                syncCalculationControls();
                renderSummaryArea();
            } else {
                mainBody.replaceChildren(buildCalculationStatusView());
            }
            return;
        }
        hideAnnualSummary();
        mainBody.replaceChildren(buildEmptyView());
    }

    function syncActionButtons() {
        const disabled = mode !== 'calculation'
            || currentDetail === null
            || isStale();
        addTransactionButton.disabled = disabled;
        shareLinkButton.disabled = disabled;
    }

    function hideAnnualSummary() {
        annualSummary.hidden = true;
        annualSummary.replaceChildren();
    }

    function showAnnualSummary(summary) {
        annualSummary.replaceChildren(
            el('h2', {
                className: 'sidebar-title expense-calculator-annual-summary-title',
                children: 'Annual totals',
            }),
            createTotals(summary.total),
        );
        annualSummary.hidden = false;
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
        calculationRefs = null;
        const {node, titleInput} = buildAddView();
        hideAnnualSummary();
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

    function buildCalculationView() {
        const viewButtons = new Map();
        const viewSelector = el('div', {
            className: 'expense-calculator-view-selector',
            attributes: {
                role: 'group',
                'aria-label': 'View',
                'aria-keyshortcuts': 'ArrowUp ArrowDown',
            },
            children: VIEW_OPTIONS.map((option) => {
                const button = el('button', {
                    className: 'expense-calculator-view-button',
                    attributes: {
                        type: 'button',
                        'data-view': option.value,
                        'aria-pressed': String(option.value === currentView),
                    },
                    children: option.label,
                });
                button.addEventListener('click', () => setCurrentView(option.value));
                viewButtons.set(option.value, button);
                return button;
            }),
        });
        const heading = el('h3', {
            className: 'expense-calculator-period-heading',
            children: formatPeriodHeading(currentView, cursor),
        });
        const periodNav = el('div', {
            className: 'expense-calculator-period-nav',
            attributes: {
                role: 'group',
                'aria-label': 'Period navigation',
                'aria-keyshortcuts': 'ArrowLeft ArrowRight',
            },
            children: [
                createPeriodButton('Previous', 'expense-calculator-previous', () => shiftPeriod(-1)),
                heading,
                createPeriodButton('Next', 'expense-calculator-next', () => shiftPeriod(1)),
                createPeriodButton('Today', 'expense-calculator-today', () => goToToday()),
            ],
        });
        const summaryMessage = createMessageBox();
        const summaryStatus = el('p', {
            className: 'expense-calculator-summary-status',
            attributes: {role: 'status'},
            children: 'Loading summary…',
        });
        const summaryBody = el('div', {className: 'expense-calculator-summary-body'});
        const node = el('section', {
            className: 'expense-calculator-calculation',
            attributes: {'aria-label': 'Calculation'},
            children: [
                el('div', {
                    className: 'expense-calculator-controls',
                    children: [viewSelector, periodNav],
                }),
                summaryMessage,
                summaryStatus,
                summaryBody,
            ],
        });
        calculationRefs = {
            viewButtons,
            heading,
            summaryMessage,
            summaryStatus,
            summaryBody,
        };
        return node;
    }

    function createPeriodButton(label, className, onClick) {
        const button = el('button', {
            className: `button expense-calculator-period-button ${className}`,
            attributes: {type: 'button'},
            children: label,
        });
        button.addEventListener('click', onClick);
        return button;
    }

    function syncCalculationControls() {
        if (calculationRefs === null) {
            return;
        }
        for (const [view, button] of calculationRefs.viewButtons) {
            button.setAttribute('aria-pressed', String(view === currentView));
        }
        calculationRefs.heading.textContent = formatPeriodHeading(currentView, cursor);
    }

    function renderSummaryArea() {
        if (calculationRefs === null) {
            hideAnnualSummary();
            return;
        }
        const {summaryMessage, summaryStatus, summaryBody} = calculationRefs;
        if (summaryLoading || (currentSummary === null && summaryError === null)) {
            hideAnnualSummary();
            clearMessage(summaryMessage);
            summaryStatus.hidden = false;
            summaryBody.replaceChildren();
            return;
        }
        if (summaryError !== null) {
            hideAnnualSummary();
            showMessage(summaryMessage, summaryError);
            summaryStatus.hidden = true;
            summaryBody.replaceChildren();
            return;
        }
        clearMessage(summaryMessage);
        summaryStatus.hidden = true;
        if (currentView === 'annual') {
            showAnnualSummary(currentSummary);
        } else {
            hideAnnualSummary();
        }
        summaryBody.replaceChildren(buildSummaryContent(
            currentSummary,
            currentView,
            editOccurrenceTransaction,
        ));
    }

    function setCurrentView(nextView) {
        if (isStale()
            || !VIEW_OPTIONS.some((option) => option.value === nextView)
            || nextView === currentView) {
            return;
        }
        currentView = nextView;
        void loadSummary();
    }

    function shiftPeriod(delta) {
        if (isStale() || currentDetail === null) {
            return;
        }
        cursor = shiftCursor(cursor, currentView, delta);
        void loadSummary();
    }

    function goToToday() {
        if (isStale() || currentDetail === null) {
            return;
        }
        cursor = currentLocalDate();
        void loadSummary();
    }

    function handleNavigationKey(event) {
        if (isKeyboardNavigationBlocked(event) || !isCalculationWorkspaceActive()) {
            return;
        }
        if (event.key === 'ArrowLeft') {
            event.preventDefault();
            shiftPeriod(-1);
            return;
        }
        if (event.key === 'ArrowRight') {
            event.preventDefault();
            shiftPeriod(1);
            return;
        }
        if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
            const nextView = adjacentView(currentView, event.key === 'ArrowUp' ? -1 : 1);
            if (nextView === null) {
                return;
            }
            event.preventDefault();
            setCurrentView(nextView);
        }
    }

    function isCalculationWorkspaceActive() {
        return !isStale()
            && mode === 'calculation'
            && currentDetail !== null
            && !detailLoading
            && detailError === null
            && calculationRefs !== null;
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
        if (currentDetail === null || isStale()) {
            return;
        }
        closeShareLinkModal();
        closeTransactionModal();
        const calculation = currentDetail.calculation;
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
        if (mode !== 'calculation' || currentDetail === null || isStale()) {
            return;
        }
        closeTransactionModal();
        closeShareLinkModal();
        const modal = openShareLinkModal({
            calculation: currentDetail.calculation,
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
        if (currentDetail === null) {
            return;
        }
        const transaction = currentDetail.transactions.find((entry) => entry.id === transactionId);
        if (transaction === undefined) {
            return;
        }
        showTransactionModal(transaction);
    }

    async function refreshOpenCalculation() {
        if (selectedCalculationId === null || isStale() || mode !== 'calculation') {
            return;
        }
        const calculationId = selectedCalculationId;
        const requestVersion = ++detailVersion;
        await loadDetail(calculationId, requestVersion);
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
    let currentView = DEFAULT_VIEW;
    let cursor = localDateFromNow(now);
    let currentDetail = null;
    let currentSummary = null;
    let mode = calculationId === null ? 'invalid' : 'loading';
    let detailLoading = false;
    let detailError = null;
    let summaryLoading = false;
    let summaryError = null;
    let detailVersion = 0;
    let summaryVersion = 0;
    let cleanedUp = false;
    let calculationRefs = null;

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
    const unregisterHotkeys = registerViewHotkeys(page, {
        ArrowLeft: handleNavigationKey,
        ArrowRight: handleNavigationKey,
        ArrowUp: handleNavigationKey,
        ArrowDown: handleNavigationKey,
    });

    onCleanup(() => {
        cleanedUp = true;
        detailVersion++;
        summaryVersion++;
        calculationRefs = null;
        if (signal !== null) {
            signal.removeEventListener('abort', handleViewAbort);
        }
        unregisterHotkeys();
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

    function enterInvalidState() {
        detailVersion++;
        summaryVersion++;
        currentDetail = null;
        currentSummary = null;
        detailLoading = false;
        detailError = null;
        summaryLoading = false;
        summaryError = null;
        calculationRefs = null;
        mode = 'invalid';
        hideAnnualSummary();
        renderMain();
    }

    function renderMain() {
        calculationRefs = null;
        if (mode === 'calculation' && currentDetail !== null) {
            mainBody.replaceChildren(buildCalculationView());
            syncCalculationControls();
            renderSummaryArea();
            return;
        }
        hideAnnualSummary();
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
        showMessage(message, detailError ?? messageForStatus(0));
        return el('section', {
            className: 'expense-calculator-calculation expense-calculator-calculation-status '
                + 'expense-calculator-shared-error',
            attributes: {'aria-label': 'Shared calculation'},
            children: [message],
        });
    }

    function buildCalculationView() {
        const viewButtons = new Map();
        const viewSelector = el('div', {
            className: 'expense-calculator-view-selector',
            attributes: {
                role: 'group',
                'aria-label': 'View',
                'aria-keyshortcuts': 'ArrowUp ArrowDown',
            },
            children: VIEW_OPTIONS.map((option) => {
                const button = el('button', {
                    className: 'expense-calculator-view-button',
                    attributes: {
                        type: 'button',
                        'data-view': option.value,
                        'aria-pressed': String(option.value === currentView),
                    },
                    children: option.label,
                });
                button.addEventListener('click', () => setCurrentView(option.value));
                viewButtons.set(option.value, button);
                return button;
            }),
        });
        const heading = el('h3', {
            className: 'expense-calculator-period-heading',
            children: formatPeriodHeading(currentView, cursor),
        });
        const periodNav = el('div', {
            className: 'expense-calculator-period-nav',
            attributes: {
                role: 'group',
                'aria-label': 'Period navigation',
                'aria-keyshortcuts': 'ArrowLeft ArrowRight',
            },
            children: [
                createPeriodButton('Previous', 'expense-calculator-previous', () => shiftPeriod(-1)),
                heading,
                createPeriodButton('Next', 'expense-calculator-next', () => shiftPeriod(1)),
                createPeriodButton('Today', 'expense-calculator-today', () => goToToday()),
            ],
        });
        const summaryMessage = createMessageBox();
        const summaryStatus = el('p', {
            className: 'expense-calculator-summary-status',
            attributes: {role: 'status'},
            children: 'Loading summary…',
        });
        const summaryBody = el('div', {className: 'expense-calculator-summary-body'});
        const calculation = currentDetail.calculation;
        const node = el('section', {
            className: 'expense-calculator-calculation expense-calculator-calculation--shared',
            attributes: {
                'aria-label': 'Calculation',
                'data-calculation-id': String(calculation.id),
            },
            children: [
                el('header', {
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
                el('div', {
                    className: 'expense-calculator-controls',
                    children: [viewSelector, periodNav],
                }),
                summaryMessage,
                summaryStatus,
                summaryBody,
            ],
        });
        calculationRefs = {
            viewButtons,
            heading,
            summaryMessage,
            summaryStatus,
            summaryBody,
        };
        return node;
    }

    function createPeriodButton(label, className, onClick) {
        const button = el('button', {
            className: `button expense-calculator-period-button ${className}`,
            attributes: {type: 'button'},
            children: label,
        });
        button.addEventListener('click', onClick);
        return button;
    }

    function syncCalculationControls() {
        if (calculationRefs === null) {
            return;
        }
        for (const [view, button] of calculationRefs.viewButtons) {
            button.setAttribute('aria-pressed', String(view === currentView));
        }
        calculationRefs.heading.textContent = formatPeriodHeading(currentView, cursor);
    }

    function hideAnnualSummary() {
        annualSummary.hidden = true;
        annualSummary.replaceChildren();
        rightSidebar.hidden = true;
        page.classList.remove('expense-calculator-layout--with-annual');
    }

    function showAnnualSummary(summary) {
        annualSummary.replaceChildren(
            el('h2', {
                className: 'sidebar-title expense-calculator-annual-summary-title',
                children: 'Annual totals',
            }),
            createTotals(summary.total),
        );
        annualSummary.hidden = false;
        rightSidebar.hidden = false;
        page.classList.add('expense-calculator-layout--with-annual');
    }

    function renderSummaryArea() {
        if (calculationRefs === null) {
            hideAnnualSummary();
            return;
        }
        const {summaryMessage, summaryStatus, summaryBody} = calculationRefs;
        if (summaryLoading || (currentSummary === null && summaryError === null)) {
            hideAnnualSummary();
            clearMessage(summaryMessage);
            summaryStatus.hidden = false;
            summaryStatus.textContent = 'Loading summary…';
            summaryBody.replaceChildren();
            return;
        }
        if (summaryError !== null) {
            hideAnnualSummary();
            showMessage(summaryMessage, summaryError);
            summaryStatus.hidden = true;
            summaryBody.replaceChildren();
            return;
        }
        clearMessage(summaryMessage);
        summaryStatus.hidden = true;
        if (currentView === 'annual') {
            showAnnualSummary(currentSummary);
        } else {
            hideAnnualSummary();
        }
        summaryBody.replaceChildren(buildSummaryContent(
            currentSummary,
            currentView,
            null,
        ));
    }

    async function loadSharedDetail() {
        if (calculationId === null || isStale()) {
            return;
        }
        const requestVersion = ++detailVersion;
        mode = 'loading';
        detailLoading = true;
        detailError = null;
        renderMain();
        try {
            const data = await sharedReadClient.get(buildSharedDetailUrl(calculationId, shareToken), {signal});
            if (isStale() || requestVersion !== detailVersion) {
                return;
            }
            const detail = normalizeDetail(data);
            if (detail === null) {
                enterInvalidState();
                return;
            }
            currentDetail = detail;
            detailLoading = false;
            detailError = null;
            currentSummary = null;
            summaryLoading = true;
            summaryError = null;
            mode = 'calculation';
            renderMain();
            if (!isStale() && requestVersion === detailVersion) {
                await loadSharedSummary();
            }
        } catch (error) {
            if (isStale() || isAbortError(error) || requestVersion !== detailVersion) {
                return;
            }
            if (error?.status === 404) {
                enterInvalidState();
                return;
            }
            detailLoading = false;
            detailError = messageForStatus(error?.status ?? 0);
            mode = 'error';
            renderMain();
        }
    }

    async function loadSharedSummary() {
        if (calculationId === null
            || isStale()
            || mode !== 'calculation'
            || currentDetail === null) {
            return;
        }
        const requestVersion = ++summaryVersion;
        const view = currentView;
        const summaryUrl = buildSharedSummaryUrl(calculationId, shareToken, view, cursor);
        summaryLoading = true;
        summaryError = null;
        currentSummary = null;
        if (calculationRefs !== null) {
            syncCalculationControls();
            renderSummaryArea();
        }
        try {
            const data = await sharedReadClient.get(summaryUrl, {signal});
            if (isStale()
                || requestVersion !== summaryVersion
                || mode !== 'calculation'
                || currentDetail === null
                || currentView !== view) {
                return;
            }
            const summary = normalizeSummary(data);
            if (summary === null) {
                summaryLoading = false;
                summaryError = 'The server returned an invalid summary response.';
                if (calculationRefs !== null) {
                    renderSummaryArea();
                }
                return;
            }
            currentSummary = summary;
            summaryLoading = false;
            summaryError = null;
            if (calculationRefs !== null) {
                renderSummaryArea();
            }
        } catch (error) {
            if (isStale()
                || isAbortError(error)
                || requestVersion !== summaryVersion
                || mode !== 'calculation'
                || currentDetail === null
                || currentView !== view) {
                return;
            }
            if (error?.status === 404) {
                enterInvalidState();
                return;
            }
            summaryLoading = false;
            currentSummary = null;
            summaryError = messageForStatus(error?.status ?? 0);
            if (calculationRefs !== null) {
                renderSummaryArea();
            }
        }
    }

    function setCurrentView(nextView) {
        if (isStale()
            || !VIEW_OPTIONS.some((option) => option.value === nextView)
            || nextView === currentView) {
            return;
        }
        currentView = nextView;
        void loadSharedSummary();
    }

    function shiftPeriod(delta) {
        if (isStale() || currentDetail === null) {
            return;
        }
        cursor = shiftCursor(cursor, currentView, delta);
        void loadSharedSummary();
    }

    function goToToday() {
        if (isStale() || currentDetail === null) {
            return;
        }
        cursor = localDateFromNow(now);
        void loadSharedSummary();
    }

    function handleNavigationKey(event) {
        if (isKeyboardNavigationBlocked(event) || !isCalculationWorkspaceActive()) {
            return;
        }
        if (event.key === 'ArrowLeft') {
            event.preventDefault();
            shiftPeriod(-1);
            return;
        }
        if (event.key === 'ArrowRight') {
            event.preventDefault();
            shiftPeriod(1);
            return;
        }
        if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
            const nextView = adjacentView(currentView, event.key === 'ArrowUp' ? -1 : 1);
            if (nextView === null) {
                return;
            }
            event.preventDefault();
            setCurrentView(nextView);
        }
    }

    function isCalculationWorkspaceActive() {
        return !isStale()
            && mode === 'calculation'
            && currentDetail !== null
            && !detailLoading
            && detailError === null
            && calculationRefs !== null;
    }
}

function adjacentView(view, direction) {
    const index = VIEW_OPTIONS.findIndex((option) => option.value === view);
    if (index < 0) {
        return null;
    }
    return VIEW_OPTIONS[index + direction]?.value ?? null;
}

function localDateFromNow(now) {
    const value = typeof now === 'function' ? now() : now;
    const date = value instanceof Date && !Number.isNaN(value.getTime()) ? value : new Date();
    return new Date(date.getFullYear(), date.getMonth(), date.getDate(), 12, 0, 0, 0);
}

function isKeyboardNavigationBlocked(event) {
    if (event.defaultPrevented
        || event.altKey
        || event.ctrlKey
        || event.metaKey
        || event.shiftKey) {
        return true;
    }
    const target = event.target;
    if (target instanceof Element && (
        target.closest('input, textarea, select, [contenteditable="true"]') !== null
        || (target instanceof HTMLElement && target.isContentEditable)
    )) {
        return true;
    }
    return document.querySelector(
        '.modal-backdrop, dialog[open], [role="dialog"][aria-modal="true"]',
    ) !== null;
}

function buildSharedDetailUrl(calculationId, shareToken) {
    const params = new URLSearchParams();
    params.set(CALCULATION_QUERY_PARAM, String(calculationId));
    params.set(SHARE_QUERY_PARAM, shareToken);
    return `${RoutePath.API_SHARED_EXPENSE_CALCULATION}?${params.toString()}`;
}

function buildSharedSummaryUrl(calculationId, shareToken, view, date) {
    const params = new URLSearchParams();
    params.set(CALCULATION_QUERY_PARAM, String(calculationId));
    params.set(SHARE_QUERY_PARAM, shareToken);
    for (const [key, value] of buildSummaryParams(view, date)) {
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

function positiveId(value) {
    if (typeof value === 'number') {
        return Number.isSafeInteger(value) && value > 0 ? value : null;
    }
    if (typeof value !== 'string') {
        return null;
    }
    const trimmed = value.trim();
    if (!/^[0-9]+$/.test(trimmed)) {
        return null;
    }
    const parsed = Number(trimmed);
    return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : null;
}

function normalizeCalculation(value) {
    if (value === null || typeof value !== 'object') {
        return null;
    }
    const id = positiveId(value.id);
    if (id === null) {
        return null;
    }
    return {
        id,
        title: typeof value.title === 'string' ? value.title : '',
        currency: typeof value.currency === 'string' ? value.currency : 'EUR',
        created: typeof value.created === 'string' ? value.created : '',
    };
}

function normalizeDetail(data) {
    const calculation = normalizeCalculation(data?.calculation);
    if (calculation === null) {
        return null;
    }
    return {
        calculation,
        transactions: Array.isArray(data?.transactions)
            ? data.transactions.map(normalizeTransaction).filter((transaction) => transaction !== null)
            : [],
    };
}

function normalizeTransaction(value) {
    if (value === null || typeof value !== 'object') {
        return null;
    }
    const id = positiveId(value.id);
    if (id === null) {
        return null;
    }
    return {
        id,
        calculationId: positiveId(value.calculationId),
        type: value.type === 'income' ? 'income' : 'expense',
        amountCents: safeCents(value.amountCents),
        interval: ['once', 'weekly', 'monthly', 'annually'].includes(value.interval)
            ? value.interval
            : 'once',
        frequency: positiveIntegerOr(value.frequency, 1),
        dayOfWeek: optionalPositiveInteger(value.dayOfWeek, 7),
        dayOfMonth: optionalPositiveInteger(value.dayOfMonth, 31),
        month: optionalPositiveInteger(value.month, 12),
        startDate: typeof value.startDate === 'string' ? value.startDate : '',
        endDate: typeof value.endDate === 'string' ? value.endDate : '',
    };
}

function positiveIntegerOr(value, fallback) {
    return Number.isSafeInteger(value) && value >= 1 ? value : fallback;
}

function optionalPositiveInteger(value, maximum) {
    return Number.isSafeInteger(value) && value >= 1 && value <= maximum ? value : null;
}

function normalizeSummary(data) {
    if (data === null || typeof data !== 'object' || !Array.isArray(data.periods)) {
        return null;
    }
    return {
        view: typeof data.view === 'string' ? data.view : '',
        periods: data.periods.map((period) => ({
            isoYear: Number.isSafeInteger(period?.isoYear) ? period.isoYear : null,
            weekNumber: Number.isSafeInteger(period?.weekNumber) ? period.weekNumber : null,
            year: Number.isSafeInteger(period?.year) ? period.year : null,
            month: Number.isSafeInteger(period?.month) ? period.month : null,
            startDate: typeof period?.startDate === 'string' ? period.startDate : '',
            endDate: typeof period?.endDate === 'string' ? period.endDate : '',
            occurrences: Array.isArray(period?.occurrences)
                ? period.occurrences.map(normalizeOccurrence)
                : [],
            totals: normalizeTotals(period?.totals),
        })),
        total: normalizeTotals(data.total),
    };
}

function normalizeOccurrence(value) {
    return {
        transactionId: positiveId(value?.transactionId),
        date: typeof value?.date === 'string' ? value.date : '',
        type: value?.type === 'income' ? 'income' : 'expense',
        amountCents: safeCents(value?.amountCents),
    };
}

function normalizeTotals(value) {
    return {
        incomeCents: safeCents(value?.incomeCents),
        expenseCents: safeCents(value?.expenseCents),
        netCents: safeCents(value?.netCents),
    };
}

function safeCents(value) {
    return Number.isSafeInteger(value) ? value : 0;
}

function buildSummaryContent(summary, view, onEditOccurrence) {
    return view === 'annual'
        ? buildAnnualWeekGrid(summary, onEditOccurrence)
        : buildPeriodCards(summary, view, onEditOccurrence);
}

function buildPeriodCards(summary, view, onEditOccurrence) {
    const periods = summary.periods.length > 0
        ? summary.periods
        : [{
            year: null,
            month: null,
            isoYear: null,
            weekNumber: null,
            startDate: '',
            endDate: '',
            occurrences: [],
            totals: summary.total,
        }];
    return el('div', {
        className: `expense-calculator-cards expense-calculator-cards--${view}`,
        children: periods.map((period) => buildPeriodCard(period, view, onEditOccurrence)),
    });
}

function buildPeriodCard(period, view, onEditOccurrence) {
    const title = view === 'monthly'
        ? monthlyPeriodLabel(period)
        : weeklyPeriodLabel(period);
    const range = formatDateRange(period);
    const occurrences = period.occurrences.length === 0
        ? el('p', {
            className: 'expense-calculator-period-empty',
            children: 'No occurrences in this period.',
        })
        : buildOccurrenceList(period.occurrences, onEditOccurrence);
    return el('article', {
        className: `expense-calculator-period-card expense-calculator-period-card--${view}`,
        attributes: {
            'data-start-date': period.startDate,
            'data-end-date': period.endDate,
        },
        children: [
            el('header', {
                className: 'expense-calculator-period-card-header',
                children: [
                    el('h3', {className: 'expense-calculator-period-title', children: title}),
                    range === ''
                        ? null
                        : el('p', {className: 'expense-calculator-period-range', children: range}),
                ],
            }),
            occurrences,
            createTotals(period.totals),
        ],
    });
}

function monthlyPeriodLabel(period) {
    if (Number.isSafeInteger(period.month) && period.month >= 1 && period.month <= 12) {
        const yearPart = Number.isSafeInteger(period.year) ? ` ${period.year}` : '';
        return `${MONTH_NAMES[period.month - 1]}${yearPart}`;
    }
    return formatDateRange(period) || 'Selected month';
}

function weeklyPeriodLabel(period) {
    const weekPart = Number.isSafeInteger(period.weekNumber)
        ? `CW ${period.weekNumber}`
        : 'Selected week';
    const yearPart = Number.isSafeInteger(period.isoYear) ? `, ${period.isoYear}` : '';
    return `${weekPart}${yearPart}`;
}

function buildAnnualWeekGrid(summary, onEditOccurrence) {
    return el('div', {
        className: 'expense-calculator-week-grid',
        attributes: {role: 'list', 'aria-label': 'ISO calendar weeks'},
        children: summary.periods.map((period, index) => buildWeekCell(period, index, onEditOccurrence)),
    });
}

function buildWeekCell(period, index, onEditOccurrence) {
    const weekNumber = Number.isSafeInteger(period.weekNumber) ? period.weekNumber : index + 1;
    const range = formatDateRange(period);
    const occurrences = period.occurrences.length === 0
        ? el('p', {className: 'expense-calculator-week-empty', children: 'No occurrences'})
        : buildOccurrenceList(period.occurrences, onEditOccurrence);
    return el('article', {
        className: 'expense-calculator-week-cell',
        attributes: {
            role: 'listitem',
            'data-week-number': String(weekNumber),
        },
        children: [
            el('header', {
                className: 'expense-calculator-week-header',
                children: [
                    el('h3', {
                        className: 'expense-calculator-week-title',
                        children: `CW ${weekNumber}`,
                    }),
                    range === ''
                        ? null
                        : el('p', {className: 'expense-calculator-week-range', children: range}),
                ],
            }),
            occurrences,
        ],
    });
}

function buildOccurrenceList(occurrences, onEditOccurrence) {
    return el('ul', {
        className: 'expense-calculator-occurrences',
        children: occurrences.map((occurrence) => buildOccurrenceItem(occurrence, onEditOccurrence)),
    });
}

function buildOccurrenceItem(occurrence, onEditOccurrence) {
    const type = occurrence.type === 'income' ? 'income' : 'expense';
    const label = type === 'income' ? 'Income' : 'Expense';
    const dateAttributes = occurrence.date === '' ? {} : {datetime: occurrence.date};
    const children = [
        el('time', {
            className: 'expense-calculator-occurrence-date',
            attributes: dateAttributes,
            children: occurrence.date,
        }),
        el('span', {
            className: 'expense-calculator-occurrence-type',
            children: label,
        }),
        el('span', {
            className: 'expense-calculator-occurrence-amount',
            children: formatEuroCents(occurrence.amountCents),
        }),
    ];
    if (typeof onEditOccurrence === 'function') {
        const editAttributes = {
            type: 'button',
            'aria-label': `Edit ${label.toLowerCase()} transaction on ${occurrence.date} for ${formatEuroCents(occurrence.amountCents)}`,
        };
        if (occurrence.transactionId !== null) {
            editAttributes['data-transaction-id'] = String(occurrence.transactionId);
        }
        const editButton = el('button', {
            className: 'button expense-calculator-occurrence-edit',
            attributes: editAttributes,
            children: 'Edit',
        });
        if (occurrence.transactionId !== null) {
            editButton.addEventListener('click', (event) => {
                event.preventDefault();
                onEditOccurrence(occurrence.transactionId);
            });
        } else {
            editButton.disabled = true;
        }
        children.push(editButton);
    }
    return el('li', {
        className: `expense-calculator-occurrence expense-calculator-occurrence--${type}`,
        children,
    });
}

function createTotals(totals) {
    return el('dl', {
        className: 'expense-calculator-totals',
        children: [
            createTotalRow('income', 'Total income', totals.incomeCents),
            createTotalRow('expense', 'Total expenses', totals.expenseCents),
            createTotalRow('net', 'Net sum', totals.netCents),
        ],
    });
}

function createTotalRow(key, label, cents) {
    return el('div', {
        className: `expense-calculator-total expense-calculator-total--${key}`,
        attributes: {'data-total': key},
        children: [
            el('dt', {children: label}),
            el('dd', {children: formatEuroCents(cents)}),
        ],
    });
}

function formatDateRange(period) {
    if (period.startDate !== '' && period.endDate !== '') {
        return `${period.startDate} – ${period.endDate}`;
    }
    return period.startDate !== '' ? period.startDate : period.endDate;
}

function buildSummaryParams(view, date) {
    const params = new URLSearchParams();
    params.set('view', view);
    if (view === 'annual') {
        params.set('year', String(date.getFullYear()));
    } else if (view === 'monthly') {
        params.set('year', String(date.getFullYear()));
        params.set('month', String(date.getMonth() + 1));
    } else {
        const iso = isoWeekOf(date);
        params.set('year', String(iso.year));
        params.set('week', String(iso.week));
    }
    return params;
}

function formatPeriodHeading(view, date) {
    if (view === 'annual') {
        return String(date.getFullYear());
    }
    if (view === 'monthly') {
        return `${MONTH_NAMES[date.getMonth()]} ${date.getFullYear()}`;
    }
    const iso = isoWeekOf(date);
    return `${iso.year} CW ${iso.week}`;
}

function isoWeekOf(date) {
    const utc = new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()));
    const day = utc.getUTCDay() || 7;
    utc.setUTCDate(utc.getUTCDate() + 4 - day);
    const isoYear = utc.getUTCFullYear();
    const yearStart = new Date(Date.UTC(isoYear, 0, 1));
    const week = Math.ceil((((utc.getTime() - yearStart.getTime()) / 86400000) + 1) / 7);
    return {year: isoYear, week};
}

function shiftCursor(date, view, step) {
    if (view === 'annual') {
        return createLocalDate(date.getFullYear() + step, date.getMonth(), date.getDate());
    }
    if (view === 'monthly') {
        const targetMonthIndex = date.getMonth() + step;
        const targetYear = date.getFullYear() + Math.floor(targetMonthIndex / 12);
        const normalizedMonth = ((targetMonthIndex % 12) + 12) % 12;
        const day = Math.min(date.getDate(), daysInMonth(targetYear, normalizedMonth));
        return createLocalDate(targetYear, normalizedMonth, day);
    }
    const next = createLocalDate(date.getFullYear(), date.getMonth(), date.getDate());
    next.setDate(next.getDate() + step * 7);
    return createLocalDate(next.getFullYear(), next.getMonth(), next.getDate());
}

function createLocalDate(year, monthIndex, day) {
    const date = new Date(2000, 0, 1, 12, 0, 0, 0);
    date.setFullYear(year, monthIndex, day);
    return date;
}

function daysInMonth(year, monthIndex) {
    return createLocalDate(year, monthIndex + 1, 0).getDate();
}
