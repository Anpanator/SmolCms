/**
 * Endpoint builders for the task panel. The composition root injects the
 * shared route table and path builder so this module never hard-codes URLs.
 */
export function createTaskPanelApi(RoutePath, projectApiPath) {
    return Object.freeze({
        task: (taskId) => projectApiPath(RoutePath.API_PROJECT_TASK, {taskId}),
        updateTask: (taskId) => projectApiPath(RoutePath.API_PROJECT_TASK_UPDATE, {taskId}),
        deleteTask: (taskId) => projectApiPath(RoutePath.API_PROJECT_TASK_DELETE, {taskId}),
        taskState: (projectId, taskId) => projectApiPath(RoutePath.API_PROJECT_TASK_STATE, {
            projectId,
            taskId,
        }),
        addProject: (taskId) => projectApiPath(RoutePath.API_PROJECT_TASK_ADD_PROJECT, {taskId}),
        removeProject: (taskId) => projectApiPath(RoutePath.API_PROJECT_TASK_REMOVE_PROJECT, {taskId}),
        addDependency: (taskId) => projectApiPath(RoutePath.API_PROJECT_TASK_ADD_DEPENDENCY, {taskId}),
        removeDependency: (taskId) => projectApiPath(RoutePath.API_PROJECT_TASK_REMOVE_DEPENDENCY, {taskId}),
        comments: (taskId) => projectApiPath(RoutePath.API_PROJECT_TASK_COMMENTS, {taskId}),
        commentUpdate: (taskId, commentId) => projectApiPath(
            RoutePath.API_PROJECT_TASK_COMMENT_UPDATE,
            {taskId, commentId},
        ),
        commentDelete: (taskId, commentId) => projectApiPath(
            RoutePath.API_PROJECT_TASK_COMMENT_DELETE,
            {taskId, commentId},
        ),
        commentDecision: (taskId, commentId) => projectApiPath(
            RoutePath.API_PROJECT_TASK_COMMENT_DECISION,
            {taskId, commentId},
        ),
    });
}
