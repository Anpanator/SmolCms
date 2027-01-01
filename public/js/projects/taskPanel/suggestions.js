/**
 * Network loaders for the task panel's project and task autocomplete
 * suggestions. Pure sorting/filtering lives in normalize.js.
 */
import {get} from '../../api.js';
import {asObject} from '../../normalize.js';
import {RoutePath} from '../../routes.js';
import {
    buildProjectSuggestions,
    buildTaskSuggestions,
} from './normalize.js';

export async function loadProjectSuggestions(query, {signal}, excludedProjectIds) {
    const data = await get(
        `${RoutePath.API_PROJECTS}?q=${encodeURIComponent(query)}`,
        {signal},
    );
    return buildProjectSuggestions(asObject(data), excludedProjectIds);
}

export async function loadTaskSuggestions(query, {signal}, activeProjectId, excludedTaskIds) {
    const data = await get(
        `${RoutePath.API_PROJECT_TASK_SUGGEST}?q=${encodeURIComponent(query)}`,
        {signal},
    );
    return buildTaskSuggestions(asObject(data), activeProjectId, excludedTaskIds);
}
