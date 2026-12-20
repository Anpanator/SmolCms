/**
 * Explicit store for the panel's two relationship draft objects. The action
 * sections own the DOM rows and metadata; this store owns which draft is
 * currently active and its serialized capture for refreshes.
 */
import {captureDependencyDraft, captureProjectDraft} from './normalize.js';

export function createDraftStore() {
    let dependency = null;
    let project = null;
    return {
        get dependency() {
            return dependency;
        },
        set dependency(draft) {
            dependency = draft;
        },
        get project() {
            return project;
        },
        set project(draft) {
            project = draft;
        },
        hasPendingActionDraft() {
            return dependency?.pending === true || project?.pending === true;
        },
        captureDependency() {
            return captureDependencyDraft(dependency);
        },
        captureProject() {
            return captureProjectDraft(project);
        },
        clear() {
            dependency = null;
            project = null;
        },
    };
}
