/**
 * Builds the task panel's separate core/title/description edit forms and
 * exposes draft capture/read validation. Keeps the existing form separation
 * so project, dependency, and comment forms never nest.
 */
import {el} from '../../dom.js';
import {
    createControlField,
    createField,
    setFieldErrors,
} from '../../forms.js';
import {VALIDATION_CONTRACT} from '../../validationContract.js';
import {attachWysiwygEditor} from '../../wysiwygEditor.js';
import {
    createDynamicField,
    createFieldsTable,
    resizeDescription,
} from './fieldControls.js';
import {
    isValidDateValue,
    membershipForProject,
    readDynamicValue,
} from './normalize.js';

const TASK_TITLE_MAX_LENGTH = VALIDATION_CONTRACT.limits.taskTitleMax;
const TASK_DESCRIPTION_MAX_LENGTH = VALIDATION_CONTRACT.limits.taskDescriptionMax;
const TASK_TEXT_FIELD_MAX_LENGTH = VALIDATION_CONTRACT.limits.taskTextFieldMax;

export function createEditForm({
    task,
    draft = null,
    projectId,
    getRevision,
    markEdited,
}) {
    const draftValues = draft !== null && typeof draft === 'object' ? draft : null;
    const titleField = createField({
        label: 'Title',
        name: 'title',
        value: draftValues === null ? task.title : (draftValues.title ?? task.title),
    });
    titleField.input.setAttribute('maxlength', String(TASK_TITLE_MAX_LENGTH));
    titleField.input.addEventListener('input', () => markEdited(false));
    const descriptionControl = el('textarea', {
        className: 'field-input project-task-description',
        attributes: {
            name: 'description',
            rows: '1',
            maxlength: String(TASK_DESCRIPTION_MAX_LENGTH),
        },
    });
    descriptionControl.value = draftValues === null
        ? task.description
        : (draftValues.description ?? task.description);
    descriptionControl.addEventListener('input', () => {
        resizeDescription(descriptionControl);
        markEdited(false);
    });
    const descriptionError = el('p', {
        className: 'field-error',
        attributes: {hidden: 'hidden'},
    });
    const descriptionField = createControlField({
        label: 'Description',
        name: 'description',
        control: descriptionControl,
        errorElement: descriptionError,
    });
    const descriptionEditor = attachWysiwygEditor(descriptionControl, {
        previewLabel: 'Formatted description preview',
    });
    const priorityControl = el('input', {
        className: 'field-input project-task-field-control',
        attributes: {name: 'priority', id: 'field-priority', type: 'number', min: '1', max: '10', step: '1'},
    });
    priorityControl.value = draftValues === null
        ? String(task.priority)
        : String(draftValues.priority ?? task.priority);
    priorityControl.addEventListener('input', () => markEdited(false));
    priorityControl.addEventListener('change', () => markEdited(true));
    const priorityError = el('p', {
        className: 'field-error',
        attributes: {hidden: 'hidden'},
    });
    const draftFieldValues = draftValues !== null
        && draftValues.fieldValues !== null
        && typeof draftValues.fieldValues === 'object'
        && !Array.isArray(draftValues.fieldValues)
        ? draftValues.fieldValues
        : null;
    const dynamicEntries = task.fields.map((field) => createDynamicField(
        field,
        task.fieldValues,
        draftFieldValues,
    ));
    for (const entry of dynamicEntries) {
        if (['select', 'checkbox', 'date'].includes(entry.field.type)) {
            entry.control.addEventListener('change', () => markEdited(true));
        } else {
            entry.control.addEventListener('input', () => markEdited(false));
            if (entry.field.type === 'number') {
                entry.control.addEventListener('change', () => markEdited(true));
            }
        }
    }
    const fieldsTable = createFieldsTable(
        task,
        priorityControl,
        priorityError,
        dynamicEntries,
        membershipForProject(task, projectId),
    );
    // Content controls are split into sibling forms so the action sections
    // can sit between the core table and Title/Description without ever
    // nesting the project, dependency, or comment forms.
    const form = el('form', {
        className: 'form project-task-edit-form project-task-core-form',
        attributes: {novalidate: 'novalidate', 'data-task-section': 'core'},
        children: [fieldsTable],
    });
    titleField.wrapper.classList.add('project-task-title-field');
    descriptionField.wrapper.classList.add('project-task-description-field');
    const titleForm = el('form', {
        className: 'project-task-content-form project-task-title-form',
        attributes: {novalidate: 'novalidate'},
        children: [titleField.wrapper],
    });
    const descriptionForm = el('form', {
        className: 'project-task-content-form project-task-description-form',
        attributes: {novalidate: 'novalidate'},
        children: [descriptionField.wrapper],
    });
    const titleElement = el('section', {
        className: 'project-task-section project-task-title-section',
        attributes: {'data-task-section': 'title', 'aria-label': 'Title'},
        children: [titleForm],
    });
    const descriptionElement = el('section', {
        className: 'project-task-section project-task-description-section',
        attributes: {'data-task-section': 'description', 'aria-label': 'Description'},
        children: [descriptionForm],
    });
    const fields = {
        title: titleField,
        description: descriptionField,
        priority: {input: priorityControl, errorElement: priorityError},
        ...Object.fromEntries(dynamicEntries.map((entry) => [
            `dynamic-${entry.field.id}`,
            {input: entry.control, errorElement: entry.errorElement},
        ])),
    };

    function captureDraft() {
        return {
            title: titleField.input.value,
            description: descriptionControl.value,
            priority: priorityControl.value,
            fieldValues: Object.fromEntries(dynamicEntries.map((entry) => [
                String(entry.field.id),
                readDynamicValue(entry.field, entry.control),
            ])),
            revision: getRevision(),
        };
    }

    function readDraft() {
        const titleValue = titleField.input.value.trim();
        const priority = Number(priorityControl.value);
        const errors = {
            title: titleValue === ''
                ? 'Enter a title.'
                : [...titleValue].length > TASK_TITLE_MAX_LENGTH
                    ? `Title must be at most ${TASK_TITLE_MAX_LENGTH} characters.`
                    : null,
            description: [...descriptionControl.value].length > TASK_DESCRIPTION_MAX_LENGTH
                ? `Description must be at most ${TASK_DESCRIPTION_MAX_LENGTH} characters.`
                : null,
            priority: !priorityControl.validity.badInput
                && Number.isInteger(priority) && priority >= 1 && priority <= 10
                ? null
                : 'Priority must be between 1 (highest) and 10 (lowest).',
        };
        for (const entry of dynamicEntries) {
            const {field, control} = entry;
            const value = readDynamicValue(field, control);
            let error = null;
            if (control.validity.badInput) {
                error = `Enter a valid ${field.type} value.`;
            } else if (field.type === 'text' && [...value].length > TASK_TEXT_FIELD_MAX_LENGTH) {
                error = `Text must be at most ${TASK_TEXT_FIELD_MAX_LENGTH} characters.`;
            } else if (field.type === 'number' && value !== '' && !Number.isFinite(Number(value))) {
                error = 'Enter a numeric value.';
            } else if (field.type === 'date' && value !== '' && !isValidDateValue(value)) {
                error = 'Enter a date in Y-m-d format.';
            } else if (field.type === 'select' && value !== '' && !field.options.includes(value)) {
                error = 'Choose one of the available options.';
            }
            errors[`dynamic-${field.id}`] = error;
        }
        setFieldErrors(fields, errors);
        if (Object.values(errors).some(Boolean)) {
            return null;
        }
        return {
            title: titleValue,
            description: descriptionControl.value,
            priority,
            fieldValues: Object.fromEntries(dynamicEntries.map((entry) => [
                String(entry.field.id),
                readDynamicValue(entry.field, entry.control),
            ])),
        };
    }

    const submitContent = (event) => {
        event.preventDefault();
        markEdited(true);
    };
    for (const contentForm of [form, titleForm, descriptionForm]) {
        contentForm.addEventListener('submit', submitContent);
    }

    return {
        element: form,
        titleElement,
        descriptionElement,
        descriptionControl,
        descriptionEditor,
        readDraft,
        captureDraft,
    };
}
