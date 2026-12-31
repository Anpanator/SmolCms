/**
 * Shared image rating sidebar controls for image detail, tagme, and home
 * quick-filter views. Importing this module has no side effects.
 */
import {postJson} from './api.js';
import {el} from './dom.js';
import {clearMessage, createMessageBox, messageForStatus, showMessage} from './forms.js';
import {RoutePath} from './routes.js';

const RATING_URL = RoutePath.API_IMAGE_RATING;
const CONFIRM_LABEL = 'Confirm?';
export const IMAGE_RATING_OPTIONS = Object.freeze([
    Object.freeze({value: 'safe', label: 'Safe'}),
    Object.freeze({value: 'questionable', label: 'Questionable'}),
    Object.freeze({value: 'nudity', label: 'Nudity'}),
    Object.freeze({value: 'hardcore', label: 'Hardcore'}),
]);
const RATING_VALUES = new Set(IMAGE_RATING_OPTIONS.map((option) => option.value));

let nextRatingControlId = 1;

function createRatingSection(onSelect) {
    const headingId = `image-rating-title-${nextRatingControlId++}`;
    const buttons = new Map();
    const buttonGroup = el('div', {
        className: 'image-rating-buttons',
        attributes: {role: 'group', 'aria-labelledby': headingId},
    });
    for (const option of IMAGE_RATING_OPTIONS) {
        const button = el('button', {
            className: 'image-rating-button',
            attributes: {
                type: 'button',
                'data-rating': option.value,
                'aria-pressed': 'false',
            },
            children: option.label,
        });
        button.addEventListener('click', () => onSelect(option.value));
        buttons.set(option.value, button);
        buttonGroup.append(button);
    }
    const element = el('section', {
        className: 'image-rating',
        attributes: {'aria-labelledby': headingId},
        children: [
            el('h2', {className: 'sidebar-title', attributes: {id: headingId}, children: 'Rating'}),
            buttonGroup,
        ],
    });
    return {element, buttons};
}

/**
 * @param {{
 *   session?: *,
 *   status?: HTMLParagraphElement,
 *   signal?: AbortSignal|null,
 *   onChange?: (rating: string, imageId: number) => void,
 * }} [options]
 * @returns {{
 *   element: HTMLElement,
 *   update: (image: object|null) => void,
 *   cancel: () => void,
 * } | null}
 */
export function createImageRatingControl({
    session,
    status = createMessageBox(),
    signal = null,
    onChange = () => {},
} = {}) {
    if (!session?.getUser?.()) {
        return null;
    }

    const {element, buttons} = createRatingSection((rating) => handleClick(rating));
    element.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && armed !== null && !pending) {
            event.preventDefault();
            cancel();
        }
    });

    let imageId = null;
    let currentRating = null;
    let armed = null;
    let pending = false;
    let requestToken = 0;

    render();
    return {element, update, cancel};

    function update(image) {
        requestToken++;
        imageId = parseImageId(image?.id);
        currentRating = normalizeRating(image?.rating);
        armed = null;
        pending = false;
        render();
    }

    function cancel() {
        if (armed === null || pending) {
            return;
        }
        armed = null;
        render();
    }

    function handleClick(rating) {
        if (imageId === null || pending) {
            return;
        }
        if (rating === currentRating) {
            if (armed !== null) {
                cancel();
            }
            return;
        }
        if (armed !== rating) {
            armed = rating;
            render();
            return;
        }
        void submitRating(rating);
    }

    async function submitRating(rating) {
        const requestedImageId = imageId;
        if (requestedImageId === null || pending || signal?.aborted) {
            return;
        }
        const previousRating = currentRating;
        const token = ++requestToken;
        pending = true;
        render();
        clearMessage(status);
        try {
            const data = await postJson(RATING_URL, {imageId: requestedImageId, rating});
            if (signal?.aborted || token !== requestToken) {
                return;
            }
            currentRating = normalizeRating(data?.rating) ?? rating;
            armed = null;
            pending = false;
            render();
            onChange(currentRating, requestedImageId);
        } catch (error) {
            if (signal?.aborted || token !== requestToken) {
                return;
            }
            currentRating = previousRating;
            armed = null;
            pending = false;
            render();
            showMessage(status, messageForStatus(error?.status ?? 0));
        }
    }

    function render() {
        const unavailable = imageId === null;
        for (const option of IMAGE_RATING_OPTIONS) {
            const button = buttons.get(option.value);
            const isActive = currentRating === option.value;
            const isArmed = armed === option.value;
            const isPending = pending && isArmed;
            button.textContent = isArmed ? CONFIRM_LABEL : option.label;
            button.classList.toggle('image-rating-button--active', isActive);
            button.classList.toggle('image-rating-button--armed', isArmed);
            button.classList.toggle('image-rating-button--pending', isPending);
            button.setAttribute('aria-pressed', String(isActive));
            button.disabled = unavailable;
            button.setAttribute('aria-disabled', String(unavailable || pending));
        }
        element.classList.toggle('image-rating--pending', pending);
        element.setAttribute('aria-busy', String(pending));
    }
}

/**
 * Quick rating filter button group for the home sidebar. Shares the image
 * rating control's appearance without mutating any image.
 *
 * @param {{
 *   activeRating?: string|null,
 *   onSelect?: (rating: string) => void,
 * }} [options]
 * @returns {{
 *   element: HTMLElement,
 *   update: (activeRating: string|null) => void,
 * }}
 */
export function createImageRatingFilterControl({
    activeRating = null,
    onSelect = () => {},
} = {}) {
    let currentRating = normalizeRating(activeRating);
    const {element, buttons} = createRatingSection((rating) => onSelect(rating));
    render();
    return {element, update};

    function update(rating) {
        currentRating = normalizeRating(rating);
        render();
    }

    function render() {
        for (const option of IMAGE_RATING_OPTIONS) {
            const button = buttons.get(option.value);
            const isActive = currentRating === option.value;
            button.classList.toggle('image-rating-button--active', isActive);
            button.setAttribute('aria-pressed', String(isActive));
        }
    }
}

function parseImageId(value) {
    return Number.isSafeInteger(value) && value > 0 ? value : null;
}

function normalizeRating(value) {
    return typeof value === 'string' && RATING_VALUES.has(value) ? value : null;
}
