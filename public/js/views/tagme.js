/**
 * Tagme queue view: one random image awaiting tags with the shared image
 * details and tag-editing controls. Moderators can queue the current image for
 * deletion and move on to the next random image. Importing this module has no
 * side effects.
 */
import {get} from '../api.js';
import {el} from '../dom.js';
import {clearMessage, messageForStatus, showMessage} from '../forms.js';
import {createImageTaggingWorkspace} from '../imageTaggingWorkspace.js';
import {RoutePath} from '../routes.js';

const RANDOM_IMAGE_URL = RoutePath.API_TAGME_RANDOM;
const EMPTY_QUEUE_MESSAGE = 'No images are waiting for tags right now. Try again later.';

/**
 * @param {{
 *   session?: *,
 *   query?: URLSearchParams,
 *   signal?: AbortSignal|null,
 *   onCleanup?: (cleanup: () => void) => void,
 * }} [context]
 */
export function createTagmeView({session, query: _query, signal = null} = {}) {
    const nextButton = el('button', {
        className: 'button button--primary tagme-next-button',
        attributes: {type: 'button', disabled: ''},
        children: 'Next random image',
    });
    let isLoading = false;
    const workspace = createImageTaggingWorkspace({
        session,
        signal,
        layoutClassName: 'layout tagme-layout',
        layoutLabel: 'Tagme queue',
        sidebarClassName: 'sidebar',
        contentClassName: 'content tagme-content',
        defaultQuickTagsEnabled: true,
        clearStatusOnDelete: true,
        isDeleteUnavailable: () => isLoading,
        isHotkeyBlocked: () => isLoading,
        onControlsChanged: ({deleting}) => {
            nextButton.disabled = isLoading || deleting;
        },
        loadImage: () => loadRandomImage(),
        afterDelete: async (_image, _context, workspace) => {
            workspace.applyImage(null);
            await workspace.reload();
        },
    });
    const toolbar = el('div', {
        className: 'tagme-toolbar',
        children: [
            el('h1', {className: 'content-title', children: 'Tagme queue'}),
            nextButton,
        ],
    });
    workspace.content.prepend(toolbar);
    nextButton.addEventListener('click', () => void loadRandomImage());
    void workspace.reload();

    return workspace.element;

    async function loadRandomImage() {
        if (isLoading || workspace.isDeleting()) {
            return;
        }
        isLoading = true;
        workspace.refreshControls();
        clearMessage(workspace.status);
        try {
            const data = await get(RANDOM_IMAGE_URL, {signal});
            if (signal?.aborted) {
                return;
            }
            const image = data?.image ?? null;
            if (!image) {
                workspace.applyImage(null);
                showMessage(workspace.status, EMPTY_QUEUE_MESSAGE, 'info');
                return;
            }
            workspace.applyImage(image);
        } catch (error) {
            if (signal?.aborted) {
                return;
            }
            if (error?.status === 404) {
                workspace.applyImage(null);
                showMessage(workspace.status, EMPTY_QUEUE_MESSAGE, 'info');
                return;
            }
            showMessage(workspace.status, messageForStatus(error?.status ?? 0));
        } finally {
            isLoading = false;
            if (!signal?.aborted) {
                workspace.refreshControls();
            }
        }
    }
}
