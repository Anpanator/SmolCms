/**
 * Task detail side panel: core task fields, per-project state transitions,
 * dynamic project fields, dependencies, project memberships, comments/decisions,
 * and deletion. This module is the thin composition root; stateful sections and
 * controllers live in ./taskPanel/ and pure helpers are re-exported here.
 * Importing this module has no side effects.
 */
import {projectApiPath, RoutePath} from '../routes.js';
import {createTaskPanelApi} from './taskPanel/api.js';
import {createPanelElements} from './taskPanel/panelElements.js';
import {createTaskPanelRuntime} from './taskPanel/runtime.js';

export {normalizeComments, normalizeTaskDetail} from './taskPanel/normalize.js';
export {TASK_AUTO_SAVE_DELAY_MS} from './taskPanel/savePolicy.js';

/**
 * @param {{
 *   taskId?: number|string|null,
 *   projectId?: number|string|null,
 *   onOpenTask?: ((task: {taskId: *, projectId: *}) => void|Promise<void>)|null,
 *   onClose?: () => void,
 *   onTeardown?: () => void,
 *   onChanged?: (details?: {contentSave?: boolean}) => void|Promise<void>,
 *   onDeleteStart?: () => void,
 *   autoSaveDelayMs?: number,
 *   setTimeoutFn?: (callback: () => void, delay: number) => *,
 *   clearTimeoutFn?: (timerId: *) => void,
 *   nowFn?: () => number,
 *   eventTarget?: EventTarget,
 *   signal?: AbortSignal|null,
 * }} [options]
 * @returns {{element: HTMLElement, close: (options?: *) => Promise<boolean>,
 *   keepOpen: () => boolean, cancel: () => void, flush: (options?: *) => Promise<boolean>,
 *   reload: () => Promise<void>, syncState: Function, beginExternalMutation: Function}}
 */
export function createTaskPanel(options = {}) {
    const elements = createPanelElements();
    const api = createTaskPanelApi(RoutePath, projectApiPath);
    return createTaskPanelRuntime({options, elements, api});
}
