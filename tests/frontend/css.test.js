/**
 * Deterministic checks against the real stylesheet: CSSOM rule inspection
 * plus computed styles of a mounted fixture. The runner page links
 * ../../public/css/main.css.
 */
import {assertDeepEqual, assertEqual, assertMatches, assertNotEqual, assertTrue} from './assert.js';
import {createQuickTagsView} from '../../public/js/quickTags.js';

const SEMANTIC_COLOR_VARIABLES = [
    '--color-bg',
    '--color-surface',
    '--color-surface-alt',
    '--color-border',
    '--color-text',
    '--color-muted',
    '--color-accent',
    '--color-accent-strong',
    '--color-accent-contrast',
    '--color-danger',
    '--color-success',
    '--color-warning',
];

const COMPONENT_COLOR_VARIABLES = [
    '--color-warning-indicator',
    '--color-image-backdrop',
    '--color-modal-backdrop',
    '--color-danger-hover',
    '--color-surface-hover',
];

const LIGHT_COLOR_VALUES = {
    '--color-bg': '#f4f1ea',
    '--color-surface': '#ffffff',
    '--color-surface-alt': '#efe9dd',
    '--color-border': '#d8d2c4',
    '--color-text': '#2b2b26',
    '--color-muted': '#6f6a5e',
    '--color-accent': '#4a6da7',
    '--color-accent-strong': '#35578c',
    '--color-accent-contrast': '#ffffff',
    '--color-danger': '#b3261e',
    '--color-success': '#1e6b3a',
    '--color-warning': '#8a5a00',
};

const LIGHT_PALETTE_VALUES = {
    ...LIGHT_COLOR_VALUES,
    '--color-warning-indicator': '#e68a00',
    '--color-image-backdrop': '#20201d',
    '--color-surface-hover': '#d8d2c4',
};

const DARK_PALETTE_VALUES = {
    '--color-bg': '#1b1e23',
    '--color-surface': '#272b31',
    '--color-surface-alt': '#343941',
    '--color-border': '#7b8496',
    '--color-text': '#d8dce3',
    '--color-muted': '#adb4c0',
    '--color-accent': '#9dbcf9',
    '--color-accent-strong': '#b9c9e8',
    '--color-accent-contrast': '#1b1e23',
    '--color-danger': '#ff9b93',
    '--color-success': '#8fd6a4',
    '--color-warning': '#f2c66d',
    '--color-warning-indicator': '#f2c66d',
    '--color-image-backdrop': '#16191d',
    '--color-surface-hover': '#3d4454',
};

function findMainStylesheet() {
    for (const sheet of document.styleSheets) {
        if ((sheet.href ?? '').endsWith('/public/css/main.css')) {
            return sheet;
        }
    }
    throw new Error('main.css stylesheet not found on the runner page');
}

function collectRules(sheet) {
    const rules = [];

    function collectFrom(cssRules, condition = '') {
        for (const rule of cssRules) {
            if (rule instanceof CSSStyleRule) {
                rules.push({
                    selector: rule.selectorText.replace(/\s+/g, ' '),
                    text: rule.cssText.replace(/\s+/g, '').toLowerCase(),
                    condition,
                });
            } else if (rule.styleSheet !== undefined && rule.styleSheet !== null) {
                collectFrom(rule.styleSheet.cssRules);
            } else if (rule.cssRules !== undefined) {
                collectFrom(rule.cssRules, rule.conditionText ?? condition);
            }
        }
    }

    collectFrom(sheet.cssRules);
    return rules;
}

function findRule(rules, selectorPart, textPart = '') {
    return rules.find((rule) => rule.selector.includes(selectorPart) && rule.text.includes(textPart));
}

function readVariable(name) {
    return getComputedStyle(document.documentElement).getPropertyValue(name).trim();
}

function readSemanticColors() {
    return Object.fromEntries(SEMANTIC_COLOR_VARIABLES.map((name) => [name, readVariable(name)]));
}

function withRootTheme(theme, callback) {
    const root = document.documentElement;
    const previousTheme = root.getAttribute('data-theme');
    if (theme === null) {
        root.removeAttribute('data-theme');
    } else {
        root.setAttribute('data-theme', theme);
    }

    try {
        return callback();
    } finally {
        if (previousTheme === null) {
            root.removeAttribute('data-theme');
        } else {
            root.setAttribute('data-theme', previousTheme);
        }
    }
}

export function testStylesheetIsLinkedAndParsed() {
    const sheet = findMainStylesheet();
    assertTrue(sheet.cssRules.length > 40, `expected a full stylesheet, got ${sheet.cssRules.length} rules`);
}

export function testDropdownHiddenByDefaultAndRevealedOnHover() {
    const rules = collectRules(findMainStylesheet());

    const hiddenRule = findRule(rules, '.submenu', 'visibility:hidden');
    assertTrue(hiddenRule !== undefined, 'dropdowns should be hidden by default (visibility: hidden)');

    const hoverRule = findRule(rules, ':hover', 'visibility:visible');
    assertTrue(hoverRule !== undefined, 'a :hover rule must reveal the dropdown');
    assertTrue(hoverRule.selector.includes('.submenu'), 'the :hover rule must target the submenu');

    const focusRule = findRule(rules, ':focus-within', 'visibility:visible');
    assertTrue(focusRule !== undefined, 'a :focus-within rule must reveal the dropdown for keyboard users');
    assertTrue(focusRule.selector.includes('.submenu'), 'the :focus-within rule must target the submenu');
}

export function testTileHoverRuleExists() {
    const rules = collectRules(findMainStylesheet());
    assertTrue(findRule(rules, '.tile:hover') !== undefined, 'tiles should have a hover style');
}

export function testImageTileAndReviewStylesExist() {
    const rules = collectRules(findMainStylesheet());

    assertTrue(findRule(rules, '.tile-unapproved', 'border:2pxsolid') !== undefined, 'unapproved thumbnails should have an orange border');
    assertTrue(findRule(rules, '.image-pending-warning', 'color:var(--color-danger)') !== undefined, 'pending warnings should use the danger color');
    assertTrue(findRule(rules, '.profile-api-key', 'display:flex') !== undefined, 'the profile API key section should use the page layout');
    assertTrue(findRule(rules, '.profile-api-key-value', 'overflow-wrap:anywhere') !== undefined, 'generated API keys should wrap on narrow screens');
    assertTrue(findRule(rules, '.profile-api-key-value', 'background:var(--color-bg)') !== undefined, 'generated API keys should use the page background');
    const profileGridRule = findRule(rules, '.profile-recent-uploads-grid', 'display:grid');
    assertTrue(
        /grid-template-columns:repeat\(5,minmax\(0(?:px)?,1fr\)\)/.test(profileGridRule?.text ?? ''),
        'recent uploads should use a five-column grid',
    );

    const tileImageRule = findRule(rules, '.tile-image', 'object-fit:cover');
    assertTrue(tileImageRule !== undefined, 'tile images should be cropped with object-fit: cover');

    const skeletonRule = findRule(rules, '.tile--skeleton', 'animation');
    assertTrue(skeletonRule !== undefined, 'loading skeleton tiles should have an animation');

    const gridStatusRule = findRule(rules, '.grid-status');
    assertTrue(gridStatusRule !== undefined, 'grid status messages (loading/empty/error) should be styled');

    const reviewThumbRule = findRule(rules, '.review-thumb', 'object-fit:cover');
    assertTrue(reviewThumbRule !== undefined, 'review thumbnails should be cropped with object-fit: cover');

    const reviewSelectRule = findRule(rules, '.review-select', 'display:flex');
    assertTrue(reviewSelectRule !== undefined, 'queue thumbnails should have a selectable layout');

    const reviewColumnsRule = findRule(rules, '.review-workspace', 'grid-template-columns');
    assertTrue(
        reviewColumnsRule?.text.includes('3fr') && reviewColumnsRule.text.includes('1fr'),
        'the moderation workspace should split into 75/25 columns',
    );

    const reviewImageRule = findRule(rules, '.review-image', 'max-width:100%');
    assertTrue(
        reviewImageRule?.text.includes('max-height:100%'),
        'the default review image should fit within its frame without being enlarged',
    );
    const fullSizeImageRule = findRule(rules, '.review-image--full-size', 'max-width:none');
    assertTrue(
        fullSizeImageRule?.text.includes('max-height:none'),
        'the full-size review image should use its natural dimensions',
    );
    assertTrue(
        findRule(rules, '.review-image-panel', 'max-height:100vh') !== undefined,
        'the review image area should have a viewport-height fallback',
    );
    assertTrue(
        findRule(rules, '.review-image-panel', 'max-height:100dvh') !== undefined,
        'the review image area should not exceed the dynamic viewport height',
    );
    assertTrue(
        findRule(rules, '.review-image-frame', 'overflow:auto') !== undefined,
        'the review image frame should scroll when the natural-size image overflows',
    );

    assertTrue(findRule(rules, '.review-metadata-panel') !== undefined, 'active image metadata should have a panel');
    assertTrue(
        findRule(rules, '.review-actions [data-action="delete-all"]', 'grid-column:1/-1') !== undefined,
        'the bulk delete action should span the review action row',
    );

    assertTrue(findRule(rules, '.button--danger') !== undefined, 'a danger button style should exist for Reject');
    assertTrue(findRule(rules, '.image-meta') !== undefined, 'the image metadata list should be styled');
    assertTrue(findRule(rules, '.image-download') !== undefined, 'the download link should be styled');
}

export function testProfileApiKeyActionRowStylesExist() {
    const rules = collectRules(findMainStylesheet());
    const actionsRule = findRule(rules, '.profile-api-key-actions', 'display:flex');
    assertTrue(actionsRule !== undefined, 'API key buttons should share a flex row');
    assertTrue(actionsRule.text.includes('flex-wrap:wrap'), 'the API key action row should wrap on narrow screens');
    assertTrue(actionsRule.text.includes('gap:var(--space-2)'), 'the API key action row should use the shared spacing');
    assertTrue(
        findRule(rules, '.profile-api-key-actions [hidden]', 'display:none') !== undefined,
        'hidden API key actions should not be displayed even when they carry the button class',
    );
    assertTrue(
        findRule(rules, '.profile-api-key-retry-button') === undefined,
        'the removed API key retry button should not keep unused styles',
    );
}

export function testProfilePasswordSectionStylesExist() {
    const rules = collectRules(findMainStylesheet());
    const sectionRule = findRule(rules, '.profile-password', 'display:flex');
    assertTrue(sectionRule !== undefined, 'the Change password section should use the profile card layout');
    assertTrue(sectionRule.text.includes('flex-direction:column'));
    assertTrue(findRule(rules, '.profile-password-form', 'display:flex') !== undefined);
    assertTrue(
        findRule(rules, '.profile-password-message[hidden]', 'display:none') !== undefined,
        'hidden password messages must not take space',
    );
}

export function testProfileSettingsUsesFullWidthThreeColumnLayout() {
    const rules = collectRules(findMainStylesheet());
    assertTrue(
        findRule(rules, '.view-container:has(> .profile-page)', 'max-width:none') !== undefined,
        'the Settings page should not inherit the centered view-container cap',
    );
    assertTrue(
        findRule(rules, '.page.profile-page', 'max-width:none') !== undefined,
        'the Settings page should use the full viewport width',
    );
    assertTrue(
        findRule(rules, '.page.profile-page', 'padding:var(--space-8)var(--space-4)') !== undefined,
        'the full-width Settings page should keep page padding',
    );
    assertTrue(
        findRule(rules, '.page.profile-page > .form') === undefined,
        'the removed centered Settings form cap should be cleaned up',
    );
    assertTrue(
        findRule(rules, '.page.profile-page > .profile-recent-uploads') === undefined,
        'the removed Settings Recent Uploads placement should be cleaned up',
    );

    const layoutRule = findRule(rules, '.profile-layout', 'display:grid');
    assertTrue(layoutRule !== undefined, 'the Settings columns should use a grid');
    assertMatches(
        layoutRule.text,
        /grid-template-columns:repeat\(3,minmax\(0(?:px)?,1fr\)\)/,
        'the Settings layout should render three equal flexible columns',
    );
    const singleRule = findRule(rules, '.profile-layout--single', 'grid-template-columns:minmax(0');
    assertTrue(singleRule !== undefined, 'anonymous Settings should use a single-column layout');

    const columnRule = rules.find((rule) => rule.selector === '.profile-column' && rule.text.includes('display:flex'));
    assertTrue(columnRule !== undefined, 'each Settings column should stack its sections');
    assertTrue(columnRule.text.includes('min-width:0'), 'Settings columns must shrink without horizontal overflow');
    assertTrue(findRule(rules, '.profile-column', 'min-width:0') !== undefined,
        'Settings column content must allow shrinking');

    const stackedRule = rules.find((rule) => (
        rule.condition.includes('48rem')
        && rule.selector.includes('.profile-layout')
        && /grid-template-columns:minmax\(0(?:px)?,1fr\)/.test(rule.text)
    ));
    assertTrue(stackedRule !== undefined, 'the Settings columns should stack on narrow viewports');
}

