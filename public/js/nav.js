/**
 * Header navigation, rendered from session state.
 *
 * Anonymous: Home / Login / Register.
 * Logged in: Home / Upload Image / Tagme / user display name.
 * Moderators also see Mod Queue / Tag Queue / Delete Queue / Tags, then Tools
 * (Projects / Expense Calculator for Novice and higher), then Internal. The
 * account dropdown contains profile/settings, a nested Theme -> Light / Dark
 * menu, and logout. Dropdown submenus are plain nested lists whose visibility
 * is toggled purely by CSS (:hover / :focus-within).
 * Importing this module has no side effects.
 */
import {patchJson, postJson} from './api.js';
import {AccessLevel, accessLevelName, hasAccessLevel} from './accessLevel.js';
import {el} from './dom.js';
import {RoutePath, userProfileHref} from './routes.js';
import {applyTheme, isTheme} from './theme.js';

function navLink(path, label, activePath, isActive = activePath === path) {
    return el('a', {
        className: `nav-link${isActive ? ' active' : ''}`,
        attributes: { href: path },
        children: label,
    });
}

function navItem(children) {
    return el('li', { className: 'nav-item', children });
}

function internalNavItem(activePath) {
    const isActive = activePath === RoutePath.USER_MANAGEMENT
        || activePath === RoutePath.GLOBAL_SETTINGS
        || activePath === RoutePath.AUDIT_LOG;
    return el('li', {
        className: 'nav-item has-submenu internal-nav-item',
        children: [
            el('button', {
                className: `nav-link nav-submenu-trigger internal-nav-trigger${isActive ? ' active' : ''}`,
                attributes: {type: 'button', 'aria-haspopup': 'true'},
                children: 'Internal',
            }),
            el('ul', {
                className: 'submenu',
                children: [
                    el('li', {
                        className: 'submenu-item',
                        children: navLink(RoutePath.USER_MANAGEMENT, 'User Management', activePath),
                    }),
                    el('li', {
                        className: 'submenu-item',
                        children: navLink(RoutePath.GLOBAL_SETTINGS, 'Global Settings', activePath),
                    }),
                    el('li', {
                        className: 'submenu-item',
                        children: navLink(RoutePath.AUDIT_LOG, 'Audit Log', activePath),
                    }),
                ],
            }),
        ],
    });
}

function toolsNavItem(activePath) {
    const isActive = activePath === RoutePath.PROJECTS
        || activePath === RoutePath.EXPENSE_CALCULATOR;
    return el('li', {
        className: 'nav-item has-submenu tools-nav-item',
        children: [
            el('button', {
                className: `nav-link nav-submenu-trigger tools-nav-trigger${isActive ? ' active' : ''}`,
                attributes: {type: 'button', 'aria-haspopup': 'true'},
                children: 'Tools',
            }),
            el('ul', {
                className: 'submenu tools-submenu',
                children: [
                    el('li', {
                        className: 'submenu-item',
                        children: navLink(RoutePath.PROJECTS, 'Projects', activePath),
                    }),
                    el('li', {
                        className: 'submenu-item',
                        children: navLink(RoutePath.EXPENSE_CALCULATOR, 'Expense Calculator', activePath),
                    }),
                ],
            }),
        ],
    });
}

function sessionItems(user, activePath) {
    if (user) {
        const items = [
            navItem(navLink(RoutePath.START_PAGE, 'Home', activePath)),
            navItem(navLink(RoutePath.UPLOAD_IMAGE, 'Upload Image', activePath)),
            navItem(navLink(RoutePath.TAGME_QUEUE, 'Tagme', activePath)),
        ];
        if (hasAccessLevel(user, AccessLevel.MOD)) {
            items.push(navItem(navLink(RoutePath.IMAGE_REVIEW, 'Mod Queue', activePath)));
            items.push(navItem(navLink(RoutePath.TAG_QUEUE, 'Tag Queue', activePath)));
            items.push(navItem(navLink(RoutePath.DELETE_QUEUE, 'Delete Queue', activePath)));
            items.push(navItem(navLink(RoutePath.TAGS_PAGE, 'Tags', activePath)));
        }
        if (hasAccessLevel(user, AccessLevel.NOVICE)) {
            items.push(toolsNavItem(activePath));
        }
        if (hasAccessLevel(user, AccessLevel.MOD)) {
            items.push(internalNavItem(activePath));
        }
        return items;
    }
    return [
        navItem(navLink(RoutePath.START_PAGE, 'Home', activePath)),
        navItem(navLink(RoutePath.LOGIN, 'Login', activePath)),
        navItem(navLink(RoutePath.REGISTER, 'Register', activePath)),
    ];
}

