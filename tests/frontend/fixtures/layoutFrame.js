import {assertEqual, assertTrue} from '../assert.js';

export const VIEWPORT_WIDTHS = [1024, 640, 480, 431, 430, 320];
export const THEMES = ['light', 'dark'];

/**
 * Creates one iframe with the production stylesheet loaded once. Resize the
 * frame and re-import fixtures instead of creating a new srcdoc frame for each
 * viewport or stage.
 */
export async function openMeasuredFrame({width = 1024, height = 800} = {}) {
    const frame = document.createElement('iframe');
    frame.style.width = `${width}px`;
    frame.style.height = `${height}px`;
    frame.style.border = '0';
    frame.srcdoc = `<!DOCTYPE html>
        <html><head><link rel="stylesheet" href="../../public/css/main.css">
        <style>html, body { margin: 0; padding: 0; }</style></head><body></body></html>`;
    const loaded = new Promise((resolve) => frame.addEventListener('load', resolve, {once: true}));
    document.getElementById('test-fixture').append(frame);
    await loaded;
    const doc = frame.contentDocument;
    const view = frame.contentWindow;
    assertTrue(doc !== null && view !== null, 'measured layout iframe must expose its document and window');
    assertEqual(view.innerWidth, width, `measured layout iframe viewport ${width}`);

    return {
        frame,
        doc,
        view,
        setViewport(viewportWidth) {
            frame.style.width = `${viewportWidth}px`;
            assertEqual(view.innerWidth, viewportWidth, `measured layout iframe viewport ${viewportWidth}`);
        },
        mount(source, prepare = null) {
            const clone = doc.importNode(source, true);
            if (prepare !== null) {
                prepare(clone);
            }
            doc.body.replaceChildren(clone);
            return clone;
        },
        clear() {
            doc.body.replaceChildren();
        },
        close() {
            frame.remove();
        },
    };
}

export function attachBoardLayout(panelElement) {
    const layout = document.createElement('div');
    layout.className = 'layout project-board-layout project-board-layout--panel-open';
    const sidebar = document.createElement('aside');
    sidebar.className = 'projects-sidebar';
    sidebar.textContent = 'Sidebar';
    const content = document.createElement('main');
    content.className = 'project-board-content';
    content.textContent = 'Board';
    layout.append(sidebar, content, panelElement);
    document.getElementById('test-fixture').append(layout);
    return layout;
}

/**
 * Caches intrinsic content widths for combinations whose computed styles are
 * identical (same container query band, media range, root font size, and
 * fixture content). Later samples at different widths compare actual widths to
 * the cached natural widths instead of cloning probes again.
 */
export function createMeasuredLayoutCache() {
    const intrinsicWidths = new Map();
    return {
        key(panel, parts = []) {
            const view = panel.ownerDocument.defaultView;
            assertTrue(view !== null, 'measured layout cache requires a window');
            const style = view.getComputedStyle(panel);
            const queryWidth = panel.getBoundingClientRect().width
                - Number.parseFloat(style.borderLeftWidth) - Number.parseFloat(style.borderRightWidth)
                - Number.parseFloat(style.paddingLeft) - Number.parseFloat(style.paddingRight);
            const queryBand = queryWidth <= 384 ? '384'
                : queryWidth <= 480 ? '480'
                    : queryWidth <= 768 ? '768' : 'wide';
            return JSON.stringify([
                ...parts,
                queryBand,
                view.innerWidth <= 768 ? 'compact-media' : 'wide-media',
                view.getComputedStyle(view.document.documentElement).fontSize,
            ]);
        },
        get(key) {
            return intrinsicWidths.get(key) ?? null;
        },
        set(key, widths) {
            intrinsicWidths.set(key, widths);
        },
    };
}