export function testAnchorButtonsKeepContrastingTextOnHover() {
    const rules = collectRules(findMainStylesheet());

    for (const variant of ['.button--primary:hover', '.button--danger:hover']) {
        const rule = findRule(rules, variant);
        assertTrue(rule !== undefined, `${variant} should be styled`);
        assertTrue(rule.text.includes('color:var(--color-accent-contrast)'),
            `${variant} must keep contrasting text instead of inheriting the plain link hover color`);
        assertTrue(rule.text.includes('text-decoration:none'), `${variant} must not underline`);
    }

    const fixture = document.getElementById('test-fixture');
    const download = document.createElement('a');
    download.className = 'button button--primary image-download';
    download.href = '/api/image/download?name=test.webp';
    download.textContent = 'Download';
    fixture.append(download);
    try {
        const contrast = getComputedStyle(document.documentElement).getPropertyValue('--color-accent-contrast').trim();
        assertEqual(getComputedStyle(download).color, hexToRgbString(contrast),
            'the download link should use the contrasting button text color');
    } finally {
        download.remove();
    }
}

export function testImageMetadataSeparatorUsesBorderColorAndSidebarPadding() {
    const fixture = document.getElementById('test-fixture');
    const sidebar = document.createElement('aside');
    sidebar.className = 'sidebar';
    const section = document.createElement('div');
    section.className = 'image-meta-section';
    const separator = document.createElement('hr');
    separator.className = 'image-meta-separator';
    section.append(separator);
    sidebar.append(section);
    fixture.append(sidebar);

    try {
        const sidebarStyle = getComputedStyle(sidebar);
        const borderColor = getComputedStyle(document.documentElement).getPropertyValue('--color-border').trim();
        const expectedColor = hexToRgbString(borderColor);
        assertEqual(getComputedStyle(separator).borderTopColor, expectedColor, 'the separator should use the border color');

        const sidebarRect = sidebar.getBoundingClientRect();
        const separatorRect = separator.getBoundingClientRect();
        const contentLeft = sidebarRect.left
            + parseFloat(sidebarStyle.borderLeftWidth)
            + parseFloat(sidebarStyle.paddingLeft);
        const contentRight = sidebarRect.right
            - parseFloat(sidebarStyle.borderRightWidth)
            - parseFloat(sidebarStyle.paddingRight);
        assertEqual(separatorRect.left, contentLeft, 'the separator should start at the sidebar content edge');
        assertEqual(separatorRect.right, contentRight, 'the separator should end at the sidebar content edge');
    } finally {
        sidebar.remove();
    }
}

export function testLayoutAndGridUseCssGrid() {
    const fixture = document.getElementById('test-fixture');
    const layout = document.createElement('div');
    layout.className = 'layout';
    const sidebar = document.createElement('aside');
    sidebar.className = 'sidebar';
    const content = document.createElement('section');
    content.className = 'content';
    layout.append(sidebar, content);
    fixture.append(layout);
    try {
        const layoutStyle = getComputedStyle(layout);
        assertEqual(layoutStyle.display, 'grid', '.layout should be a CSS grid');
        assertEqual(layoutStyle.gridTemplateColumns.split(' ').length, 2, '.layout should have two columns');

        const grid = document.createElement('div');
        grid.className = 'grid';
        content.append(grid);
        assertEqual(getComputedStyle(grid).display, 'grid', '.grid should be a CSS grid');

        // five equal columns declared in the stylesheet, filling the content width
        const rules = collectRules(findMainStylesheet());
        const gridRule = findRule(rules, '.grid', 'grid-template-columns:repeat(5,minmax(0');
        assertTrue(gridRule !== undefined, '.grid should use five equal columns');
        assertEqual(getComputedStyle(grid).gridTemplateColumns.split(' ').length, 5, '.grid should render five columns');
    } finally {
        layout.remove();
    }
}

export function testFocusedLayoutDoesNotShowAnOutline(fixture) {
    const layout = document.createElement('div');
    layout.className = 'layout';
    layout.tabIndex = -1;
    fixture.append(layout);

    try {
        layout.focus();
        assertEqual(document.activeElement, layout, '.layout should be focused for the shortcut navigation');
        assertEqual(getComputedStyle(layout).outlineStyle, 'none', 'focused layouts should not show an outline');
    } finally {
        layout.remove();
    }
}

export function testProjectsPagesUseTheFullViewportWidth() {
    const rules = collectRules(findMainStylesheet());

    for (const selector of [
        '.view-container:has(> .projects-page)',
        '.view-container:has(> .project-board-page)',
        '.page.projects-page',
        '.page.project-board-page',
    ]) {
        assertTrue(
            findRule(rules, selector, 'max-width:none') !== undefined,
            `${selector} should not cap the Projects layout width`,
        );
    }
}

export function testExpenseCalculatorAndToolsStylesUseTheThemeAndRespondToSmallScreens() {
    const rules = collectRules(findMainStylesheet());
    const toolsRule = findRule(rules, '.tools-nav-item > .tools-submenu');
    assertTrue(toolsRule !== undefined, 'the Tools submenu should align inside the nav');
    assertTrue(toolsRule.text.includes('left:0') && toolsRule.text.includes('right:auto'),
        'the Tools submenu should anchor to the left of its trigger');

    const sidebarPlacementRule = findRule(rules, '.expense-calculator-layout > .expense-calculator-sidebar', 'grid-area:1/1');
    assertTrue(sidebarPlacementRule !== undefined,
        'the calculations sidebar should occupy the shared left column');
    const mainPlacementRule = findRule(rules, '.expense-calculator-layout > .expense-calculator-main', 'grid-area:1/2');
    assertTrue(mainPlacementRule !== undefined,
        'the calculator workspace should occupy the shared content column');
    assertTrue(findRule(rules, '.expense-calculator-sidebar', 'box-shadow') === undefined,
        'the calculations sidebar should not add divergent sidebar chrome');
    assertTrue(findRule(rules, '.expense-calculator-right-sidebar', 'box-shadow') === undefined,
        'the actions sidebar should not add divergent sidebar chrome');
    const sidebarRule = rules.find((rule) => rule.selector === '.sidebar');
    assertTrue(sidebarRule?.text.includes('background:var(--color-surface)') === true);
    assertTrue(sidebarRule?.text.includes('border:1pxsolidvar(--color-border)') === true);
    assertTrue(sidebarRule?.text.includes('border-radius:var(--radius)') === true);
    assertTrue(sidebarRule?.text.includes('padding:var(--space-3)') === true);

    const cardRule = findRule(rules, '.expense-calculator-period-card', 'background:var(--color-surface)');
    assertTrue(cardRule !== undefined, 'period cards should use the semantic surface color');
    assertTrue(cardRule.text.includes('border:1pxsolidvar(--color-border)'),
        'period cards should use the shared border token');
    assertTrue(findRule(rules, '.expense-calculator-period-card', 'box-shadow:var(--shadow)') !== undefined,
        'period cards should be visually separated with the shared shadow');

    const expenseLayoutRule = findRule(rules, '.expense-calculator-layout', 'grid-template-columns');
    assertTrue(expenseLayoutRule !== undefined,
        'the calculator layout should always reserve the shared right sidebar column');
    assertTrue(expenseLayoutRule.text.includes('var(--sidebar-width)'),
        'the calculator layout should retain the left sidebar column width');
    assertTrue(expenseLayoutRule.text.includes('var(--quick-tags-sidebar-width)'),
        'the calculator right sidebar should match the image view right sidebar width');
    assertTrue(findRule(rules, '.layout--with-annual-summary', 'grid-template-columns') === undefined,
        'the right sidebar must not depend on an annual-only layout modifier');
    const rightSidebarPlacementRule = findRule(
        rules,
        '.expense-calculator-layout > .expense-calculator-right-sidebar',
        'grid-area:1/3',
    );
    assertTrue(rightSidebarPlacementRule !== undefined,
        'the actions sidebar should occupy the right layout column');
    assertTrue(findRule(rules, '.expense-calculator-right-sidebar', 'background:var(--color-surface)') === undefined,
        'the actions sidebar should rely on shared sidebar styling');
    assertTrue(findRule(rules, '.expense-calculator-annual-summary', 'background:var(--color-surface)') === undefined,
        'the annual totals section should rely on the right sidebar surface');
    assertTrue(findRule(rules, '.expense-calculator-annual-summary', 'box-shadow') === undefined,
        'the annual totals section should not add divergent sidebar chrome');
    assertTrue(findRule(rules, '.expense-calculator-annual-summary[hidden]', 'display:none') !== undefined,
        'hidden annual totals must not add space inside the right sidebar');
    assertTrue(findRule(rules, '.expense-calculator-add-transaction', 'width:100%') !== undefined,
        'Add Transaction should fill the right sidebar width');
    assertTrue(findRule(rules, '.expense-calculator-week-grid', 'display:grid') !== undefined,
        'annual weeks should render in a grid');

    assertTrue(findRule(rules, '.expense-calculator-list-item--active', 'background:var(--color-accent)') !== undefined,
        'the selected calculation should be highlighted with the accent color');
    assertTrue(findRule(rules, '.expense-calculator-occurrence--income .expense-calculator-occurrence-type',
        'color:var(--color-success)') !== undefined, 'income labels should use the success color');
    assertTrue(findRule(rules, '.expense-calculator-occurrence--expense .expense-calculator-occurrence-type',
        'color:var(--color-danger)') !== undefined, 'expense labels should use the danger color');
    assertTrue(findRule(rules, '.expense-calculator-list-item:focus-visible', 'outline:2px') !== undefined,
        'calculator controls should keep a visible focus outline');

    const mobileLayoutRule = rules.find((rule) => (
        rule.selector === '.layout'
        && rule.condition.includes('48rem')
        && /grid-template-columns:1fr/.test(rule.text)
    ));
    assertTrue(mobileLayoutRule !== undefined, 'the shared layout should stack on small screens');
    const mobileExpenseRule = rules.find((rule) => (
        rule.condition.includes('48rem')
        && rule.selector.includes('.expense-calculator-layout > .expense-calculator-main')
        && rule.selector.includes('.expense-calculator-layout > .expense-calculator-right-sidebar')
        && rule.selector.includes('.expense-calculator-layout > .expense-calculator-sidebar')
        && rule.text.includes('grid-area:auto/1')
    ));
    assertTrue(mobileExpenseRule !== undefined,
        'the calculator sidebars and content should stack consistently on small screens');
}

export function testExpenseCalculatorTransactionModalStylesUseThemeAndHideConditionalFields(fixture) {
    const rules = collectRules(findMainStylesheet());
    assertTrue(
        findRule(rules, '.form.expense-calculator-transaction-form', 'padding:0') !== undefined,
        'the transaction modal form should sit inside the modal panel without nested card styling',
    );
    assertTrue(
        findRule(rules, '.expense-calculator-transaction-field[hidden]', 'display:none') !== undefined,
        'hidden conditional schedule fields must stay hidden despite the field flex rule',
    );
    const editRule = findRule(rules, '.button.expense-calculator-occurrence-edit', 'color:var(--color-accent)');
    assertTrue(editRule !== undefined, 'occurrence Edit actions should use the accent color');
    assertTrue(
        findRule(rules, '.button.expense-calculator-occurrence-edit:focus-visible', 'outline:2px') !== undefined,
        'occurrence Edit actions should keep a visible focus outline',
    );
    assertTrue(
        findRule(rules, '.expense-calculator-transaction-delete', 'margin-right:auto') !== undefined,
        'Delete transaction should sit opposite Cancel and Save',
    );
    assertTrue(
        findRule(rules, '.modal-actions.expense-calculator-transaction-actions', 'margin-top:var(--space-2)') !== undefined,
        'transaction actions should use compact spacing inside the modal form',
    );

    const wrapper = document.createElement('div');
    wrapper.className = 'field expense-calculator-transaction-field';
    wrapper.hidden = true;
    const input = document.createElement('input');
    input.className = 'field-input';
    wrapper.append(input);
    fixture.append(wrapper);
    try {
        assertEqual(getComputedStyle(wrapper).display, 'none');
    } finally {
        wrapper.remove();
    }
}

