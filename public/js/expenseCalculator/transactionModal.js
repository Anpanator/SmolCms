/**
 * Create, edit, and delete transaction modal for the expense calculator page.
 * Importing this module has no side effects.
 */
import {patchJson, postJson, request} from '../api.js';
import {el} from '../dom.js';
import {
    clearMessage,
    createControlField,
    createMessageBox,
    messageForStatus,
    setFieldErrors,
    showMessage,
} from '../forms.js';
import {createConfirmDialog, createModal} from '../modal.js';
import {formatEuroCents, formatEuroCentsForInput, parseEuroToCents} from './money.js';
import {projectApiPath, RoutePath} from '../routes.js';
import {LIMITS} from '../validation.js';

const TRANSACTION_TYPES = Object.freeze([
    {value: 'expense', label: 'Expense'},
    {value: 'income', label: 'Income'},
]);
const INTERVALS = Object.freeze([
    {value: 'once', label: 'Once'},
    {value: 'weekly', label: 'Weekly'},
    {value: 'monthly', label: 'Monthly'},
    {value: 'annually', label: 'Annually'},
]);
const WEEKDAY_OPTIONS = Object.freeze([
    {value: '1', label: 'Monday'},
    {value: '2', label: 'Tuesday'},
    {value: '3', label: 'Wednesday'},
    {value: '4', label: 'Thursday'},
    {value: '5', label: 'Friday'},
    {value: '6', label: 'Saturday'},
    {value: '7', label: 'Sunday'},
]);
const MONTH_OPTIONS = Object.freeze([
    {value: '1', label: 'January'},
    {value: '2', label: 'February'},
    {value: '3', label: 'March'},
    {value: '4', label: 'April'},
    {value: '5', label: 'May'},
    {value: '6', label: 'June'},
    {value: '7', label: 'July'},
    {value: '8', label: 'August'},
    {value: '9', label: 'September'},
    {value: '10', label: 'October'},
    {value: '11', label: 'November'},
    {value: '12', label: 'December'},
]);
const EURO_AMOUNT_PATTERN = /^\d+(?:\.\d{1,2})?$/;
const ZERO_AMOUNT_PATTERN = /^0+(?:\.0{1,2})?$/;

let nextTransactionModalTitleId = 1;

/**
 * Opens the create/edit transaction dialog for one calculation.
 *
 * @param {{
 *   calculation: {id: number, title: string},
 *   transaction?: object|null,
 *   onChanged?: () => Promise<void>|void,
 *   onClose?: () => void,
 *   isStale?: () => boolean,
 * }} options
 * @returns {{element: HTMLDivElement, close: () => void}}
 */
