/**
 * Reusable expense-calculator workspace: detail and summary loading, period
 * and view navigation, annual totals, occurrence rendering, and arrow
 * hotkeys. Owner and read-only shared views supply their transport,
 * endpoints, header, edit callback, and state transition hooks.
 * Importing this module has no side effects.
 */
import {isAbortError} from '../api.js';
import {el} from '../dom.js';
import {
    clearMessage,
    createMessageBox,
    messageForStatus,
    showMessage,
} from '../forms.js';
import {registerViewHotkeys, shouldIgnoreHotkeyEvent} from '../hotkeys.js';
import {localDateFromNow, isoWeekOf, shiftCursor} from './dates.js';
import {formatEuroCents} from './money.js';
import {normalizeDetail, normalizeSummary} from './model.js';

const DEFAULT_VIEW = 'monthly';
const INVALID_DETAIL_MESSAGE = 'The server returned an invalid calculation response.';
const INVALID_SUMMARY_MESSAGE = 'The server returned an invalid summary response.';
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
 *   page: HTMLElement,
 *   mainBody: HTMLElement,
 *   annualSummary: HTMLElement,
 *   signal?: AbortSignal|null,
 *   now?: (() => Date)|Date,
 *   isStale?: () => boolean,
 *   read: (url: string, options: {signal: AbortSignal|null}) => Promise<*>,
 *   detailUrl: (calculationId: number) => string,
 *   summaryUrl: (calculationId: number, params: URLSearchParams) => string,
 *   buildHeader?: ((calculation: object) => Node|Node[]|null)|null,
 *   sectionClassName?: string,
 *   sectionAttributes?: (calculation: object) => Record<string, string>,
 *   onEditOccurrence?: ((transactionId: number) => void)|null,
 *   onDetailStateChange?: (state: {status: string, error?: *}) => void,
 *   onSummaryNotFound?: (() => void)|null,
 *   onAnnualVisibilityChange?: ((visible: boolean) => void)|null,
 * }} options
 */
export function createExpenseWorkspace({
    page,
    mainBody,
    annualSummary,
    signal = null,
    now = () => new Date(),
    isStale = () => false,
    read,
    detailUrl,
    summaryUrl,
    buildHeader = null,
    sectionClassName = 'expense-calculator-calculation',
    sectionAttributes = () => ({}),
    onEditOccurrence = null,
    onDetailStateChange = () => {},
    onSummaryNotFound = null,
    onAnnualVisibilityChange = null,
}) {
    let currentView = DEFAULT_VIEW;
    let cursor = localDateFromNow(now);
    let calculationId = null;
    let currentDetail = null;
    let currentSummary = null;
    let detailLoading = false;
    let detailError = null;
    let summaryLoading = false;
    let summaryError = null;
    let detailVersion = 0;
    let summaryVersion = 0;
    let calculationRefs = null;

    const unregisterHotkeys = registerViewHotkeys(page, {
        ArrowLeft: handleNavigationKey,
        ArrowRight: handleNavigationKey,
        ArrowUp: handleNavigationKey,
        ArrowDown: handleNavigationKey,
    });

    return {
        loadDetail,
        reset,
        dispose,
        detachView,
        renderCalculation,
        hideAnnualSummary,
        hasDetail,
        getDetail,
        getDetailError,
    };

    async function loadDetail(id, {clear = false} = {}) {
        if (id === null || isStale()) {
            return;
        }
        const requestVersion = ++detailVersion;
        calculationId = id;
        if (clear) {
            summaryVersion++;
            currentDetail = null;
            currentSummary = null;
            detailLoading = true;
            detailError = null;
            summaryLoading = false;
            summaryError = null;
            calculationRefs = null;
            onDetailStateChange({status: 'loading'});
        }
        try {
            const data = await read(detailUrl(id), {signal});
            if (isStale()
                || requestVersion !== detailVersion
                || calculationId !== id) {
                return;
            }
            const detail = normalizeDetail(data);
            if (detail === null) {
                detailLoading = false;
                detailError = INVALID_DETAIL_MESSAGE;
                onDetailStateChange({status: 'invalid'});
                return;
            }
            currentDetail = detail;
            detailLoading = false;
            detailError = null;
            currentSummary = null;
            summaryError = null;
            summaryLoading = true;
            onDetailStateChange({status: 'ready'});
            if (!isStale()
                && requestVersion === detailVersion
                && calculationId === id) {
                await loadSummary();
            }
        } catch (error) {
            if (isStale()
                || isAbortError(error)
                || requestVersion !== detailVersion
                || calculationId !== id) {
                return;
            }
            detailLoading = false;
            detailError = messageForStatus(error?.status ?? 0);
            onDetailStateChange({status: 'error', error});
        }
    }

    function reset() {
        detailVersion++;
        summaryVersion++;
        calculationId = null;
        currentDetail = null;
        currentSummary = null;
        detailLoading = false;
        detailError = null;
        summaryLoading = false;
        summaryError = null;
        calculationRefs = null;
    }

    function dispose() {
        detailVersion++;
        summaryVersion++;
        calculationRefs = null;
        unregisterHotkeys();
    }

    function detachView() {
        calculationRefs = null;
    }

    function hasDetail() {
        return currentDetail !== null;
    }

    function getDetail() {
        return currentDetail;
    }

    function getDetailError() {
        return detailError;
    }

    function renderCalculation() {
        if (currentDetail === null) {
            return;
        }
        calculationRefs = null;
        const node = buildCalculationView();
        mainBody.replaceChildren(node);
        syncCalculationControls();
        renderSummaryArea();
    }

    async function loadSummary() {
        if (calculationId === null || currentDetail === null) {
            return;
        }
        const requestVersion = ++summaryVersion;
        const requestCalculationId = calculationId;
        const view = currentView;
        const params = buildSummaryParams(view, cursor);
        const url = summaryUrl(requestCalculationId, params);
        summaryLoading = true;
        summaryError = null;
        currentSummary = null;
        if (calculationRefs !== null) {
            syncCalculationControls();
            renderSummaryArea();
        }
        try {
            const data = await read(url, {signal});
            if (isStale()
                || requestVersion !== summaryVersion
                || calculationId !== requestCalculationId
                || currentDetail === null
                || currentView !== view) {
                return;
            }
            const summary = normalizeSummary(data);
            if (summary === null) {
                summaryLoading = false;
                summaryError = INVALID_SUMMARY_MESSAGE;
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
                || calculationId !== requestCalculationId
                || currentDetail === null
                || currentView !== view) {
                return;
            }
            if (error?.status === 404 && onSummaryNotFound !== null) {
                onSummaryNotFound();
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
        const header = buildHeader === null ? null : buildHeader(calculation);
        const node = el('section', {
            className: sectionClassName,
            attributes: {
                'aria-label': 'Calculation',
                ...sectionAttributes(calculation),
            },
            children: [
                header,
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
        if (onAnnualVisibilityChange !== null) {
            onAnnualVisibilityChange(false);
        }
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
        if (onAnnualVisibilityChange !== null) {
            onAnnualVisibilityChange(true);
        }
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
            onEditOccurrence,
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
        cursor = localDateFromNow(now);
        void loadSummary();
    }

    function handleNavigationKey(event) {
        if (shouldIgnoreHotkeyEvent(event) || !isCalculationWorkspaceActive()) {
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