export function testShareLinkSidebarAndModalStylesUseThemeAndWrap() {
    const rules = collectRules(findMainStylesheet());
    assertTrue(
        findRule(rules, '.expense-calculator-share-link-button', 'width:100%') !== undefined,
        'Share link should fill the right sidebar width',
    );
    assertTrue(
        findRule(rules, '.expense-calculator-share-link-button', 'background:var(--color-surface-alt)') !== undefined,
        'Share link should use the shared surface styling',
    );
    assertTrue(
        findRule(rules, '.expense-calculator-share-link-status[hidden]', 'display:none') !== undefined,
        'hidden share-link status states must not take space',
    );
    assertTrue(
        findRule(rules, '.expense-calculator-share-link-name', 'overflow-wrap:anywhere') !== undefined,
        'share-link names should wrap inside the modal',
    );
    assertTrue(
        findRule(rules, '.expense-calculator-share-link-item', 'min-width:0') !== undefined,
        'share-link rows must shrink inside the modal',
    );
    assertTrue(
        findRule(rules, '.form.expense-calculator-share-link-form', 'padding:0') !== undefined,
        'the share-link form should sit inside the modal panel without nested card styling',
    );
}

export function testFocusedViewContainerDoesNotShowAnOutline(fixture) {
    const container = document.createElement('main');
    container.className = 'view-container';
    container.tabIndex = -1;
    fixture.append(container);

    try {
        container.focus();
        assertEqual(document.activeElement, container, 'the router should focus the view container');
        assertEqual(getComputedStyle(container).outlineStyle, 'none', 'the main view should not show an outline');
    } finally {
        container.remove();
    }
}

export function testHomeGridStartsAtTopNextToSidebarColumn() {
    const fixture = document.getElementById('test-fixture');
    const layout = document.createElement('div');
    layout.className = 'layout home-layout';
    const column = document.createElement('div');
    column.className = 'home-sidebar-column';
    const toolbar = document.createElement('div');
    toolbar.className = 'home-toolbar';
    const search = document.createElement('form');
    search.className = 'search-view';
    search.style.height = '2rem';
    toolbar.append(search);
    const sidebar = document.createElement('aside');
    sidebar.className = 'sidebar';
    column.append(toolbar, sidebar);
    const content = document.createElement('section');
    content.className = 'content';
    const grid = document.createElement('div');
    grid.className = 'grid';
    grid.style.height = '10rem';
    content.append(grid);
    layout.append(column, content);
    fixture.append(layout);

    try {
        const toolbarRect = toolbar.getBoundingClientRect();
        const searchRect = search.getBoundingClientRect();
        const columnRect = column.getBoundingClientRect();
        const sidebarRect = sidebar.getBoundingClientRect();
        const contentRect = content.getBoundingClientRect();
        const gridRect = grid.getBoundingClientRect();

        assertEqual(searchRect.left, sidebarRect.left, 'search should align with the sidebar below it');
        assertEqual(sidebarRect.width, columnRect.width, 'the sidebar should fill the sidebar column width');
        assertEqual(Math.round(sidebarRect.top - toolbarRect.bottom), 16,
            'the sidebar should sit below the search with the shared layout gap');
        assertEqual(gridRect.top, toolbarRect.top,
            'the thumbnail grid should start at the top next to the search');
        assertTrue(contentRect.left > sidebarRect.right, 'the grid should keep the content column');

        const rules = collectRules(findMainStylesheet());
        assertTrue(findRule(rules, '.home-sidebar-column', 'display:flex') !== undefined,
            'search and sidebar should share a column');
        assertTrue(findRule(rules, '.home-sidebar-column', 'gap:var(--space-4)') !== undefined,
            'the sidebar should sit below the search with the shared gap');
        assertTrue(findRule(rules, '.home-layout > .content', 'grid-area:1/2') !== undefined,
            'the home content should start at the top of the layout');
    } finally {
        layout.remove();
    }
}

export function testImageToolbarAlignsWithSidebarAndImageColumns() {
    const fixture = document.getElementById('test-fixture');
    const layout = document.createElement('div');
    layout.className = 'layout image-layout';
    const toolbar = document.createElement('div');
    toolbar.className = 'image-toolbar';
    const search = document.createElement('form');
    search.className = 'search-view';
    search.style.height = '2rem';
    toolbar.append(search);

    const sidebar = document.createElement('aside');
    sidebar.className = 'sidebar image-sidebar';
    const navigation = document.createElement('nav');
    navigation.className = 'image-nav';
    const next = document.createElement('button');
    next.className = 'button';
    next.textContent = 'Next';
    const previous = document.createElement('button');
    previous.className = 'button';
    previous.textContent = 'Prev';
    navigation.append(next, previous);
    sidebar.append(navigation);

    const sidebarColumn = document.createElement('div');
    sidebarColumn.className = 'image-sidebar-column';
    sidebarColumn.append(toolbar, sidebar);

    const content = document.createElement('section');
    content.className = 'content image-content';
    const image = document.createElement('img');
    image.className = 'image-view-image';
    image.style.width = '2rem';
    image.style.height = '20rem';
    content.append(image);
    layout.append(sidebarColumn, content);
    fixture.append(layout);

    try {
        const toolbarRect = toolbar.getBoundingClientRect();
        const searchRect = search.getBoundingClientRect();
        const navigationRect = navigation.getBoundingClientRect();
        const sidebarColumnRect = sidebarColumn.getBoundingClientRect();
        const sidebarRect = sidebar.getBoundingClientRect();
        const imageRect = image.getBoundingClientRect();
        const contentRect = content.getBoundingClientRect();
        const nextRect = next.getBoundingClientRect();
        const previousRect = previous.getBoundingClientRect();

        assertEqual(searchRect.left, sidebarRect.left, 'search should align with the sidebar below it');
        assertEqual(sidebarRect.width, sidebarColumnRect.width, 'the sidebar should fill the sidebar column width');
        assertTrue(navigationRect.left >= sidebarRect.left && navigationRect.right <= sidebarRect.right,
            'navigation should sit inside the sidebar');
        assertEqual(imageRect.top, toolbarRect.top, 'the image should start where the search bar starts');
        assertEqual(Math.round(sidebarRect.top - toolbarRect.bottom), 16,
            'a tall image must not push the sidebar down');
        assertTrue(contentRect.left > sidebarRect.right, 'the image should remain in the content column');
        assertEqual(nextRect.width, previousRect.width, 'previous/next controls should have the same width');
        assertEqual(nextRect.height, previousRect.height, 'previous/next controls should have the same height');
    } finally {
        layout.remove();
    }
}

export function testTileImageCoversTheTile() {
    const fixture = document.getElementById('test-fixture');
    const tile = document.createElement('a');
    tile.className = 'tile tile--link';
    const image = document.createElement('img');
    image.className = 'tile-image';
    tile.append(image);
    fixture.append(tile);
    try {
        const style = getComputedStyle(image);
        assertEqual(style.objectFit, 'cover', 'tile images should use object-fit: cover');
        assertEqual(getComputedStyle(tile).aspectRatio, '1 / 1', 'tiles should stay square-ish');
    } finally {
        tile.remove();
    }
}

export function testFormElementsAreStyled() {
    const fixture = document.getElementById('test-fixture');
    const field = document.createElement('div');
    field.className = 'field';
    const input = document.createElement('input');
    input.className = 'field-input';
    const button = document.createElement('button');
    button.className = 'button';
    field.append(input);
    fixture.append(field, button);
    try {
        const inputStyle = getComputedStyle(input);
        assertNotEqualString(inputStyle.borderTopWidth, '0px', 'inputs should have a visible border');
        assertEqual(getComputedStyle(button).cursor, 'pointer', 'buttons should show a pointer cursor');
    } finally {
        field.remove();
        button.remove();
    }
}

export function testUploadPageUsesOneThirdTwoThirdsColumns() {
    const rules = collectRules(findMainStylesheet());
    const layoutRule = findRule(rules, '.upload-layout', 'display:grid');
    assertTrue(layoutRule !== undefined, 'the upload form and error column should use a grid');
    assertMatches(
        layoutRule.text,
        /grid-template-columns:minmax\(0(?:px)?,1fr\)minmax\(0(?:px)?,2fr\)/,
        'the upload form should take one third and the error column two thirds',
    );
    assertTrue(findRule(rules, '.page.upload-page', 'max-width:') !== undefined,
        'the upload page should be wide enough for two columns');
    assertTrue(findRule(rules, '.upload-errors', 'display:flex') !== undefined,
        'the upload error column should have a styled layout');
    assertTrue(findRule(rules, '.upload-errors[hidden]', 'display:none') !== undefined,
        'the upload error column should stay hidden until there are errors');
}

export function testProjectBoardOpenPanelUsesConfirmedGridTrackSizing() {
    const rules = collectRules(findMainStylesheet());
    const panelRule = rules.find((rule) => (
        rule.selector === '.project-board-layout.project-board-layout--panel-open'
        && rule.text.includes('grid-template-columns:')
    ));
    assertTrue(panelRule !== undefined, 'the open task panel should have its own grid track rule');
    assertMatches(
        panelRule?.text ?? '',
        /grid-template-columns:var\(--sidebar-width\)minmax\(0(?:px)?,2fr\)minmax\(430px,1fr\);/,
        'the open panel should keep the sidebar and 2fr/1fr tracks with a global 430px minimum',
    );
}

export function testSearchInputAndPaginationStylesAreAvailable() {
    const rules = collectRules(findMainStylesheet());
    const searchInputRule = findRule(rules, '.search-input', 'overflow:hidden');
    assertTrue(searchInputRule?.text.includes('white-space:nowrap'), 'the search field should stay single-line without overflow');
    assertTrue(findRule(rules, '.search-submit', 'position:absolute') !== undefined, 'the search icon should sit inside the field');
    assertTrue(findRule(rules, '.search-suggestions', 'position:absolute') !== undefined, 'suggestions should overlay below the field');
    assertTrue(findRule(rules, '.pagination', 'display:flex') !== undefined, 'pagination controls should have a styled row');
    assertTrue(
        findRule(rules, '.home-pagination', 'justify-content:space-between') !== undefined,
        'home pagination should fit above the tags in the sidebar',
    );
    assertTrue(findRule(rules, '.tags-link--active', 'font-weight:600') !== undefined, 'active tags should be visually distinct');
}

export function testAuditLogSidebarPaginationStylesAreScoped() {
    const rules = collectRules(findMainStylesheet());
    const genericPagination = rules.find((rule) => rule.selector === '.pagination' && rule.condition === '');
    assertTrue(genericPagination !== undefined, 'generic pagination styles should remain available');
    assertTrue(genericPagination.text.includes('justify-content:center'), 'generic pagination should stay centered');
    assertMatches(genericPagination.text, /margin-top:var\(--space-4\)/, 'generic pagination should keep its top margin');

    const sidebarPagination = findRule(rules, '.audit-log-sidebar .pagination', 'flex-wrap:wrap');
    assertTrue(sidebarPagination !== undefined, 'audit log sidebar pagination should wrap in the narrow sidebar');
    assertTrue(sidebarPagination.text.includes('justify-content:space-between'), 'audit log sidebar pagination should spread across the sidebar');
    assertMatches(sidebarPagination.text, /margin-top:0(?:px)?/, 'audit log sidebar pagination should rely on the sidebar gap');
    assertEqual(sidebarPagination.condition, '', 'desktop audit log pagination styles should not depend on a media query');

    const sidebarButton = findRule(rules, '.audit-log-sidebar .pagination-button', 'padding:var(--space-1)var(--space-2)');
    assertTrue(sidebarButton !== undefined, 'audit log sidebar pagination buttons should use compact padding');

    const mobileSidebarPagination = rules.find((rule) => (
        rule.selector.includes('.audit-log-sidebar .pagination')
        && rule.text.includes('justify-content:center')
        && rule.condition.includes('48rem')
    ));
    assertTrue(mobileSidebarPagination !== undefined, 'audit log sidebar pagination should center on small screens');

    const unscopedAuditPaginationRules = rules.filter((rule) => (
        rule.selector.includes('audit-log')
        && rule.selector.includes('pagination')
        && !rule.selector.includes('.audit-log-sidebar')
    ));
    assertEqual(unscopedAuditPaginationRules.length, 0, 'audit log pagination rules must be scoped to the audit log sidebar');
}