export function openTransactionModal({
    calculation,
    transaction = null,
    onChanged = () => {},
    onClose = () => {},
    isStale = () => false,
} = {}) {
    const isEdit = transaction !== null && typeof transaction === 'object';
    const calculationId = positiveId(calculation?.id);
    const transactionId = isEdit ? positiveId(transaction.id) : null;

    const typeField = createSelectField({
        label: 'Type',
        name: 'type',
        options: TRANSACTION_TYPES,
        value: isEdit && transaction.type === 'income' ? 'income' : 'expense',
    });
    const amountInput = el('input', {
        className: 'field-input',
        attributes: {
            type: 'text',
            inputmode: 'decimal',
            autocomplete: 'off',
            placeholder: '0.00',
        },
    });
    amountInput.value = isEdit && Number.isSafeInteger(transaction.amountCents)
        ? formatEuroCentsForInput(transaction.amountCents)
        : '';
    const amountField = createTransactionField({
        label: 'Amount (EUR)',
        name: 'amount',
        control: amountInput,
    });
    const currencyField = el('div', {
        className: 'field expense-calculator-currency-field',
        children: [
            el('span', {className: 'field-label', children: 'Currency'}),
            el('p', {className: 'expense-calculator-currency', children: 'EUR (€)'}),
        ],
    });
    const intervalValue = isEdit && INTERVALS.some((option) => option.value === transaction.interval)
        ? transaction.interval
        : 'once';
    const intervalField = createSelectField({
        label: 'Interval',
        name: 'interval',
        options: INTERVALS,
        value: intervalValue,
    });
    const frequencyInput = el('input', {
        className: 'field-input',
        attributes: {
            type: 'number',
            min: '1',
            max: String(LIMITS.expenseFrequencyMax),
            step: '1',
            inputmode: 'numeric',
        },
    });
    frequencyInput.value = String(prefillInteger(
        transaction?.frequency,
        1,
        LIMITS.expenseFrequencyMax,
    ));
    const frequencyField = createTransactionField({
        label: 'Every N weeks',
        name: 'frequency',
        control: frequencyInput,
        conditional: true,
    });
    const frequencyLabel = frequencyField.wrapper.querySelector('.field-label');

    const dayOfWeekField = createSelectField({
        label: 'Day of week',
        name: 'dayOfWeek',
        options: WEEKDAY_OPTIONS,
        value: String(prefillInteger(transaction?.dayOfWeek, 1, 7)),
        conditional: true,
    });
    const dayOfMonthInput = el('input', {
        className: 'field-input',
        attributes: {
            type: 'number',
            min: '1',
            max: '31',
            step: '1',
            inputmode: 'numeric',
        },
    });
    dayOfMonthInput.value = String(prefillInteger(transaction?.dayOfMonth, 1, 31));
    const dayOfMonthField = createTransactionField({
        label: 'Day of month',
        name: 'dayOfMonth',
        control: dayOfMonthInput,
        conditional: true,
    });
    const monthField = createSelectField({
        label: 'Month',
        name: 'month',
        options: MONTH_OPTIONS,
        value: String(prefillInteger(transaction?.month, 1, 12)),
        conditional: true,
    });
    const startDateInput = el('input', {
        className: 'field-input',
        attributes: {type: 'date', required: 'required'},
    });
    startDateInput.value = isEdit && typeof transaction.startDate === 'string'
        ? transaction.startDate
        : '';
    const startDateField = createTransactionField({
        label: 'Start date',
        name: 'startDate',
        control: startDateInput,
    });
    const endDateInput = el('input', {
        className: 'field-input',
        attributes: {type: 'date', required: 'required'},
    });
    endDateInput.value = isEdit && typeof transaction.endDate === 'string'
        ? transaction.endDate
        : '';
    const endDateField = createTransactionField({
        label: 'End date',
        name: 'endDate',
        control: endDateInput,
    });

    const fields = {
        type: typeField,
        amount: amountField,
        interval: intervalField,
        frequency: frequencyField,
        dayOfWeek: dayOfWeekField,
        dayOfMonth: dayOfMonthField,
        month: monthField,
        startDate: startDateField,
        endDate: endDateField,
    };
    const formMessage = createMessageBox();
    const deleteButton = isEdit
        ? el('button', {
            className: 'button button--danger expense-calculator-transaction-delete',
            attributes: {type: 'button'},
            children: 'Delete transaction',
        })
        : null;
    const cancelButton = el('button', {
        className: 'button modal-cancel expense-calculator-transaction-cancel',
        attributes: {type: 'button'},
        children: 'Cancel',
    });
    const saveButton = el('button', {
        className: 'button button--primary expense-calculator-transaction-save',
        attributes: {type: 'submit'},
        children: 'Save',
    });
    const actions = el('div', {
        className: 'modal-actions expense-calculator-transaction-actions',
        children: [deleteButton, cancelButton, saveButton],
    });
    const form = el('form', {
        className: 'form expense-calculator-transaction-form',
        attributes: {
            novalidate: 'novalidate',
            'aria-label': isEdit ? 'Edit transaction' : 'Add transaction',
        },
        children: [
            typeField.wrapper,
            amountField.wrapper,
            currencyField,
            intervalField.wrapper,
            frequencyField.wrapper,
            dayOfWeekField.wrapper,
            dayOfMonthField.wrapper,
            monthField.wrapper,
            startDateField.wrapper,
            endDateField.wrapper,
            formMessage,
            actions,
        ],
    });
    const titleId = `transaction-modal-title-${nextTransactionModalTitleId++}`;
    const titleText = `${isEdit ? 'Edit' : 'Add'} transaction – ${String(calculation?.title ?? '')}`;
    const panel = el('div', {
        className: 'expense-calculator-transaction-panel',
        children: [
            el('h2', {
                className: 'modal-title expense-calculator-transaction-title',
                attributes: {id: titleId},
                children: titleText,
            }),
            form,
        ],
    });
    const modal = createModal({content: panel, labelledBy: titleId});
    const createUrl = projectApiPath(
        RoutePath.API_EXPENSE_CALCULATION_TRANSACTIONS_POST,
        {calculationId},
    );
    const updateUrl = isEdit
        ? projectApiPath(
            RoutePath.API_EXPENSE_CALCULATION_TRANSACTION_UPDATE,
            {calculationId, transactionId},
        )
        : null;
    const deleteUrl = isEdit
        ? projectApiPath(
            RoutePath.API_EXPENSE_CALCULATION_TRANSACTION_DELETE,
            {calculationId, transactionId},
        )
        : null;
    let closed = false;
    let submitting = false;
    let deleting = false;
    let confirmingDelete = false;

    modal.element.addEventListener('modalclose', () => {
        closed = true;
        onClose();
    }, {once: true});
    intervalField.input.addEventListener('change', () => syncConditionalFields());
    startDateInput.addEventListener('change', () => {
        if (startDateInput.value !== '' && endDateInput.value === '') {
            endDateInput.value = startDateInput.value;
        }
    });
    cancelButton.addEventListener('click', () => modal.close());
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        void submit();
    });
    if (deleteButton !== null) {
        deleteButton.addEventListener('click', () => {
            void confirmAndDelete();
        });
    }
    syncConditionalFields();

    return {element: modal.element, close: modal.close};

    function setFieldVisible(field, visible) {
        field.wrapper.hidden = !visible;
        field.input.hidden = !visible;
        field.input.disabled = !visible;
    }

    function syncConditionalFields() {
        const interval = intervalField.input.value;
        const isOnce = interval === 'once';
        setFieldVisible(frequencyField, !isOnce);
        if (isOnce) {
            frequencyInput.value = '1';
        }
        setFieldVisible(dayOfWeekField, interval === 'weekly');
        setFieldVisible(dayOfMonthField, interval === 'monthly' || interval === 'annually');
        setFieldVisible(monthField, interval === 'annually');
        const unit = interval === 'weekly'
            ? 'weeks'
            : interval === 'monthly'
                ? 'months'
                : interval === 'annually' ? 'years' : 'weeks';
        frequencyLabel.textContent = `Every N ${unit}`;
    }

    function readSubmission() {
        const errors = {
            type: null,
            amount: null,
            interval: null,
            frequency: null,
            dayOfWeek: null,
            dayOfMonth: null,
            month: null,
            startDate: null,
            endDate: null,
        };
        const type = typeField.input.value;
        if (type !== 'expense' && type !== 'income') {
            errors.type = 'Select a transaction type.';
        }

        const amountText = amountInput.value.trim();
        let amountCents = null;
        if (amountText === '') {
            errors.amount = 'Amount is required.';
        } else {
            amountCents = parseEuroToCents(amountText);
            if (amountCents === null) {
                if (!EURO_AMOUNT_PATTERN.test(amountText)) {
                    errors.amount = 'Enter a positive amount in EUR with at most 2 decimal places.';
                } else if (ZERO_AMOUNT_PATTERN.test(amountText)) {
                    errors.amount = 'Amount must be greater than zero.';
                } else {
                    errors.amount = `Amount must be at most ${formatEuroCents(LIMITS.expenseAmountMaxCents)}.`;
                }
            }
        }

        const interval = intervalField.input.value;
        const intervalValid = INTERVALS.some((option) => option.value === interval);
        if (!intervalValid) {
            errors.interval = 'Select an interval.';
        }

        let frequency = 1;
        if (interval !== 'once') {
            const parsedFrequency = parsePositiveInteger(
                frequencyInput.value,
                LIMITS.expenseFrequencyMax,
            );
            if (parsedFrequency === null) {
                errors.frequency = `Frequency must be a whole number between 1 and ${LIMITS.expenseFrequencyMax}.`;
            } else {
                frequency = parsedFrequency;
            }
        }

        let dayOfWeek = null;
        let dayOfMonth = null;
        let month = null;
        if (interval === 'weekly') {
            const parsedDayOfWeek = parsePositiveInteger(dayOfWeekField.input.value, 7);
            if (parsedDayOfWeek === null) {
                errors.dayOfWeek = 'Day of week must be between 1 and 7.';
            } else {
                dayOfWeek = parsedDayOfWeek;
            }
        } else if (interval === 'monthly') {
            const parsedDayOfMonth = parsePositiveInteger(dayOfMonthInput.value, 31);
            if (parsedDayOfMonth === null) {
                errors.dayOfMonth = 'Day of month must be between 1 and 31.';
            } else {
                dayOfMonth = parsedDayOfMonth;
            }
        } else if (interval === 'annually') {
            const parsedMonth = parsePositiveInteger(monthField.input.value, 12);
            if (parsedMonth === null) {
                errors.month = 'Month must be between 1 and 12.';
            } else {
                month = parsedMonth;
            }
            const parsedDayOfMonth = parsePositiveInteger(dayOfMonthInput.value, 31);
            if (parsedDayOfMonth === null) {
                errors.dayOfMonth = 'Day of month must be between 1 and 31.';
            } else if (parsedMonth !== null && parsedDayOfMonth > daysInMonth(2024, parsedMonth)) {
                errors.dayOfMonth = 'Day must be a valid day for the selected month.';
            } else {
                dayOfMonth = parsedDayOfMonth;
            }
        }

        let startDate = startDateInput.value.trim();
        let endDate = endDateInput.value.trim();
        const startValid = startDate !== '' && isValidCalendarDate(startDate);
        if (startDate === '') {
            errors.startDate = 'Start date is required.';
        } else if (!startValid) {
            errors.startDate = 'Start date must be a valid date.';
        }
        if (endDate === '' && startValid) {
            endDate = startDate;
            endDateInput.value = endDate;
        }
        const endValid = endDate !== '' && isValidCalendarDate(endDate);
        if (endDate === '') {
            errors.endDate = 'End date is required.';
        } else if (!endValid) {
            errors.endDate = 'End date must be a valid date.';
        } else if (startValid && endDate < startDate) {
            errors.endDate = 'End date must not be before the start date.';
        }

        const hasErrors = Object.values(errors).some((message) => message !== null);
        return {
            errors,
            payload: hasErrors ? null : {
                type,
                amountCents,
                interval,
                frequency,
                dayOfWeek,
                dayOfMonth,
                month,
                startDate,
                endDate,
            },
        };
    }

    async function submit() {
        if (submitting || deleting || confirmingDelete) {
            return;
        }
        clearMessage(formMessage);
        const {errors, payload} = readSubmission();
        setFieldErrors(fields, errors);
        const firstError = Object.values(errors).find((message) => message !== null);
        if (firstError !== undefined) {
            showMessage(formMessage, firstError);
            return;
        }

        submitting = true;
        saveButton.disabled = true;
        if (deleteButton !== null) {
            deleteButton.disabled = true;
        }
        try {
            if (isEdit) {
                await patchJson(updateUrl, payload);
            } else {
                await postJson(createUrl, payload);
            }
        } catch (error) {
            if (!closed && !isStale()) {
                showMessage(formMessage, messageForStatus(error?.status ?? 0));
            }
            return;
        } finally {
            submitting = false;
            if (!closed && !isStale()) {
                saveButton.disabled = false;
                if (deleteButton !== null) {
                    deleteButton.disabled = false;
                }
            }
        }
        if (isStale()) {
            return;
        }
        modal.close();
        await refreshAfterMutation();
    }

    async function confirmAndDelete() {
        if (deleteButton === null || submitting || deleting || confirmingDelete) {
            return;
        }
        confirmingDelete = true;
        let confirmed = false;
        try {
            const dialog = createConfirmDialog({
                message: 'Delete this transaction?',
                confirmLabel: 'Delete',
                cancelLabel: 'Cancel',
            });
            confirmed = await dialog.result;
        } finally {
            confirmingDelete = false;
        }
        if (!confirmed || closed || isStale()) {
            return;
        }

        clearMessage(formMessage);
        deleting = true;
        deleteButton.disabled = true;
        saveButton.disabled = true;
        try {
            await request(deleteUrl, {method: 'DELETE'});
        } catch (error) {
            if (!closed && !isStale()) {
                showMessage(formMessage, messageForStatus(error?.status ?? 0));
            }
            return;
        } finally {
            deleting = false;
            if (!closed && !isStale()) {
                deleteButton.disabled = false;
                saveButton.disabled = false;
            }
        }
        if (isStale()) {
            return;
        }
        modal.close();
        await refreshAfterMutation();
    }

    async function refreshAfterMutation() {
        if (typeof onChanged !== 'function') {
            return;
        }
        try {
            await onChanged();
        } catch {
            // The view owns any refresh error state.
        }
    }
}

