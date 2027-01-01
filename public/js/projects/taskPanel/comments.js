/**
 * Comments and decision section: rendering, composer, editing, deletion,
 * option/custom resolution, and independent reload/request ordering.
 */
import {get, postJson, request} from '../../api.js';
import {el} from '../../dom.js';
import {clearMessage, showMessage} from '../../forms.js';
import {createConfirmDialog} from '../../modal.js';
import {VALIDATION_CONTRACT} from '../../validationContract.js';
import {attachWysiwygEditor, renderMarkdown} from '../../wysiwygEditor.js';
import {displayDate, normalizeComments} from './normalize.js';

const MAX_COMMENT_BODY_LENGTH = VALIDATION_CONTRACT.limits.taskCommentBodyMax;
const DECISION_OPTION_MAX = VALIDATION_CONTRACT.limits.decisionOptionMax;
const DECISION_LABEL_MAX = VALIDATION_CONTRACT.limits.decisionLabelMax;
const DECISION_TEXT_MAX = VALIDATION_CONTRACT.limits.decisionTextMax;
const DECISION_CUSTOM_TEXT_MAX = VALIDATION_CONTRACT.limits.decisionCustomTextMax;

export function createCommentsController(ctx) {
    let comments = [];
    let commentsElements = null;
    let commentsRequestId = 0;
    let pendingCommentConfirmation = null;

    return {
        createSection,
        load,
        invalidateForClose,
    };

    function invalidateForClose() {
        commentsRequestId++;
        pendingCommentConfirmation?.close();
    }

    function createSection() {
        const status = el('p', {
            className: 'project-task-empty project-task-comments-status',
            children: 'Loading comments…',
        });
        const list = el('ul', {
            className: 'project-task-comments',
            attributes: {hidden: 'hidden'},
        });
        const bodyInput = el('textarea', {
            className: 'field-input project-task-comment-input',
            attributes: {
                name: 'body',
                rows: '3',
                placeholder: 'Write a comment…',
                maxlength: String(MAX_COMMENT_BODY_LENGTH),
            },
        });
        bodyInput.id = 'project-task-comment-body';

        const decisionToggle = el('input', {
            className: 'project-task-decision-toggle',
            attributes: {type: 'checkbox', id: 'project-task-comment-decision'},
        });
        const simpleType = el('input', {
            attributes: {
                type: 'radio',
                name: 'commentDecisionType',
                id: 'project-task-comment-decision-simple',
                value: 'simple',
            },
        });
        const optionsType = el('input', {
            attributes: {
                type: 'radio',
                name: 'commentDecisionType',
                id: 'project-task-comment-decision-options',
                value: 'options',
            },
        });
        simpleType.checked = true;
        const optionsContainer = el('div', {className: 'project-task-decision-option-list'});
        const addOptionButton = el('button', {
            className: 'button project-task-decision-option-add',
            attributes: {type: 'button'},
            children: 'Add option',
        });
        const optionsArea = el('div', {
            className: 'project-task-decision-options',
            attributes: {hidden: 'hidden'},
            children: [optionsContainer, addOptionButton],
        });
        const decisionFields = el('div', {
            className: 'project-task-decision-fields',
            attributes: {hidden: 'hidden'},
            children: [
                el('div', {
                    className: 'project-task-decision-types',
                    children: [
                        el('label', {
                            className: 'project-task-decision-type',
                            attributes: {for: simpleType.id},
                            children: [simpleType, ' Simple (Approve/Reject)'],
                        }),
                        el('label', {
                            className: 'project-task-decision-type',
                            attributes: {for: optionsType.id},
                            children: [optionsType, ' Options'],
                        }),
                    ],
                }),
                optionsArea,
            ],
        });

        function addOptionRow(values = {}) {
            const labelInput = el('input', {
                className: 'field-input project-task-decision-option-label',
                attributes: {
                    type: 'text',
                    placeholder: 'Option label',
                    maxlength: String(DECISION_LABEL_MAX),
                    'aria-label': 'Decision option label',
                },
            });
            const textInput = el('input', {
                className: 'field-input project-task-decision-option-text',
                attributes: {
                    type: 'text',
                    placeholder: 'Option text',
                    maxlength: String(DECISION_TEXT_MAX),
                    'aria-label': 'Decision option text',
                },
            });
            labelInput.value = values.label ?? '';
            textInput.value = values.text ?? '';
            const remove = el('button', {
                className: 'button button--link project-task-decision-option-remove',
                attributes: {type: 'button'},
                children: 'Remove',
            });
            const row = el('div', {
                className: 'project-task-decision-option-row',
                children: [labelInput, textInput, remove],
            });
            remove.addEventListener('click', () => {
                row.remove();
                refreshOptionControls();
            });
            optionsContainer.append(row);
            refreshOptionControls();
            return row;
        }

        function refreshOptionControls() {
            const rows = optionsContainer.querySelectorAll('.project-task-decision-option-row');
            rows.forEach((row) => {
                const remove = row.querySelector('.project-task-decision-option-remove');
                if (remove !== null) {
                    remove.disabled = rows.length <= 1;
                }
            });
            addOptionButton.disabled = rows.length >= DECISION_OPTION_MAX;
        }

        function syncDecisionControls() {
            decisionFields.hidden = !decisionToggle.checked;
            optionsArea.hidden = !optionsType.checked;
        }

        function resetDecisionComposer() {
            decisionToggle.checked = false;
            simpleType.checked = true;
            optionsContainer.replaceChildren();
            addOptionRow();
            syncDecisionControls();
        }

        function readDecisionPayload() {
            if (!decisionToggle.checked) {
                return {decision: null, error: null};
            }
            if (!optionsType.checked) {
                return {decision: {type: 'simple'}, error: null};
            }
            const rows = [...optionsContainer.querySelectorAll('.project-task-decision-option-row')];
            if (rows.length < 1) {
                return {decision: null, error: 'Add at least one decision option.'};
            }
            if (rows.length > DECISION_OPTION_MAX) {
                return {
                    decision: null,
                    error: `A decision accepts at most ${DECISION_OPTION_MAX} options.`,
                };
            }
            const options = [];
            const labels = new Set();
            for (const row of rows) {
                const label = row.querySelector('.project-task-decision-option-label').value.trim();
                const text = row.querySelector('.project-task-decision-option-text').value.trim();
                if (label.length === 0 || [...label].length > DECISION_LABEL_MAX) {
                    return {
                        decision: null,
                        error: `Every option needs a label of at most ${DECISION_LABEL_MAX} characters.`,
                    };
                }
                if (text.length === 0 || [...text].length > DECISION_TEXT_MAX) {
                    return {
                        decision: null,
                        error: `Every option needs text of at most ${DECISION_TEXT_MAX} characters.`,
                    };
                }
                const normalizedLabel = label.toLowerCase();
                if (labels.has(normalizedLabel)) {
                    return {decision: null, error: 'Decision option labels must be unique.'};
                }
                labels.add(normalizedLabel);
                options.push({label, text});
            }
            return {decision: {type: 'options', options}, error: null};
        }

        decisionToggle.addEventListener('change', syncDecisionControls);
        simpleType.addEventListener('change', syncDecisionControls);
        optionsType.addEventListener('change', syncDecisionControls);
        addOptionButton.addEventListener('click', () => {
            if (optionsContainer.querySelectorAll('.project-task-decision-option-row').length < DECISION_OPTION_MAX) {
                addOptionRow();
            }
        });
        addOptionRow();

        const submit = el('button', {
            className: 'button project-task-comment-submit',
            attributes: {type: 'submit'},
            children: 'Add comment',
        });
        const form = el('form', {
            className: 'project-task-inline-form project-task-comment-form',
            attributes: {novalidate: 'novalidate'},
            children: [
                el('label', {
                    className: 'field-label',
                    attributes: {for: bodyInput.id},
                    children: 'Add a comment',
                }),
                bodyInput,
                el('label', {
                    className: 'field-label project-task-decision-toggle-label',
                    attributes: {for: decisionToggle.id},
                    children: [decisionToggle, ' Decision'],
                }),
                decisionFields,
                submit,
            ],
        });
        const bodyEditor = attachWysiwygEditor(bodyInput, {
            ariaLabel: 'Comment',
        });
        form.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter' || !event.ctrlKey || event.defaultPrevented) {
                return;
            }
            const target = event.target;
            const fromBody = target === bodyInput
                || (target instanceof Node && bodyEditor.surface.contains(target));
            if (!fromBody) {
                return;
            }
            event.preventDefault();
            if (event.repeat) {
                return;
            }
            void confirmComment(bodyInput.value, submit);
        });
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            void addComment(bodyInput.value, submit);
        });
        commentsElements = {
            status,
            list,
            form,
            bodyInput,
            bodyEditor,
            submit,
            decisionToggle,
            resetDecisionComposer,
            readDecisionPayload,
        };

        return el('section', {
            className: 'project-task-section project-task-comment-section',
            attributes: {'data-task-section': 'comments'},
            children: [
                el('h3', {className: 'project-task-section-title', children: 'Comments'}),
                status,
                list,
                form,
            ],
        });
    }

    async function load() {
        const elements = commentsElements;
        if (ctx.lifecycle.closed || elements === null) {
            return;
        }
        const currentRequest = ++commentsRequestId;
        elements.status.hidden = false;
        elements.status.textContent = 'Loading comments…';
        const isStale = () => ctx.lifecycle.closed || ctx.signal.aborted;
        try {
            const data = await get(ctx.api.comments(ctx.taskId), {signal: ctx.signal});
            if (isStale() || currentRequest !== commentsRequestId || commentsElements !== elements) {
                return;
            }
            comments = normalizeComments(data);
            renderComments(elements);
        } catch (error) {
            if (isStale() || currentRequest !== commentsRequestId || commentsElements !== elements) {
                return;
            }
            elements.list.hidden = true;
            elements.status.hidden = false;
            elements.status.textContent = 'Could not load comments.';
        }
    }

    function renderComments(elements) {
        if (comments.length === 0) {
            elements.list.replaceChildren();
            elements.list.hidden = true;
            elements.status.hidden = false;
            elements.status.textContent = 'No comments yet.';
            return;
        }
        elements.status.hidden = true;
        elements.list.hidden = false;
        elements.list.replaceChildren(...comments.map((comment) => createCommentItem(comment)));
    }

    function createCommentItem(comment) {
        const item = el('li', {
            className: 'project-task-comment',
            attributes: {'data-comment-id': comment.id ?? ''},
        });
        const actions = [];
        if (comment.canEdit) {
            const edit = el('button', {
                className: 'button button--link project-task-comment-edit',
                attributes: {type: 'button'},
                children: 'Edit',
            });
            edit.addEventListener('click', () => startEditingComment(item, comment));
            actions.push(edit);
        }
        if (comment.canDelete) {
            const remove = el('button', {
                className: 'button button--link project-task-comment-delete',
                attributes: {type: 'button'},
                children: 'Delete',
            });
            remove.addEventListener('click', () => void deleteComment(comment, remove));
            actions.push(remove);
        }

        const commentBody = el('div', {
            className: 'project-task-comment-body wysiwyg-content',
        });
        commentBody.append(renderMarkdown(comment.body));
        item.replaceChildren(
            el('div', {
                className: 'project-task-comment-header',
                children: [
                    el('span', {
                        className: 'project-task-comment-heading',
                        children: [
                            el('span', {
                                className: 'project-task-comment-author',
                                children: comment.authorDisplayName,
                            }),
                            ...(comment.decision === null ? [] : [el('span', {
                                className: 'project-task-decision-badge',
                                children: 'Decision',
                            })]),
                        ],
                    }),
                    el('span', {
                        className: 'project-task-comment-date',
                        children: comment.edited && comment.updated !== ''
                            ? `${displayDate(comment.created)} · edited ${displayDate(comment.updated)}`
                            : displayDate(comment.created),
                    }),
                ],
            }),
            commentBody,
            ...(comment.decision === null ? [] : [createDecisionSection(comment, comment.decision)]),
            ...(actions.length === 0 ? [] : [el('div', {
                className: 'project-task-comment-actions',
                children: actions,
            })]),
        );
        return item;
    }

    function createDecisionSection(comment, decision) {
        const decided = decision.status === 'decided';
        const table = el('table', {
            className: 'project-task-fields-table project-task-decision-table',
            attributes: {'aria-label': 'Decision options'},
        });
        const tbody = el('tbody');
        const chosenOption = decision.options.find(
            (option) => decided && String(option.id) === String(decision.chosenOptionId),
        );

        for (const option of decision.options) {
            const isChosen = chosenOption !== undefined && String(option.id) === String(chosenOption.id);
            const isLoser = decided && !isChosen;
            const action = el('td', {className: 'project-task-decision-action'});
            if (!decided && decision.canDecide) {
                const choose = el('button', {
                    className: 'button project-task-decision-choose',
                    attributes: {type: 'button', 'data-option-id': option.id ?? ''},
                    children: 'Choose',
                });
                choose.addEventListener('click', () => void resolveDecision(comment, {optionId: option.id}, choose, table));
                action.append(choose);
            }
            tbody.append(el('tr', {
                className: [
                    'project-task-decision-choice',
                    isChosen ? 'project-task-decision-choice--chosen' : '',
                    isLoser ? 'project-task-decision-choice--loser' : '',
                ].filter(Boolean).join(' '),
                attributes: {'data-option-id': option.id ?? ''},
                children: [
                    el('th', {
                        className: 'project-task-decision-option-label',
                        attributes: {scope: 'row'},
                        children: [
                            ...(isChosen ? [el('span', {
                                className: 'project-task-decision-check',
                                attributes: {'aria-label': 'Chosen option'},
                                children: '✓',
                            })] : []),
                            option.label,
                        ],
                    }),
                    el('td', {
                        className: 'project-task-decision-option-text',
                        children: option.text ?? '',
                    }),
                    action,
                ],
            }));
        }

        if (!decided && decision.canDecide) {
            tbody.append(createCustomDecisionRow(comment, table));
        }
        table.append(tbody);

        const summary = decided
            ? el('p', {
                className: 'project-task-decision-summary',
                children: `Decided: ${chosenOption?.label ?? 'Unknown'} by `
                    + `${decision.decidedByDisplayName || 'Unknown'} on ${displayDate(decision.decidedAt)}`,
            })
            : null;

        return el('div', {
            className: 'project-task-decision',
            children: [table, ...(summary === null ? [] : [summary])],
        });
    }

    function createCustomDecisionRow(comment, table) {
        const input = el('input', {
            className: 'field-input project-task-decision-custom-input',
            attributes: {
                type: 'text',
                maxlength: String(DECISION_CUSTOM_TEXT_MAX),
                placeholder: 'Explanation (1-128 characters)',
                'aria-label': 'Custom decision explanation',
            },
        });
        const reveal = el('button', {
            className: 'button project-task-decision-custom-choose',
            attributes: {type: 'button'},
            children: 'Choose custom',
        });
        const confirm = el('button', {
            className: 'button button--primary project-task-decision-custom-confirm',
            attributes: {type: 'button', hidden: 'hidden'},
            children: 'Choose',
        });
        const cancel = el('button', {
            className: 'button project-task-decision-custom-cancel',
            attributes: {type: 'button', hidden: 'hidden'},
            children: 'Cancel',
        });
        input.hidden = true;

        reveal.addEventListener('click', () => {
            reveal.hidden = true;
            input.hidden = false;
            confirm.hidden = false;
            cancel.hidden = false;
            input.focus();
        });
        cancel.addEventListener('click', () => {
            reveal.hidden = false;
            input.hidden = true;
            input.value = '';
            confirm.hidden = true;
            cancel.hidden = true;
        });
        confirm.addEventListener('click', () => {
            const customText = input.value.trim();
            if (customText === '' || [...customText].length > DECISION_CUSTOM_TEXT_MAX) {
                showMessage(
                    ctx.message,
                    `Enter a custom explanation of at most ${DECISION_CUSTOM_TEXT_MAX} characters.`,
                );
                return;
            }
            void resolveDecision(comment, {customText}, confirm, table);
        });

        return el('tr', {
            className: 'project-task-decision-custom',
            children: [
                el('th', {
                    className: 'project-task-decision-option-label',
                    attributes: {scope: 'row'},
                    children: 'Custom decision',
                }),
                el('td', {className: 'project-task-decision-option-text', children: input}),
                el('td', {
                    className: 'project-task-decision-action',
                    children: [reveal, confirm, cancel],
                }),
            ],
        });
    }

    async function resolveDecision(comment, body, button, table) {
        if (button.disabled) {
            return;
        }
        setDecisionControlsDisabled(table, true);
        clearMessage(ctx.message);
        try {
            await postJson(ctx.api.commentDecision(ctx.taskId, comment.id), body);
            if (ctx.lifecycle.closed || ctx.signal.aborted) {
                return;
            }
            showMessage(ctx.message, 'Decision saved.', 'success');
            await load();
        } catch (error) {
            if (!ctx.lifecycle.closed && !ctx.signal.aborted) {
                ctx.handleError(error, 'This decision has already been resolved.');
            }
        } finally {
            if (table.isConnected) {
                setDecisionControlsDisabled(table, false);
            }
        }
    }

    function setDecisionControlsDisabled(table, disabled) {
        for (const control of table.querySelectorAll('button, input')) {
            control.disabled = disabled;
        }
    }

    function startEditingComment(item, comment) {
        const input = el('textarea', {
            className: 'field-input project-task-comment-edit-body',
            attributes: {
                name: 'body',
                rows: '3',
                maxlength: String(MAX_COMMENT_BODY_LENGTH),
                'aria-label': 'Edit comment',
            },
        });
        input.value = comment.body;
        const save = el('button', {
            className: 'button button--primary project-task-comment-save',
            attributes: {type: 'submit'},
            children: 'Save',
        });
        const cancel = el('button', {
            className: 'button project-task-comment-cancel',
            attributes: {type: 'button'},
            children: 'Cancel',
        });
        const form = el('form', {
            className: 'project-task-comment-edit-form',
            attributes: {novalidate: 'novalidate'},
            children: [
                input,
                el('div', {
                    className: 'project-task-comment-actions',
                    children: [save, cancel],
                }),
            ],
        });
        const editEditor = attachWysiwygEditor(input, {ariaLabel: 'Edit comment'});
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            void saveComment(comment, input.value, save);
        });
        cancel.addEventListener('click', () => void load());
        item.replaceChildren(form);
        editEditor.focus();
    }

    function readCommentPayload(value) {
        const body = value.trim();
        const {decision, error} = commentsElements?.readDecisionPayload?.()
            ?? {decision: null, error: null};
        if (error !== null) {
            return {body, decision: null, error};
        }
        if (body === '') {
            return {body, decision, error: 'Enter a comment.'};
        }
        return {body, decision, error: null};
    }

    async function confirmComment(value, button) {
        if (pendingCommentConfirmation !== null || button.disabled
            || !button.isConnected || ctx.lifecycle.closed || ctx.signal.aborted) {
            return;
        }
        const prepared = readCommentPayload(value);
        if (prepared.error !== null) {
            showMessage(ctx.message, prepared.error);
            return;
        }
        const dialog = createConfirmDialog({
            message: 'Add this comment?',
            confirmLabel: 'Add comment',
            cancelLabel: 'Cancel',
        });
        pendingCommentConfirmation = dialog;
        button.disabled = true;
        try {
            const confirmed = await dialog.result;
            if (!confirmed || ctx.lifecycle.closed || ctx.signal.aborted) {
                return;
            }
            button.disabled = false;
            await addComment(prepared.body, button, prepared);
        } finally {
            if (pendingCommentConfirmation === dialog) {
                pendingCommentConfirmation = null;
            }
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    async function addComment(value, button, prepared = null) {
        if (button.disabled) {
            return;
        }
        const comment = prepared ?? readCommentPayload(value);
        if (comment.error !== null) {
            showMessage(ctx.message, comment.error);
            return;
        }
        clearMessage(ctx.message);
        button.disabled = true;
        try {
            const payload = comment.decision === null
                ? {body: comment.body}
                : {body: comment.body, decision: comment.decision};
            await postJson(ctx.api.comments(ctx.taskId), payload);
            if (ctx.lifecycle.closed || ctx.signal.aborted) {
                return;
            }
            if (commentsElements?.bodyEditor?.control?.isConnected) {
                commentsElements.bodyEditor.setValue('');
            }
            commentsElements?.resetDecisionComposer?.();
            showMessage(
                ctx.message,
                comment.decision === null ? 'Comment added.' : 'Decision comment added.',
                'success',
            );
            await load();
        } catch (error) {
            if (!ctx.lifecycle.closed && !ctx.signal.aborted) {
                ctx.handleError(error);
            }
        } finally {
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    async function saveComment(comment, value, button) {
        if (button.disabled) {
            return;
        }
        const body = value.trim();
        if (body === '') {
            showMessage(ctx.message, 'Enter a comment.');
            return;
        }
        clearMessage(ctx.message);
        button.disabled = true;
        try {
            await request(ctx.api.commentUpdate(ctx.taskId, comment.id), {
                method: 'PATCH',
                body: {body},
            });
            if (ctx.lifecycle.closed || ctx.signal.aborted) {
                return;
            }
            showMessage(ctx.message, 'Comment updated.', 'success');
            await load();
        } catch (error) {
            if (!ctx.lifecycle.closed && !ctx.signal.aborted) {
                ctx.handleError(error);
            }
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }

    async function deleteComment(comment, button) {
        if (button.disabled) {
            return;
        }
        button.disabled = true;
        try {
            const dialog = createConfirmDialog({
                message: 'Delete this comment? This cannot be undone.',
                confirmLabel: 'Delete comment',
                cancelLabel: 'Keep comment',
            });
            if (!(await dialog.result) || ctx.lifecycle.closed || ctx.signal.aborted) {
                return;
            }
            clearMessage(ctx.message);
            await request(ctx.api.commentDelete(ctx.taskId, comment.id), {method: 'DELETE'});
            if (ctx.lifecycle.closed || ctx.signal.aborted) {
                return;
            }
            showMessage(ctx.message, 'Comment deleted.', 'success');
            await load();
        } catch (error) {
            if (!ctx.lifecycle.closed && !ctx.signal.aborted) {
                ctx.handleError(error);
            }
        } finally {
            if (button.isConnected) {
                button.disabled = false;
            }
        }
    }
}