export function testTagManagementTableAndFormsHaveStyles() {
    const rules = collectRules(findMainStylesheet());
    const tagsWorkspaceRule = findRule(rules, '.internal-admin-workspace', 'grid-template-columns');
    assertTrue(tagsWorkspaceRule !== undefined, 'the tag page should use the internal admin workspace split');
    assertTrue(tagsWorkspaceRule.text.includes('3fr') && tagsWorkspaceRule.text.includes('1fr'));
    assertTrue(findRule(rules, '.data-table', 'border-collapse:collapse') !== undefined, 'shared data tables should use collapsed borders');
    assertTrue(findRule(rules, '.data-table th', 'border-bottom') !== undefined, 'shared table headings and rows should be separated');
    assertTrue(findRule(rules, '.data-table-wrap', 'overflow-x:auto') !== undefined, 'shared table wrappers should scroll horizontally');
    assertTrue(findRule(rules, '.data-table-status td', 'text-align:center') !== undefined, 'shared status rows should be centered');
    assertTrue(findRule(rules, '.tags-search-panel', 'display:flex') !== undefined, 'tag search should have a dedicated sidebar panel');
    assertTrue(findRule(rules, '.tags-form-panel', 'min-width:0') !== undefined, 'form panels should be allowed to shrink');
}

export function testGalleryWidthAndQuickTagsLayoutStylesExist() {
    const rules = collectRules(findMainStylesheet());
    assertTrue(
        findRule(rules, '.view-container:has(> .home-layout)', 'max-width:var(--gallery-max-width)') !== undefined,
        'home, image, and tagme pages should receive the wider content cap',
    );
    const quickLayout = findRule(rules, '.layout--with-quick-tags', 'grid-template-columns');
    assertTrue(quickLayout?.text.includes('var(--sidebar-width)'));
    assertTrue(quickLayout?.text.includes('var(--quick-tags-sidebar-width)'));
    assertTrue(findRule(rules, '.quick-tags-columns', 'grid-template-columns') !== undefined);
    assertTrue(
        findRule(rules, '.quick-tags-group--global', 'grid-column:1/-1') !== undefined,
        'the most-used group should span both quick-tag columns',
    );
    const globalListRule = findRule(rules, '.quick-tags-group--global .quick-tags-list', 'display:grid');
    assertTrue(
        globalListRule?.text.includes('repeat(2') && globalListRule.text.includes('1fr'),
        'most-used tags should use two columns',
    );
    const buttonRule = findRule(rules, '.quick-tag-button', 'text-overflow:ellipsis');
    assertTrue(buttonRule?.text.includes('overflow:hidden'), 'quick-tag names should not overflow their buttons');
    assertTrue(findRule(rules, '.quick-tag-button--active', 'background:var(--color-accent)') !== undefined);
    assertTrue(findRule(rules, '.quick-tags-sidebar[hidden]', 'display:none') !== undefined);
    assertTrue(
        findRule(rules, '.quick-tag-button[aria-disabled="true"]', 'cursor:wait') !== undefined,
        'pending quick-tag buttons should look disabled without losing focus',
    );
    assertTrue(
        findRule(rules, '.button[aria-disabled="true"]', 'cursor:wait') !== undefined,
        'aria-disabled buttons such as the quick-tags toggle should look disabled',
    );
}

export function testQuickTagGroupTitlesMatchQuickTagTileHeights(fixture) {
    const quickTags = createQuickTagsView();
    quickTags.element.hidden = false;
    const buttons = [...quickTags.element.querySelectorAll('.quick-tags-list')].map((list, index) => {
        const item = document.createElement('li');
        item.className = 'quick-tag-item';
        const button = document.createElement('button');
        button.className = 'quick-tag-button';
        button.textContent = `tag-${index}`;
        item.append(button);
        list.replaceChildren(item);
        return button;
    });
    fixture.append(quickTags.element);

    try {
        const buttonHeight = buttons[0].getBoundingClientRect().height;
        assertTrue(buttonHeight > 0, 'quick-tag buttons should have a measurable height');
        for (const heading of quickTags.element.querySelectorAll('.quick-tags-group-title')) {
            assertEqual(
                heading.getBoundingClientRect().height,
                buttonHeight,
                `${heading.textContent} should match the quick-tag tile height`,
            );
        }
        for (const button of buttons) {
            assertEqual(button.getBoundingClientRect().height, buttonHeight,
                'quick-tag buttons should share the same tile height');
        }
    } finally {
        quickTags.element.remove();
    }
}

export function testQuickTagGroupsUseTheRequestedTwoColumnLayout(fixture) {
    const quickTags = createQuickTagsView();
    quickTags.element.hidden = false;
    const globalList = quickTags.element.querySelector('.quick-tags-group--global .quick-tags-list');
    globalList.replaceChildren(...['global-1', 'global-2', 'global-3'].map((name) => {
        const item = document.createElement('li');
        item.className = 'quick-tag-item';
        const button = document.createElement('button');
        button.className = 'quick-tag-button';
        button.textContent = name;
        item.append(button);
        return item;
    }));
    fixture.append(quickTags.element);

    try {
        const columns = quickTags.element.querySelector('.quick-tags-columns');
        const recent = quickTags.element.querySelector('.quick-tags-group--user-recent').getBoundingClientRect();
        const mostUsedByUser = quickTags.element.querySelector('.quick-tags-group--user-most-used').getBoundingClientRect();
        const mostUsed = quickTags.element.querySelector('.quick-tags-group--global').getBoundingClientRect();
        const columnsRect = columns.getBoundingClientRect();
        const [first, second, third] = [...globalList.querySelectorAll('.quick-tag-button')]
            .map((button) => button.getBoundingClientRect());

        assertEqual(recent.top, mostUsedByUser.top, 'personal tag groups should share the top row');
        assertTrue(recent.left < mostUsedByUser.left, 'Your recent should be to the left of Your most used');
        assertEqual(mostUsed.left, columnsRect.left, 'Most used should start at the left edge of both columns');
        assertEqual(mostUsed.right, columnsRect.right, 'Most used should span both columns');
        assertEqual(first.top, second.top, 'the first two Most used tags should share a row');
        assertTrue(first.left < second.left, 'Most used tags should sit in two columns');
        assertTrue(third.top > first.top, 'the third Most used tag should start a new row');
    } finally {
        quickTags.element.remove();
    }
}

export function testImageTagEditingAndTagmeControlsHaveStyles() {
    const rules = collectRules(findMainStylesheet());
    assertTrue(findRule(rules, '.tag-add-row', 'display:flex') !== undefined, 'tag input and Add button should share a row');
    assertTrue(findRule(rules, '.tag-remove-button', 'color:var(--color-danger)') !== undefined, 'remove controls should use the danger color');
    assertTrue(findRule(rules, '.tagme-toolbar', 'display:flex') !== undefined, 'the Tagme title and refresh action should share a toolbar');
    assertTrue(findRule(rules, '.form-message--info', 'color:var(--color-accent-strong)') !== undefined, 'informational tag messages should be styled');
}

export function testImageRatingControlStylesUseThemeStates(fixture) {
    const rules = collectRules(findMainStylesheet());
    assertTrue(findRule(rules, '.image-rating-buttons', 'display:flex') !== undefined,
        'the rating button group should stack its buttons');
    assertTrue(findRule(rules, '.image-rating-buttons', 'flex-direction:column') !== undefined,
        'the rating button group should be vertical inside the narrow sidebar');
    const activeRule = findRule(rules, '.image-rating-button--active', 'background:var(--color-accent)');
    assertTrue(activeRule !== undefined, 'the active rating should use the accent background');
    assertTrue(activeRule.selector.includes('aria-pressed'), 'the active highlight should also follow aria-pressed');
    assertTrue(activeRule.text.includes('color:var(--color-accent-contrast)'),
        'the active rating should keep contrasting text');
    const armedRule = findRule(rules, '.image-rating-button--armed', 'color:var(--color-warning)');
    assertTrue(armedRule !== undefined, 'the armed confirmation button should use the warning color');
    assertTrue(armedRule.text.includes('background:color-mix')
        && armedRule.text.includes('var(--color-surface)'),
    'the armed confirmation background should mix with the semantic surface');
    assertTrue(findRule(rules, '.image-rating-button--pending', 'cursor:wait') !== undefined,
        'a pending rating change should use a wait cursor');
    assertTrue(findRule(rules, '.image-rating-button:disabled', 'cursor:not-allowed') !== undefined,
        'rating buttons without an image should look unavailable');
    assertTrue(findRule(rules, '.image-rating-button[aria-disabled="true"]', 'opacity:0.65') !== undefined,
        'rating buttons should stay visually distinct while another action is pending');

    const section = document.createElement('section');
    section.className = 'image-rating';
    const active = document.createElement('button');
    active.className = 'image-rating-button image-rating-button--active';
    active.setAttribute('aria-pressed', 'true');
    const armed = document.createElement('button');
    armed.className = 'image-rating-button image-rating-button--armed';
    armed.setAttribute('aria-pressed', 'false');
    armed.textContent = 'Confirm?';
    const pending = document.createElement('button');
    pending.className = 'image-rating-button image-rating-button--armed image-rating-button--pending';
    section.append(active, armed, pending);
    fixture.append(section);
    try {
        const snapshot = () => {
            const activeStyle = getComputedStyle(active);
            const armedStyle = getComputedStyle(armed);
            const pendingStyle = getComputedStyle(pending);
            return {
                activeBackground: activeStyle.backgroundColor,
                activeColor: activeStyle.color,
                armedColor: armedStyle.color,
                armedBackground: armedStyle.backgroundColor,
                pendingOpacity: pendingStyle.opacity,
                pendingCursor: pendingStyle.cursor,
                accent: readVariable('--color-accent'),
                accentContrast: readVariable('--color-accent-contrast'),
                warning: readVariable('--color-warning'),
            };
        };
        const light = withRootTheme('light', snapshot);
        assertEqual(light.activeBackground, hexToRgbString(light.accent));
        assertEqual(light.activeColor, hexToRgbString(light.accentContrast));
        assertEqual(light.armedColor, hexToRgbString(light.warning));
        assertNotEqual(light.armedBackground, light.activeBackground,
            'the armed confirmation state should stand apart from the active rating');
        assertEqual(light.pendingCursor, 'wait');
        assertEqual(light.pendingOpacity, '0.85');

        const dark = withRootTheme('dark', snapshot);
        assertEqual(dark.activeBackground, hexToRgbString(dark.accent));
        assertEqual(dark.activeColor, hexToRgbString(dark.accentContrast));
        assertEqual(dark.armedColor, hexToRgbString(dark.warning));
        assertNotEqual(light.activeBackground, dark.activeBackground,
            'the rating highlight should respond to the light/dark palette');
        assertNotEqual(light.armedColor, dark.armedColor,
            'the armed confirmation state should respond to the light/dark palette');
    } finally {
        fixture.replaceChildren();
    }
}

export function testImageNavigationAndModActionStylesExist() {
    const rules = collectRules(findMainStylesheet());
    assertTrue(findRule(rules, '.layout-toolbar', 'grid-column:1/-1') !== undefined, 'the toolbars should span above the layout columns');
    assertTrue(findRule(rules, '.layout-toolbar', 'grid-template-columns:subgrid') !== undefined, 'toolbar controls should align with the sidebar and content columns');
    assertTrue(findRule(rules, '.layout-toolbar .search-view', 'margin-bottom:0') !== undefined, 'toolbar search should align with adjacent controls');
    assertTrue(findRule(rules, '.image-nav', 'display:grid') !== undefined, 'previous/next controls should share a row in the sidebar');
    assertTrue(findRule(rules, '.image-nav', 'grid-template-columns:repeat(2,minmax(0') !== undefined,
        'previous/next controls should have equal widths');
    assertTrue(findRule(rules, '.image-nav', 'margin-bottom:var(--space-4)') !== undefined, 'navigation should be separated from the sidebar content below it');
    assertTrue(findRule(rules, '.image-nav .button', 'width:100%') !== undefined, 'previous/next controls should fill their equal columns');
    assertTrue(
        findRule(rules, '.image-view-image', 'max-height:calc(100vh-var(--site-header-height)-2*var(--space-4))') !== undefined,
        'the image should have a viewport-height fallback below the header and layout padding',
    );
    assertTrue(
        findRule(rules, '.image-view-image', 'max-height:calc(100dvh-var(--site-header-height)-2*var(--space-4))') !== undefined,
        'the image should use the dynamic viewport height remaining below the header and layout padding',
    );
    assertTrue(findRule(rules, '.image-view', 'justify-content:flex-start') !== undefined, 'the image should be aligned to the left');
    assertTrue(findRule(rules, '.image-layout > .image-content', 'grid-area:1/2') !== undefined,
        'the image content should start at the top without a toolbar row above it');
    assertTrue(findRule(rules, '.image-sidebar-column', 'display:flex') !== undefined,
        'tag search and the sidebar should share a top-aligned column');
    assertTrue(findRule(rules, '.image-sidebar-column', 'gap:var(--space-4)') !== undefined,
        'the sidebar should sit directly below the search');
    assertTrue(findRule(rules, '.image-toolbar .search-view', 'margin-bottom:0') !== undefined,
        'the search spacing should come from the sidebar column gap');
    assertTrue(findRule(rules, '.mod-actions', 'display:flex') !== undefined, 'the mod actions section should have a styled layout');
    assertTrue(findRule(rules, '.button--danger') !== undefined, 'the delete action should reuse the danger button style');
}