/**
 * Header navigation with session-aware items and an account dropdown.
 *
 * @param {{ session: *, navigate: Function, root?: HTMLElement }} deps
 * @returns {{ element: HTMLElement, setActive: (path: string) => void, destroy: () => void }}
 */
export function createHeaderNav({ session, navigate, root = document.documentElement }) {
    const nav = el('nav', { className: 'top-nav', attributes: { 'aria-label': 'Main navigation' } });
    const list = el('ul', { className: 'nav-list' });
    nav.append(list);

    let activePath = null;
    let renderedUser = session.getUser();
    let renderedUserId = renderedUser?.id ?? null;
    let renderedQuickTags = session.getQuickTagsEnabled?.() ?? false;
    let themePending = false;
    let themeRequestVersion = 0;
    let themeError = '';
    const ownerDocument = nav.ownerDocument;
    const ownerWindow = ownerDocument.defaultView ?? window;
    let viewportListenersInstalled = false;

    function currentTheme() {
        return typeof session.getTheme === 'function' ? session.getTheme() : 'light';
    }

    /**
     * Keep the nested flyout inside the visual viewport. Absolute offsets are
     * calculated from the menu's current rect so this also works after scroll.
     */
    function positionThemeMenu(menu) {
        const submenu = menu.querySelector('.theme-submenu');
        if (!submenu || !nav.isConnected) {
            return;
        }
        // Override the fixed no-JS fallback before applying measured offsets.
        submenu.style.position = 'absolute';
        submenu.style.inset = 'auto';
        const margin = 8;
        const viewportWidth = Math.max(
            0,
            ownerDocument.documentElement.clientWidth || ownerWindow.innerWidth,
        );
        const viewportHeight = Math.max(
            0,
            ownerWindow.innerHeight || ownerDocument.documentElement.clientHeight,
        );
        const availableWidth = Math.max(0, viewportWidth - margin * 2);
        const availableHeight = Math.max(0, viewportHeight - margin * 2);
        // The min() preserves the normal 12rem width when there is room and
        // prevents the stylesheet minimum from defeating a narrow clamp.
        submenu.style.minWidth = `min(12rem, ${availableWidth}px)`;
        submenu.style.maxWidth = `${availableWidth}px`;
        submenu.style.maxHeight = `${availableHeight}px`;
        submenu.style.overflowY = 'auto';

        const menuRect = menu.getBoundingClientRect();
        const width = submenu.offsetWidth;
        const height = submenu.offsetHeight;
        const rightSpace = viewportWidth - menuRect.right - margin;
        const leftSpace = menuRect.left - margin;
        const desiredLeft = rightSpace >= width || rightSpace >= leftSpace
            ? menuRect.right
            : menuRect.left - width;
        const maximumLeft = Math.max(margin, viewportWidth - width - margin);
        const left = Math.min(Math.max(desiredLeft, margin), maximumLeft);
        const maximumTop = Math.max(margin, viewportHeight - height - margin);
        const top = Math.min(Math.max(menuRect.top, margin), maximumTop);

        submenu.style.left = `${left - menuRect.left}px`;
        submenu.style.right = 'auto';
        submenu.style.top = `${top - menuRect.top}px`;
    }

    function positionThemeMenus() {
        if (!nav.isConnected) {
            return;
        }
        installViewportListeners();
        for (const menu of nav.querySelectorAll('.account-theme-menu')) {
            positionThemeMenu(menu);
        }
    }

    function positionOpenThemeMenus() {
        if (!nav.isConnected) {
            removeViewportListeners();
            return;
        }
        positionThemeMenus();
    }

    function installViewportListeners() {
        if (viewportListenersInstalled || !nav.isConnected) {
            return;
        }
        viewportListenersInstalled = true;
        ownerWindow.addEventListener('resize', positionOpenThemeMenus);
        ownerDocument.addEventListener('scroll', positionOpenThemeMenus, true);
    }

    function removeViewportListeners() {
        if (!viewportListenersInstalled) {
            return;
        }
        viewportListenersInstalled = false;
        ownerWindow.removeEventListener('resize', positionOpenThemeMenus);
        ownerDocument.removeEventListener('scroll', positionOpenThemeMenus, true);
    }

    function handleThemeMenuEvent(event) {
        const menu = event.target?.closest?.('.account-theme-menu');
        if (!menu || !nav.contains(menu)) {
            return;
        }
        installViewportListeners();
        positionThemeMenu(menu);
    }

    nav.addEventListener('focusin', handleThemeMenuEvent);
    nav.addEventListener('pointerover', handleThemeMenuEvent);
    nav.addEventListener('mouseover', handleThemeMenuEvent);

    function updateThemeChoices() {
        const selectedTheme = currentTheme();
        for (const button of nav.querySelectorAll('.theme-choice')) {
            const selected = button.dataset.theme === selectedTheme;
            button.setAttribute('aria-pressed', String(selected));
            // Keep the choice focusable while its activation is blocked by
            // selectTheme()'s pending guard. Native disabling blurs the button
            // and consequently closes the focus-within submenu on keyboard use.
            button.disabled = false;
            button.setAttribute('aria-disabled', String(themePending));
        }
        const error = nav.querySelector('.theme-error');
        if (error !== null) {
            error.textContent = themeError;
            error.hidden = themeError === '';
        }
        positionThemeMenus();
    }

    const unsubscribe = session.subscribe((user, quickTagsEnabled) => {
        const nextUserId = user?.id ?? null;
        const identityChanged = nextUserId !== renderedUserId;
        const shouldRender = identityChanged
            || user !== renderedUser
            || quickTagsEnabled !== renderedQuickTags;
        if (identityChanged) {
            // A late response for the previous account must not change the new
            // account's selection or re-enable its buttons.
            themeRequestVersion++;
            themePending = false;
            themeError = '';
        }
        renderedUser = user;
        renderedUserId = nextUserId;
        renderedQuickTags = quickTagsEnabled;
        if (shouldRender) {
            render(user);
        } else {
            // Theme-only notifications update the existing buttons instead of
            // replacing them, preserving keyboard focus in the submenu.
            updateThemeChoices();
        }
    });

    function buildLogoutButton() {
        const button = el('button', {
            className: 'nav-logout button button--link',
            attributes: { type: 'button' },
            children: 'Logout',
        });
        button.addEventListener('click', async () => {
            try {
                await postJson(RoutePath.LOGOUT);
            } catch {
                // logout is best effort: the session refresh below decides the UI state
            }
            try {
                await session.refresh();
            } catch {
                // The refresh itself failed (offline or a stale session the
                // backend rejected). Do not keep presenting a logged-in UI.
                session.setUser(null);
            }
            navigate(RoutePath.START_PAGE);
        });
        return button;
    }

    async function selectTheme(nextTheme) {
        if (themePending || !isTheme(nextTheme)) {
            return;
        }
        const userId = session.getUser()?.id;
        if (userId === null || userId === undefined) {
            return;
        }

        const requestVersion = ++themeRequestVersion;
        themePending = true;
        themeError = '';
        updateThemeChoices();
        try {
            const data = await patchJson(RoutePath.API_PROFILE_THEME, {theme: nextTheme});
            if (requestVersion !== themeRequestVersion || session.getUser()?.id !== userId) {
                return;
            }
            if (!isTheme(data?.theme)) {
                throw new Error('The server returned an invalid theme.');
            }
            // setTheme notifies the bootstrap subscriber, which applies the
            // root theme synchronously. Apply here as well for standalone nav
            // users; both operations are idempotent.
            session.setTheme(data.theme);
            applyTheme(data.theme, root);
        } catch {
            if (requestVersion !== themeRequestVersion || session.getUser()?.id !== userId) {
                return;
            }
            // Neither the session nor the root is changed on failure, so the
            // previous selection and palette remain visible.
            themeError = 'Could not save the theme. Please try again.';
        } finally {
            if (requestVersion === themeRequestVersion) {
                themePending = false;
                updateThemeChoices();
            }
        }
    }

    function buildThemeMenu() {
        const choices = ['light', 'dark'].map((theme) => {
            const button = el('button', {
                className: `nav-link theme-choice theme-option theme-option--${theme}`,
                attributes: {
                    type: 'button',
                    'data-theme': theme,
                    'aria-pressed': 'false',
                },
                children: theme === 'light' ? 'Light' : 'Dark',
            });
            button.addEventListener('click', () => void selectTheme(theme));
            button.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    if (!event.repeat) {
                        void selectTheme(theme);
                    }
                }
            });
            return el('li', {className: 'submenu-item', children: button});
        });
        const error = el('li', {
            className: 'submenu-item theme-error',
            attributes: {role: 'alert', 'aria-live': 'polite', hidden: 'hidden'},
        });

        return el('li', {
            className: 'nav-item has-submenu account-theme-menu',
            children: [
                el('button', {
                    className: 'nav-link nav-submenu-trigger theme-menu-trigger',
                    attributes: {type: 'button', 'aria-haspopup': 'true'},
                    children: 'Theme',
                }),
                el('ul', {
                    className: 'submenu theme-submenu',
                    children: [...choices, error],
                }),
            ],
        });
    }

    function buildAccountDropdown(user) {
        const profileHref = userProfileHref(user.id);
        const accountLinks = [];
        if (profileHref !== null) {
            accountLinks.push(el('li', {
                className: 'submenu-item',
                children: navLink(profileHref, 'Profile', activePath, activePath === RoutePath.USER_PROFILE),
            }));
        }
        accountLinks.push(el('li', {
            className: 'submenu-item',
            children: navLink(RoutePath.SETTINGS, 'Settings', activePath),
        }));
        accountLinks.push(buildThemeMenu());
        accountLinks.push(el('li', {
            className: 'submenu-item submenu-label',
            children: `Access level: ${accessLevelName(user.accessLevel)}`,
        }));
        accountLinks.push(el('li', {className: 'submenu-item', children: buildLogoutButton()}));

        return el('li', {
            className: 'nav-item has-submenu account-menu',
            children: [
                el('button', {
                    className: 'nav-link nav-submenu-trigger',
                    attributes: {
                        type: 'button',
                        'aria-haspopup': 'true',
                    },
                    children: user.displayName,
                }),
                el('ul', {
                    className: 'submenu account-submenu',
                    children: accountLinks,
                }),
            ],
        });
    }

    function render(user) {
        const activeElement = ownerDocument.activeElement;
        const restoreThemeChoice = activeElement !== null
            && nav.contains(activeElement)
            && activeElement.classList.contains('theme-choice');
        const focusedTheme = restoreThemeChoice ? activeElement.dataset.theme : null;
        const restoreThemeTrigger = activeElement !== null
            && nav.contains(activeElement)
            && activeElement.classList.contains('theme-menu-trigger');
        const items = sessionItems(user, activePath);
        if (user) {
            items.push(buildAccountDropdown(user));
        }
        list.replaceChildren(...items);
        updateThemeChoices();
        if ((restoreThemeChoice || restoreThemeTrigger) && nav.isConnected) {
            // A replacement submenu is visibility:hidden until its ancestor
            // has focus. Reopen the account and Theme levels in order before
            // focusing the choice; focusing the hidden replacement directly is
            // refused by Chromium and leaves the error submenu closed.
            nav.querySelector('.account-menu > .nav-submenu-trigger')?.focus({preventScroll: true});
            const themeTrigger = nav.querySelector('.theme-menu-trigger');
            themeTrigger?.focus({preventScroll: true});
            if (restoreThemeChoice) {
                for (const button of nav.querySelectorAll('.theme-choice')) {
                    if (button.dataset.theme === focusedTheme) {
                        button.focus({preventScroll: true});
                        break;
                    }
                }
            }
        }
    }

    render(session.getUser());

    return {
        element: nav,
        setActive(path) {
            activePath = path;
            render(session.getUser());
        },
        destroy() {
            themeRequestVersion++;
            themePending = false;
            nav.removeEventListener('focusin', handleThemeMenuEvent);
            nav.removeEventListener('pointerover', handleThemeMenuEvent);
            nav.removeEventListener('mouseover', handleThemeMenuEvent);
            removeViewportListeners();
            unsubscribe();
        },
    };
}
