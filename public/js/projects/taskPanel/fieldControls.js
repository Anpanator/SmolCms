/**
 * DOM builders for the task panel's field table and dynamic project-field
 * controls.
 */
import {el} from '../../dom.js';
import {VALIDATION_CONTRACT} from '../../validationContract.js';
import {getWysiwygEditor} from '../../wysiwygEditor.js';
import {displayDate, isChecked} from './normalize.js';

const TASK_TEXT_FIELD_MAX_LENGTH = VALIDATION_CONTRACT.limits.taskTextFieldMax;

export function resizeDescription(control) {
    const editor = getWysiwygEditor(control);
    if (editor !== null) {
        editor.resize();
        return;
    }
    control.style.height = 'auto';
    control.style.height = `${control.scrollHeight}px`;
}

function createReadonlyFieldRow(label, value) {
    return el('tr', {
        className: 'project-task-field-row',
        children: [
            el('th', {
                className: 'project-task-field-label',
                attributes: {scope: 'row'},
                children: label,
            }),
            el('td', {className: 'project-task-field-value', children: value}),
        ],
    });
}

function createControlFieldRow(label, control, errorElement = null, fieldId = null) {
    const row = el('tr', {
        className: 'project-task-field-row',
        children: [
            el('th', {
                className: 'project-task-field-label',
                attributes: {scope: 'row'},
                children: el('label', {attributes: {for: control.id}, children: label}),
            }),
            el('td', {className: 'project-task-field-value', children: [control, errorElement]}),
        ],
    });
    if (fieldId !== null) {
        row.setAttribute('data-field-id', fieldId ?? '');
    }
    return row;
}

export function createFieldsTable(task, priorityControl, priorityError, dynamicEntries, membership) {
    return el('table', {
        className: 'project-task-fields-table',
        attributes: {'aria-label': 'Task fields'},
        children: el('tbody', {
            children: [
                createReadonlyFieldRow('Task ID', task.id ?? ''),
                createReadonlyFieldRow('Project ID', membership?.projectIdValue ?? ''),
                createReadonlyFieldRow('Created', displayDate(task.created)),
                createControlFieldRow('Priority (1 = highest)', priorityControl, priorityError),
                ...dynamicEntries.map((entry) => entry.row),
            ],
        }),
    });
}

export function createDynamicField(field, values, draftValues = null) {
    const key = String(field.id);
    const value = draftValues !== null && Object.prototype.hasOwnProperty.call(draftValues, key)
        ? draftValues[key]
        : values.get(key);
    let control;
    if (field.type === 'select') {
        control = el('select', {
            className: 'field-input',
            children: [
                el('option', {attributes: {value: ''}, children: '—'}),
                ...field.options.map((option) => el('option', {
                    attributes: {value: option},
                    children: option,
                })),
            ],
        });
        control.value = value === undefined || value === null ? '' : String(value);
    } else if (field.type === 'checkbox') {
        control = el('input', {
            className: 'field-input project-task-checkbox',
            attributes: {type: 'checkbox'},
        });
        control.checked = isChecked(value);
    } else {
        const type = field.type === 'number' || field.type === 'date' ? field.type : 'text';
        control = el('input', {
            className: 'field-input',
            attributes: {type},
        });
        control.value = value === undefined || value === null ? '' : String(value);
    }
    const name = `projectField-${field.id}`;
    control.id = `field-${name}`;
    control.setAttribute('name', name);
    if (field.type === 'text') {
        control.setAttribute('maxlength', String(TASK_TEXT_FIELD_MAX_LENGTH));
    }
    const errorElement = el('p', {
        className: 'field-error',
        attributes: {hidden: 'hidden'},
    });
    return {
        field,
        row: createControlFieldRow(field.name, control, errorElement, field.id),
        control,
        errorElement,
    };
}