export function testProjectDisclosureHiddenAndSemanticFocusStyles(fixture) {
    const rules = collectRules(findMainStylesheet());
    assertTrue(findRule(rules, '.project-task-project-form[hidden]', 'display:none') !== undefined,
        'the project form hidden state must override its flex display rule');
    assertTrue(findRule(rules, '.button.project-task-add-icon', 'color:var(--color-success)') !== undefined,
        'the Projects plus should reuse the semantic success color');
    const hover = findRule(rules, '.button.project-task-project-add:hover', 'background:var(--color-surface-hover)');
    assertTrue(hover !== undefined && hover.selector.includes(':focus-visible'),
        'the Projects plus needs semantic hover and focus-visible styling');
    const focus = findRule(rules, '.button.project-task-project-add:focus-visible', 'outline:2px');
    assertTrue(focus !== undefined && focus.text.includes('var(--color-accent)'),
        'the Projects plus needs a visible semantic focus outline');
    assertTrue(findRule(rules, '.button.project-task-project-add:disabled', 'cursor:not-allowed') !== undefined,
        'the one-way open trigger needs a visible disabled style');

    const section = document.createElement('section');
    section.className = 'project-task-section project-task-projects';
    const header = document.createElement('div');
    header.className = 'project-task-section-header';
    const title = document.createElement('h3');
    title.className = 'project-task-section-title';
    title.textContent = 'Projects';
    const add = document.createElement('button');
    add.className = 'button button--link project-task-project-add project-task-add-icon';
    add.type = 'button';
    add.textContent = '+';
    header.append(title, add);
    const form = document.createElement('form');
    form.className = 'project-task-inline-form project-task-project-form';
    const input = document.createElement('input');
    input.className = 'field-input';
    const submit = document.createElement('button');
    submit.className = 'button project-task-project-submit';
    submit.textContent = 'Add project';
    const cancel = document.createElement('button');
    cancel.className = 'button button--link project-task-project-cancel project-task-remove-icon';
    cancel.type = 'button';
    cancel.textContent = '−';
    form.append(input, submit, cancel);
    section.append(header, form);
    fixture.append(section);
    form.hidden = true;
    add.style.transition = 'none';
    cancel.style.transition = 'none';

    try {
        assertEqual(getComputedStyle(form).display, 'none');
        for (const control of [input, submit, cancel]) {
            assertEqual(control.getClientRects().length, 0,
                'hidden project controls must not be visible or focusable');
        }
        form.hidden = false;
        const themeColors = [];
        for (const theme of ['light', 'dark']) {
            withRootTheme(theme, () => {
                add.focus();
                assertTrue(add.matches(':focus-visible'));
                const addStyle = getComputedStyle(add);
                assertEqual(addStyle.color, hexToRgbString(readVariable('--color-success')));
                assertEqual(addStyle.outlineStyle, 'solid');
                assertEqual(addStyle.outlineColor, hexToRgbString(readVariable('--color-accent')));
                cancel.focus();
                assertTrue(cancel.matches(':focus-visible'));
                const cancelStyle = getComputedStyle(cancel);
                assertEqual(cancelStyle.color, hexToRgbString(readVariable('--color-danger')));
                assertEqual(cancelStyle.outlineColor, hexToRgbString(readVariable('--color-accent')));
                themeColors.push({success: addStyle.color, danger: cancelStyle.color});
            });
        }
        assertNotEqual(themeColors[0].success, themeColors[1].success,
            'the green plus should respond to the light/dark semantic palette');
        assertNotEqual(themeColors[0].danger, themeColors[1].danger,
            'the local cancel minus should respond to the light/dark semantic palette');
        add.disabled = true;
        assertEqual(getComputedStyle(add).cursor, 'not-allowed');
        assertEqual(getComputedStyle(add).opacity, '0.55');
    } finally {
        add.blur();
        cancel.blur();
        fixture.replaceChildren();
    }
}

export function testProjectDisclosureWrapsWithoutNarrowOverflow(fixture) {
    const panel = document.createElement('aside');
    panel.className = 'project-task-panel';
    panel.style.position = 'static';
    panel.style.maxHeight = 'none';
    const section = document.createElement('section');
    section.className = 'project-task-section project-task-projects';
    const form = document.createElement('form');
    form.className = 'project-task-inline-form project-task-project-form';
    const suggest = document.createElement('div');
    suggest.className = 'auto-suggest project-task-project-suggest';
    const input = document.createElement('input');
    input.className = 'field-input';
    input.value = 'A very long project query that must remain flexible';
    const listbox = document.createElement('ul');
    listbox.className = 'search-suggestions auto-suggest__listbox';
    const option = document.createElement('li');
    option.className = 'search-suggestion';
    option.textContent = 'AnExtremelyLongUnbrokenProjectSuggestionNameThatMustWrap';
    listbox.append(option);
    suggest.append(input, listbox);
    const submit = document.createElement('button');
    submit.className = 'button project-task-project-submit';
    submit.textContent = 'Add project';
    const cancel = document.createElement('button');
    cancel.className = 'button button--link project-task-project-cancel project-task-remove-icon';
    cancel.textContent = '−';
    form.append(suggest, submit, cancel);
    section.append(form);
    panel.append(section);
    fixture.append(panel);

    try {
        for (const width of [240, 170]) {
            panel.style.width = `${width}px`;
            form.style.width = `${width}px`;
            const formStyle = getComputedStyle(form);
            assertEqual(formStyle.flexWrap, 'wrap');
            assertEqual(formStyle.minWidth, '0px');
            assertEqual(getComputedStyle(panel).minWidth, '430px',
                'the disclosure fixture must not override the global task-view minimum');
            assertTrue(panel.getBoundingClientRect().width >= 430,
                'the panel must remain 430px even when its assigned width is smaller');
            const formRect = form.getBoundingClientRect();
            assertTrue(Math.abs(formRect.width - width) <= 1,
                `${width}px: the form itself must exercise the narrow wrapping case`);
            const suggestRect = suggest.getBoundingClientRect();
            const submitRect = submit.getBoundingClientRect();
            assertTrue(submitRect.top >= suggestRect.bottom - 1,
                `${width}px form: the submit control should wrap below the flexible combobox`);
            for (const control of [suggest, submit, cancel]) {
                const rect = control.getBoundingClientRect();
                assertTrue(rect.left >= formRect.left - 1 && rect.right <= formRect.right + 1,
                    `${width}px: ${control.className} must stay inside the project form`);
            }
            const listboxRect = listbox.getBoundingClientRect();
            assertTrue(listboxRect.left >= suggestRect.left - 1 && listboxRect.right <= suggestRect.right + 1,
                `${width}px: the suggestion listbox should follow the flexible input width`);
            assertTrue(form.scrollWidth <= form.clientWidth + 1,
                `${width}px: the revealed form must not overflow horizontally`);
            assertTrue(panel.scrollWidth <= panel.clientWidth + 1,
                `${width}px: the revealed form must not overflow the panel`);
            assertTrue(document.documentElement.scrollWidth <= window.innerWidth + 1,
                `${width}px: the revealed form must not overflow the page`);
        }
    } finally {
        fixture.replaceChildren();
    }
}

export function testTaskActionsMenuStylesAndObsoleteDangerZoneRemoved() {
    const rules = collectRules(findMainStylesheet());
    const actions = findRule(rules, '.project-task-panel-actions', 'display:flex');
    assertTrue(actions !== undefined, 'Close and Task actions should share a header action row');
    assertTrue(actions.text.includes('justify-content:flex-end'), 'the header actions should be right-aligned');
    const menu = findRule(rules, '.project-task-actions-menu', 'position:absolute');
    assertTrue(menu !== undefined, 'the popup should be positioned below the header');
    assertTrue(menu.text.includes('right:0'), 'the popup should be right-aligned');
    assertTrue(menu.text.includes('max-width:100%'), 'the popup should not overflow a narrow header');
    assertTrue(menu.text.includes('background:var(--color-surface)'), 'the popup should use the semantic surface');
    assertTrue(menu.text.includes('border:1pxsolidvar(--color-border)'), 'the popup should use the semantic border');
    assertTrue(menu.text.includes('box-shadow:var(--shadow-strong)'), 'the popup should use the semantic shadow');
    assertTrue(findRule(rules, '.project-task-actions-menu[hidden]', 'display:none') !== undefined,
        'the hidden popup must not be displayed by its flex rule');
    const item = findRule(rules, '.project-task-actions-menu .project-task-delete', 'width:100%');
    assertTrue(item !== undefined, 'the Delete item should fill the popup width');
    assertTrue(item.text.includes('color:var(--color-danger)'), 'the Delete item should use the semantic danger color');
    assertTrue(findRule(rules, '.project-task-actions-menu .project-task-delete:hover',
        'background:var(--color-surface-alt)') !== undefined, 'the Delete item needs a semantic hover style');
    const focus = findRule(rules, '.project-task-actions-menu .project-task-delete:focus-visible', 'outline:2px');
    assertTrue(focus !== undefined && focus.text.includes('var(--color-accent)'),
        'the Delete item needs a visible semantic focus style');
    assertTrue(findRule(rules, '.project-task-panel-actions', 'flex-wrap:wrap') !== undefined,
        'the header actions should wrap at narrow widths');
    assertTrue(findRule(rules, '.project-task-actions-menu', 'left:auto') !== undefined,
        'the narrow popup should remain right-aligned');
    assertTrue(findRule(rules, '.project-task-danger-zone') === undefined,
        'the obsolete bottom danger-zone rule should be removed');
    assertTrue(findRule(rules, '.project-task-comment-actions') !== undefined,
        'comment action styles should remain intact');
    assertTrue(findRule(rules, '.project-task-conflict') !== undefined,
        'conflict danger styles should remain intact');
    assertTrue(findRule(rules, '.project-task-remove-icon', 'color:var(--color-danger)') !== undefined,
        'other danger controls should retain their semantic color');
}