function createSelectField({label, name, options, value, conditional = false}) {
    const select = el('select', {
        className: 'field-input',
        children: options.map((option) => el('option', {
            attributes: {value: option.value},
            children: option.label,
        })),
    });
    select.value = value;
    return createTransactionField({label, name, control: select, conditional});
}

function createTransactionField({label, name, control, conditional = false}) {
    const errorElement = el('p', {className: 'field-error', attributes: {hidden: 'hidden'}});
    return createControlField({
        label,
        name,
        control,
        errorElement,
        className: conditional ? 'field expense-calculator-transaction-field' : 'field',
    });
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

function prefillInteger(value, fallback, maximum) {
    return Number.isSafeInteger(value) && value >= 1 && value <= maximum ? value : fallback;
}

function parsePositiveInteger(value, maximum) {
    const text = String(value ?? '').trim();
    if (!/^[0-9]+$/.test(text)) {
        return null;
    }
    const number = Number(text);
    return Number.isSafeInteger(number) && number >= 1 && number <= maximum ? number : null;
}

function isValidCalendarDate(value) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
    if (match === null) {
        return false;
    }
    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    if (month < 1 || month > 12 || day < 1) {
        return false;
    }
    return day <= daysInMonth(year, month);
}

function daysInMonth(year, month) {
    if (month === 2) {
        const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
        return leap ? 29 : 28;
    }
    return [4, 6, 9, 11].includes(month) ? 30 : 31;
}
