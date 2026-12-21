/**
 * Semantic computed-typography contract for task-panel content after the
 * Dependencies section, captured from clean db7aeb7 with comment editing,
 * decision composition, custom decisions, and decided options open.
 *
 * Entries use semantic descendant selectors scoped to a section rather than
 * DOM paths or nth-child positions, so adding wrappers or reordering siblings
 * does not require fixture churn. Every matching element must keep its size;
 * the contract does not require an exact element count or hierarchy.
 */
import {assertEqual, assertTrue} from '../assert.js';

const BODY = 1;
const LABEL = 0.9;
const ERROR = 0.85;
const SECTION_TITLE = 0.95;
const METADATA = 0.75;
const COMMENT_ACTION = 0.85;
const DECISION_BADGE = 0.7;
const DECISION_LABEL = 0.75;
const DECISION_ACTION = 0.75;
const DECISION_SUMMARY = 0.8;
const OPTION_REMOVE = 0.8;
// Native checkbox/radio controls keep their browser default computed size.
const NATIVE_CONTROL_PX = '13.3333px';

export const POST_DEPENDENCIES_TYPOGRAPHY = Object.freeze([
    // Title section: inherited body text, labels, input, and error text.
    {section: 'title', role: 'title section', selector: null, rem: BODY},
    {section: 'title', role: 'title form', selector: '.project-task-title-form', rem: BODY},
    {section: 'title', role: 'title field', selector: '.project-task-title-field', rem: BODY},
    {section: 'title', role: 'title label', selector: '.project-task-title-form .field-label', rem: LABEL},
    {section: 'title', role: 'title input', selector: '.project-task-title-form input[name="title"]', rem: BODY},
    {section: 'title', role: 'title error', selector: '.project-task-title-form .field-error', rem: ERROR},

    // Description section: inherited body text, labels, textarea, and error text.
    {section: 'description', role: 'description section', selector: null, rem: BODY},
    {section: 'description', role: 'description form', selector: '.project-task-description-form', rem: BODY},
    {section: 'description', role: 'description field', selector: '.project-task-description-field', rem: BODY},
    {
        section: 'description',
        role: 'description label',
        selector: '.project-task-description-form .field-label',
        rem: LABEL,
    },
    {
        section: 'description',
        role: 'description textarea',
        selector: '.project-task-description-form textarea[name="description"]',
        rem: BODY,
    },
    {
        section: 'description',
        role: 'description error',
        selector: '.project-task-description-form .field-error',
        rem: ERROR,
    },

    // Comments section: heading, status, list, and comment item containers.
    {section: 'comments', role: 'comments section', selector: null, rem: BODY},
    {section: 'comments', role: 'comments heading', selector: '.project-task-section-title', rem: SECTION_TITLE},
    {section: 'comments', role: 'comments status', selector: '.project-task-comments-status', rem: LABEL},
    {section: 'comments', role: 'comments list', selector: '.project-task-comments', rem: BODY},
    {section: 'comments', role: 'comment item', selector: '.project-task-comment', rem: BODY},

    // Comment editing form and its actions.
    {section: 'comments', role: 'comment edit form', selector: '.project-task-comment-edit-form', rem: BODY},
    {
        section: 'comments',
        role: 'comment edit textarea',
        selector: '.project-task-comment-edit-body',
        rem: BODY,
    },
    {
        section: 'comments',
        role: 'comment edit actions',
        selector: '.project-task-comment-edit-form .project-task-comment-actions',
        rem: BODY,
    },
    {
        section: 'comments',
        role: 'comment save button',
        selector: '.project-task-comment-edit-form .project-task-comment-save',
        rem: COMMENT_ACTION,
    },
    {
        section: 'comments',
        role: 'comment cancel button',
        selector: '.project-task-comment-edit-form .project-task-comment-cancel',
        rem: COMMENT_ACTION,
    },

    // Comment header metadata and body.
    {section: 'comments', role: 'comment header', selector: '.project-task-comment-header', rem: BODY},
    {section: 'comments', role: 'comment heading', selector: '.project-task-comment-heading', rem: BODY},
    {section: 'comments', role: 'comment author', selector: '.project-task-comment-author', rem: BODY},
    {section: 'comments', role: 'decision badge', selector: '.project-task-decision-badge', rem: DECISION_BADGE},
    {section: 'comments', role: 'comment date', selector: '.project-task-comment-date', rem: METADATA},
    {section: 'comments', role: 'comment body', selector: '.project-task-comment-body', rem: BODY},

    // Decision tables, rows, labels, actions, and resolved summary.
    {section: 'comments', role: 'decision section', selector: '.project-task-decision', rem: BODY},
    {section: 'comments', role: 'decision table', selector: '.project-task-decision-table', rem: BODY},
    {section: 'comments', role: 'decision table body', selector: '.project-task-decision-table tbody', rem: BODY},
    {section: 'comments', role: 'decision choice row', selector: '.project-task-decision-choice', rem: BODY},
    {
        section: 'comments',
        role: 'chosen decision row',
        selector: '.project-task-decision-choice--chosen',
        rem: BODY,
    },
    {
        section: 'comments',
        role: 'losing decision row',
        selector: '.project-task-decision-choice--loser',
        rem: BODY,
    },
    {
        section: 'comments',
        role: 'decision option label',
        selector: '.project-task-decision-table .project-task-decision-option-label',
        rem: DECISION_LABEL,
    },
    {section: 'comments', role: 'decision chosen check', selector: '.project-task-decision-check', rem: DECISION_LABEL},
    {
        section: 'comments',
        role: 'decision option text',
        selector: '.project-task-decision-table .project-task-decision-option-text',
        rem: BODY,
    },
    {
        section: 'comments',
        role: 'decision action cell',
        selector: '.project-task-decision-table .project-task-decision-action',
        rem: BODY,
    },
    {
        section: 'comments',
        role: 'decision choose button',
        selector: '.project-task-decision-choose',
        rem: DECISION_ACTION,
    },
    {section: 'comments', role: 'custom decision row', selector: '.project-task-decision-custom', rem: BODY},
    {
        section: 'comments',
        role: 'custom decision label',
        selector: '.project-task-decision-custom .project-task-decision-option-label',
        rem: DECISION_LABEL,
    },
    {
        section: 'comments',
        role: 'custom decision input',
        selector: '.project-task-decision-custom-input',
        rem: DECISION_LABEL,
    },
    {
        section: 'comments',
        role: 'custom decision choose button',
        selector: '.project-task-decision-custom-choose',
        rem: DECISION_ACTION,
    },
    {
        section: 'comments',
        role: 'custom decision confirm button',
        selector: '.project-task-decision-custom-confirm',
        rem: DECISION_ACTION,
    },
    {
        section: 'comments',
        role: 'custom decision cancel button',
        selector: '.project-task-decision-custom-cancel',
        rem: DECISION_ACTION,
    },
    {section: 'comments', role: 'decision summary', selector: '.project-task-decision-summary', rem: DECISION_SUMMARY},

    // Comment actions on saved comments.
    {section: 'comments', role: 'comment actions', selector: '.project-task-comment-actions', rem: BODY},
    {section: 'comments', role: 'comment edit button', selector: '.project-task-comment-edit', rem: COMMENT_ACTION},
    {
        section: 'comments',
        role: 'comment delete button',
        selector: '.project-task-comment-delete',
        rem: COMMENT_ACTION,
    },

    // Comment composer, including decision fields and custom option inputs.
    {section: 'comments', role: 'comment form', selector: '.project-task-comment-form', rem: BODY},
    {section: 'comments', role: 'comment form label', selector: '.project-task-comment-form .field-label', rem: LABEL},
    {
        section: 'comments',
        role: 'decision toggle label',
        selector: '.project-task-decision-toggle-label',
        rem: LABEL,
    },
    {section: 'comments', role: 'comment form textarea', selector: '.project-task-comment-input', rem: BODY},
    {
        section: 'comments',
        role: 'decision toggle checkbox',
        selector: '.project-task-decision-toggle',
        px: NATIVE_CONTROL_PX,
    },
    {section: 'comments', role: 'decision composer fields', selector: '.project-task-decision-fields', rem: BODY},
    {section: 'comments', role: 'decision composer types', selector: '.project-task-decision-types', rem: BODY},
    {section: 'comments', role: 'decision type label', selector: '.project-task-decision-type', rem: BODY},
    {
        section: 'comments',
        role: 'decision simple radio',
        selector: '#project-task-comment-decision-simple',
        px: NATIVE_CONTROL_PX,
    },
    {
        section: 'comments',
        role: 'decision options radio',
        selector: '#project-task-comment-decision-options',
        px: NATIVE_CONTROL_PX,
    },
    {section: 'comments', role: 'decision composer options', selector: '.project-task-decision-options', rem: BODY},
    {section: 'comments', role: 'decision option list', selector: '.project-task-decision-option-list', rem: BODY},
    {section: 'comments', role: 'decision option row', selector: '.project-task-decision-option-row', rem: BODY},
    {
        section: 'comments',
        role: 'decision option label input',
        selector: '.project-task-decision-option-row .project-task-decision-option-label',
        rem: BODY,
    },
    {
        section: 'comments',
        role: 'decision option text input',
        selector: '.project-task-decision-option-row .project-task-decision-option-text',
        rem: BODY,
    },
    {
        section: 'comments',
        role: 'decision option remove button',
        selector: '.project-task-decision-option-remove',
        rem: OPTION_REMOVE,
    },
    {section: 'comments', role: 'decision option add button', selector: '.project-task-decision-option-add', rem: BODY},
    {section: 'comments', role: 'comment submit button', selector: '.project-task-comment-submit', rem: BODY},
]);