export function testTaskActionsMenuThemesAndNarrowGeometry(fixture) {
    const panel = document.createElement('aside');
    panel.className = 'project-task-panel';
    panel.style.position = 'relative';
    panel.style.width = '220px';
    panel.style.maxHeight = 'none';
    panel.style.overflow = 'visible';
    const header = document.createElement('div');
    header.className = 'project-task-panel-header';
    const title = document.createElement('h2');
    title.className = 'project-task-panel-title';
    title.textContent = 'Task ALP-101';
    const actions = document.createElement('div');
    actions.className = 'project-task-panel-actions';
    const close = document.createElement('button');
    close.className = 'button project-task-close';
    close.textContent = 'Close';
    const trigger = document.createElement('button');
    trigger.className = 'button project-task-actions-trigger';
    trigger.textContent = '☰';
    const menu = document.createElement('div');
    menu.className = 'project-task-actions-menu';
    const item = document.createElement('button');
    item.className = 'button button--danger project-task-delete';
    item.textContent = 'Delete task';
    menu.append(item);
    actions.append(close, trigger, menu);
    header.append(title, actions);
    panel.append(header);
    fixture.append(panel);
    menu.hidden = false;

    try {
        const light = withRootTheme('light', () => ({
            background: getComputedStyle(menu).backgroundColor,
            border: getComputedStyle(menu).borderTopColor,
            shadow: getComputedStyle(menu).boxShadow,
            danger: getComputedStyle(item).color,
            surface: readVariable('--color-surface'),
            borderVariable: readVariable('--color-border'),
            dangerVariable: readVariable('--color-danger'),
        }));
        assertEqual(light.background, hexToRgbString(light.surface));
        assertEqual(light.border, hexToRgbString(light.borderVariable));
        assertEqual(light.danger, hexToRgbString(light.dangerVariable));
        const dark = withRootTheme('dark', () => ({
            background: getComputedStyle(menu).backgroundColor,
            border: getComputedStyle(menu).borderTopColor,
            shadow: getComputedStyle(menu).boxShadow,
            danger: getComputedStyle(item).color,
            surface: readVariable('--color-surface'),
            borderVariable: readVariable('--color-border'),
            dangerVariable: readVariable('--color-danger'),
        }));
        assertEqual(dark.background, hexToRgbString(dark.surface));
        assertEqual(dark.border, hexToRgbString(dark.borderVariable));
        assertEqual(dark.danger, hexToRgbString(dark.dangerVariable));
        assertNotEqual(dark.background, light.background, 'the popup should respond to the dark surface');
        assertNotEqual(dark.shadow, light.shadow, 'the popup should respond to the dark shadow');
        assertNotEqual(dark.danger, light.danger, 'the Delete item should respond to the dark danger color');

        panel.style.width = '170px';
        const headerRect = header.getBoundingClientRect();
        const menuRect = menu.getBoundingClientRect();
        assertTrue(menuRect.width > 0, 'the narrow popup should remain visible');
        assertTrue(menuRect.left >= headerRect.left - 1 && menuRect.right <= headerRect.right + 1,
            `the popup should stay inside a narrow header: ${JSON.stringify({headerRect, menuRect})}`);
        assertTrue(menuRect.width <= headerRect.width + 1,
            'the popup should not create horizontal page overflow');
    } finally {
        fixture.replaceChildren();
    }
}

export function testGlobalSettingsStylesExist() {
    const rules = collectRules(findMainStylesheet());
    assertTrue(findRule(rules, '.global-settings-group', 'display:grid') !== undefined,
        'global settings groups should use a stacked layout');
    assertTrue(findRule(rules, '.global-setting-status--overridden', 'color:var(--color-warning)') !== undefined,
        'active setting overrides should be visually marked');
    assertTrue(findRule(rules, '.global-settings-actions', 'display:flex') !== undefined,
        'global settings actions should share a flex row');
    assertTrue(findRule(rules, '.global-settings-retry') === undefined,
        'the removed global settings retry button should not keep unused styles');
}

export function testSiteFooterStylesAreRemoved() {
    const rules = collectRules(findMainStylesheet());
    assertTrue(findRule(rules, '.site-footer') === undefined, 'the site footer should be removed');
    assertTrue(findRule(rules, '.bottom-nav') === undefined, 'the footer navigation should be removed');
}

export function testDarkThemeOverridesTheCompleteSemanticPalette() {
    const rules = collectRules(findMainStylesheet());
    const darkRule = rules.find((rule) => rule.selector === ':root[data-theme="dark"]');
    assertTrue(darkRule !== undefined, 'the dark palette should use the explicit root data-theme contract');

    for (const variable of [...SEMANTIC_COLOR_VARIABLES, ...COMPONENT_COLOR_VARIABLES]) {
        assertTrue(darkRule.text.includes(`${variable}:`), `${variable} should have a dark override`);
    }
    assertTrue(darkRule.text.includes('color-scheme:dark'), 'dark mode should set the native color scheme');
    assertTrue(darkRule.text.includes('--shadow:'), 'dark mode should override the regular shadow');
    assertTrue(darkRule.text.includes('--shadow-strong:'), 'dark mode should override the strong shadow');

    const defaultColors = withRootTheme(null, readSemanticColors);
    for (const [variable, expected] of Object.entries(LIGHT_COLOR_VALUES)) {
        assertEqual(defaultColors[variable], expected, `${variable} should keep its original light value`);
    }
    const lightColors = withRootTheme('light', readSemanticColors);
    assertDeepEqual(lightColors, defaultColors, 'explicit light mode should match the default palette');

    const defaultShadows = withRootTheme(null, () => [readVariable('--shadow'), readVariable('--shadow-strong')]);
    const lightShadows = withRootTheme('light', () => [readVariable('--shadow'), readVariable('--shadow-strong')]);
    assertDeepEqual(lightShadows, defaultShadows, 'explicit light mode should keep the default shadows');

    withRootTheme('dark', () => {
        assertEqual(getComputedStyle(document.documentElement).colorScheme, 'dark');
        const darkColors = readSemanticColors();
        for (const variable of SEMANTIC_COLOR_VARIABLES) {
            assertNotEqual(darkColors[variable], defaultColors[variable], `${variable} should change in dark mode`);
        }
        assertNotEqual(readVariable('--shadow'), defaultShadows[0], 'the regular shadow should change in dark mode');
        assertNotEqual(readVariable('--shadow-strong'), defaultShadows[1], 'the strong shadow should change in dark mode');
    });
}

export function testSoftenedDarkPaletteValuesAndUnchangedLightValues() {
    const readPalette = () => Object.fromEntries(
        Object.keys(LIGHT_PALETTE_VALUES).map((name) => [name, readVariable(name)]),
    );
    const defaultColors = withRootTheme(null, readPalette);
    for (const [variable, expected] of Object.entries(LIGHT_PALETTE_VALUES)) {
        assertEqual(defaultColors[variable], expected, `${variable} should keep its original light value`);
    }
    const lightColors = withRootTheme('light', readPalette);
    assertDeepEqual(lightColors, defaultColors, 'explicit light mode should preserve the complete original hex palette');

    withRootTheme('dark', () => {
        const darkColors = readPalette();
        for (const [variable, expected] of Object.entries(DARK_PALETTE_VALUES)) {
            assertEqual(darkColors[variable], expected, `${variable} should use the softened dark value`);
        }
    });
}

export function testThemeComponentsUseSemanticColorsAndPreserveLight(fixture) {
    const form = document.createElement('form');
    form.className = 'form';
    const input = document.createElement('input');
    input.className = 'field-input';
    form.append(input);

    const primary = document.createElement('button');
    primary.className = 'button button--primary';
    const danger = document.createElement('button');
    danger.className = 'button button--danger';
    const submenu = document.createElement('ul');
    submenu.className = 'submenu';
    const boardCard = document.createElement('article');
    boardCard.className = 'project-board-card';
    const taskPanel = document.createElement('aside');
    taskPanel.className = 'project-task-panel';
    const adminSection = document.createElement('section');
    adminSection.className = 'project-edit-section';
    const tile = document.createElement('div');
    tile.className = 'tile-unapproved';
    const review = document.createElement('div');
    review.className = 'review-image-panel';
    const backdrop = document.createElement('div');
    backdrop.className = 'modal-backdrop';
    const modal = document.createElement('section');
    modal.className = 'modal-panel';
    backdrop.append(modal);

    const elements = {form, input, primary, danger, submenu, boardCard, taskPanel, adminSection, tile, review, backdrop, modal};
    for (const element of Object.values(elements)) {
        element.style.transition = 'none';
    }
    fixture.append(form, primary, danger, submenu, boardCard, taskPanel, adminSection, tile, review, backdrop);

    function snapshot() {
        return Object.fromEntries(Object.entries(elements).map(([name, element]) => {
            const style = getComputedStyle(element);
            return [name, {
                background: style.backgroundColor,
                color: style.color,
                border: style.borderTopColor,
                shadow: style.boxShadow,
            }];
        }));
    }

    try {
        const defaultSnapshot = withRootTheme(null, snapshot);
        const lightSnapshot = withRootTheme('light', snapshot);
        assertDeepEqual(lightSnapshot, defaultSnapshot, 'explicit light mode should preserve all representative component styles');
        assertEqual(defaultSnapshot.tile.border, hexToRgbString('#e68a00'), 'the original light unapproved border should be preserved');
        assertEqual(defaultSnapshot.review.background, hexToRgbString('#20201d'), 'the original light review backdrop should be preserved');
        assertDeepEqual(
            parseColor(defaultSnapshot.backdrop.background),
            parseColor('rgba(0, 0, 0, 0.55)'),
            'the original light modal overlay should be preserved',
        );

        withRootTheme('dark', () => {
            const darkSnapshot = snapshot();
            for (const name of Object.keys(elements)) {
                assertNotEqual(
                    JSON.stringify(darkSnapshot[name]),
                    JSON.stringify(defaultSnapshot[name]),
                    `${name} should respond to the dark palette`,
                );
            }

            function expectColor(element, property, variable) {
                assertEqual(
                    getComputedStyle(element)[property],
                    hexToRgbString(readVariable(variable)),
                    `${element.className} should use ${variable} for ${property}`,
                );
            }

            expectColor(form, 'backgroundColor', '--color-surface');
            expectColor(input, 'backgroundColor', '--color-bg');
            expectColor(input, 'color', '--color-text');
            expectColor(input, 'borderTopColor', '--color-border');
            expectColor(primary, 'backgroundColor', '--color-accent');
            expectColor(primary, 'color', '--color-accent-contrast');
            expectColor(danger, 'backgroundColor', '--color-danger');
            expectColor(danger, 'color', '--color-accent-contrast');
            expectColor(submenu, 'backgroundColor', '--color-surface');
            expectColor(submenu, 'borderTopColor', '--color-border');
            expectColor(boardCard, 'backgroundColor', '--color-bg');
            expectColor(taskPanel, 'backgroundColor', '--color-surface');
            expectColor(adminSection, 'backgroundColor', '--color-surface');
            expectColor(tile, 'borderTopColor', '--color-warning-indicator');
            expectColor(review, 'backgroundColor', '--color-image-backdrop');
            expectColor(modal, 'backgroundColor', '--color-surface');
        });
    } finally {
        fixture.replaceChildren();
    }
}

export function testThemeNoticesAndConflictBannerKeepContrast(fixture) {
    const definitions = [
        ['pending', 'image-pending-warning', 'color-mix(in srgb, var(--color-danger) 10%, white)'],
        ['info', 'form-message--info', 'color-mix(in srgb, var(--color-accent) 10%, white)'],
        ['error', 'form-message--error', 'color-mix(in srgb, var(--color-danger) 10%, white)'],
        ['formSuccess', 'form-message--success', 'color-mix(in srgb, var(--color-success) 10%, white)'],
        ['noticeSuccess', 'notice notice--success', 'color-mix(in srgb, var(--color-success) 12%, white)'],
        ['noticeWarning', 'notice notice--warning', 'color-mix(in srgb, var(--color-warning) 12%, white)'],
        ['conflict', 'project-task-conflict', 'color-mix(in srgb, var(--color-warning) 8%, white)'],
    ];
    const elements = definitions.map(([name, className, originalBackground]) => {
        const element = document.createElement('div');
        element.className = className;
        element.textContent = name;
        fixture.append(element);
        return {name, element, originalBackground};
    });

    function snapshot() {
        return Object.fromEntries(elements.map(({name, element}) => {
            const style = getComputedStyle(element);
            return [name, {color: style.color, background: style.backgroundColor}];
        }));
    }

    function checkContrast(theme) {
        for (const {name, element} of elements) {
            const style = getComputedStyle(element);
            assertContrast(style.color, style.backgroundColor, 4.5, `${theme} ${name} text`);
        }
    }

    function checkOriginalLightBackgrounds() {
        for (const {name, element, originalBackground} of elements) {
            const reference = document.createElement('div');
            reference.style.background = originalBackground;
            fixture.append(reference);
            assertEqual(
                getComputedStyle(element).backgroundColor,
                getComputedStyle(reference).backgroundColor,
                `${name} should preserve its original light background`,
            );
            reference.remove();
        }
    }

    try {
        const rules = collectRules(findMainStylesheet());
        for (const selector of [
            '.image-pending-warning',
            '.tag-remove-button:hover',
            '.form-message--info',
            '.notice--success',
            '.notice--warning',
            '.form-message--error',
            '.form-message--success',
            '.project-task-conflict',
        ]) {
            const rule = findRule(rules, selector, 'background:color-mix');
            assertTrue(rule !== undefined, `${selector} should retain its semantic color mix`);
            assertTrue(rule.text.includes('var(--color-surface)'), `${selector} should mix with the semantic surface`);
            assertTrue(!rule.text.includes(',white)'), `${selector} should not mix with hard-coded white`);
        }
        assertTrue(
            findRule(rules, '.button--danger:hover', 'background:var(--color-danger-hover)') !== undefined,
            'the danger hover should use its semantic color',
        );

        const defaultSnapshot = withRootTheme(null, () => {
            checkOriginalLightBackgrounds();
            checkContrast('default');
            return snapshot();
        });
        const lightSnapshot = withRootTheme('light', () => {
            checkOriginalLightBackgrounds();
            checkContrast('light');
            return snapshot();
        });
        assertDeepEqual(lightSnapshot, defaultSnapshot, 'explicit light mode should preserve notice and conflict colors');

        withRootTheme('dark', () => {
            checkContrast('dark');
            const darkSnapshot = snapshot();
            for (const {name} of elements) {
                assertNotEqual(darkSnapshot[name].background, defaultSnapshot[name].background,
                    `${name} should have a dark surface mix`);
            }
        });
    } finally {
        fixture.replaceChildren();
    }
}

export function testDependencyStateBadgeUsesSemanticThemeColorsAndContrast(fixture) {
    const badge = document.createElement('span');
    badge.className = 'project-task-dependency-state';
    badge.textContent = 'WIP';
    const expectedForeground = document.createElement('span');
    expectedForeground.style.color = 'color-mix(in srgb, var(--color-muted) 96%, var(--color-text))';
    const table = document.createElement('table');
    table.className = 'project-task-dependencies-table';
    const body = document.createElement('tbody');
    const row = document.createElement('tr');
    const cell = document.createElement('td');
    cell.className = 'project-task-dependency-state-cell';
    cell.append(badge);
    row.append(cell);
    body.append(row);
    table.append(body);
    fixture.append(table, expectedForeground);

    try {
        const rules = collectRules(findMainStylesheet());
        const rule = findRule(
            rules,
            '.project-task-dependency-state',
            'background:var(--color-surface-alt)',
        );
        assertTrue(rule !== undefined, 'the dependency state badge needs a semantic surface-alt background');
        for (const declaration of [
            'var(--color-muted)',
            'var(--color-text)',
            'var(--color-border)',
            'border-radius:var(--radius)',
            'width:max-content',
            'max-width:100%',
        ]) {
            assertTrue(rule.text.includes(declaration), `the dependency state badge should retain ${declaration}`);
        }
        const wrapRule = findRule(
            rules,
            '.project-task-dependency-state',
            'white-space:normal',
        );
        assertTrue(wrapRule !== undefined, 'the state badge needs an explicit capped wrapping rule');
        for (const declaration of ['overflow-wrap:anywhere', 'word-break:normal']) {
            assertTrue(wrapRule.text.includes(declaration), `the state wrapping rule needs ${declaration}`);
        }
        for (const kindColor of ['--color-danger', '--color-success', '--color-warning', '--color-accent']) {
            assertTrue(!rule.text.includes(kindColor),
                `the neutral dependency state badge must not depend on ${kindColor}`);
        }

        for (const theme of [null, 'light', 'dark']) {
            withRootTheme(theme, () => {
                const label = theme ?? 'default';
                const style = getComputedStyle(badge);
                assertEqual(style.color, getComputedStyle(expectedForeground).color,
                    `${label}: the badge should use contrast-safe semantic muted text`);
                assertEqual(style.backgroundColor, hexToRgbString(readVariable('--color-surface-alt')),
                    `${label}: the badge should use the semantic alternate surface`);
                assertEqual(style.borderTopColor, hexToRgbString(readVariable('--color-border')),
                    `${label}: the badge should use the semantic border color`);
                assertContrast(style.color, style.backgroundColor, 4.5, `${label} dependency state badge`);
                assertEqual(style.display, 'inline-block',
                    `${label}: the badge should stay compact inside its dedicated state cell`);
                assertEqual(style.whiteSpace, 'normal', `${label}: state names must wrap inside the cap`);
                assertEqual(style.overflowWrap, 'anywhere',
                    `${label}: unbroken state tokens need a wrapping fallback`);
                assertEqual(style.wordBreak, 'normal', `${label}: state word-break must be normal`);
                assertEqual(style.maxWidth, '100%', `${label}: the badge must fit its capped cell`);
            });
        }
    } finally {
        fixture.replaceChildren();
    }
}

export function testDependencyTooltipUsesSemanticThemeStyles(fixture) {
    const cell = document.createElement('td');
    cell.className = 'project-task-dependency-relation';
    const anchor = document.createElement('span');
    anchor.className = 'project-task-dependency-relation-anchor';
    const icon = document.createElement('span');
    icon.className = 'project-task-dependency-relation-icon';
    icon.tabIndex = 0;
    icon.textContent = '⛔';
    const tooltip = document.createElement('span');
    tooltip.className = 'project-task-tooltip';
    tooltip.setAttribute('role', 'tooltip');
    tooltip.textContent = 'Blocked';
    anchor.append(icon, tooltip);
    cell.append(anchor);
    const row = document.createElement('tr');
    row.className = 'project-task-dependency';
    row.append(cell);
    const body = document.createElement('tbody');
    body.append(row);
    const table = document.createElement('table');
    table.className = 'project-task-dependencies-table';
    table.append(body);
    fixture.append(table);

    try {
        const rules = collectRules(findMainStylesheet());
        const tooltipRule = findRule(rules, '.project-task-tooltip', 'background:var(--color-surface)');
        assertTrue(tooltipRule !== undefined, 'the dependency tooltip needs a semantic surface background');
        for (const declaration of [
            'position:absolute',
            'border:1pxsolidvar(--color-border)',
            'color:var(--color-text)',
            'border-radius:var(--radius)',
            'box-shadow:var(--shadow)',
            'font-size:0.75rem',
            'white-space:nowrap',
            'pointer-events:none',
            'display:none',
        ]) {
            assertTrue(tooltipRule.text.includes(declaration),
                `the dependency tooltip should retain ${declaration}`);
        }
        const revealRule = rules.find((rule) => (
            rule.selector.includes('.project-task-dependency-relation-icon:hover')
            && rule.selector.includes('.project-task-dependency-relation-icon:focus')
            && rule.selector.includes('.project-task-tooltip')
            && rule.text.includes('display:block')
        ));
        assertTrue(revealRule !== undefined,
            'hovering or focusing the relation icon should reveal its tooltip');
        const focusRule = findRule(
            rules,
            '.project-task-dependency-relation-icon:focus-visible',
            'outline:2pxsolidvar(--color-accent)',
        );
        assertTrue(focusRule !== undefined, 'the focusable relation icon needs a semantic focus outline');

        for (const theme of [null, 'light', 'dark']) {
            withRootTheme(theme, () => {
                const label = theme ?? 'default';
                const hiddenStyle = getComputedStyle(tooltip);
                assertEqual(hiddenStyle.display, 'none', `${label}: the tooltip should start hidden`);
                icon.focus();
                const style = getComputedStyle(tooltip);
                assertEqual(style.display, 'block', `${label}: focus should reveal the tooltip`);
                assertEqual(style.color, hexToRgbString(readVariable('--color-text')),
                    `${label}: the tooltip should use the semantic text color`);
                assertEqual(style.backgroundColor, hexToRgbString(readVariable('--color-surface')),
                    `${label}: the tooltip should use the semantic surface color`);
                assertEqual(style.borderTopColor, hexToRgbString(readVariable('--color-border')),
                    `${label}: the tooltip should use the semantic border color`);
                assertContrast(style.color, style.backgroundColor, 4.5, `${label} dependency tooltip`);
                assertEqual(style.pointerEvents, 'none', `${label}: the tooltip must stay unobtrusive`);
                icon.blur();
            });
        }
    } finally {
        icon.blur();
        fixture.replaceChildren();
    }
}

export function testDependencyNoBreakRulesAreScopedAndScrollFree() {
    const rules = collectRules(findMainStylesheet());
    for (const selector of [
        '.project-task-dependencies-table td:nth-child(1)',
        '.project-task-dependencies-table td:nth-child(2)',
        '.project-task-dependencies-table td:nth-child(5)',
        '.project-task-dependencies-table .project-task-dependency-link',
    ]) {
        const rule = findRule(rules, selector, 'white-space:nowrap');
        assertTrue(rule !== undefined, `${selector} needs an explicit no-break rule`);
        for (const declaration of ['overflow-wrap:normal', 'word-break:normal']) {
            assertTrue(rule.text.includes(declaration), `${selector} must retain ${declaration}`);
        }
    }

    const titleRule = findRule(rules, '.project-task-dependencies-table td:nth-child(3)', 'width:100%');
    assertTrue(titleRule !== undefined, 'the title must retain width:100%');
    for (const declaration of ['min-width:0', 'white-space:normal', 'overflow-wrap:anywhere', 'word-break:normal']) {
        assertTrue(titleRule.text.includes(declaration), `the title wrapping rule needs ${declaration}`);
    }

    const stateSizing = findRule(rules, '.project-task-dependencies-table td:nth-child(4)', 'max-width:5.8125rem');
    assertTrue(stateSizing !== undefined, 'wide state cells must use the measured 93px cap');
    for (const declaration of ['min-width:0', 'white-space:normal', 'overflow-wrap:anywhere', 'word-break:normal']) {
        assertTrue(stateSizing.text.includes(declaration), `the capped state cell needs ${declaration}`);
    }
    const compactStateSizing = findRule(
        rules,
        '.project-task-dependencies-table td:nth-child(4)',
        'max-width:4.5625rem',
    );
    assertTrue(compactStateSizing !== undefined, 'compact state cells must use the measured 73px cap');
    assertTrue(compactStateSizing.condition.includes('48rem'),
        'the compact state cap must cover the complete medium-width container range');
    assertTrue(compactStateSizing.text.includes('padding-right:0')
        && compactStateSizing.text.includes('padding-left:0'),
    'compact state-cell inline padding must be removed');
    const globalForm = rules.find((rule) => (
        rule.selector.includes('.project-task-dependency-form')
        && rule.condition === ''
        && rule.text.includes('max-width:100%')
    ));
    const globalSuggest = rules.find((rule) => (
        rule.selector.includes('.project-task-dependency-form .auto-suggest')
        && rule.condition === ''
        && rule.text.includes('max-width:100%')
    ));
    assertTrue(globalForm !== undefined && globalSuggest !== undefined,
        'the draft form and autocomplete must also have global inline containment');
    assertTrue(!rules.some((rule) => rule.selector.includes('.project-task-dependency-submit')),
        'the removed Add dependency button must not retain CSS rules');
    assertTrue(!rules.some((rule) => rule.condition.includes('26rem')
        && rule.selector.includes('.project-task-dependency')),
    'the superseded 26rem dependency boundary must not leave a compact-rule gap');
    const collapsedTable = findRule(rules, '.project-task-dependencies-table', 'border-collapse:collapse');
    assertTrue(collapsedTable !== undefined,
        'collapsed Dependencies borders must keep scrollWidth equal to clientWidth');
    assertTrue(
        findRule(rules, '.project-task-dependencies-table .project-task-dependency-link', 'overflow-wrap:anywhere')
            === undefined,
        'the superseded Dependencies Project ID wrapping rule must be removed',
    );

    const panelRule = findRule(rules, '.project-task-panel', 'overflow-y:auto');
    assertTrue(panelRule !== undefined, 'the panel must preserve vertical scrolling');
    assertTrue(
        !panelRule.text.includes('overflow-x:hidden')
            && !panelRule.text.includes('overflow-x:clip')
            && !panelRule.text.includes('overflow:hidden auto')
            && !panelRule.text.includes('overflow:hiddenauto'),
        'the panel must not clip horizontal content',
    );
    const minimumPanel = findRule(rules, '.project-task-panel', 'min-width:430px');
    assertTrue(minimumPanel !== undefined && minimumPanel.condition === '',
        'the 430px task-view minimum must apply globally, not inside a narrow media exception');
    assertTrue(
        !rules.some((rule) => rule.condition.includes('429')
            && rule.selector.includes('.project-task-panel') && rule.text.includes('min-width:430px')),
        'the superseded 429px-only panel minimum must be removed',
    );
    assertTrue(
        findRule(rules, '.project-task-dependency-section', 'overflow-x:auto') === undefined
            && findRule(rules, '.project-task-dependency-section', 'overflow-x:scroll') === undefined,
        'the Dependencies section must not become a horizontal scroll container',
    );

    const compactLink = findRule(
        rules,
        '.project-task-dependencies-table .project-task-dependency-link',
        'font-size:0.75rem',
    );
    assertTrue(compactLink !== undefined, 'the narrow Dependencies ID must prefer 0.75rem');
    const reducedLink = findRule(rules, '.project-task-dependency-link', 'font-size:0.65rem');
    const reducedDraftLink = findRule(rules, '.project-task-dependency-draft-project', 'font-size:0.65rem');
    assertTrue(reducedLink === undefined && reducedDraftLink === undefined,
        'the global 430px panel keeps existing and draft IDs at the preferred 0.75rem compact size');
    const smallestTitle = findRule(rules, '.project-task-dependencies-table td:nth-child(3)', 'min-width:2.5rem');
    assertTrue(smallestTitle !== undefined, 'the smallest grid panels must retain a 40px title floor');
    const smallestSection = findRule(
        rules,
        '.project-task-dependency-section',
        'margin-inline:calc(-1*var(--space-4))',
    );
    assertTrue(smallestSection !== undefined, 'the smallest grid panels may use the panel inline padding');
    assertTrue(smallestSection.condition.includes('30rem'),
        'the zero-padding section rule must cover the 451px compact boundary');
    const compactRelation = findRule(
        rules,
        '.project-task-dependencies-table .field-input.project-task-dependency-relation-select',
        'font-size:0.65rem',
    );
    assertTrue(compactRelation !== undefined, 'the relation select may use the readable 0.65rem floor');
    assertTrue(compactRelation.condition.includes('30rem'),
        'the tighter relation rule must use the same 30rem boundary as the compact table');
    assertTrue(compactRelation.text.includes('padding:0.15rem'),
        'relation-select compaction must be limited to a slight padding reduction');
    const actionSizing = findRule(rules, '.project-task-dependencies-table td:nth-child(5)', 'min-width:2.75rem');
    assertTrue(actionSizing !== undefined, 'action cells must remain at least 2.75rem at every width');
    const draftAction = findRule(
        rules,
        '.project-task-dependencies-table .project-task-dependency-draft .project-task-dependency-actions',
        'min-width:2.75rem',
    );
    assertTrue(draftAction !== undefined, 'an empty draft action cell must retain its 2.75rem column');
    const cancelRule = findRule(rules, '.project-task-dependency-cancel', 'white-space:nowrap');
    assertTrue(cancelRule !== undefined, 'title-cell draft cancel needs an explicit no-break rule');
    for (const declaration of ['overflow-wrap:normal', 'word-break:normal']) {
        assertTrue(cancelRule.text.includes(declaration), `draft cancel must retain ${declaration}`);
    }
    assertTrue(
        findRule(rules, '.project-task-project-id', 'white-space:nowrap') === undefined,
        'the separate Projects Project ID must not inherit the Dependencies no-break rule',
    );
}