export function assertPostDependenciesTypography(panelRoot, label) {
    const view = panelRoot.ownerDocument.defaultView;
    assertTrue(view !== null, `${label}: post-Dependencies typography needs a window`);
    const rootFontSize = Number.parseFloat(
        view.getComputedStyle(panelRoot.ownerDocument.documentElement).fontSize,
    );
    assertTrue(Number.isFinite(rootFontSize), `${label}: post-Dependencies typography needs a root font size`);
    const sizeForRem = (rem) => `${Number((rootFontSize * rem).toFixed(4))}px`;

    for (const entry of POST_DEPENDENCIES_TYPOGRAPHY) {
        const section = panelRoot.querySelector(`[data-task-section="${entry.section}"]`);
        assertTrue(section !== null, `${label}: missing post-Dependencies ${entry.section} section`);
        const elements = entry.selector === null
            ? [section]
            : [...section.querySelectorAll(entry.selector)];
        assertTrue(
            elements.length > 0,
            `${label}: expected post-Dependencies ${entry.role} (${entry.selector ?? entry.section}) to exist`,
        );
        const expected = entry.px ?? sizeForRem(entry.rem);
        for (const element of elements) {
            assertEqual(
                view.getComputedStyle(element).fontSize,
                expected,
                `${label}: post-Dependencies ${entry.role} must retain its db7aeb7 typography`,
            );
        }
    }
}