export function testThemeTextAndFocusContrast(fixture) {
    const form = document.createElement('form');
    form.className = 'form';
    const input = document.createElement('input');
    input.className = 'field-input';
    form.append(input);

    const sidebar = document.createElement('aside');
    sidebar.className = 'sidebar';
    const muted = document.createElement('p');
    muted.className = 'projects-sidebar-title';
    muted.textContent = 'Muted text';
    sidebar.append(muted);

    const link = document.createElement('a');
    link.href = '#theme-contrast';
    link.textContent = 'Accent link';
    const primary = document.createElement('button');
    primary.className = 'button button--primary';
    primary.textContent = 'Primary';
    const danger = document.createElement('button');
    danger.className = 'button button--danger';
    danger.textContent = 'Danger';
    primary.style.transition = 'none';
    danger.style.transition = 'none';
    const primaryHover = document.createElement('div');
    primaryHover.style.background = 'var(--color-accent-strong)';
    primaryHover.style.color = 'var(--color-accent-contrast)';
    const dangerHover = document.createElement('div');
    dangerHover.style.background = 'var(--color-danger-hover)';
    dangerHover.style.color = 'var(--color-accent-contrast)';
    const originalDangerHover = document.createElement('div');
    originalDangerHover.style.background = 'color-mix(in srgb, var(--color-danger) 80%, black)';

    const searchReset = document.createElement('button');
    searchReset.className = 'button search-box-reset';
    searchReset.textContent = 'Reset';
    const modalCancel = document.createElement('button');
    modalCancel.className = 'button modal-cancel';
    modalCancel.textContent = 'Cancel';
    searchReset.style.transition = 'none';
    modalCancel.style.transition = 'none';

    // Hover and focus share a rule. These probes apply its semantic background;
    // native focus-visible styling is exercised separately below.
    const searchResetHover = document.createElement('div');
    searchResetHover.className = 'search-box-reset';
    searchResetHover.style.background = 'var(--color-surface-hover)';
    const modalCancelHover = document.createElement('div');
    modalCancelHover.className = 'modal-cancel';
    modalCancelHover.style.background = 'var(--color-surface-hover)';

    const reviewedControls = [
        ['search reset', searchReset, searchResetHover],
        ['modal cancel', modalCancel, modalCancelHover],
    ];

    fixture.append(form, sidebar, link, primary, danger, primaryHover, dangerHover, originalDangerHover,
        searchReset, modalCancel, searchResetHover, modalCancelHover);

    function assertReviewedControlContrast(theme, state, element) {
        const label = theme ?? 'default';
        const style = getComputedStyle(element);
        assertContrast(style.color, style.backgroundColor, 4.5, `${label} ${state} text`);
        assertEqual(style.color, hexToRgbString(readVariable('--color-text')),
            `${label} ${state} should use the semantic text color`);
        assertEqual(style.backgroundColor, hexToRgbString(readVariable('--color-surface-hover')),
            `${label} ${state} should use the semantic hover surface`);
        if (theme !== 'dark') {
            assertEqual(style.backgroundColor, hexToRgbString('#d8d2c4'),
                `${label} ${state} should preserve the original light background`);
        }
    }

    try {
        const rules = collectRules(findMainStylesheet());
        for (const selector of ['.search-box-reset:hover', '.modal-cancel:hover']) {
            const rule = findRule(rules, selector, 'background:var(--color-surface-hover)');
            assertTrue(rule !== undefined, `${selector} should use the semantic hover surface`);
            assertTrue(rule.selector.includes(':focus-visible'),
                `${selector} should share its background with the focus-visible state`);
        }

        for (const theme of [null, 'light', 'dark']) {
            withRootTheme(theme, () => {
                const label = theme ?? 'default';
                const bodyStyle = getComputedStyle(document.body);
                assertContrast(bodyStyle.color, bodyStyle.backgroundColor, 4.5, `${label} body text`);

                const inputStyle = getComputedStyle(input);
                assertContrast(inputStyle.color, inputStyle.backgroundColor, 4.5, `${label} input text`);
                assertContrast(getComputedStyle(muted).color, getComputedStyle(sidebar).backgroundColor,
                    4.5, `${label} muted text`);
                assertContrast(getComputedStyle(link).color, bodyStyle.backgroundColor, 4.5, `${label} link text`);

                for (const [name, element] of [['primary', primary], ['danger', danger],
                    ['primary hover', primaryHover], ['danger hover', dangerHover]]) {
                    const style = getComputedStyle(element);
                    assertContrast(style.color, style.backgroundColor, 4.5, `${label} ${name} button text`);
                }
                assertColorEqual(getComputedStyle(dangerHover).backgroundColor,
                    getComputedStyle(originalDangerHover).backgroundColor,
                    `${label} danger hover should retain its intended color mix`);

                for (const [name, , hoverProbe] of reviewedControls) {
                    assertReviewedControlContrast(theme, `${name} hover`, hoverProbe);
                }

                input.focus();
                const focusedStyle = getComputedStyle(input);
                assertEqual(focusedStyle.outlineStyle, 'solid', `${label} input should have a focus indicator`);
                assertEqual(focusedStyle.outlineColor, hexToRgbString(readVariable('--color-accent')),
                    `${label} focus should use the accent color`);
                assertContrast(focusedStyle.outlineColor, getComputedStyle(form).backgroundColor,
                    3, `${label} focus against the surrounding surface`);
                assertContrast(focusedStyle.outlineColor, inputStyle.backgroundColor,
                    3, `${label} focus against the input surface`);

                for (const [name, control] of reviewedControls) {
                    control.focus();
                    assertTrue(control.matches(':focus-visible'),
                        `${label} ${name} should receive focus-visible styling`);
                    assertReviewedControlContrast(theme, `${name} focus`, control);
                }
            });
        }
    } finally {
        for (const control of [input, searchReset, modalCancel]) {
            control.blur();
        }
        fixture.replaceChildren();
    }
}

function parseColor(value) {
    const rgbMatch = value.match(/^rgba?\((.*)\)$/);
    if (rgbMatch !== null) {
        const parts = rgbMatch[1].replace('/', ' ').split(/[\s,]+/).filter(Boolean);
        const channels = parts.slice(0, 3).map((part) => part.endsWith('%')
            ? parseFloat(part) * 255 / 100
            : parseFloat(part));
        const alpha = parts.length > 3
            ? (parts[3].endsWith('%') ? parseFloat(parts[3]) / 100 : parseFloat(parts[3]))
            : 1;
        return {channels, alpha};
    }

    const srgbMatch = value.match(/^color\(srgb\s+(.*)\)$/);
    if (srgbMatch !== null) {
        const parts = srgbMatch[1].replace('/', ' ').split(/[\s,]+/).filter(Boolean);
        const channels = parts.slice(0, 3).map((part) => parseFloat(part) * 255);
        const alpha = parts.length > 3 ? parseFloat(parts[3]) : 1;
        return {channels, alpha};
    }

    throw new Error(`Unsupported computed color: ${value}`);
}

function relativeLuminance(color) {
    const [red, green, blue] = color.channels.map((channel) => {
        const value = channel / 255;
        return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
}

function assertColorEqual(actual, expected, message) {
    const actualColor = parseColor(actual);
    const expectedColor = parseColor(expected);
    assertTrue(
        actualColor.alpha === expectedColor.alpha && actualColor.channels.every((channel, index) =>
            Math.abs(channel - expectedColor.channels[index]) < 0.02),
        `${message} (expected ${expected}, got ${actual})`,
    );
}

function assertContrast(foreground, background, minimum, message) {
    const foregroundColor = parseColor(foreground);
    const backgroundColor = parseColor(background);
    assertTrue(backgroundColor.alpha === 1, `${message} should have an opaque background`);
    const composited = {
        channels: foregroundColor.channels.map((channel, index) => channel * foregroundColor.alpha
            + backgroundColor.channels[index] * (1 - foregroundColor.alpha)),
        alpha: 1,
    };
    const lighter = Math.max(relativeLuminance(composited), relativeLuminance(backgroundColor));
    const darker = Math.min(relativeLuminance(composited), relativeLuminance(backgroundColor));
    const ratio = (lighter + 0.05) / (darker + 0.05);
    assertTrue(ratio >= minimum,
        `${message} should have at least ${minimum}:1 contrast (got ${ratio.toFixed(2)}:1)`);
}

function assertNotEqualString(actual, expected, message) {
    if (actual === expected) {
        throw new Error(`${message} (got ${expected})`);
    }
}

export function testErrorColorVariableAndFieldErrorUsage() {
    const rootStyle = getComputedStyle(document.documentElement);
    const danger = rootStyle.getPropertyValue('--color-danger').trim();
    assertMatches(danger, /^#[0-9a-fA-F]{6}$/, '--color-danger should be defined as a hex color');

    const fixture = document.getElementById('test-fixture');
    const fieldError = document.createElement('p');
    fieldError.className = 'field-error';
    fixture.append(fieldError);
    try {
        const rgb = hexToRgbString(danger);
        assertEqual(getComputedStyle(fieldError).color, rgb, '.field-error should use the danger color');
    } finally {
        fieldError.remove();
    }
}

function hexToRgbString(hex) {
    const value = hex.replace('#', '');
    const r = parseInt(value.slice(0, 2), 16);
    const g = parseInt(value.slice(2, 4), 16);
    const b = parseInt(value.slice(4, 6), 16);
    return `rgb(${r}, ${g}, ${b})`;
}

export function testShellUsesFlexColumn() {
    const bodyStyle = getComputedStyle(document.body);
    assertEqual(bodyStyle.display, 'flex');
    assertEqual(bodyStyle.flexDirection, 'column');
}
